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
 * HIZLI SATIŞ — 2. adım (atomik faturalandırma).
 *
 * Satış siparişi TEK çağrıda kesilmiş fatura + stok çıkışı + tam tahsilat +
 * para üstüne çevrilir. Aynı siparişe ikinci çağrı idempotenttir: yeni belge,
 * payment, stok hareketi veya seri üretmez.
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

    /** Yeni bir satış siparişi açar ve id'sini döndürür. */
    protected function siparis(array $ek = []): int
    {
        return (int) $this->apiPost('/api/v1/quick-sales', $this->satis($ek), $this->a['headers'])
            ->assertCreated()->json('sale.document.id');
    }

    protected function faturalandir(int $siparisId, ?array $headers = null): TestResponse
    {
        return $this->apiPost(
            "/api/v1/quick-sales/{$siparisId}/invoice",
            [],
            $headers ?? $this->a['headers']
        );
    }

    public function test_siparis_tek_adimda_ihrac_edilmis_ve_odennmis_faturaya_donusur(): void
    {
        $siparisId = $this->siparis([
            'payment_method' => 'cash',
            'amount_tendered' => 250,
        ]);

        $res = $this->faturalandir($siparisId)->assertCreated();
        $fatura = $res->json('sale.document');

        $this->assertSame('invoice', $fatura['type']);
        // İhraç edilir, tahsilatla birlikte nihai durum "paid" olur (eski akışla aynı).
        $this->assertSame('paid', $fatura['status']);
        $this->assertSame('Satış faturalandırıldı.', $res->json('message'));
        $this->assertSame(10.0, (float) $res->json('change'));
        $this->assertSame($siparisId, (int) $fatura['converted_from_id']);
        $this->assertSame('paid', $res->json('sale.payment.document_status'));
        $this->assertSame('cash', $res->json('sale.payment.method'));
        $this->assertSame("/api/v1/quick-sales/{$fatura['id']}/receipt.pdf", $res->json('receipt_pdf_url'));

        // Sipariş onaylandı ve dönüşüm işaretlendi.
        $siparis = Document::findOrFail($siparisId);
        $this->assertSame('confirmed', $siparis->status);
        $meta = json_decode((string) $siparis->channel_meta, true);
        $this->assertSame((int) $fatura['id'], (int) $meta['converted_invoice_id']);

        // Stok düştü (10 → 8), çıkış hareketi fatura serisini izler.
        $this->assertSame(8.0, (float) $this->apiGet("/api/v1/products/{$this->productId}", $this->a['headers'])
            ->assertOk()->json('product.stock_quantity'));
        $this->assertSame(1, StockMovement::where('company_id', $this->a['company_id'])
            ->where('type', 'out')->where('reference', 'issue:'.$fatura['id'])->count());

        // Tam tahsilat tek payment olarak bağlı.
        $odeme = Payment::where('document_id', $fatura['id'])->firstOrFail();
        $this->assertSame('in', $odeme->direction);
        $this->assertEqualsWithDelta((float) $fatura['grand_total'], (float) $odeme->amount, 0.01);
        $this->assertSame(10.0, (float) $odeme->change_amount);
        $this->assertSame(1, Payment::where('company_id', $this->a['company_id'])->count());
    }

    public function test_ikinci_faturalandirma_cagrisi_idempotenttir(): void
    {
        $siparisId = $this->siparis(['amount_tendered' => 250]);

        $ilk = $this->faturalandir($siparisId)->assertCreated();
        $faturaId = (int) $ilk->json('sale.document.id');
        $seri = $ilk->json('sale.document.serial');
        $odemeId = (int) $ilk->json('sale.payment.id');

        $ikinci = $this->faturalandir($siparisId)->assertOk();

        $this->assertSame($faturaId, (int) $ikinci->json('sale.document.id'));
        $this->assertSame($seri, $ikinci->json('sale.document.serial'));
        $this->assertSame($odemeId, (int) $ikinci->json('sale.payment.id'));
        $this->assertSame($ilk->json('receipt_pdf_url'), $ikinci->json('receipt_pdf_url'));
        $this->assertSame(10.0, (float) $ikinci->json('change'));

        // Tek fatura, tek payment, tek stok çıkışı.
        $this->assertSame(2, Document::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(1, Payment::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(1, StockMovement::where('company_id', $this->a['company_id'])
            ->where('type', 'out')->count());
        $this->assertSame(8.0, (float) $this->apiGet("/api/v1/products/{$this->productId}", $this->a['headers'])
            ->assertOk()->json('product.stock_quantity'));
    }

    public function test_onaylanmis_siparis_de_faturalandirilabilir(): void
    {
        $siparisId = $this->siparis();

        $this->apiPost("/api/v1/documents/{$siparisId}/status", ['status' => 'confirmed'], $this->a['headers'])
            ->assertOk()->assertJsonPath('document.status', 'confirmed');

        $this->faturalandir($siparisId)->assertCreated()
            ->assertJsonPath('sale.document.type', 'invoice')
            ->assertJsonPath('sale.document.status', 'paid');
    }

    public function test_yanlis_belge_turu_veya_baska_firma_404_doner(): void
    {
        // Satış siparişi olmayan belge (teklif) dönüştürülemez.
        $teklifId = $this->apiPost('/api/v1/documents', [
            'type' => 'quote',
            'party_id' => $this->partyId,
            'items' => [['name' => 'Teklif kalemi', 'quantity' => 1, 'unit_price' => 100]],
        ], $this->a['headers'])->assertCreated()->json('document.id');

        $this->faturalandir((int) $teklifId)->assertNotFound();

        // Başka firmanın siparişi görünmez/yazılmaz.
        $siparisId = $this->siparis();
        $b = $this->register('pos-fatura-b@firma.test', 'Pos Fatura B Firmasi');
        $this->faturalandir($siparisId, $b['headers'])->assertNotFound();

        $this->assertSame(1, Document::where('company_id', $this->a['company_id'])
            ->where('type', Document::TYPE_SALES_ORDER)->count());
        $this->assertSame(0, Payment::where('company_id', $this->a['company_id'])->count());
        $this->assertSame(0, Document::where('company_id', $b['company_id'])->count());
    }
}
