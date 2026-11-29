<?php

namespace Tests\Feature\Api;

use App\Models\Document;
use App\Models\Party;
use App\Models\Payment;
use App\Models\StockMovement;
use App\Services\DocumentSettlement;
use App\Services\PartyBalance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RegistersCompany;
use Tests\TestCase;

/**
 * Teklifin muhasebe yalıtımı: kabul edilen teklif cariyi/stok/ödemeyi etkilemez;
 * fatura (ve iade/alım) ile onaylı mrc satış siparişi tahsilat konusudur. Tsoft
 * siparişleri muhasebe dışı kalır. Ayrıca teklif → fatura dönüşümünün yeni taslak
 * belge açıp yan etki üretmediğini doğrular.
 */
class QuoteAccountingIsolationTest extends TestCase
{
    use RefreshDatabase;
    use RegistersCompany;

    /** @return array{headers: array<string,string>, company_id: int, user_id: int} */
    protected function firma(): array
    {
        return $this->register('teklif-muhasebe@firma.test', 'Teklif Muhasebe');
    }

    protected function cari(array $ctx, string $name = 'Müşteri AŞ'): int
    {
        return $this->apiPost('/api/v1/parties', ['name' => $name], $ctx['headers'])
            ->assertCreated()->json('party.id');
    }

    protected function belge(array $ctx, int $partyId, string $type, array $items): array
    {
        return $this->apiPost('/api/v1/documents', [
            'type' => $type,
            'party_id' => $partyId,
            'items' => $items,
        ], $ctx['headers'])->assertCreated()->json('document');
    }

