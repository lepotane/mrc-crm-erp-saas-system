<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\BankAccount;
use App\Models\Currency;
use App\Models\Document;
use App\Models\Payment;
use App\Services\DocumentSettlement;
use App\Support\Audit;
use App\Support\ExchangeRates;
use App\Support\PlanLimits;
use App\Support\ReportCache;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Hızlı satış — POS (iki adımlı akış).
 *
 * 1) `POST /quick-sales` yalnızca bir SATIŞ SİPARİŞİ açar (`draft`, vade yok,
 *    stok/tahsilat/fiş YOK). Ödeme niyeti (yöntem, hesap, alınan tutar, para
 *    üstü) siparişin `channel_meta` alanına yazılır.
 * 2) `POST /quick-sales/{document}/invoice` bu siparişi TEK transaction'da
 *    kesilmiş fatura + stok çıkışı + tahsilat + para üstüne çevirir. Aynı
 *    siparişe ikinci çağrı yeni belge/payment/fiş üretmez (idempotent).
 *
 * Kurallar esnetilmez: satırlar `DocumentController::buildLines` ile kurulur,
 * stok/maliyet `applyIssueEffects` ile düşer, tahsilat `Payment` alanlarıyla
 * yazılır.
 *
 * - `POST /quick-sales` → `{sale: {document, payment: null, ...}, change, receipt_pdf_url: null, message}`
 * - `POST /quick-sales/{document}/invoice` → `{sale: {document, payment}, change, receipt_pdf_url, message}`
 * - `GET /quick-sales/{document}/receipt.pdf?size=58|80|a5&inline=1` — fiş PDF'i
 *   (yalnız faturalar; `type=invoice` zorunlu).
 */
class QuickSaleController extends DocumentController
{
    /**
     * Hızlı satışın 1. adımı: yalnızca satış siparişi (taslak) açar.
     *
     * Stok, tahsilat ve fiş bu aşamada oluşmaz; ödeme niyeti siparişin
     * `channel_meta` alanında saklanır ve faturalandırma adımınca kullanılır.
     *
     * @response array{sale: array{document: array, payment: null, document_status: string, receipt_pdf_url: null}, change: float, receipt_pdf_url: null, message: string}
     */
    public function store(Request $request)
    {
        $company = $this->tenantCompany($request);
        $companyId = $this->tenantId($request);

        PlanLimits::for($company)->assertWithinLimit('documents_per_month', $company);

        $data = $request->validate([
            'party_id' => ['required', 'integer',
                Rule::exists('parties', 'id')->where('company_id', $companyId)],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.product_id' => ['nullable', 'integer',
                Rule::exists('products', 'id')->where('company_id', $companyId)],
            'items.*.name' => ['nullable', 'string', 'max:190'],
            'items.*.quantity' => ['required', 'numeric'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            // Fiyat sınıfı: POS sepetindeki fiyatın hangi para birimi
            // listesinden geldiği (DocumentController ile aynı kural;
            // yoksa buildLines kalemindeki bilgi kaybolurdu).
            'items.*.price_currency_code' => ['nullable', 'string', Rule::in(Currency::activeCodes())],
            'items.*.discount_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'currency_code' => ['nullable', 'string', Rule::in(Currency::activeCodes())],
            'warehouse_id' => ['nullable', 'integer',
                Rule::exists('warehouses', 'id')->where('company_id', $companyId)],
            'notes' => ['nullable', 'string', 'max:2000'],
            'payment_method' => ['nullable', 'string', Rule::in(Payment::MANUAL_METHODS)],
            'bank_account_id' => ['nullable', 'integer',
                Rule::exists('bank_accounts', 'id')->where('company_id', $companyId)],
            'amount_tendered' => ['nullable', 'numeric', 'min:0'],
        ]);

        $currencyCode = $data['currency_code'] ?? $this->companyCurrency($request);
        $issueDate = date('Y-m-d');

        // Toplam işlem ÖNCESİ bilinir (buildLines salt okunur): para üstü kuralı
        // 422'si hiçbir yazma yapmadan döner — yarım sipariş kalmaz.
        $warehouseId = $this->resolveWarehouseId($request, $companyId, $data['warehouse_id'] ?? null);
        [$previewLines, $previewTotals] = $this->buildLines($companyId, $data['items'], false, $this->defaultTaxRate($request));
        $grand = round((float) $previewTotals['grand_total'], 4);

        $tendered = isset($data['amount_tendered']) ? round((float) $data['amount_tendered'], 2) : null;

        if ($tendered !== null && $tendered < $grand) {
            throw ValidationException::withMessages([
                'amount_tendered' => [__('Alınan tutar toplamdan az olamaz.')],
            ]);
        }

        if (! empty($data['bank_account_id'])) {
            $bankAccount = BankAccount::where('company_id', $companyId)->findOrFail($data['bank_account_id']);

            if (! $bankAccount->is_active) {
                throw ValidationException::withMessages([
                    'bank_account_id' => [__('Pasif hesaba ödeme kaydedilemez.')],
                ]);
            }

            if ($bankAccount->currency_code !== $currencyCode) {
                throw ValidationException::withMessages([
                    'bank_account_id' => [__('Ödeme para birimi hesap para birimiyle aynı olmalıdır.')],
                ]);
            }
        }

        // Ödeme niyeti siparişe yazılır; faturalandırma adımı bu veriyi okur.
        // channel_meta modelde cast'li olmadığından JSON string olarak saklanır.
        $intent = [
            'payment_method' => $data['payment_method'] ?? Payment::METHOD_CASH,
            'bank_account_id' => ! empty($data['bank_account_id']) ? (int) $data['bank_account_id'] : null,
            'amount_tendered' => $tendered,
            'change' => $tendered === null ? null : round($tendered - $grand, 4),
        ];

        $document = DB::transaction(function () use ($request, $companyId, $data, $currencyCode, $issueDate, $warehouseId, $previewLines, $previewTotals, $intent) {
            // SATIŞ SİPARİŞİ: stok/tahsilat/fiş yok, vade yok.
            $document = Document::create([
                'company_id' => $companyId,
                'origin' => 'mrc',
                'type' => Document::TYPE_SALES_ORDER,
                'serial' => Document::nextSerial($companyId, Document::TYPE_SALES_ORDER, (int) date('Y')),
                'party_id' => $data['party_id'],
                'warehouse_id' => $warehouseId,
                'status' => 'draft',
                'issue_date' => $issueDate,
                'due_date' => null,
                'currency_code' => $currencyCode,
                'exchange_rate' => ExchangeRates::rateFor($currencyCode, $issueDate) ?? 1,
                'rate_date' => $issueDate,
                'subtotal' => $previewTotals['subtotal'],
                'discount_total' => $previewTotals['discount_total'],
                'tax_total' => $previewTotals['tax_total'],
                'grand_total' => $previewTotals['grand_total'],
                'notes' => $data['notes'] ?? null,
                'channel_meta' => json_encode($intent, JSON_UNESCAPED_UNICODE),
                'created_by' => $request->user()->id,
            ]);
            $this->forceMrcOrigin($document);
            $this->persistLines($companyId, $document, $previewLines);

            return $document;
        });

        $change = $tendered === null ? 0.0 : round($tendered - $grand, 2);

        ReportCache::bump($companyId);
        Audit::fromRequest($request, 'document.created', $companyId, $document, [
            'serial' => $document->serial, 'type' => $document->type, 'via' => 'quick-sale',
        ]);

        $document->load(['items', 'party']);

        return response()->json([
            'sale' => [
                'document' => $this->present($document),
                'payment' => null,
                'document_status' => 'draft',
                'receipt_pdf_url' => null,
            ],
            'change' => $change,
            'receipt_pdf_url' => null,
            'message' => __('Satış siparişi oluşturuldu.'),
        ], 201);
    }

