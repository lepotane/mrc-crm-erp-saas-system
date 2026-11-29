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
 * 1) `POST /quick-sales` satışı TEK transaction'da TAM muhasebe etkisiyle
 *    tamamlar: kesilmiş fatura (`issued`) + stok çıkışı + tam tahsilat + para
 *    üstü. Fatura cari bakiye ve raporlara girer; ayrıca satış siparişi
 *    oluşturulmaz (aynı satışın iki kez sayılması önlenir).
 * 2) `POST /quick-sales/{document}/invoice` yalnızca RESMİLEŞTİRME adımıdır:
 *    aynı faturanın `channel_meta` alanına `formalized`/`formalized_at` işareti
 *    konur. Yeni belge, stok hareketi veya ödeme YAZILMAZ; tekrar çağrı
 *    idempotenttir.
 *
 * Kurallar esnetilmez: satırlar `DocumentController::buildLines` ile kurulur,
 * stok/maliyet `applyIssueEffects` ile düşer, tahsilat `Payment` alanlarıyla
 * yazılır ve belge durumu `DocumentSettlement` ile oturtulur.
 *
 * - `POST /quick-sales` → `{sale: {document, payment, document_status, receipt_pdf_url}, change, receipt_pdf_url, message}`
 * - `POST /quick-sales/{document}/invoice` → aynı gövde; `message: 'Satış faturası resmileştirildi.'`
 * - `GET /quick-sales/{document}/receipt.pdf?size=58|80|a5&inline=1` — fiş PDF'i
 *   (yalnız faturalar; `type=invoice` zorunlu, satış anında geçerli).
 */
