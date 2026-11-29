<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Party;
use App\Models\Payment;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Cari bakiye dökümü (tek hesaplama noktası: bakiye ucu + ödeme cevabındaki party_balance).
 *
 * İşaret sözleşmesi: balance pozitifse alacağımız (müşteri bize borçlu),
 * negatifse borcumuz. Formül:
 * balance = opening_balance + sales_issued_total − receipts_total
 *           − purchases_issued_total + payments_out_total
 * Yalnız issued/partially_paid/paid durumundaki belgeler ile onaylanmış,
 * mrc kaynaklı ve henüz faturalaşmamış satış siparişleri sayılır. Ödemeler
 * belgesizse (avans) ya da yönle uyumlu, muhasebeleşmiş bir belgeye bağlıysa sayılır.
 */
class PartyBalance
{
    public static function overall(Party $party): float
    {
        return round((float) static::for($party)['totals']['balance'], 4);
    }

    /**
     * Belge öncesi / sonrası cari bakiyesi (fiş, fatura, teklif alt bilgisi için).
     *
     * Mevcut döküm "sonra" değeridir. "Önce" değerini bulmak için bu belgenin
     * ve ona bağlı ödemelerin etkisini geri çıkarırız; PartyBalance::build()
     * ile aynı işaret sözleşmesi kullanılır (pozitif = alacağımız).
     *
     * @return array{before: float, after: float, currency: string}
     */
    public static function aroundDocument(Document $document): array
    {
        $party = $document->party;
        $currency = $document->currency_code ?: ($party?->currency_code ?: 'TRY');

        if (! $party) {
            return ['before' => 0.0, 'after' => 0.0, 'currency' => $currency];
        }

        $after = static::for($party);
        $afterTotal = round((float) ($after['totals']['balance'] ?? 0), 4);
        $afterCurrency = round((float) ($after['by_currency'][$currency]['balance'] ?? $afterTotal), 4);

        $effect = 0.0;
        $informalSale = $document->type === Document::TYPE_SALES_ORDER
            && $document->status === 'confirmed'
            && $document->origin === 'mrc'
            && ! static::isFormalized($document);
        $settled = in_array($document->status, ['issued', 'partially_paid', 'paid'], true) || $informalSale;

        if ($settled) {
            if ($document->type === Document::TYPE_INVOICE || $informalSale) {
                $effect += (float) $document->grand_total;
            } elseif ($document->type === Document::TYPE_PURCHASE) {
                $effect -= (float) $document->grand_total;
            }

            $payments = Payment::where('company_id', $document->company_id)
                ->where('document_id', $document->id)
                ->get();
            foreach ($payments as $payment) {
                $effect += $payment->direction === Payment::DIRECTION_IN
                    ? -(float) $payment->amount
                    : (float) $payment->amount;
            }
        }

        $effect = round($effect, 4);

        return [
            'before' => round($afterCurrency - $effect, 4),
            'after' => $afterCurrency,
            'currency' => $currency,
        ];
    }

    /**
     * @return array{totals: array, by_currency: array, aging: array, open_documents: array, paid_map: array}
     */
    public static function for(Party $party): array
    {
        $companyId = (int) $party->company_id;

        $docs = static::queryDocuments($companyId, [$party->id])->get();
        $payments = static::queryPayments($companyId, [$party->id])->get();

        return static::build($party, $docs, $payments);
    }