    /**
     * Hızlı satışın 2. adımı: satış siparişini TEK transaction'da faturalandır.
     *
     * Yeni fatura (`draft` → `issued`) + stok çıkışı + tam tahsilat + para üstü
     * birlikte yazılır; sipariş "confirmed" olur ve dönüşüm işareti alır. Aynı
     * siparişe ikinci çağrı mevcut faturayı/payment/fişi döndürür (idempotent).
     *
     * @response array{sale: array{document: array, payment: array}, change: float, receipt_pdf_url: string, message: string}
     */
    public function invoice(Request $request, Document $document)
    {
        $companyId = $this->tenantId($request);
        $this->authorizeDocument($request, $document);

        abort_if(
            $document->type !== Document::TYPE_SALES_ORDER
                || $document->origin !== 'mrc'
                || ! in_array($document->status, ['draft', 'confirmed'], true),
            404,
            __('Belge bulunamadı.')
        );

        $result = DB::transaction(function () use ($request, $companyId, $document) {
            // Satır kilidi: aynı siparişe gelen iki çağrıdan yalnızca biri yazar.
            $order = Document::where('company_id', $companyId)
                ->where('id', $document->id)
                ->lockForUpdate()
                ->first();

            abort_if(! $order, 404, __('Belge bulunamadı.'));

            // Dönüştürülmüş fatura, dönüşüm işaretidir: tekrar çağrı yazmaz.
            $existing = Document::where('company_id', $companyId)
                ->where('converted_from_id', $order->id)
                ->where('type', Document::TYPE_INVOICE)
                ->latest('id')
                ->first();

            if ($existing) {
                return [
                    'created' => false,
                    'invoice' => $existing,
                    'payment' => $this->paymentFor($companyId, $existing),
                ];
            }

            abort_if(
                $order->type !== Document::TYPE_SALES_ORDER
                    || $order->origin !== 'mrc'
                    || ! in_array($order->status, ['draft', 'confirmed'], true),
                404,
                __('Belge bulunamadı.')
            );

            $company = $this->tenantCompany($request);
            PlanLimits::for($company)->assertWithinLimit('documents_per_month', $company);

            $meta = $this->decodeQuickSaleMeta($order);
            $method = $meta['payment_method'] ?? Payment::METHOD_CASH;
            if (! in_array($method, Payment::MANUAL_METHODS, true)) {
                $method = Payment::METHOD_CASH;
            }
            $bankAccountId = ! empty($meta['bank_account_id']) ? (int) $meta['bank_account_id'] : null;
            $tendered = isset($meta['amount_tendered'])
                ? round((float) $meta['amount_tendered'], 2)
                : null;

            $issueDate = date('Y-m-d');
            $warehouseId = (int) ($order->warehouse_id
                ?: $this->resolveWarehouseId($request, $companyId, null));

            $order->loadMissing('items');
            $lines = $order->items->map(fn ($i) => [
                'product_id' => $i->product_id,
                'name' => $i->name,
                'quantity' => (float) $i->quantity,
                'unit_price' => (float) $i->unit_price,
                'price_currency_code' => $i->price_currency_code,
                'discount_rate' => (float) $i->discount_rate,
                'tax_rate' => (float) $i->tax_rate,
                'sort_order' => (int) $i->sort_order,
            ])->all();

            [$rebuilt, $totals] = $this->buildLines($companyId, $lines, true, $this->defaultTaxRate($request));

            // Yeni belge, yeni seri: DocumentController::convert ile aynı kural.
            $invoice = Document::create([
                'company_id' => $companyId,
                'origin' => 'mrc',
                'type' => Document::TYPE_INVOICE,
                'serial' => Document::nextSerial($companyId, Document::TYPE_INVOICE, (int) date('Y')),
                'party_id' => $order->party_id,
                'warehouse_id' => $warehouseId,
                'status' => 'draft',
                'issue_date' => $issueDate,
                'due_date' => $this->dueDateFromTerm($issueDate, $this->defaultPaymentDays($request)),
                'currency_code' => $order->currency_code,
                'exchange_rate' => $order->exchange_rate,
                'rate_date' => $order->rate_date,
                'subtotal' => $totals['subtotal'],
                'discount_total' => $totals['discount_total'],
                'tax_total' => $totals['tax_total'],
                'grand_total' => $totals['grand_total'],
                'notes' => $order->notes,
                'created_by' => $request->user()->id,
                'converted_from_id' => $order->id,
            ]);
            $this->forceMrcOrigin($invoice);
            $this->persistLines($companyId, $invoice, $rebuilt);

            // draft → issued (satır kilidi + işlem-içi yeniden denetim).
            Document::where('id', $invoice->id)->lockForUpdate()->first();
            $invoice->refresh();

            if (! $invoice->canTransitionTo('issued')) {
                throw ValidationException::withMessages([
                    'status' => [__('Hızlı satış faturalandırılamadı.')],
                ]);
            }

            $invoice->update(['status' => 'issued']);
            $this->applyIssueEffects($companyId, $invoice->refresh(), $warehouseId, (int) $request->user()->id);

            $grand = round((float) $invoice->grand_total, 4);
            if ($tendered !== null && $tendered < $grand) {
                throw ValidationException::withMessages([
                    'amount_tendered' => [__('Alınan tutar toplamdan az olamaz.')],
                ]);
            }

            $payment = Payment::create([
                'company_id' => $companyId,
                'party_id' => $order->party_id,
                'document_id' => $invoice->id,
                'bank_account_id' => $bankAccountId,
                'direction' => Payment::DIRECTION_IN,
                'amount' => $grand,
                'currency_code' => $invoice->currency_code,
                'exchange_rate' => $invoice->exchange_rate,
                'method' => $method,
                'paid_at' => $issueDate,
                'note' => null,
                'created_by' => $request->user()->id,
                'tendered_amount' => $tendered,
                'change_amount' => $tendered === null ? null : round($tendered - $grand, 4),
            ]);

            $documentStatus = DocumentSettlement::recalculate($invoice->refresh());

            // Sipariş onaylanır; dönüşüm işareti channel_meta'da da tutulur.
            $meta['converted_invoice_id'] = $invoice->id;
            $meta['converted_at'] = now()->toISOString();
            $order->update([
                'status' => 'confirmed',
                'channel_meta' => json_encode($meta, JSON_UNESCAPED_UNICODE),
            ]);

            return [
                'created' => true,
                'invoice' => $invoice,
                'payment' => $payment,
                'document_status' => $documentStatus,
                'tendered' => $tendered,
            ];
        });

        $invoice = $result['invoice'];
        $payment = $result['payment'];

        if ($result['created']) {
            // Transaction commit edildi; writeback ve denetim olayları opsiyonel.
            $this->dispatchTsoftWriteback($companyId, (int) $invoice->id);

            ReportCache::bump($companyId);

            Audit::fromRequest($request, 'document.created', $companyId, $invoice, [
                'serial' => $invoice->serial, 'type' => $invoice->type, 'via' => 'quick-sale-invoice',
            ]);
            Audit::fromRequest($request, 'document.converted', $companyId, $invoice, [
                'from_serial' => $document->serial, 'from_type' => $document->type,
                'to_serial' => $invoice->serial, 'to_type' => $invoice->type,
                'via' => 'quick-sale-invoice',
            ]);
            Audit::fromRequest($request, 'document.status', $companyId, $invoice, [
                'serial' => $invoice->serial, 'from' => 'draft', 'to' => 'issued', 'via' => 'quick-sale-invoice',
            ]);
            Audit::fromRequest($request, 'payment.created', $companyId, $payment, [
                'amount' => (float) $payment->amount, 'direction' => 'in',
                'method' => $payment->method, 'document_serial' => $invoice->serial,
            ]);
        }

        $tendered = $result['tendered'] ?? ($payment?->tendered_amount !== null
            ? (float) $payment->tendered_amount
            : null);
        $grandNow = round((float) $invoice->grand_total, 4);
        $change = $payment?->change_amount !== null
            ? round((float) $payment->change_amount, 2)
            : ($tendered !== null ? round($tendered - $grandNow, 2) : 0.0);
        $documentStatus = $result['document_status'] ?? $invoice->status;

        $invoice->load(['items', 'party']);

        return response()->json([
            'sale' => [
                'document' => $this->present($invoice),
                'payment' => $payment ? [
                    'id' => $payment->id,
                    'method' => $payment->method,
                    'amount' => (float) $payment->amount,
                    'document_status' => $documentStatus,
                ] : null,
            ],
            'change' => $change,
            'receipt_pdf_url' => "/api/v1/quick-sales/{$invoice->id}/receipt.pdf",
            'message' => __('Satış faturalandırıldı.'),
        ], $result['created'] ? 201 : 200);
    }

