<?php

namespace Crater\Services\Accounting;

use Crater\Models\CreditSettlement;
use Crater\Models\Invoice;
use Crater\Models\SalesNote;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Uses up customer credits and settles debit notes.
 *
 *   credit_note  -> APPLY to an open invoice | REFUND (Dr AR, Cr bank)
 *   payment      -> the advance part of a payment: APPLY | REFUND
 *   debit_note   -> RECEIPT (Dr bank, Cr AR)
 *
 * APPLY changes the invoice's due amount (no journal: AR control account is unchanged); REFUND/RECEIPT post
 * a journal. Every write runs under the company row lock, sources and invoices can never be over-used.
 */
class CreditSettlementService
{
    protected const ALLOWED = [
        'credit_note' => ['APPLY', 'REFUND'],
        'payment' => ['APPLY', 'REFUND'],
        'debit_note' => ['RECEIPT'],
    ];

    /** @var SalesNotePostingService */
    protected $posting;

    public function __construct(SalesNotePostingService $posting)
    {
        $this->posting = $posting;
    }

    public function create(int $companyId, ?int $userId, array $data): CreditSettlement
    {
        $type = (string) ($data['source_type'] ?? '');
        $kind = strtoupper((string) ($data['kind'] ?? ''));
        $amount = (int) ($data['amount'] ?? 0);

        if (! isset(self::ALLOWED[$type]) || ! in_array($kind, self::ALLOWED[$type], true)) {
            throw new AccountingRuleException('That action is not possible for this document.');
        }
        if ($amount <= 0) {
            throw new AccountingRuleException('The amount must be greater than zero.');
        }

        $settlement = DB::transaction(function () use ($companyId, $userId, $data, $type, $kind, $amount) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('id');

            [$customerId, $balance, $currencyId] = $this->source($companyId, $type, (int) $data['source_id']);

            if ($amount > $balance) {
                throw new AccountingRuleException('Only '.number_format($balance / 100, 2).' is left on this document.');
            }

            $invoiceId = null;
            if ($kind === 'APPLY') {
                $invoice = Invoice::where('company_id', $companyId)->where('customer_id', $customerId)->lockForUpdate()->find($data['invoice_id'] ?? 0);
                if (! $invoice) {
                    throw new AccountingRuleException('Choose an invoice of the same customer.');
                }
                if ($invoice->status === 'DRAFT') {
                    throw new AccountingRuleException('The invoice is still a draft.');
                }
                if ($currencyId && $invoice->currency_id && (int) $currencyId !== (int) $invoice->currency_id) {
                    throw new AccountingRuleException('The invoice is in a different currency.');
                }
                if ($amount > (int) $invoice->due_amount) {
                    throw new AccountingRuleException('The invoice only has '.number_format($invoice->due_amount / 100, 2).' due.');
                }

                $invoice->subtractInvoicePayment($amount);
                $invoiceId = $invoice->id;
            }

            $settlement = CreditSettlement::create([
                'company_id' => $companyId,
                'source_type' => $type,
                'source_id' => (int) $data['source_id'],
                'customer_id' => $customerId,
                'kind' => $kind,
                'invoice_id' => $invoiceId,
                'amount' => $amount,
                'settle_date' => $data['settle_date'] ?? now()->toDateString(),
                'payment_method_id' => $kind === 'APPLY' ? null : ($data['payment_method_id'] ?? null),
                'account_id' => $kind === 'APPLY' ? null : ($data['account_id'] ?? null),
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'creator_id' => $userId,
            ]);

            $this->recomputeSource($type, (int) $data['source_id']);

            return $settlement;
        });

        if ($kind !== 'APPLY') {
            $this->posting->safely('settlement', $settlement->id, $companyId);
        }

