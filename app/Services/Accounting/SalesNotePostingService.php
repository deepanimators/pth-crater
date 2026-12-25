<?php

namespace Crater\Services\Accounting;

use Crater\Models\Account;
use Illuminate\Support\Facades\DB;

/**
 * Posts sales credit/debit notes and their cash settlements to the general ledger. One journal per
 * source, replaced idempotently. Amounts are minor units in the company base currency.
 *
 * Credit note:  Dr 4100 Sales (taxable value) | Dr CGST/SGST/IGST/Other Taxes Payable | Cr 1200 Accounts Receivable
 *               (the exact reverse of the invoice; Bill of Supply notes carry no tax lines)
 * Debit note:   Dr 1200 Accounts Receivable | Cr 4100 Sales | Cr tax payable
 * Refund (credit note or advance): Dr 1200 Accounts Receivable | Cr bank / cash
 * Receipt (debit note):            Dr bank / cash | Cr 1200 Accounts Receivable
 * Applying a credit to an invoice needs no journal (the AR control account is unchanged).
 */
class SalesNotePostingService
{
    public const SOURCE_NOTE = 'sales_note';
    public const SOURCE_SETTLEMENT = 'credit_settlement';

    public function enabled(int $companyId): bool
    {
        return app(PostingService::class)->enabled($companyId);
    }

    // ---------------------------------------------------------------- builders (pure)

    public function buildNoteEntry(object $note, $taxRows): ?array
    {
        $rate = $this->rate($note);
        $total = $this->money($note->total, $rate);

        if ($total <= 0) {
            return null;
        }

        $credit = $note->note_type === 'CREDIT';
        $posting = app(PostingService::class);

        $taxByCode = [];
        $taxSum = 0;
        foreach ($taxRows as $tax) {
            $amount = $this->money($tax->amount, $rate);
            if ($amount === 0) {
                continue;
            }
            $code = $posting->taxAccountCode((string) $tax->name, (int) ($note->company_id ?? 0), $tax->tax_type_id ?? null, $tax->gst_component ?? null);
            $taxByCode[$code] = ($taxByCode[$code] ?? 0) + $amount;
            $taxSum += $amount;
        }

        $sales = $total - $taxSum;   // taxable value; derived so the entry always balances after currency rounding

        $label = ($credit ? 'Credit note ' : 'Debit note ').$note->note_number;
        $customer = ! empty($note->customer_name) ? ' - '.$note->customer_name : '';
        $ar = ['account_code' => '1200', 'customer_id' => $note->customer_id, 'memo' => $label.(! empty($note->original_invoice_number) ? ' against '.$note->original_invoice_number : '')];
        $lines = [];

        // the "sales side" lines are Dr for a credit note, Cr for a debit note
        $side = function (string $code, int $amount, string $memo) use ($credit) {
            $dr = $credit ? max($amount, 0) : max(-$amount, 0);
            $cr = $credit ? max(-$amount, 0) : max($amount, 0);

            return ['account_code' => $code, 'debit' => $dr, 'credit' => $cr, 'memo' => $memo];
        };

        if ($sales !== 0) {
            $lines[] = $side('4100', $sales, $credit ? 'Sales return / credit' : 'Additional sales');
        }
        foreach ($taxByCode as $code => $amount) {
            $lines[] = $side((string) $code, $amount, 'Tax');
        }
        $lines[] = $ar + ['debit' => $credit ? 0 : $total, 'credit' => $credit ? $total : 0];

        return [
            'date' => (string) $note->note_date,
            'memo' => $label.$customer,
            'lines' => $lines,
            'rounding_tolerance' => 0,
        ];
    }