    /**
     * TOPLU döküm : cari bakiye raporu sayfa başına 100 cari işler;
     * her cari için iki sorgu (belge + ödeme) = 200 sorgu. Bu metot verilen cari kümesinin
     * belge ve ödemelerini FIRMA BAŞINA TEK iki sorguda çeker ve `build()` ile aynı satırı
     * paylaşır — tekil ve toplu sonuçların birbirinden sapması mümkün değil (aynı kod).
     *
     * Kiracı güvenliği: çağıran zaten kiracı süzgecinden geçmiş Party modelleri verir;
     * yine de firma eşleşmesi burada denetlenir, böylece dışarıdan sızan cari id'si
     * döküme sızmaz (`where('company_id')` + PHP tarafı filtre).
     *
     * @param  iterable<Party>  $parties
     * @return array<int, array{totals: array, by_currency: array, aging: array, open_documents: array, paid_map: array}>
     *                                                                                                                    anahtar = party_id
     */
    public static function batch(iterable $parties): array
    {
        /** @var array<int, list<Party>> $firmaBazinda */
        $firmaBazinda = [];
        foreach ($parties as $party) {
            $firmaBazinda[(int) $party->company_id][] = $party;
        }

        $out = [];

        foreach ($firmaBazinda as $companyId => $group) {
            $ids = array_values(array_unique(array_map(static fn (Party $p) => (int) $p->id, $group)));

            $docs = static::queryDocuments($companyId, $ids)->get()->groupBy('party_id');
            $payments = static::queryPayments($companyId, $ids)->get()->groupBy('party_id');

            foreach ($group as $party) {
                if ((int) $party->company_id !== $companyId) {
                    continue; // kiracı dışı model bu döküme giremez
                }
                $out[(int) $party->id] = static::build(
                    $party,
                    $docs->get((int) $party->id, collect()),
                    $payments->get((int) $party->id, collect()),
                );
            }
        }

        return $out;
    }

    protected static function queryDocuments(int $companyId, array $partyIds)
    {
        return Document::where('company_id', $companyId)
            ->whereIn('party_id', $partyIds)
            ->where(function ($q) use ($companyId) {
                // Muhasebeleşmiş fatura/alım belgeleri.
                $q->where(function ($q) {
                    $q->whereIn('status', ['issued', 'partially_paid', 'paid'])
                        ->whereIn('type', [Document::TYPE_INVOICE, Document::TYPE_PURCHASE]);
                })
                // Gayriresmî (mrc) satış: onaylandıysa ve henüz fatura kesilmediyse
                // alacak olarak cariye girer. Tsoft siparişleri ve faturalaşan
                // siparişler asla cariyi etkilemez (çift sayım olmasın).
                    ->orWhere(function ($q) use ($companyId) {
                        static::applyInformalSalesOrderGuard($q, 'documents', $companyId);
                    });
            })
            ->orderBy('due_date')
            ->orderBy('id');
    }

    /** converted_from_id ile bu siparişe kesilmiş (silinmemiş) fatura var mı? */
    public static function isFormalized(Document $document): bool
    {
        return Document::where('company_id', $document->company_id)
            ->where('type', Document::TYPE_INVOICE)
            ->where('converted_from_id', $document->id)
            ->whereNull('deleted_at')
            ->exists();
    }

    /**
     * Onaylı, mrc kaynaklı ve faturalaşmamış satış siparişi koşulu.
     * Faturalaşma, converted_from_id = sipariş id olan bir fatura varlığıdır.
     */
    protected static function applyInformalSalesOrderGuard($query, string $alias, int $companyId): void
    {
        $query->where("{$alias}.type", Document::TYPE_SALES_ORDER)
            ->where("{$alias}.status", 'confirmed')
            ->where("{$alias}.origin", 'mrc')
            ->whereNotExists(function ($sub) use ($alias, $companyId) {
                $sub->selectRaw('1')
                    ->from('documents as inv')
                    ->whereColumn('inv.converted_from_id', '=', "{$alias}.id")
                    ->where('inv.company_id', $companyId)
                    ->where('inv.type', Document::TYPE_INVOICE)
                    ->whereNull('inv.deleted_at');
            });
    }

