<?php

namespace Tests\Feature\Api;

use App\Models\Document;
use App\Models\Party;
use App\Models\Payment;
use App\Models\StockMovement;
use App\Services\PartyBalance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RegistersCompany;
use Tests\TestCase;

/**
 * HIZLI SATIŞ — POS (satış anı).
 *
 * Kilitlenen sözleşme: `POST /quick-sales` TEK çağrıda ihraç faturası + stok
 * çıkışı + tam tahsilat + para üstü + fiş yazar. Satış siparişi oluşmaz;
 * cari bakiye ve raporlar bu faturadan beslenir.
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

    public function test_hizli_satis_tek_adimda_ihrac_fatura_stok_tahsilat_fis_yazar(): void
    {
        $res = $this->apiPost('/api/v1/quick-sales', $this->satis([
            'payment_method' => 'cash',
            'amount_tendered' => 250,
        ]), $this->a['headers'])->assertCreated();

        $sale = $res->json('sale');
        $doc = $sale['document'];

        $this->assertSame('invoice', $doc['type']);
        $this->assertSame('paid', $doc['status']);
        $this->assertStringStartsWith('FTR-', $doc['serial']);
        $this->assertNotNull($doc['due_date']);
        $this->assertSame('Satış tamamlandı.', $res->json('message'));
        $this->assertSame(10.0, (float) $res->json('change'));

        // Satırlar ve toplamlar sunucuda hesaplanır (2x100 + %20 KDV).
        $this->assertEqualsWithDelta(
            (float) $doc['subtotal'] - (float) $doc['discount_total'] + (float) $doc['tax_total'],
            (float) $doc['grand_total'],
            0.01
        );

        // TEK belge: satış siparişi/dönüşüm yok, çift muhasebe yok.
        $this->assertNull($doc['converted_from_id']);
        $this->assertSame(0, Document::where('company_id', $this->a['company_id'])
            ->where('type', Document::TYPE_SALES_ORDER)->count());
        $this->assertSame(1, Document::where('company_id', $this->a['company_id'])
            ->where('type', Document::TYPE_INVOICE)->count());

        // Ödeme niyeti metadata'da; resmileştirme işareti henüz yok.
        $meta = $doc['channel_meta'];
        $this->assertSame('cash', $meta['payment_method']);
        $this->assertSame(250.0, (float) $meta['amount_tendered']);
        $this->assertSame(10.0, (float) $meta['change']);
        $this->assertFalse($meta['formalized']);

        // Payment satış anında gerçekten yazıldı.
        $this->assertNotNull($sale['payment']);
        $this->assertSame('cash', $sale['payment']['method']);
        $this->assertSame('paid', $sale['document_status']);
        $this->assertEqualsWithDelta((float) $doc['grand_total'], (float) $sale['payment']['amount'], 0.01);
        $odeme = Payment::where('document_id', $doc['id'])->firstOrFail();
        $this->assertSame('in', $odeme->direction);
        $this->assertSame(10.0, (float) $odeme->change_amount);
        $this->assertSame(1, Payment::where('company_id', $this->a['company_id'])->count());

        // Fiş satış anında geçerli.
        $this->assertSame("/api/v1/quick-sales/{$doc['id']}/receipt.pdf", $sale['receipt_pdf_url']);
        $this->assertSame($sale['receipt_pdf_url'], $res->json('receipt_pdf_url'));

        // Stok düştü (10 → 8), çıkış hareketi fatura serisini izler.
        $this->assertSame(8.0, (float) $this->apiGet("/api/v1/products/{$this->productId}", $this->a['headers'])
            ->assertOk()->json('product.stock_quantity'));
        $this->assertSame(1, StockMovement::where('company_id', $this->a['company_id'])
            ->where('type', 'out')->where('reference', 'issue:'.$doc['id'])->count());

        // Cari bakiye: ihraç fatura satış, bağlı tahsilat makbuz olarak sayılır.
        $bakiye = PartyBalance::for(Party::findOrFail($this->partyId));
        $this->assertEqualsWithDelta((float) $doc['grand_total'], (float) $bakiye['totals']['sales_total'], 0.01);
        $this->assertEqualsWithDelta((float) $doc['grand_total'], (float) $bakiye['totals']['receipts_total'], 0.01);
        $this->assertSame(0.0, round((float) $bakiye['totals']['balance'], 4));
    }

    public function test_alinan_tutar_yetersizse_hicbir_kayit_yazilmaz(): void
    {
        $this->apiPost('/api/v1/quick-sales', $this->satis(['amount_tendered' => 10]), $this->a['headers'])
            ->assertStatus(422)->assertJsonValidationErrors('amount_tendered');

        // Yarı satış kalmadı: belge, stok hareketi ve tahsilat yok.
        $this->assertSame(0, Document::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(0, Payment::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(0, StockMovement::where('company_id', $this->a['company_id'])
            ->where('type', 'out')->count());
    }

    public function test_fis_pdf_satis_anoninda_alinabilir(): void
    {
        $res = $this->apiPost('/api/v1/quick-sales', $this->satis(), $this->a['headers'])->assertCreated();
        $faturaId = $res->json('sale.document.id');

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
        $faturaId = $this->apiPost('/api/v1/quick-sales', $this->satis(), $this->a['headers'])
            ->assertCreated()->json('sale.document.id');

        $b = $this->register('pos-b@firma.test', 'Pos B Firmasi');
        $this->apiGet("/api/v1/quick-sales/{$faturaId}/receipt.pdf", $b['headers'])->assertNotFound();
    }

    public function test_pos_modulu_kapalinca_uc_kapanir(): void
    {
        $this->apiPatch('/api/v1/modules/pos', ['enabled' => false], $this->a['headers'])->assertOk();

        $this->apiPost('/api/v1/quick-sales', $this->satis(), $this->a['headers'])
            ->assertForbidden()->assertJsonPath('code', 'module_disabled');
    }

    public function test_odeme_yontemi_ve_hesap_paymenta_islenir(): void
    {
        $hesapId = $this->apiPost('/api/v1/bank-accounts', [
            'name' => 'POS Kasası', 'type' => 'cash',
        ], $this->a['headers'])->assertCreated()->json('bank_account.id');

        $res = $this->apiPost('/api/v1/quick-sales', $this->satis([
            'payment_method' => 'card',
            'bank_account_id' => $hesapId,
        ]), $this->a['headers'])->assertCreated();

        $this->assertSame('card', $res->json('sale.payment.method'));
        $this->assertSame('card', $res->json('sale.document.channel_meta.payment_method'));
        $this->assertSame($hesapId, (int) $res->json('sale.document.channel_meta.bank_account_id'));
        $this->assertSame(0.0, (float) $res->json('change'));

        $odeme = Payment::where('document_id', $res->json('sale.document.id'))->firstOrFail();
        $this->assertSame('card', $odeme->method);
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

        $faturaId = $res->json('sale.document.id');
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

        $this->assertSame('invoice', $res->json('sale.document.type'));
        $this->assertSame(1, Document::where('company_id', $this->a['company_id'])
            ->where('party_id', $newPartyId)->count());
        $this->assertSame(1, Payment::where('company_id', $this->a['company_id'])
            ->where('party_id', $newPartyId)->count());
        $this->assertNotNull($res->json('sale.payment.id'));
    }
}
