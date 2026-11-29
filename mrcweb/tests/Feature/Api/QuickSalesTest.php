<?php

namespace Tests\Feature\Api;

use App\Models\Document;
use App\Models\Payment;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\RegistersCompany;
use Tests\TestCase;

/**
 * HIZLI SATIŞ — POS (1. adım).
 *
 * Kilitlenen sözleşme: `POST /quick-sales` yalnızca TASLAK SATIŞ SİPARİŞİ açar.
 * Bu aşamada fatura/stok/tahsilat/fiş YOK; ödeme niyeti siparişin
 * `channel_meta` alanında saklanır. Faturalandırma ayrı (atomik) uçtadır.
 */
class QuickSalesTest extends TestCase
{
    use RefreshDatabase;
    use RegistersCompany;

    /** @var array<string,mixed> */
    protected array $a = [];

    protected int $partyId = 0;

    protected int $productId = 0;

    protected int $warehouseId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = $this->register('pos@firma.test', 'Pos Firmasi');
        $h = $this->a['headers'];

        $this->partyId = $this->apiPost('/api/v1/parties', ['name' => 'Perakende Müşteri', 'type' => 'customer'], $h)
            ->assertCreated()->json('party.id');

        $this->productId = $this->apiPost('/api/v1/products', ['name' => 'POS Ürünü', 'sale_price' => 100], $h)
            ->assertCreated()->json('product.id');

        $this->warehouseId = $this->defaultWarehouseId($this->a);

