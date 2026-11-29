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
 * HIZLI SATIŞ — resmileştirme adımı.
 *
 * Fatura satış anında ihraç edilmiş, stoğu düşülmüş ve tahsilatı bağlanmış olarak
 * oluşur. `POST /quick-sales/{document}/invoice` yalnızca metadata damgası vurur:
 * yeni belge, payment veya stok hareketi YAZMAZ. Tekrar çağrı idempotenttir.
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

    /** Yeni satışı tamamlar ve fatura id'sini döndürür. */
    protected function satisYap(array $ek = []): int
    {
        return (int) $this->apiPost('/api/v1/quick-sales', $this->satis($ek), $this->a['headers'])
            ->assertCreated()->json('sale.document.id');
    }

    protected function resmiles(int $faturaId, ?array $headers = null): TestResponse
    {
        return $this->apiPost(
            "/api/v1/quick-sales/{$faturaId}/invoice",
            [],
            $headers ?? $this->a['headers']
        );
    }

    public function test_resmiletme_yeni_belge_payment_veya_stok_hareketi_yaratmaz(): void
    {
        $faturaId = $this->satisYap([
            'payment_method' => 'cash',
            'amount_tendered' => 250,
        ]);

        $ilkDoc = Document::findOrFail($faturaId);
        $seri = $ilkDoc->serial;
        $odemeId = (int) Payment::where('document_id', $faturaId)->firstOrFail()->id;

        $res = $this->resmiles($faturaId)->assertOk();
        $doc = $res->json('sale.document');

        $this->assertSame('Satış faturası resmileştirildi.', $res->json('message'));
        $this->assertSame($faturaId, (int) $doc['id']);
        $this->assertSame($seri, $doc['serial']);
        $this->assertSame('invoice', $doc['type']);
        $this->assertSame('paid', $doc['status']);
        $this->assertNull($doc['converted_from_id']);
        $this->assertSame($odemeId, (int) $res->json('sale.payment.id'));
        $this->assertSame('paid', $res->json('sale.document_status'));
        $this->assertSame(10.0, (float) $res->json('change'));
        $this->assertSame("/api/v1/quick-sales/{$faturaId}/receipt.pdf", $res->json('receipt_pdf_url'));

        // Yalnızca metadata damgası değişti; ödeme niyeti korundu.
        $meta = $doc['channel_meta'];
        $this->assertTrue($meta['formalized']);
        $this->assertNotNull($meta['formalized_at']);
        $this->assertSame('cash', $meta['payment_method']);
        $this->assertSame(250.0, (float) $meta['amount_tendered']);
        $this->assertSame($doc['grand_total'], $ilkDoc->fresh()->grand_total);

        // İkinci belge/payment/stok hareketi YOK.
        $this->assertSame(1, Document::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(0, Document::where('company_id', $this->a['company_id'])
            ->where('type', Document::TYPE_SALES_ORDER)->count());
        $this->assertSame(1, Payment::where('company_id', $this->a['company_id'])->count());
        $this->assertSame($odemeId, (int) Payment::where('document_id', $faturaId)->firstOrFail()->id);
        $this->assertSame(1, StockMovement::where('company_id', $this->a['company_id'])
            ->where('type', 'out')->where('reference', 'issue:'.$faturaId)->count());
        $this->assertSame(8.0, (float) $this->apiGet("/api/v1/products/{$this->productId}", $this->a['headers'])
            ->assertOk()->json('product.stock_quantity'));
    }

    public function test_ikinci_resmiletme_cagrisi_idempotenttir(): void
    {
        $faturaId = $this->satisYap(['amount_tendered' => 250]);

        $ilk = $this->resmiles($faturaId)->assertOk();
        $seri = $ilk->json('sale.document.serial');
        $odemeId = (int) $ilk->json('sale.payment.id');
        $damga = $ilk->json('sale.document.channel_meta.formalized_at');

        $ikinci = $this->resmiles($faturaId)->assertOk();

        $this->assertSame($faturaId, (int) $ikinci->json('sale.document.id'));
        $this->assertSame($seri, $ikinci->json('sale.document.serial'));
        $this->assertSame($odemeId, (int) $ikinci->json('sale.payment.id'));
        $this->assertSame($ilk->json('receipt_pdf_url'), $ikinci->json('receipt_pdf_url'));
        $this->assertSame(10.0, (float) $ikinci->json('change'));
        $this->assertSame($damga, $ikinci->json('sale.document.channel_meta.formalized_at'));

        // Tek fatura, tek payment, tek stok çıkışı; stok yeniden düşmedi.
        $this->assertSame(1, Document::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(1, Payment::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(1, StockMovement::where('company_id', $this->a['company_id'])
            ->where('type', 'out')->count());
        $this->assertSame(8.0, (float) $this->apiGet("/api/v1/products/{$this->productId}", $this->a['headers'])
            ->assertOk()->json('product.stock_quantity'));
    }

    public function test_yanlis_belge_turu_veya_baska_firma_404_doner(): void
    {
        // Fatura olmayan belge (teklif) resmileştirilemez.
        $teklifId = $this->apiPost('/api/v1/documents', [
            'type' => 'quote',
            'party_id' => $this->partyId,
            'items' => [['name' => 'Teklif kalemi', 'quantity' => 1, 'unit_price' => 100]],
        ], $this->a['headers'])->assertCreated()->json('document.id');

        $this->resmiles((int) $teklifId)->assertNotFound();

        // Başka firmanın faturası görünmez/yazılmaz.
        $faturaId = $this->satisYap();
        $b = $this->register('pos-fatura-b@firma.test', 'Pos Fatura B Firmasi');
        $this->resmiles($faturaId, $b['headers'])->assertNotFound();

        $this->assertSame(1, Document::where('company_id', $this->a['company_id'])
            ->where('type', Document::TYPE_INVOICE)->count());
        $this->assertSame(1, Payment::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(0, Document::where('company_id', $b['company_id'])->count());

        // Başka firmanın denemesi A firmasının damgasını değiştirmedi.
        $meta = json_decode((string) Document::findOrFail($faturaId)->channel_meta, true);
        $this->assertFalse($meta['formalized']);
    }
}