class QuickSaleController extends DocumentController
{
    /**
     * Hızlı satışı TEK transaction'da tam muhasebe etkisiyle tamamlar.
     *
     * @response array{sale: array{document: array, payment: array, document_status: string, receipt_pdf_url: string}, change: float, receipt_pdf_url: string, message: string}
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

        // Ödeme niyeti + resmileştirme işareti fatura metadata'sında tutulur.
        // channel_meta modelde cast'li olmadığından JSON string olarak saklanır.
        $intent = [
            'payment_method' => $data['payment_method'] ?? Payment::METHOD_CASH,
            'bank_account_id' => ! empty($data['bank_account_id']) ? (int) $data['bank_account_id'] : null,
            'amount_tendered' => $tendered,
            'change' => $tendered === null ? null : round($tendered - $grand, 4),
            'formalized' => false,
        ];

        $result = DB::transaction(function () use ($request, $companyId, $data, $currencyCode, $issueDate, $warehouseId, $previewLines, $previewTotals, $intent, $tendered, $grand) {
            // TEK BELGE: kesilmiş fatura. Satış siparişi açılmaz; aksi hâlde
            // aynı satış hem sipariş hem fatura olarak iki kez sayılırdı.
            $document = Document::create([
                'company_id' => $companyId,
                'origin' => 'mrc',
                'type' => Document::TYPE_INVOICE,
                'serial' => Document::nextSerial($companyId, Document::TYPE_INVOICE, (int) date('Y')),
                'party_id' => $data['party_id'],
                'warehouse_id' => $warehouseId,
                'status' => 'draft',
                'issue_date' => $issueDate,
                'due_date' => $this->dueDateFromTerm($issueDate, $this->defaultPaymentDays($request)),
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

            // draft → issued: stok çıkışı (ve satır COGS'u) tam bir kez uygulanır.
            $document->refresh();
            if (! $document->canTransitionTo('issued')) {
                throw ValidationException::withMessages([
                    'status' => [__('Hızlı satış tamamlanamadı.')],
                ]);
            }
            $document->update(['status' => 'issued']);
            $this->applyIssueEffects($companyId, $document->refresh(), $warehouseId, (int) $request->user()->id);

            // Tam tahsilat tek payment olarak bağlanır (para üstü dahil).
            $payment = Payment::create([
                'company_id' => $companyId,
                'party_id' => (int) $data['party_id'],
                'document_id' => $document->id,
                'bank_account_id' => $intent['bank_account_id'],
                'direction' => Payment::DIRECTION_IN,
                'amount' => $grand,
                'currency_code' => $document->currency_code,
                'exchange_rate' => $document->exchange_rate,
                'method' => $intent['payment_method'],
                'paid_at' => $issueDate,
                'note' => null,
                'created_by' => $request->user()->id,
                'tendered_amount' => $tendered,
                'change_amount' => $tendered === null ? null : round($tendered - $grand, 4),
            ]);

            $documentStatus = DocumentSettlement::recalculate($document->refresh());

            return [
                'document' => $document->refresh(),
                'payment' => $payment,
                'document_status' => $documentStatus,
            ];
        });

        $document = $result['document'];
        $payment = $result['payment'];
        $documentStatus = $result['document_status'];
        $receiptUrl = "/api/v1/quick-sales/{$document->id}/receipt.pdf";

        // Transaction commit edildi; writeback ve denetimler opsiyoneldir.
        // (Yazma köprüsü servis içinde dry_run ile korunur.)
        $this->dispatchTsoftWriteback($companyId, (int) $document->id);

        ReportCache::bump($companyId);
        Audit::fromRequest($request, 'document.created', $companyId, $document, [
            'serial' => $document->serial, 'type' => $document->type, 'via' => 'quick-sale',
        ]);
        Audit::fromRequest($request, 'document.status', $companyId, $document, [
            'serial' => $document->serial, 'from' => 'draft', 'to' => 'issued', 'via' => 'quick-sale',
        ]);
        Audit::fromRequest($request, 'payment.created', $companyId, $payment, [
            'amount' => (float) $payment->amount, 'direction' => 'in',
            'method' => $payment->method, 'document_serial' => $document->serial,
        ]);

        $document->load(['items', 'party']);

        return response()->json([
            'sale' => [
                'document' => $this->present($document),
                'payment' => [
                    'id' => $payment->id,
                    'method' => $payment->method,
                    'amount' => (float) $payment->amount,
                    'document_status' => $documentStatus,
                ],
                'document_status' => $documentStatus,
                'receipt_pdf_url' => $receiptUrl,
            ],
            'change' => $tendered === null ? 0.0 : round($tendered - $grand, 2),
            'receipt_pdf_url' => $receiptUrl,
            'message' => __('Satış tamamlandı.'),
        ], 201);
    }

    /**
     * Hızlı satışın 2. adımı: YALNIZCA resmileştirme (damga / seri / işaret).
     *
     * Fatura satış anında ihraç edilmiş, stoğu düşülmüş ve tahsilatı bağlanmış
     * olduğundan bu uç YENİ belge, stok hareketi veya payment YAZMAZ. Satır
     * kilidiyle tekrar çağrı idempotenttir; aynı belge/payment/fiş döner.
     *
     * @response array{sale: array{document: array, payment: array, document_status: string, receipt_pdf_url: string}, change: float, receipt_pdf_url: string, message: string}
     */
    public function invoice(Request $request, Document $document)
    {
        $companyId = $this->tenantId($request);
        $this->authorizeDocument($request, $document);

        abort_if(
            $document->type !== Document::TYPE_INVOICE || $document->origin !== 'mrc',
            404,
            __('Belge bulunamadı.')
        );

        $result = DB::transaction(function () use ($companyId, $document) {
            // Satır kilidi: aynı fatura için iki çağrıdan yalnızca biri yazar.
            $locked = Document::where('company_id', $companyId)
                ->where('id', $document->id)
                ->lockForUpdate()
                ->first();

            abort_if(! $locked, 404, __('Belge bulunamadı.'));

            $meta = $this->decodeQuickSaleMeta($locked);

            // Zaten resmileştirilmişse hiçbir şey yazılmaz (idempotent).
            if (($meta['formalized'] ?? null) === true) {
                return ['formalized' => false, 'document' => $locked];
            }

            abort_if(
                $locked->type !== Document::TYPE_INVOICE || $locked->origin !== 'mrc',
                404,
                __('Belge bulunamadı.')
            );

            // Formalizasyon = yalnızca metadata damgası. Belge serisi/durumu,
            // satırları, stoğu ve ödemesi birebir korunur.
            $meta['formalized'] = true;
            $meta['formalized_at'] = now()->toISOString();
            $locked->update([
                'channel_meta' => json_encode($meta, JSON_UNESCAPED_UNICODE),
            ]);

            return ['formalized' => true, 'document' => $locked->refresh()];
        });

        $invoice = $result['document'];
        $payment = $this->paymentFor($companyId, $invoice);

        if ($result['formalized']) {
            ReportCache::bump($companyId);
            // Audit::ACTIONS sabit listesinde `document.formalized` yok; mevcut
            // `document.updated` eylemi resmileştirme izi olarak kullanılır.
            Audit::fromRequest($request, 'document.updated', $companyId, $invoice, [
                'serial' => $invoice->serial, 'type' => $invoice->type,
                'via' => 'quick-sale-formalize', 'formalized' => true,
            ]);
        }

        $tendered = $payment?->tendered_amount !== null
            ? (float) $payment->tendered_amount
            : null;
        $grandNow = round((float) $invoice->grand_total, 4);
        $change = $payment?->change_amount !== null
            ? round((float) $payment->change_amount, 2)
            : ($tendered !== null ? round($tendered - $grandNow, 2) : 0.0);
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