    /**
     * Cariye giren ödemeler: belgesiz ödemeler (avans/manuel tahsilat) olduğu gibi sayılır.
     *
     * Belgeye bağlı ödemeler ise yalnızca muhasebeleşmiş ve yönle uyumlu bir belgeye
     * bağlıysa sayılır; aksi hâlde teklif/sipariş gibi bir belgeye bağlanan ödeme
     * (ör. sipariş ödemesi) cari bakiyesini bozardı. Yön kuralı PaymentController
     * ile aynıdır: in → invoice/return, out → purchase/return. Ek olarak onaylı,
     * mrc kaynaklı ve faturalaşmamış satış siparişlerine bağlı tahsilatlar (in)
     * cariye girer; Tsoft siparişleri ve faturalaşmış siparişler girmez.
     */
    protected static function queryPayments(int $companyId, array $partyIds)
    {
        $openStatuses = ['issued', 'partially_paid', 'paid'];
        $inTypes = [Document::TYPE_INVOICE, Document::TYPE_RETURN];
        $outTypes = [Document::TYPE_PURCHASE, Document::TYPE_RETURN];

        return Payment::where('payments.company_id', $companyId)
            ->whereIn('payments.party_id', $partyIds)
            ->where(function ($q) use ($companyId, $openStatuses, $inTypes, $outTypes) {
                $q->whereNull('payments.document_id')
                    // Fatura/iade ve alım/iade belgelerine bağlı ödemeler.
                    ->orWhere(function ($q) use ($companyId, $openStatuses, $inTypes, $outTypes) {
                        $q->whereExists(function ($doc) use ($companyId, $openStatuses, $inTypes, $outTypes) {
                            $doc->selectRaw('1')
                                ->from('documents')
                                ->whereColumn('documents.id', '=', 'payments.document_id')
                                ->where('documents.company_id', $companyId)
                                ->whereNull('documents.deleted_at')
                                ->whereIn('documents.status', $openStatuses)
                                ->where(function ($type) use ($inTypes, $outTypes) {
                                    $type->where(function ($in) use ($inTypes) {
                                        $in->where('payments.direction', Payment::DIRECTION_IN)
                                            ->whereIn('documents.type', $inTypes);
                                    })->orWhere(function ($out) use ($outTypes) {
                                        $out->where('payments.direction', Payment::DIRECTION_OUT)
                                            ->whereIn('documents.type', $outTypes);
                                    });
                                });
                        });
                    })
                    // Gayriresmî mrc satışına bağlı tahsilat.
                    ->orWhere(function ($q) use ($companyId) {
                        $q->where('payments.direction', Payment::DIRECTION_IN)
                            ->whereExists(function ($doc) use ($companyId) {
                                $doc->selectRaw('1')
                                    ->from('documents')
                                    ->whereColumn('documents.id', '=', 'payments.document_id')
                                    ->where('documents.company_id', $companyId)
                                    ->whereNull('documents.deleted_at');
                                static::applyInformalSalesOrderGuard($doc, 'documents', $companyId);
                            });
                    });
            });
    }

