<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\BankAccount;
use App\Models\Currency;
use App\Models\Document;
use App\Models\Payment;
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
 * Hızlı satış — POS (gayriresmî satış + resmileştirme).
 *
 * 1) `POST /quick-sales` TEK transaction'da GAYRİRESMÎ satışı açar: onaylanmış
 *    satış siparişi (`confirmed`, `origin=mrc`) + TEK stok çıkışı + (para gerçekten
 *    alındıysa) TEK tahsilat. Fatura YAZILMAZ; cari bakiye bu aşamada etkilenmez.
 *    Eksik tutar 422 değildir — kredi satışıdır, kalanı cari borç olarak durur.
 * 2) `POST /quick-sales/{document}/invoice` yalnızca RESMİLEŞTİRME adımıdır:
 *    satış siparişinden yeni FTR serili fatura üretir, varsa tek payment'ı
 *    faturaya TAŞIR; stoğu ve payment'ı TEKRAR YAZMAZ. Tekrar çağrı idempotenttir.
 *
 * Tsoft'tan gelen siparişler (`origin=tsoft`) asla hızlı satış sayılmaz ve
 * resmileştirilemez. Kurallar esnetilmez: satırlar `buildLines` ile kurulur,
 * stok/maliyet `applyIssueEffects` ile düşer, belge durumu `confirmed`'dur.
 *
 * - `POST /quick-sales` → `{sale: {document, payment|null, document_status, receipt_pdf_url, formalized}, change, receipt_pdf_url, message}`
 * - `POST /quick-sales/{document}/invoice` → aynı gövde; `message: 'Satış faturası resmileştirildi.'`
 * - `GET /quick-sales/{document}/receipt.pdf?size=58|80|a5&inline=1` — fiş PDF'i
 *   (yalnız resmî faturalar; satış anında `receipt_pdf_url` null döner).
 */