    /**
     * @param object $settlement credit_settlements row
     * @param object $source     the note (exchange_rate) or payment row (exchange_rate), for the base-currency amount
     */
    public function buildSettlementEntry(object $settlement, object $source, ?string $label = null): ?array
    {
        if (! in_array($settlement->kind, ['REFUND', 'RECEIPT'], true)) {
            return null;   // APPLY has no journal
        }

        $amount = $this->money($settlement->amount, $this->rate($source));
        if ($amount <= 0) {
            return null;
        }

        $companyId = (int) $settlement->company_id;
        $posting = app(PostingService::class);
        $cashCode = null;
        if (! empty($settlement->account_id)) {
            $cashCode = Account::where('company_id', $companyId)->where('id', $settlement->account_id)->where('is_active', true)->value('code');
        }
        $cashCode = $cashCode ?: $posting->paymentAccountCode($companyId, $settlement->payment_method_id);

        $refund = $settlement->kind === 'REFUND';
        $memo = ($refund ? 'Refund ' : 'Receipt ').($label ?: '').(! empty($settlement->reference) ? ' ref '.$settlement->reference : '');

        return [
            'date' => (string) $settlement->settle_date,
            'memo' => trim($memo),
            'lines' => [
                ['account_code' => '1200', 'debit' => $refund ? $amount : 0, 'credit' => $refund ? 0 : $amount, 'customer_id' => $settlement->customer_id, 'memo' => trim($memo)],
                ['account_code' => (string) $cashCode, 'debit' => $refund ? 0 : $amount, 'credit' => $refund ? $amount : 0, 'memo' => $refund ? 'Refund paid' : 'Received'],
            ],
        ];
    }

    // ---------------------------------------------------------------- per-document sync

    public function syncNote(int $id, int $companyId): string
    {
        $note = DB::table('sales_notes')
            ->leftJoin('customers', 'customers.id', '=', 'sales_notes.customer_id')
            ->where('sales_notes.id', $id)
            ->select('sales_notes.*', 'customers.name as customer_name')
            ->first();

        if (! $note) {
            app(LedgerService::class)->replaceForSource($companyId, self::SOURCE_NOTE, $id, null);

            return 'removed';
        }

        $taxRows = DB::table('sales_note_taxes')->where('sales_note_id', $id)->get(['name', 'amount', 'tax_type_id', 'gst_component']);
        $entry = $this->buildNoteEntry($note, $taxRows);
        app(LedgerService::class)->replaceForSource((int) $note->company_id, self::SOURCE_NOTE, $id, $entry);

        return $entry ? 'posted' : 'removed';
    }

    public function syncSettlement(int $id, int $companyId): string
    {
        $s = DB::table('credit_settlements')->where('id', $id)->first();

        if (! $s) {
            app(LedgerService::class)->replaceForSource($companyId, self::SOURCE_SETTLEMENT, $id, null);

            return 'removed';
        }

        $label = '';
        if ($s->source_type === 'payment') {
            $source = DB::table('payments')->where('id', $s->source_id)->first(['exchange_rate', 'payment_number']);
            $label = 'of advance '.($source->payment_number ?? '');
        } else {
            $source = DB::table('sales_notes')->where('id', $s->source_id)->first(['exchange_rate', 'note_number']);
            $label = ($s->kind === 'REFUND' ? 'of ' : 'for ').($source->note_number ?? '');
        }

        $entry = $source ? $this->buildSettlementEntry($s, $source, $label) : null;
        app(LedgerService::class)->replaceForSource((int) $s->company_id, self::SOURCE_SETTLEMENT, $id, $entry);

        return $entry ? 'posted' : 'removed';
    }

    /** failures must never break saving a document (the backfill/repair re-posts) */
    public function safely(string $what, int $id, int $companyId): void
    {
        try {
            if (! $this->enabled($companyId)) {
                return;
            }

            if ($what === 'note') {
                $this->syncNote($id, $companyId);
            } elseif ($what === 'settlement') {
                $this->syncSettlement($id, $companyId);
            }
        } catch (\Throwable $e) {
            \Log::channel('stderr')->error('sales note posting failed', [
                'type' => $what, 'id' => $id, 'company_id' => $companyId, 'error' => $e->getMessage(),
            ]);
        }
    }

    // ---------------------------------------------------------------- helpers

    protected function rate(object $doc): float
    {
        $rate = (float) ($doc->exchange_rate ?? 1);

        return $rate > 0 ? $rate : 1.0;
    }

    protected function money($amount, float $rate): int
    {
        return (int) round((int) $amount * $rate);
    }
}