    /**
     * Tek bir carinin dökümü: belge/ödeme kümelerinden hesaplama. `for()` ve `batch()`
     * buradan beslenir.
     *
     * @param  Collection<int, Document>  $docs
     * @param  Collection<int, Payment>  $payments
     */
    protected static function build(Party $party, $docs, $payments): array
    {
        $paidByDoc = [];
        foreach ($payments as $p) {
            if ($p->document_id === null) {
                continue;
            }
            $paidByDoc[$p->document_id] = round(($paidByDoc[$p->document_id] ?? 0) + (float) $p->amount, 4);
        }

        $totals = ['sales_total' => 0.0, 'purchases_total' => 0.0, 'receipts_total' => 0.0, 'payments_total' => 0.0, 'balance' => 0.0];
        $byCurrency = [];
        $openDocuments = [];
        $today = Carbon::today();

        $bucket = function (string $ccy): array {
            return ['sales' => 0.0, 'purchases' => 0.0, 'receipts' => 0.0, 'payments' => 0.0, 'balance' => 0.0];
        };

        foreach ($docs as $doc) {
            $ccy = $doc->currency_code;
            $byCurrency[$ccy] ??= $bucket($ccy);
            $grand = round((float) $doc->grand_total, 4);

            // Onaylı mrc satış siparişi de satış bacağıdır (fatura kesilmeden önce).
            if ($doc->type === Document::TYPE_INVOICE || $doc->type === Document::TYPE_SALES_ORDER) {
                $totals['sales_total'] = round($totals['sales_total'] + $grand, 4);
                $byCurrency[$ccy]['sales'] = round($byCurrency[$ccy]['sales'] + $grand, 4);
            } else {
                $totals['purchases_total'] = round($totals['purchases_total'] + $grand, 4);
                $byCurrency[$ccy]['purchases'] = round($byCurrency[$ccy]['purchases'] + $grand, 4);
            }

            $paidTotal = round($paidByDoc[$doc->id] ?? 0, 4);
            $openAmount = round($grand - $paidTotal, 4);

            if ($openAmount > 0) {
                $due = $doc->due_date ? Carbon::parse($doc->due_date->format('Y-m-d')) : null;
                $daysOverdue = $due ? max(0, (int) $today->diffInDays($due, false) * -1) : 0;

                $openDocuments[] = [
                    'id' => $doc->id,
                    'type' => $doc->type,
                    'serial' => $doc->serial,
                    'issue_date' => $doc->issue_date?->format('Y-m-d'),
                    'due_date' => $doc->due_date?->format('Y-m-d'),
                    'grand_total' => $grand,
                    'paid_total' => $paidTotal,
                    'open_amount' => $openAmount,
                    'days_overdue' => $daysOverdue,
                ];
            }
        }

        foreach ($payments as $p) {
            $ccy = $p->currency_code;
            $byCurrency[$ccy] ??= $bucket($ccy);
            $amount = round((float) $p->amount, 4);

            if ($p->direction === Payment::DIRECTION_IN) {
                $totals['receipts_total'] = round($totals['receipts_total'] + $amount, 4);
                $byCurrency[$ccy]['receipts'] = round($byCurrency[$ccy]['receipts'] + $amount, 4);
            } else {
                $totals['payments_total'] = round($totals['payments_total'] + $amount, 4);
                $byCurrency[$ccy]['payments'] = round($byCurrency[$ccy]['payments'] + $amount, 4);
            }
        }

        $opening = round((float) $party->opening_balance, 4);
        $totals['balance'] = round(
            $opening + $totals['sales_total'] - $totals['receipts_total'] - $totals['purchases_total'] + $totals['payments_total'],
            4
        );

        // Açılış bakiyesi carinin kendi para birimi kutusuna yazılır.
        $partyCcy = $party->currency_code ?: 'TRY';
        $byCurrency[$partyCcy] ??= $bucket($partyCcy);
        foreach ($byCurrency as $ccy => &$box) {
            $boxOpening = $ccy === $partyCcy ? $opening : 0.0;
            $box['balance'] = round($boxOpening + $box['sales'] - $box['receipts'] - $box['purchases'] + $box['payments'], 4);
        }
        unset($box);
        ksort($byCurrency);

        // Yaşlandırma: yalnız açık tutarı kalan satış faturaları, vade üzerinden.
        $aging = ['not_due' => 0.0, 'days_1_30' => 0.0, 'days_31_60' => 0.0, 'days_61_90' => 0.0, 'days_over_90' => 0.0];
        foreach ($openDocuments as $open) {
            if ($open['type'] !== Document::TYPE_INVOICE) {
                continue;
            }
            $overdue = $open['days_overdue'];
            $key = match (true) {
                $overdue <= 0 => 'not_due',
                $overdue <= 30 => 'days_1_30',
                $overdue <= 60 => 'days_31_60',
                $overdue <= 90 => 'days_61_90',
                default => 'days_over_90',
            };
            $aging[$key] = round($aging[$key] + $open['open_amount'], 4);
        }

        // Vade artan sırada; vadesizler sonda.
        usort($openDocuments, fn ($a, $b) => ($a['due_date'] ?? '9999-12-31') <=> ($b['due_date'] ?? '9999-12-31') ?: $a['id'] <=> $b['id']);

        return [
            'totals' => $totals,
            'by_currency' => $byCurrency,
            'aging' => $aging,
            'open_documents' => $openDocuments,
            'paid_map' => $paidByDoc,
        ];
    }
}