        // Açılış stoğu: 10 adet, maliyet 40.
        $this->apiPost('/api/v1/stock-movements', [
            'product_id' => $this->productId,
            'warehouse_id' => $this->warehouseId,
            'type' => 'in',
            'quantity' => 10,
            'unit_cost' => 40,
        ], $h)->assertCreated();
    }

    /** @return array<string,mixed> */
    protected function satis(array $ek = []): array
    {
        return array_merge([
            'party_id' => $this->partyId,
            'items' => [['product_id' => $this->productId, 'quantity' => 2, 'unit_price' => 100]],
        ], $ek);
    }

    /** Satış siparişini atomik adımda faturalandırır. */
    protected function faturalandir(int $siparisId, ?array $headers = null): TestResponse
    {
        return $this->apiPost(
            "/api/v1/quick-sales/{$siparisId}/invoice",
            [],
            $headers ?? $this->a['headers']
        );
    }

    public function test_hizli_satis_satis_siparisi_acar_stok_tahsilat_fis_yok(): void
    {
        $res = $this->apiPost('/api/v1/quick-sales', $this->satis([
            'payment_method' => 'cash',
            'amount_tendered' => 250,
        ]), $this->a['headers'])->assertCreated();

        $sale = $res->json('sale');
        $doc = $sale['document'];

        $this->assertSame('sales_order', $doc['type']);
        $this->assertSame('draft', $doc['status']);
        $this->assertStringStartsWith('SIP-', $doc['serial']);
        $this->assertNull($doc['due_date']);
        $this->assertNull($sale['payment']);
        $this->assertSame('draft', $sale['document_status']);
        $this->assertNull($sale['receipt_pdf_url']);
        $this->assertNull($res->json('receipt_pdf_url'));
        $this->assertSame('Satış siparişi oluşturuldu.', $res->json('message'));
        $this->assertSame(10.0, (float) $res->json('change'));

        // Satırlar ve toplamlar sunucuda hesaplanır (2x100 + %20 KDV).
        $this->assertEqualsWithDelta(
            (float) $doc['subtotal'] - (float) $doc['discount_total'] + (float) $doc['tax_total'],
            (float) $doc['grand_total'],
            0.01
        );

        // Ödeme niyeti siparişte saklanır; faturalandırma adımı bunu okur.
        $meta = $doc['channel_meta'];
        $this->assertSame('cash', $meta['payment_method']);
        $this->assertSame(250.0, (float) $meta['amount_tendered']);
        $this->assertSame(10.0, (float) $meta['change']);

        // HİÇ stok/tahsilat/fiş hareketi oluşmadı.
        $this->assertSame(10.0, (float) $this->apiGet("/api/v1/products/{$this->productId}", $this->a['headers'])
            ->assertOk()->json('product.stock_quantity'));
        $this->assertSame(0, StockMovement::where('company_id', $this->a['company_id'])
            ->where('type', 'out')->count());
        $this->assertSame(0, Payment::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(0, Document::where('company_id', $this->a['company_id'])
            ->where('type', Document::TYPE_INVOICE)->count());
    }

    public function test_alinan_tutar_yetersizse_siparis_bile_acilmaz(): void
    {
        $this->apiPost('/api/v1/quick-sales', $this->satis(['amount_tendered' => 10]), $this->a['headers'])
            ->assertStatus(422)->assertJsonValidationErrors('amount_tendered');

        // Yarı satış kalmadı: belge, stok hareketi ve tahsilat yok.
        $this->assertSame(0, Document::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(0, Payment::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(0, StockMovement::where('company_id', $this->a['company_id'])
            ->where('type', 'out')->count());
    }

    public function test_fis_pdf_yalniz_faturalandirilan_satis_icindir(): void
    {
        $res = $this->apiPost('/api/v1/quick-sales', $this->satis(), $this->a['headers'])->assertCreated();
        $siparisId = $res->json('sale.document.id');

        // Sipariş için fiş yok (controller type=invoice zorunlu kılar).
        $this->apiGet("/api/v1/quick-sales/{$siparisId}/receipt.pdf", $this->a['headers'])->assertNotFound();

        $faturaId = $this->faturalandir($siparisId)->assertCreated()->json('sale.document.id');

        foreach (['80', 'a5'] as $boyut) {
            $pdf = $this->apiGet("/api/v1/quick-sales/{$faturaId}/receipt.pdf?size={$boyut}&inline=1", $this->a['headers'])
                ->assertOk();
            $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
            $this->assertStringStartsWith('%PDF', $pdf->getContent());
        }

        $this->apiGet("/api/v1/quick-sales/{$faturaId}/receipt.pdf?size=99", $this->a['headers'])->assertStatus(422);
    }

    public function test_baska_firmanin_fisi_gorunmez(): void
    {
        $res = $this->apiPost('/api/v1/quick-sales', $this->satis(), $this->a['headers'])->assertCreated();
        $faturaId = $this->faturalandir($res->json('sale.document.id'))->json('sale.document.id');

        $b = $this->register('pos-b@firma.test', 'Pos B Firmasi');
        $this->apiGet("/api/v1/quick-sales/{$faturaId}/receipt.pdf", $b['headers'])->assertNotFound();
    }

    public function test_pos_modulu_kapalinca_uc_kapanir(): void
    {
        $this->apiPatch('/api/v1/modules/pos', ['enabled' => false], $this->a['headers'])->assertOk();

        $this->apiPost('/api/v1/quick-sales', $this->satis(), $this->a['headers'])
            ->assertForbidden()->assertJsonPath('code', 'module_disabled');
    }

    public function test_odeme_yontemi_ve_hesap_niyet_olarak_saklanir(): void
    {
        $hesapId = $this->apiPost('/api/v1/bank-accounts', [
            'name' => 'POS Kasası', 'type' => 'cash',
        ], $this->a['headers'])->assertCreated()->json('bank_account.id');

        $res = $this->apiPost('/api/v1/quick-sales', $this->satis([
            'payment_method' => 'card',
            'bank_account_id' => $hesapId,
        ]), $this->a['headers'])->assertCreated();

        $this->assertSame('card', $res->json('sale.document.channel_meta.payment_method'));
        $this->assertSame($hesapId, (int) $res->json('sale.document.channel_meta.bank_account_id'));
        $this->assertSame(0.0, (float) $res->json('change'));

        // Niyet faturalandırmada gerçek payment'a taşınır.
        $fatura = $this->faturalandir($res->json('sale.document.id'))->assertCreated();
        $this->assertSame('card', $fatura->json('sale.payment.method'));
        $odeme = Payment::where('document_id', $fatura->json('sale.document.id'))->firstOrFail();
        $this->assertSame($hesapId, (int) $odeme->bank_account_id);
    }

    public function test_pos_fiyat_sinifi_kaleme_islenir(): void
    {
        $res = $this->apiPost('/api/v1/quick-sales', $this->satis([
            'items' => [[
                'product_id' => $this->productId,
                'quantity' => 1,
                'unit_price' => 100,
                'price_currency_code' => 'USD',
            ]],
        ]), $this->a['headers'])->assertCreated();

        $siparisId = $res->json('sale.document.id');
        $this->assertSame('USD', Document::findOrFail($siparisId)->items()->first()->price_currency_code);

        // Dönüşümde fiyat sınıfı kaybolmaz.
        $faturaId = $this->faturalandir($siparisId)->assertCreated()->json('sale.document.id');
        $this->assertSame('USD', Document::findOrFail($faturaId)->items()->first()->price_currency_code);

        // Geçersiz sınıf kodu 422 verir (sessizce yutulmaz).
        $this->apiPost('/api/v1/quick-sales', $this->satis([
            'items' => [[
                'product_id' => $this->productId,
                'quantity' => 1,
                'unit_price' => 100,
                'price_currency_code' => 'XXX',
            ]],
        ]), $this->a['headers'])->assertUnprocessable();
    }

    public function test_yeni_olusturulan_cari_hizli_satta_kullanilabilir(): void
    {
        $h = $this->a['headers'];

        // Arayüzde yeni cari açılır açılmaz POS'ta seçilebilir olmalı.
        $newPartyId = $this->apiPost('/api/v1/parties', [
            'name' => 'Yeni Pos Musterisi '.uniqid(),
            'type' => 'customer',
        ], $h)->assertCreated()->json('party.id');

        $this->assertNotNull($newPartyId);

        $res = $this->apiPost('/api/v1/quick-sales', $this->satis([
            'party_id' => $newPartyId,
        ]), $h)->assertCreated();

        $this->assertSame(1, Document::where('company_id', $this->a['company_id'])
            ->where('party_id', $newPartyId)->count());
        $this->assertSame(0, Payment::where('company_id', $this->a['company_id'])
            ->where('party_id', $newPartyId)->count());

        $this->faturalandir($res->json('sale.document.id'))->assertCreated();
        $this->assertSame(1, Payment::where('company_id', $this->a['company_id'])
            ->where('party_id', $newPartyId)->count());
    }
}