class QuickSaleController extends DocumentController
{
    /**
     * Gayriresmî satışı TEK transaction'da açar: satış siparişi + stok + opsiyonel tahsilat.
     *
     * @response array{sale: array{document: array, payment: array|null, document_status: string, receipt_pdf_url: null, formalized: bool}, change: float, receipt_pdf_url: null, message: string}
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
            // Eksik tahsilat artık hata DEĞİL: kredi satışına izin verilir.
            'amount_tendered' => ['nullable', 'numeric', 'min:0'],
        ]);

        $currencyCode = $data['currency_code'] ?? $this->companyCurrency($request);
        $issueDate = date('Y-m-d');

        $warehouseId = $this->resolveWarehouseId($request, $companyId, $data['warehouse_id'] ?? null);
        [$lines, $totals] = $this->buildLines($companyId, $data['items'], false, $this->defaultTaxRate($request));
        $grand = round((float) $totals['grand_total'], 4);

        $tendered = isset($data['amount_tendered']) ? round((float) $data['amount_tendered'], 2) : null;
        $change = $tendered === null ? null : round(max(0.0, $tendered - $grand), 4);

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

        // Ödeme niyenti + resmileştirme işareti satış siparişi metadata'sında tutulur.
        // channel_meta modelde cast'li olmadığından JSON string olarak saklanır.
        $intent = [
            'payment_method' => $data['payment_method'] ?? Payment::METHOD_CASH,
            'bank_account_id' => ! empty($data['bank_account_id']) ? (int) $data['bank_account_id'] : null,
            'amount_tendered' => $tendered,
            'change' => $change,
            'formalized' => false,
            'stock_applied' => true,
        ];

        $result = DB::transaction(function () use ($request, $companyId, $data, $currencyCode, $issueDate, $warehouseId, $lines, $totals, $intent, $tendered, $grand, $change) {
            // TEK belge: onaylı satış siparişi. Fatura yalnızca resmileştirme
            // adımında yeni seriyle açılır; satış anında fatura YOK.
            $sale = Document::create([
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
                'subtotal' => $totals['subtotal'],
                'discount_total' => $totals['discount_total'],
                'tax_total' => $totals['tax_total'],
                'grand_total' => $totals['grand_total'],
                'notes' => $data['notes'] ?? null,
                'channel_meta' => json_encode($intent, JSON_UNESCAPED_UNICODE),
                'created_by' => $request->user()->id,
            ]);
            $this->forceMrcOrigin($sale);
            $this->persistLines($companyId, $sale, $lines);

            // draft → confirmed (satış siparişinde son durum).
            $sale->refresh();
            if (! $sale->canTransitionTo('confirmed')) {
                throw ValidationException::withMessages([
                    'status' => [__('Hızlı satış tamamlanamadı.')],
                ]);
            }
            $sale->update(['status' => 'confirmed']);
            $sale->refresh();

            // Stok TEK sefer düşer. applyIssueEffects yalnızca fatura/alış/iade
            // tiplerinde çalışır; gayriresmî satışı bellek üzerinden fatura olarak
            // sunarız. Kayıtlı satır sales_order kalır, hareket izi ise
            // `issue:<satış siparişi id>` olarak yazılır (canonical stok yolu).
            $persistedType = $sale->type;
            $sale->type = Document::TYPE_INVOICE;
            try {
                $this->applyIssueEffects($companyId, $sale, $warehouseId, (int) $request->user()->id);
            } finally {
                $sale->type = $persistedType;
            }

            // Para gerçekten alındıysa TEK tahsilat; alınmadıysa kredi satışı
            // (kalan tutar resmileştirmede cari borç olarak görünür).
            $payment = null;
            if ($tendered !== null && $tendered > 0) {
                $payment = Payment::create([
                    'company_id' => $companyId,
                    'party_id' => (int) $data['party_id'],
                    'document_id' => $sale->id,
                    'bank_account_id' => $intent['bank_account_id'],
                    'direction' => Payment::DIRECTION_IN,
                    'amount' => min($tendered, $grand),
                    'currency_code' => $sale->currency_code,
                    'exchange_rate' => $sale->exchange_rate,
                    'method' => $intent['payment_method'],
                    'paid_at' => $issueDate,
                    'note' => null,
                    'created_by' => $request->user()->id,
                    'tendered_amount' => $tendered,
                    'change_amount' => $change,
                ]);
            }

            return ['sale' => $sale->refresh(), 'payment' => $payment];
        });

        $sale = $result['sale'];
        $payment = $result['payment'];
        $documentStatus = 'confirmed';
        $topChange = $change === null ? 0.0 : round($change, 2);

        // Transaction commit edildi; writeback ve denetimler opsiyoneldir.
        // (Yazma köprüsü servis içinde dry_run ile korunur.)
        $this->dispatchTsoftWriteback($companyId, (int) $sale->id);

        ReportCache::bump($companyId);
        Audit::fromRequest($request, 'document.created', $companyId, $sale, [
            'serial' => $sale->serial, 'type' => $sale->type, 'via' => 'quick-sale-informal',
        ]);
        if ($payment) {
            Audit::fromRequest($request, 'payment.created', $companyId, $payment, [
                'amount' => (float) $payment->amount, 'direction' => 'in',
                'method' => $payment->method, 'document_serial' => $sale->serial,
            ]);
        }

        $sale->load(['items', 'party']);

        return response()->json([
            'sale' => [
                'document' => $this->present($sale),
                'payment' => $payment ? [
                    'id' => $payment->id,
                    'method' => $payment->method,
                    'amount' => (float) $payment->amount,
                    'document_status' => $documentStatus,
                ] : null,
                'document_status' => $documentStatus,
                'receipt_pdf_url' => '/api/v1/quick-sales/'.$sale->id.'/receipt.pdf',
                'formalized' => false,
            ],
            'change' => $topChange,
            'receipt_pdf_url' => '/api/v1/quick-sales/'.$sale->id.'/receipt.pdf',
            'message' => __('Satış fişi oluşturuldu.'),
        ], 201);
    }

    /**
     * Gayriresmî satışı RESMİLEŞTİRİR: satış siparişinden fatura açar, payment'ı
     * taşır. Stok ve payment tekrar yazılmaz. İkinci çağrı mevcut faturayı döner.
     *
     * @response array{sale: array{document: array, payment: array|null, document_status: string, receipt_pdf_url: string}, change: float, receipt_pdf_url: string, message: string}
     */
    public function invoice(Request $request, Document $document)
    {
        $companyId = $this->tenantId($request);
        $this->authorizeDocument($request, $document);

        // Yalnız MRC kaynaklı, iptal edilmemiş satış siparişleri resmileşir.
        // Tsoft siparişleri asla buradan geçmez.
        abort_if(
            $document->type !== Document::TYPE_SALES_ORDER
                || $document->origin !== 'mrc'
                || $document->status === 'cancelled',
            404,
            __('Belge bulunamadı.')
        );

        $result = DB::transaction(function () use ($request, $companyId, $document) {
            // Satır kilidi: aynı satış için iki çağrıdan yalnızca biri yazar.
            $locked = Document::where('company_id', $companyId)
                ->where('id', $document->id)
                ->lockForUpdate()
                ->first();

            abort_if(! $locked, 404, __('Belge bulunamadı.'));

            $meta = $this->decodeQuickSaleMeta($locked);

            // Zaten resmileştirilmişse hiçbir şey yazılmaz (idempotent).
            if (($meta['formalized'] ?? null) === true && ! empty($meta['formalized_invoice_id'])) {
                $existing = Document::where('company_id', $companyId)
                    ->where('id', (int) $meta['formalized_invoice_id'])
                    ->first();
                abort_if(! $existing, 404, __('Belge bulunamadı.'));

                return ['invoice' => $existing, 'created' => false];
            }

            abort_if(
                $locked->type !== Document::TYPE_SALES_ORDER
                    || $locked->origin !== 'mrc'
                    || $locked->status === 'cancelled'
                    || ($meta['formalized'] ?? null) === true,
                404,
                __('Belge bulunamadı.')
            );

            $locked->loadMissing('items');
            $saleItems = $locked->items->values();
            $lines = $saleItems->map(fn ($i) => [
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

            $payment = $this->paymentFor($companyId, $locked);
            $paidTotal = $payment ? round((float) $payment->amount, 4) : 0.0;
            $grand = round((float) $locked->grand_total, 4);
            $status = $grand > 0 && $paidTotal >= $grand ? 'paid' : 'issued';

            $issueDate = date('Y-m-d');
            $invoice = Document::create([
                'company_id' => $companyId,
                'origin' => 'mrc',
                'type' => Document::TYPE_INVOICE,
                'serial' => Document::nextSerial($companyId, Document::TYPE_INVOICE, (int) date('Y')),
                'party_id' => $locked->party_id,
                'warehouse_id' => $locked->warehouse_id,
                'status' => $status,
                'issue_date' => $issueDate,
                'due_date' => $this->dueDateFromTerm($issueDate, $this->defaultPaymentDays($request)),
                'currency_code' => $locked->currency_code,
                'exchange_rate' => $locked->exchange_rate,
                'rate_date' => $locked->rate_date,
                'subtotal' => $totals['subtotal'],
                'discount_total' => $totals['discount_total'],
                'tax_total' => $totals['tax_total'],
                'grand_total' => $totals['grand_total'],
                'notes' => $locked->notes,
                'channel_meta' => json_encode(['formalized_from' => $locked->id], JSON_UNESCAPED_UNICODE),
                'created_by' => $request->user()->id,
                'converted_from_id' => $locked->id,
            ]);
            $this->forceMrcOrigin($invoice);
            $invoice->update($totals);
            $this->persistLines($companyId, $invoice, $rebuilt);

            // COGS satış anında stok hareketiyle dondurulmuştu; kâr raporu fatura
            // satırlarını okuduğundan aynı birim maliyeti faturaya taşırız.
            foreach ($invoice->items()->orderBy('id')->get() as $index => $item) {
                if ($saleItems[$index]?->cogs !== null) {
                    $item->update(['cogs' => $saleItems[$index]->cogs]);
                }
            }

            // KRİTİK: yeni payment YOK ve applyIssueEffects ÇAĞRILMAZ. Stok satış
            // anında düşüldü; varsa tek tahsilatı faturaya TAŞI (rapor tutarlılığı).
            if ($payment) {
                $payment->update(['document_id' => $invoice->id]);
            }

            // Satış confirmed kalır; yalnız resmileştirme damgası eklenir.
            $meta['formalized'] = true;
            $meta['formalized_at'] = now()->toISOString();
            $meta['formalized_invoice_id'] = $invoice->id;
            $locked->update([
                'channel_meta' => json_encode($meta, JSON_UNESCAPED_UNICODE),
            ]);

            return ['invoice' => $invoice->refresh(), 'created' => true];
        });

        $invoice = $result['invoice'];

        if ($result['created']) {
            ReportCache::bump($companyId);
            $sale = $invoice->sourceDocument;
            Audit::fromRequest($request, 'document.converted', $companyId, $invoice, [
                'from_serial' => $sale?->serial,
                'from_type' => $sale?->type,
                'to_serial' => $invoice->serial,
                'to_type' => $invoice->type,
                'via' => 'quick-sale-formalize',
            ]);
            // Yazma köprüsü servis içinde dry_run ile korunur.
            $this->dispatchTsoftWriteback($companyId, (int) $invoice->id);
        }

        $payment = $this->paymentFor($companyId, $invoice);
        $tendered = ($payment?->tendered_amount !== null) ? (float) $payment->tendered_amount : null;
        $grandNow = round((float) $invoice->grand_total, 4);
        $change = $payment?->change_amount !== null
            ? round((float) $payment->change_amount, 2)
            : ($tendered !== null ? round(max(0.0, $tendered - $grandNow), 2) : 0.0);
        $documentStatus = $invoice->status;
        $receiptUrl = "/api/v1/quick-sales/{$invoice->id}/receipt.pdf";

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
                'document_status' => $documentStatus,
                'receipt_pdf_url' => $receiptUrl,
            ],
            'change' => $change,
            'receipt_pdf_url' => $receiptUrl,
            'message' => __('Satış faturası resmileştirildi.'),
        ], 200);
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
        // Fiş hem resmî faturada hem de MRC'de oluşturulmuş gayriresmî satış
        // fişinde yazdırılabilir. Tsoft siparişleri ve teklifler asla değil.
        $isInformalSale = $document->type === Document::TYPE_SALES_ORDER
            && $document->origin === 'mrc'
            && in_array($document->status, ['confirmed', 'issued', 'partially_paid', 'paid'], true);

        abort_if(
            $document->company_id !== $this->tenantId($request)
                || ! ($document->type === Document::TYPE_INVOICE || $isInformalSale),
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