    protected function kalem(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Kalem', 'quantity' => 2, 'unit_price' => 100, 'tax_rate' => 0,
        ], $overrides);
    }

    protected function bakiye(int $partyId): float
    {
        return PartyBalance::overall(Party::findOrFail($partyId));
    }

    public function test_kabul_edilen_teklif_cari_stok_ve_odeme_yaratmaz(): void
    {
        $ctx = $this->firma();
        $partyId = $this->cari($ctx);

        $teklif = $this->belge($ctx, $partyId, 'quote', [$this->kalem()]);
        $this->apiPost("/api/v1/documents/{$teklif['id']}/status", ['status' => 'sent'], $ctx['headers'])->assertOk();
        $this->apiPost("/api/v1/documents/{$teklif['id']}/status", ['status' => 'accepted'], $ctx['headers'])
            ->assertOk()->assertJsonPath('document.status', 'accepted');

        // Kabul, satış değildir: ne cari borcu ne stok hareketi ne de ödeme olur.
        $this->assertSame(0.0, $this->bakiye($partyId));
        $this->assertSame(0, StockMovement::where('company_id', $ctx['company_id'])->count());
        $this->assertSame(0, Payment::where('company_id', $ctx['company_id'])->count());
        $this->assertSame(0, Document::where('company_id', $ctx['company_id'])
            ->where('type', 'invoice')->count());

        // Teklif doğrudan ihraç edilemez (durum makinesi kapalı kaldı).
        $draft = $this->belge($ctx, $partyId, 'quote', [$this->kalem()]);
        $this->apiPost("/api/v1/documents/{$draft['id']}/status", ['status' => 'issued'], $ctx['headers'])
            ->assertStatus(422)->assertJsonValidationErrors('status');
    }

    public function test_fatura_disi_belgeye_bagli_odeme_cariye_girmez_belgesiz_odeme_girer(): void
    {
        $ctx = $this->firma();
        $partyId = $this->cari($ctx);

        $siparis = $this->belge($ctx, $partyId, 'sales_order', [$this->kalem()]);
        $this->apiPost("/api/v1/documents/{$siparis['id']}/status", ['status' => 'confirmed'], $ctx['headers'])->assertOk();
        // Tsoft siparişi gerçek satış olsa bile muhasebe dışıdır; cariyi etkilemez.
        DB::table('documents')->where('id', $siparis['id'])->update(['origin' => 'tsoft']);

        // API yön kuralı izin vermediği için siparişe bağlı ödeme DB'den yazılır.
        Payment::create([
            'company_id' => $ctx['company_id'],
            'party_id' => $partyId,
            'document_id' => $siparis['id'],
            'direction' => Payment::DIRECTION_IN,
            'amount' => 500,
            'currency_code' => 'TRY',
            'exchange_rate' => 1,
            'method' => Payment::METHOD_CASH,
            'paid_at' => date('Y-m-d'),
            'created_by' => $ctx['user_id'],
        ]);

        $this->assertSame(0.0, $this->bakiye($partyId));
        $this->assertSame(0.0, PartyBalance::for(Party::findOrFail($partyId))['totals']['receipts_total']);

        $report = $this->apiGet('/api/v1/reports/party-balances', $ctx['headers'])->assertOk();
        $this->assertSame(0.0, round((float) $report->json('totals.net_balance'), 4));

        // Belgesiz (avans) tahsilat cariye girer; rapor ve servis aynı sayıyı verir.
        $this->apiPost('/api/v1/payments', [
            'party_id' => $partyId, 'direction' => 'in', 'amount' => 250,
            'reference' => 'AVANS-1',
        ], $ctx['headers'])->assertCreated();

        $this->assertSame(-250.0, $this->bakiye($partyId));
        $this->assertSame(250.0, PartyBalance::for(Party::findOrFail($partyId))['totals']['receipts_total']);

        $report = $this->apiGet('/api/v1/reports/party-balances', $ctx['headers'])->assertOk();
        $this->assertSame(-250.0, round((float) $report->json('totals.net_balance'), 4));
        $this->assertSame(-250.0, round((float) $report->json('data.0.balance'), 4));
    }

    public function test_onayli_mrc_satis_siparisi_ve_tahsilati_cariye_yansir(): void
    {
        $ctx = $this->firma();
        $partyId = $this->cari($ctx);

        $siparis = $this->belge($ctx, $partyId, 'sales_order', [$this->kalem()]);
        $this->apiPost("/api/v1/documents/{$siparis['id']}/status", ['status' => 'confirmed'], $ctx['headers'])
            ->assertOk();

        // Gayriresmî satış alacak yaratır (2 × 100).
        $this->assertSame(200.0, $this->bakiye($partyId));

        $this->apiPost('/api/v1/payments', [
            'party_id' => $partyId, 'direction' => 'in', 'amount' => 50,
            'document_id' => $siparis['id'],
        ], $ctx['headers'])->assertCreated();

        $this->assertSame(150.0, $this->bakiye($partyId));
        $this->assertSame(50.0, PartyBalance::for(Party::findOrFail($partyId))['totals']['receipts_total']);

        // Rapor ve servis aynı sayıyı verir.
        $report = $this->apiGet('/api/v1/reports/party-balances', $ctx['headers'])->assertOk();
        $this->assertSame(150.0, round((float) $report->json('totals.net_balance'), 4));
        $this->assertSame(150.0, round((float) $report->json('data.0.balance'), 4));
    }

    public function test_zorla_ihrac_edilen_teklif_ve_siparis_settle_edilmez(): void
    {
        $ctx = $this->firma();
        $partyId = $this->cari($ctx);

        $teklif = $this->belge($ctx, $partyId, 'quote', [$this->kalem()]);
        DB::table('documents')->where('id', $teklif['id'])->update(['status' => 'paid']);
        Payment::create([
            'company_id' => $ctx['company_id'], 'party_id' => $partyId,
            'document_id' => $teklif['id'], 'direction' => Payment::DIRECTION_IN,
            'amount' => 10, 'currency_code' => 'TRY', 'exchange_rate' => 1,
            'method' => Payment::METHOD_CASH, 'paid_at' => date('Y-m-d'),
            'created_by' => $ctx['user_id'],
        ]);

        $forced = Document::findOrFail($teklif['id']);
        $this->assertSame('paid', DocumentSettlement::recalculate($forced));
        $this->assertSame('paid', $forced->refresh()->status);

        $siparis = $this->belge($ctx, $partyId, 'sales_order', [$this->kalem()]);
        DB::table('documents')->where('id', $siparis['id'])->update(['status' => 'issued']);
        $forcedOrder = Document::findOrFail($siparis['id']);
        $this->assertSame('issued', DocumentSettlement::recalculate($forcedOrder));
        $this->assertSame('issued', $forcedOrder->refresh()->status);
    }

    public function test_teklif_faturaya_donusup_ihrac_edildiginde_stok_ve_tahsilat_isler(): void
    {
        $ctx = $this->firma();
        $partyId = $this->cari($ctx);
        $urun = $this->apiPost('/api/v1/products', [
            'name' => 'Stoklü Ürün', 'cost_price' => 20, 'sale_price' => 100, 'tax_rate' => 0,
        ], $ctx['headers'])->assertCreated()->json('product');

        $teklif = $this->belge($ctx, $partyId, 'quote', [
            $this->kalem(['product_id' => $urun['id'], 'name' => 'Stoklü Ürün']),
        ]);
        $this->apiPost("/api/v1/documents/{$teklif['id']}/status", ['status' => 'sent'], $ctx['headers'])->assertOk();
        $this->apiPost("/api/v1/documents/{$teklif['id']}/status", ['status' => 'accepted'], $ctx['headers'])->assertOk();

        // Dönüşüm yeni taslak fatura açar; henüz yan etki yok.
        $donusum = $this->apiPost("/api/v1/documents/{$teklif['id']}/convert", ['to' => 'invoice'], $ctx['headers'])
            ->assertCreated();
        $fatura = $donusum->json('document');
        $this->assertSame('invoice', $fatura['type']);
        $this->assertSame('draft', $fatura['status']);
        $this->assertSame($teklif['id'], $fatura['converted_from_id']);
        $this->assertSame(
            round((float) $teklif['grand_total'], 4),
            round((float) $fatura['grand_total'], 4)
        );
        $this->assertCount(1, $donusum->json('items'));
        $this->assertSame(0, StockMovement::where('company_id', $ctx['company_id'])->count());
        $this->assertSame(0, Payment::where('company_id', $ctx['company_id'])->count());
        $this->assertSame(0.0, $this->bakiye($partyId));

        // İhraç: stok çıkışı yazılır, cari alacak doğar.
        $this->apiPost("/api/v1/documents/{$fatura['id']}/status", ['status' => 'issued'], $ctx['headers'])
            ->assertOk()->assertJsonPath('stock_applied', true);
        $this->assertSame(1, StockMovement::where('company_id', $ctx['company_id'])
            ->where('reference', 'issue:'.$fatura['id'])->count());
        $this->assertSame(200.0, $this->bakiye($partyId));

        // Tahsilat settlement motorundan geçer ve cariye yansır.
        $this->apiPost('/api/v1/payments', [
            'party_id' => $partyId, 'direction' => 'in', 'amount' => 50,
            'document_id' => $fatura['id'],
        ], $ctx['headers'])->assertCreated()->assertJsonPath('document_status', 'partially_paid');
        $this->assertSame(150.0, $this->bakiye($partyId));

        $this->apiPost('/api/v1/payments', [
            'party_id' => $partyId, 'direction' => 'in', 'amount' => 150,
            'document_id' => $fatura['id'],
        ], $ctx['headers'])->assertCreated()->assertJsonPath('document_status', 'paid');
        $this->assertSame(0.0, $this->bakiye($partyId));
    }
}
