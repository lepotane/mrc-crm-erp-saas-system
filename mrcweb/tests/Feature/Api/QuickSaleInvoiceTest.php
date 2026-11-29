<?php

namespace Tests\Feature\Api;

use App\Models\Document;
use App\Models\Party;
use App\Models\Payment;
use App\Models\StockMovement;
use App\Services\PartyBalance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\RegistersCompany;
use Tests\TestCase;

/**
 * HIZLI SATIŞ — resmileştirme adımı.
 *
 * `POST /quick-sales/{document}/invoice` yalnız MRC kaynaklı, onaylı satış
 * siparişini kabul eder; yeni FTR faturası açar, varsa tek payment'ı faturaya
 * TAŞIR. Stok ve payment TEKRAR YAZILMAZ. Tekrar çağrı idempotenttir.
 */
class QuickSaleInvoiceTest extends TestCase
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

        $this->a = $this->register('pos-fatura@firma.test', 'Pos Fatura Firmasi');
        $h = $this->a['headers'];

        $this->partyId = $this->apiPost('/api/v1/parties', ['name' => 'Perakende Müşteri', 'type' => 'customer'], $h)
            ->assertCreated()->json('party.id');

        $this->productId = $this->apiPost('/api/v1/products', ['name' => 'POS Ürünü', 'sale_price' => 100], $h)
            ->assertCreated()->json('product.id');

        $this->warehouseId = $this->defaultWarehouseId($this->a);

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

    /** Yeni satışı tamamlar ve SATIŞ SİPARİŞİ id'sini döndürür. */
    protected function satisYap(array $ek = []): int
    {
        return (int) $this->apiPost('/api/v1/quick-sales', $this->satis($ek), $this->a['headers'])
            ->assertCreated()->json('sale.document.id');
    }

    protected function resmiles(int $satisId, ?array $headers = null): TestResponse
    {
        return $this->apiPost(
            "/api/v1/quick-sales/{$satisId}/invoice",
            [],
            $headers ?? $this->a['headers']
        );
    }

    public function test_resmiletme_yeni_fatura_acar_stok_ve_payment_tekrar_yazilmaz(): void
    {
        $satisId = $this->satisYap([
            'payment_method' => 'cash',
            'amount_tendered' => 250,
        ]);

        $ilkDoc = Document::findOrFail($satisId);
        $odemeId = (int) Payment::where('document_id', $satisId)->firstOrFail()->id;

        $res = $this->resmiles($satisId)->assertOk();
        $doc = $res->json('sale.document');

        $this->assertSame('Satış faturası resmileştirildi.', $res->json('message'));
        $this->assertNotSame($satisId, (int) $doc['id']);
        $this->assertSame('invoice', $doc['type']);
        $this->assertStringStartsWith('FTR-', $doc['serial']);
        $this->assertSame('paid', $doc['status']);
        $this->assertSame($satisId, (int) $doc['converted_from_id']);
        $this->assertSame($satisId, (int) $doc['channel_meta']['formalized_from']);
        $this->assertSame($odemeId, (int) $res->json('sale.payment.id'));
        $this->assertSame('paid', $res->json('sale.document_status'));
        $this->assertSame(10.0, (float) $res->json('change'));
        $this->assertSame("/api/v1/quick-sales/{$doc['id']}/receipt.pdf", $res->json('receipt_pdf_url'));
        $this->assertSame($res->json('sale.receipt_pdf_url'), $res->json('receipt_pdf_url'));

        // Satış onaylı kalır; damgası faturayı işaret eder.
        $satis = $ilkDoc->fresh();
        $this->assertSame('confirmed', $satis->status);
        $meta = json_decode((string) $satis->channel_meta, true);
        $this->assertTrue($meta['formalized']);
        $this->assertNotNull($meta['formalized_at']);
        $this->assertSame((int) $doc['id'], (int) $meta['formalized_invoice_id']);

        // Satır/total kopyalandı, COGS korundu.
        $this->assertSame($ilkDoc->items()->count(), Document::findOrFail($doc['id'])->items()->count());
        $this->assertEqualsWithDelta((float) $ilkDoc->grand_total, (float) $doc['grand_total'], 0.01);
        $this->assertNotNull(Document::findOrFail($doc['id'])->items()->first()->cogs);

        // Yeni payment YOK: mevcut ödeme faturaya TAŞINDI.
        $this->assertSame(1, Payment::where('company_id', $this->a['company_id'])->count());
        $this->assertSame($odemeId, (int) Payment::where('document_id', $doc['id'])->firstOrFail()->id);
        $this->assertSame(0, Payment::where('document_id', $satisId)->count());

        // Yeni stok hareketi YOK: tek çıkış satış anına ait.
        $this->assertSame(2, Document::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(1, StockMovement::where('company_id', $this->a['company_id'])
            ->where('type', 'out')->count());
        $this->assertSame(1, StockMovement::where('company_id', $this->a['company_id'])
            ->where('type', 'out')->where('reference', 'issue:'.$satisId)->count());
        $this->assertSame(0, StockMovement::where('company_id', $this->a['company_id'])
            ->where('reference', 'issue:'.$doc['id'])->count());
        $this->assertSame(8.0, (float) $this->apiGet("/api/v1/products/{$this->productId}", $this->a['headers'])
            ->assertOk()->json('product.stock_quantity'));

        // Cari bakiye artık fatura + makbuz olarak görünür.
        $bakiye = PartyBalance::for(Party::findOrFail($this->partyId));
        $this->assertEqualsWithDelta(240.0, (float) $bakiye['totals']['sales_total'], 0.01);
        $this->assertEqualsWithDelta(240.0, (float) $bakiye['totals']['receipts_total'], 0.01);
        $this->assertSame(0.0, round((float) $bakiye['totals']['balance'], 4));
    }

    public function test_eksik_tahsilat_faturayi_issued_olarak_resmiles_tirir(): void
    {
        $satisId = $this->satisYap(['amount_tendered' => 10]);
        $odemeId = (int) Payment::where('document_id', $satisId)->firstOrFail()->id;

        $res = $this->resmiles($satisId)->assertOk();
        $doc = $res->json('sale.document');

        $this->assertSame('issued', $doc['status']);
        $this->assertSame('issued', $res->json('sale.document_status'));
        $this->assertSame($odemeId, (int) $res->json('sale.payment.id'));
        $this->assertEqualsWithDelta(10.0, (float) $res->json('sale.payment.amount'), 0.01);
        $this->assertSame(1, Payment::where('company_id', $this->a['company_id'])->count());

        $bakiye = PartyBalance::for(Party::findOrFail($this->partyId));
        $this->assertEqualsWithDelta(240.0, (float) $bakiye['totals']['sales_total'], 0.01);
        $this->assertEqualsWithDelta(10.0, (float) $bakiye['totals']['receipts_total'], 0.01);
        $this->assertEqualsWithDelta(230.0, (float) $bakiye['totals']['balance'], 0.01);
    }

    public function test_kredi_satisinda_odeme_olmadan_resmilesme_olur(): void
    {
        $satisId = $this->satisYap();

        $res = $this->resmiles($satisId)->assertOk();

        $this->assertSame('invoice', $res->json('sale.document.type'));
        $this->assertSame('issued', $res->json('sale.document.status'));
        $this->assertNull($res->json('sale.payment'));
        $this->assertSame(0.0, (float) $res->json('change'));
        $this->assertSame(0, Payment::where('company_id', $this->a['company_id'])->count());

        $bakiye = PartyBalance::for(Party::findOrFail($this->partyId));
        $this->assertEqualsWithDelta(240.0, (float) $bakiye['totals']['sales_total'], 0.01);
        $this->assertSame(0.0, round((float) $bakiye['totals']['receipts_total'], 4));
        $this->assertEqualsWithDelta(240.0, (float) $bakiye['totals']['balance'], 0.01);
    }

    public function test_ikinci_resmiletme_cagrisi_idempotenttir(): void
    {
        $satisId = $this->satisYap(['amount_tendered' => 250]);

        $ilk = $this->resmiles($satisId)->assertOk();
        $faturaId = (int) $ilk->json('sale.document.id');
        $seri = $ilk->json('sale.document.serial');
        $odemeId = (int) $ilk->json('sale.payment.id');
        $damga = $ilk->json('sale.document.channel_meta.formalized_from') === $satisId
            ? json_decode((string) Document::findOrFail($satisId)->channel_meta, true)['formalized_at']
            : null;

        $ikinci = $this->resmiles($satisId)->assertOk();

        $this->assertSame($faturaId, (int) $ikinci->json('sale.document.id'));
        $this->assertSame($seri, $ikinci->json('sale.document.serial'));
        $this->assertSame($odemeId, (int) $ikinci->json('sale.payment.id'));
        $this->assertSame($ilk->json('receipt_pdf_url'), $ikinci->json('receipt_pdf_url'));
        $this->assertSame(10.0, (float) $ikinci->json('change'));

        $satisMeta = json_decode((string) Document::findOrFail($satisId)->channel_meta, true);
        $this->assertSame($damga, $satisMeta['formalized_at']);

        // Tek satış + tek fatura, tek payment, tek stok çıkışı.
        $this->assertSame(2, Document::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(1, Payment::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(1, StockMovement::where('company_id', $this->a['company_id'])
            ->where('type', 'out')->count());
        $this->assertSame(8.0, (float) $this->apiGet("/api/v1/products/{$this->productId}", $this->a['headers'])
            ->assertOk()->json('product.stock_quantity'));
    }

    public function test_yanlis_tur_tsoft_iptal_veya_baska_firma_404_doner(): void
    {
        // Fatura/sipariş olmayan belge (teklif) resmileştirilemez.
        $teklifId = $this->apiPost('/api/v1/documents', [
            'type' => 'quote',
            'party_id' => $this->partyId,
            'items' => [['name' => 'Teklif kalemi', 'quantity' => 1, 'unit_price' => 100]],
        ], $this->a['headers'])->assertCreated()->json('document.id');
        $this->resmiles((int) $teklifId)->assertNotFound();

        // Tsoft içe aktarımı siparişi asla informal satış değildir.
        $tsoftId = $this->apiPost('/api/v1/documents', [
            'type' => 'sales_order',
            'party_id' => $this->partyId,
            'items' => [['name' => 'Tsoft siparişi', 'quantity' => 1, 'unit_price' => 100]],
        ], $this->a['headers'])->assertCreated()->json('document.id');
        Document::whereKey($tsoftId)->update(['origin' => 'tsoft']);
        $this->resmiles((int) $tsoftId)->assertNotFound();

        // İptal edilmiş MRC siparişi resmileştirilemez.
        $iptalId = $this->satisYap();
        Document::whereKey($iptalId)->update(['status' => 'cancelled']);
        $this->resmiles($iptalId)->assertNotFound();

        // Başka firmanın siparişi görünmez/yazılmaz.
        $satisId = $this->satisYap();
        $b = $this->register('pos-fatura-b@firma.test', 'Pos Fatura B Firmasi');
        $this->resmiles($satisId, $b['headers'])->assertNotFound();

        $this->assertSame(0, Document::where('company_id', $this->a['company_id'])
            ->where('type', Document::TYPE_INVOICE)->count());
        $this->assertSame(0, Payment::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(0, Document::where('company_id', $b['company_id'])->count());
    }
}
