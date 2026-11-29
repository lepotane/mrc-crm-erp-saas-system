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
 * HIZLI SATIŞ — satış anı (gayriresmî sipariş).
 *
 * Kilitlenen sözleşme: `POST /quick-sales` TEK çağrıda ONAYLI SATIŞ SİPARİŞİ
 * (`confirmed`, `origin=mrc`, SIP serisi) + TEK stok çıkışı açar. Fatura ve FTR
 * serisi bu aşamada YOK; para alındıysa TEK payment yazılır, alınmadıysa kredi
 * satışıdır (cari borç). Fiş URL'i yalnız resmileştirmede üretilir.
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

    public function test_hizli_satis_onayli_satis_siparisiolarak_stok_duser_fatura_olmaz(): void
    {
        $res = $this->apiPost('/api/v1/quick-sales', $this->satis([
            'payment_method' => 'cash',
            'amount_tendered' => 250,
        ]), $this->a['headers'])->assertCreated();

        $sale = $res->json('sale');
        $doc = $sale['document'];

        $this->assertSame('Satış fişi oluşturuldu.', $res->json('message'));
        $this->assertSame('sales_order', $doc['type']);
        $this->assertSame('confirmed', $doc['status']);
        $this->assertStringStartsWith('SIP-', $doc['serial']);
        $this->assertNull($doc['due_date']);
        $this->assertNull($doc['converted_from_id']);
        $this->assertSame('mrc', Document::findOrFail($doc['id'])->origin);
        $this->assertFalse($sale['formalized']);
        $this->assertSame('confirmed', $sale['document_status']);
        // Satış fişinde de fiş yazdırılabilir (resmî fatura gerekmez).
        $this->assertNotNull($sale['receipt_pdf_url']);
        $this->assertNotNull($res->json('receipt_pdf_url'));
        $this->assertSame(10.0, (float) $res->json('change'));

        // Toplamlar sunucuda hesaplanır (2x100 + %20 KDV = 240).
        $this->assertEqualsWithDelta(
            (float) $doc['subtotal'] - (float) $doc['discount_total'] + (float) $doc['tax_total'],
            (float) $doc['grand_total'],
            0.01
        );
        $this->assertEqualsWithDelta(240.0, (float) $doc['grand_total'], 0.01);

        // TEK belge; fatura/FTR yok.
        $this->assertSame(1, Document::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(1, Document::where('company_id', $this->a['company_id'])
            ->where('type', Document::TYPE_SALES_ORDER)->count());
        $this->assertSame(0, Document::where('company_id', $this->a['company_id'])
            ->where('type', Document::TYPE_INVOICE)->count());
        $this->assertSame(0, Document::where('company_id', $this->a['company_id'])
            ->where('serial', 'like', 'FTR-%')->count());

        // channel_meta: ödeme niyeti + resmileştirme/stok işaretleri.
        $meta = $doc['channel_meta'];
        $this->assertSame('cash', $meta['payment_method']);
        $this->assertNull($meta['bank_account_id']);
        $this->assertSame(250.0, (float) $meta['amount_tendered']);
        $this->assertSame(10.0, (float) $meta['change']);
        $this->assertFalse($meta['formalized']);
        $this->assertTrue($meta['stock_applied']);

        // Tam tahsilat: tek payment, tutarı toplam kadar.
        $this->assertNotNull($sale['payment']);
        $this->assertSame('cash', $sale['payment']['method']);
        $this->assertSame('confirmed', $sale['payment']['document_status']);
        $this->assertEqualsWithDelta(240.0, (float) $sale['payment']['amount'], 0.01);
        $odeme = Payment::where('document_id', $doc['id'])->firstOrFail();
        $this->assertSame('in', $odeme->direction);
        $this->assertSame(250.0, (float) $odeme->tendered_amount);
        $this->assertSame(10.0, (float) $odeme->change_amount);
        $this->assertSame(1, Payment::where('company_id', $this->a['company_id'])->count());

        // Stok düştü (10 → 8), çıkış hareketi SATIŞ SİPARİŞİ id'sini izler.
        $this->assertSame(8.0, (float) $this->apiGet("/api/v1/products/{$this->productId}", $this->a['headers'])
            ->assertOk()->json('product.stock_quantity'));
        $this->assertSame(1, StockMovement::where('company_id', $this->a['company_id'])
            ->where('type', 'out')->where('reference', 'issue:'.$doc['id'])->count());
        $this->assertSame(1, StockMovement::where('company_id', $this->a['company_id'])
            ->where('type', 'out')->count());

        // Gayriresmî satış faturalaşana kadar cariye alacak olarak girer;
        // bağlı tahsilat makbuz olarak düşülür (kalan = cari borç).
        $bakiye = PartyBalance::for(Party::findOrFail($this->partyId));
        $this->assertEqualsWithDelta(240.0, (float) $bakiye['totals']['sales_total'], 0.01);
        $this->assertEqualsWithDelta(240.0, (float) $bakiye['totals']['receipts_total'], 0.01);
        $this->assertSame(0.0, round((float) $bakiye['totals']['balance'], 4));
    }

    public function test_eksik_tutar_422_degildir_toplanan_kadar_odeme_kalani_cari_borctur(): void
    {
        // 10 < 240 → 422 YOK; yalnızca gerçekten toplanan 10 tahsilat yazılır.
        $res = $this->apiPost('/api/v1/quick-sales', $this->satis(['amount_tendered' => 10]), $this->a['headers'])
            ->assertCreated();

        $this->assertSame('sales_order', $res->json('sale.document.type'));
        $this->assertNotNull($res->json('sale.payment'));
        $this->assertEqualsWithDelta(10.0, (float) $res->json('sale.payment.amount'), 0.01);
        $this->assertSame('confirmed', $res->json('sale.payment.document_status'));
        $this->assertSame(0.0, (float) $res->json('change'));
        $this->assertSame(1, Payment::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(10.0, (float) $res->json('sale.document.channel_meta.amount_tendered'));

        // Stok yine düşer; satış gerçekleşmiştir.
        $this->assertSame(8.0, (float) $this->apiGet("/api/v1/products/{$this->productId}", $this->a['headers'])
            ->assertOk()->json('product.stock_quantity'));

        // Kalan 230 cari borç olarak durur.
        $bakiye = PartyBalance::for(Party::findOrFail($this->partyId));
        $this->assertEqualsWithDelta(240.0, (float) $bakiye['totals']['sales_total'], 0.01);
        $this->assertEqualsWithDelta(10.0, (float) $bakiye['totals']['receipts_total'], 0.01);
        $this->assertEqualsWithDelta(230.0, (float) $bakiye['totals']['balance'], 0.01);
    }

    public function test_tutar_verilmezse_tam_kredi_satisi_olur(): void
    {
        $res = $this->apiPost('/api/v1/quick-sales', $this->satis(), $this->a['headers'])->assertCreated();

        $this->assertNull($res->json('sale.payment'));
        $this->assertNull($res->json('sale.document.channel_meta.amount_tendered'));
        $this->assertSame(0.0, (float) $res->json('change'));
        $this->assertSame(0, Payment::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(1, Document::where('company_id', $this->a['company_id'])
            ->where('type', Document::TYPE_SALES_ORDER)->count());

        // Tahsilat yoksa tutarın tamamı cari borçtur.
        $bakiye = PartyBalance::for(Party::findOrFail($this->partyId));
        $this->assertEqualsWithDelta(240.0, (float) $bakiye['totals']['sales_total'], 0.01);
        $this->assertSame(0.0, round((float) $bakiye['totals']['receipts_total'], 4));
        $this->assertEqualsWithDelta(240.0, (float) $bakiye['totals']['balance'], 0.01);
    }

    public function test_negatif_tutar_422_doner_ve_hicbir_kayit_yazilmaz(): void
    {
        $this->apiPost('/api/v1/quick-sales', $this->satis(['amount_tendered' => -1]), $this->a['headers'])
            ->assertStatus(422)->assertJsonValidationErrors('amount_tendered');

        $this->assertSame(0, Document::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(0, Payment::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(0, StockMovement::where('company_id', $this->a['company_id'])
            ->where('type', 'out')->count());
    }

    public function test_gecersiz_cari_veya_kalem_422_doner(): void
    {
        $this->apiPost('/api/v1/quick-sales', $this->satis(['party_id' => 999999]), $this->a['headers'])
            ->assertStatus(422)->assertJsonValidationErrors('party_id');

        $this->apiPost('/api/v1/quick-sales', $this->satis([
            'items' => [['product_id' => 999999, 'quantity' => 1, 'unit_price' => 100]],
        ]), $this->a['headers'])->assertStatus(422)->assertJsonValidationErrors('items.0.product_id');

        $this->assertSame(0, Document::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(0, Payment::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(0, StockMovement::where('company_id', $this->a['company_id'])
            ->where('type', 'out')->count());
    }

    public function test_satis_fisi_ve_fatura_fisi_yazdirilabilir(): void
    {
        $res = $this->apiPost('/api/v1/quick-sales', $this->satis(['amount_tendered' => 250]), $this->a['headers'])
            ->assertCreated();
        $satisId = (int) $res->json('sale.document.id');

        // Satış fişinde de fiş yazdırılır (resmî fatura şart değil).
        foreach (['80', 'a5'] as $boyut) {
            $pdf = $this->apiGet("/api/v1/quick-sales/{$satisId}/receipt.pdf?size={$boyut}&inline=1", $this->a['headers'])
                ->assertOk();
            $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
            $this->assertStringStartsWith('%PDF', $pdf->getContent());
        }

        $fatura = $this->apiPost("/api/v1/quick-sales/{$satisId}/invoice", [], $this->a['headers'])->assertOk();
        $faturaId = (int) $fatura->json('sale.document.id');

        $pdf = $this->apiGet("/api/v1/quick-sales/{$faturaId}/receipt.pdf?size=80&inline=1", $this->a['headers'])
            ->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->apiGet("/api/v1/quick-sales/{$satisId}/receipt.pdf?size=99", $this->a['headers'])->assertStatus(422);
    }

    public function test_baska_firmanin_fisi_gorunmez(): void
    {
        $satisId = $this->apiPost('/api/v1/quick-sales', $this->satis(), $this->a['headers'])
            ->assertCreated()->json('sale.document.id');
        $faturaId = (int) $this->apiPost("/api/v1/quick-sales/{$satisId}/invoice", [], $this->a['headers'])
            ->assertOk()->json('sale.document.id');

        $b = $this->register('pos-b@firma.test', 'Pos B Firmasi');
        $this->apiGet("/api/v1/quick-sales/{$faturaId}/receipt.pdf", $b['headers'])->assertNotFound();
        $this->apiPost("/api/v1/quick-sales/{$satisId}/invoice", [], $b['headers'])->assertNotFound();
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
            'amount_tendered' => 250,
        ]), $this->a['headers'])->assertCreated();

        $this->assertSame('card', $res->json('sale.payment.method'));
        $this->assertSame('card', $res->json('sale.document.channel_meta.payment_method'));
        $this->assertSame($hesapId, (int) $res->json('sale.document.channel_meta.bank_account_id'));
        $this->assertSame(10.0, (float) $res->json('change'));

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

        $satisId = $res->json('sale.document.id');
        $this->assertSame('USD', Document::findOrFail($satisId)->items()->first()->price_currency_code);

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

        $this->assertSame('sales_order', $res->json('sale.document.type'));
        $this->assertNull($res->json('sale.payment'));
        $this->assertSame(1, Document::where('company_id', $this->a['company_id'])
            ->where('party_id', $newPartyId)->count());
        $this->assertSame(0, Payment::where('company_id', $this->a['company_id'])
            ->where('party_id', $newPartyId)->count());
    }
}