    /** @return array<string,mixed> */
    private function decodeQuickSaleMeta(Document $document): array
    {
        $raw = $document->channel_meta;

        if (is_array($raw)) {
            return $raw;
        }
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function paymentFor(int $companyId, Document $document): ?Payment
    {
        return Payment::where('company_id', $companyId)
            ->where('document_id', $document->id)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Satış fişi PDF'i (termal 58/80 mm + A5).
     *
     * Bu uç JSON DEĞİL dosya döndürür (`DocumentPdfController` deseni):
     * `application/pdf`, `Cache-Control: no-store`. Hatalar `{message}` JSON'dur.
     */
    public function receipt(Request $request, Document $document)
    {
        abort_if(
            $document->company_id !== $this->tenantId($request)
                || $document->type !== Document::TYPE_INVOICE,
            404,
            __('Belge bulunamadı.')
        );

        $data = $request->validate([
            'size' => ['nullable', 'string', Rule::in(['58', '80', 'a5'])],
            'lang' => ['nullable', 'string', Rule::in(['tr', 'en'])],
        ]);

        $size = $data['size'] ?? '80';

        if (isset($data['lang'])) {
            app()->setLocale($data['lang']);
        }

        $payload = (new DocumentPdfController)->payload($document, 'receipt');
        $payload['isReceipt'] = true;
        $payload['size'] = $size;

        $payment = Payment::where('company_id', $document->company_id)
            ->where('document_id', $document->id)
            ->orderByDesc('id')
            ->first();

        $methodLabels = [
            Payment::METHOD_CASH => __('Nakit'),
            Payment::METHOD_BANK => __('Banka'),
            Payment::METHOD_CARD => __('Kart'),
            Payment::METHOD_TRANSFER => __('Havale / EFT'),
        ];

        $payload['paymentMethodLabel'] = $methodLabels[$payment?->method] ?? ($payment?->method ?? '—');
        $payload['tendered'] = $payment?->tendered_amount === null ? null : (float) $payment->tendered_amount;
        $payload['change'] = $payment?->change_amount === null ? null : (float) $payment->change_amount;

        $pdf = Pdf::loadView('pdf.receipt', $payload);

        $pdf->setPaper($size === 'a5' ? 'a5' : [0, 0, ($size === '58' ? 164.4 : 226.8), 1000]);

        $disposition = $request->boolean('inline')
            ? 'inline'
            : 'attachment; filename="fis-'.$document->serial.'.pdf"';

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition,
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
        ]);
    }
}