        return $settlement->load('invoice:id,invoice_number');
    }

    public function undo(CreditSettlement $settlement): void
    {
        $companyId = (int) $settlement->company_id;
        $id = $settlement->id;

        DB::transaction(function () use ($settlement, $companyId) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('id');
            $settlement = CreditSettlement::lockForUpdate()->findOrFail($settlement->id);

            if ($settlement->kind === 'APPLY' && $settlement->invoice_id) {
                $invoice = Invoice::lockForUpdate()->find($settlement->invoice_id);
                if ($invoice) {
                    $invoice->addInvoicePayment(min((int) $settlement->amount, max(0, (int) $invoice->total - (int) $invoice->due_amount)));
                }
            }

            $type = $settlement->source_type;
            $sourceId = (int) $settlement->source_id;
            $settlement->delete();
            $this->recomputeSource($type, $sourceId);
        });

        $this->posting->safely('settlement', $id, $companyId);
    }

    /**
     * An invoice is being deleted: put the credit it had absorbed back on the customer's account.
     */
    public static function releaseForInvoice(int $invoiceId, int $companyId): void
    {
        try {
            if (! Schema::hasTable('credit_settlements')) {
                return;
            }

            $rows = DB::table('credit_settlements')->where('company_id', $companyId)->where('kind', 'APPLY')->where('invoice_id', $invoiceId)->get();
            foreach ($rows as $row) {
                DB::table('credit_settlements')->where('id', $row->id)->delete();
                self::recomputeSourceStatic($row->source_type, (int) $row->source_id);
            }
        } catch (\Throwable $e) {
            \Log::channel('stderr')->error('release credits of deleted invoice failed', ['invoice_id' => $invoiceId, 'error' => $e->getMessage()]);
        }
    }

    // ------------------------------------------------------------------ queries

    /**
     * Open credits of customers: credit notes with balance, advances with balance, debit notes still owed.
     *
     * @return array{credit_notes:array,advances:array,debit_notes:array,totals:array}
     */
    public function openItems(int $companyId, ?int $customerId = null): array
    {
        $notes = DB::table('sales_notes')->join('customers', 'customers.id', '=', 'sales_notes.customer_id')
            ->where('sales_notes.company_id', $companyId)->where('sales_notes.balance', '>', 0)
            ->when($customerId, function ($q) use ($customerId) {
                $q->where('sales_notes.customer_id', $customerId);
            })
            ->orderBy('sales_notes.note_date')
            ->get(['sales_notes.id', 'sales_notes.note_type', 'sales_notes.note_number', 'sales_notes.note_date', 'sales_notes.total', 'sales_notes.balance',
                'sales_notes.customer_id', 'customers.name as customer_name', 'sales_notes.currency_id', 'sales_notes.exchange_rate']);

        $advances = [];
        if (PaymentAdvanceService::available()) {
            $advances = DB::table('payment_advances')->join('payments', 'payments.id', '=', 'payment_advances.payment_id')
                ->join('customers', 'customers.id', '=', 'payment_advances.customer_id')
                ->where('payment_advances.company_id', $companyId)->whereRaw('payment_advances.amount > payment_advances.settled_amount')
                ->when($customerId, function ($q) use ($customerId) {
                    $q->where('payment_advances.customer_id', $customerId);
                })
                ->orderBy('payments.payment_date')
                ->get(['payment_advances.id', 'payment_advances.payment_id', 'payments.payment_number', 'payments.payment_date', 'payment_advances.amount',
                    DB::raw('payment_advances.amount - payment_advances.settled_amount as balance'), 'payment_advances.customer_id',
                    'customers.name as customer_name', 'payments.currency_id', 'payments.exchange_rate'])->all();
        }

        $credit = $notes->where('note_type', 'CREDIT')->values()->all();
        $debit = $notes->where('note_type', 'DEBIT')->values()->all();

        return [
            'credit_notes' => $credit,
            'advances' => $advances,
            'debit_notes' => $debit,
            'totals' => [
                'credit_notes' => (int) array_sum(array_column($credit, 'balance')),
                'advances' => (int) array_sum(array_column($advances, 'balance')),
                'debit_notes' => (int) array_sum(array_column($debit, 'balance')),
            ],
        ];
    }

    /**
     * Ledger AR vs sub-ledger (base currency, minor units):
     *   ledger 1200 balance = open invoices - unapplied credit notes - unapplied advances + unpaid debit notes
     */
    public function reconcileAr(int $companyId, ?string $asOf = null): array
    {
        $ledger = (int) DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_lines.company_id', $companyId)->where('accounts.code', '1200')->where('journal_entries.status', 'posted')
            ->when($asOf, function ($q) use ($asOf) {
                $q->where('journal_entries.entry_date', '<=', $asOf);
            })
            ->selectRaw('coalesce(sum(journal_lines.debit - journal_lines.credit), 0) as bal')->value('bal');

        $invoices = (int) round((float) DB::table('invoices')->where('company_id', $companyId)->where('status', '<>', 'DRAFT')
            ->selectRaw('coalesce(sum(case when exchange_rate = 1 then due_amount else coalesce(base_due_amount, due_amount * exchange_rate) end), 0) as v')->value('v'));

        $credit = (int) round((float) DB::table('sales_notes')->where('company_id', $companyId)->where('note_type', 'CREDIT')
            ->selectRaw('coalesce(sum(balance * exchange_rate), 0) as v')->value('v'));
        $debit = (int) round((float) DB::table('sales_notes')->where('company_id', $companyId)->where('note_type', 'DEBIT')
            ->selectRaw('coalesce(sum(balance * exchange_rate), 0) as v')->value('v'));

        $advances = 0;
        if (PaymentAdvanceService::available()) {
            $advances = (int) round((float) DB::table('payment_advances')->join('payments', 'payments.id', '=', 'payment_advances.payment_id')
                ->where('payment_advances.company_id', $companyId)
                ->selectRaw('coalesce(sum((payment_advances.amount - payment_advances.settled_amount) * payments.exchange_rate), 0) as v')->value('v'));
        }

        $sub = $invoices - $credit - $advances + $debit;

        return [
            'ledger_ar' => $ledger,
            'open_invoices' => $invoices,
            'unapplied_credit_notes' => $credit,
            'unapplied_advances' => $advances,
            'open_debit_notes' => $debit,
            'subledger_ar' => $sub,
            'difference' => $ledger - $sub,
        ];
    }

    // ------------------------------------------------------------------ internals

    /** @return array{0:int,1:int,2:?int} [customer_id, balance, currency_id] */
    protected function source(int $companyId, string $type, int $id): array
    {
        if ($type === 'payment') {
            $advance = PaymentAdvanceService::available()
                ? DB::table('payment_advances')->where('company_id', $companyId)->where('payment_id', $id)->lockForUpdate()->first()
                : null;
            if (! $advance) {
                throw new AccountingRuleException('This payment has no advance to use.');
            }
            $currency = DB::table('payments')->where('id', $id)->value('currency_id');

            return [(int) $advance->customer_id, (int) $advance->amount - (int) $advance->settled_amount, $currency];
        }

        $note = SalesNote::where('company_id', $companyId)->where('note_type', $type === 'debit_note' ? 'DEBIT' : 'CREDIT')->lockForUpdate()->find($id);
        if (! $note) {
            throw new AccountingRuleException('Document not found.');
        }

        return [(int) $note->customer_id, (int) $note->total - (int) $note->settled_amount, $note->currency_id];
    }

    protected function recomputeSource(string $type, int $id): void
    {
        self::recomputeSourceStatic($type, $id);
    }

    protected static function recomputeSourceStatic(string $type, int $id): void
    {
        if ($type === 'payment') {
            PaymentAdvanceService::recompute($id);
        } else {
            SalesNoteService::recompute($id);
        }
    }
}
