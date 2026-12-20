<?php

namespace Crater\Services\Accounting;

use Crater\Models\BankTransaction;
use Crater\Models\JournalEntry;
use Illuminate\Support\Facades\DB;

/**
 * Suggests and records matches between statement lines and the payments (deposits) / expenses (withdrawals)
 * already recorded in TUC Book. A match creates NO new journal when the document already moved the same
 * ledger account; if it posted somewhere else (e.g. clearing account 1120, or another bank account) a
 * transfer entry is posted so that the ledger agrees with the statement.
 */
class BankMatchingService
{
    public const WINDOW_DAYS = 10;
    public const AUTO_THRESHOLD = 90;

    public function __construct(protected LedgerService $ledger)
    {
    }

    /**
     * @return array<int, array{type:string,id:int,score:int,reasons:array,label:string,date:string,amount:int,customer:?string,document:?string}>
     */
    public function candidates(BankTransaction $t, int $limit = 5): array
    {
        $out = $t->amount > 0 ? $this->paymentCandidates($t) : $this->expenseCandidates($t);
        usort($out, function ($a, $b) {
            return $b['score'] <=> $a['score'] ?: strcmp($a['date'], $b['date']);
        });

        return array_slice($out, 0, $limit);
    }

    protected function paymentCandidates(BankTransaction $t): array
    {
        $from = $t->txn_date->copy()->subDays(self::WINDOW_DAYS)->toDateString();
        $to = $t->txn_date->copy()->addDays(self::WINDOW_DAYS)->toDateString();

        $rows = DB::table('payments as p')
            ->leftJoin('customers as c', 'c.id', '=', 'p.customer_id')
            ->leftJoin('invoices as i', 'i.id', '=', 'p.invoice_id')
            ->where('p.company_id', $t->company_id)
            ->where('p.amount', abs((int) $t->amount))
            ->whereBetween('p.payment_date', [$from, $to])
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('bank_transactions as b')
                    ->whereColumn('b.matched_id', 'p.id')->where('b.matched_type', 'payment')->where('b.status', 'matched');
            })
            ->get(['p.id', 'p.payment_number', 'p.payment_date', 'p.amount', 'c.name as customer', 'i.invoice_number']);

        return $rows->map(function ($r) use ($t) {
            [$score, $reasons] = $this->score($t, $r->payment_date, $r->customer, $r->invoice_number, null);

            return [
                'type' => 'payment', 'id' => (int) $r->id, 'score' => $score, 'reasons' => $reasons,
                'label' => $r->payment_number, 'date' => $r->payment_date, 'amount' => (int) $r->amount,
                'customer' => $r->customer, 'document' => $r->invoice_number,
            ];
        })->all();
    }

    protected function expenseCandidates(BankTransaction $t): array
    {
        $from = $t->txn_date->copy()->subDays(self::WINDOW_DAYS)->toDateString();
        $to = $t->txn_date->copy()->addDays(self::WINDOW_DAYS)->toDateString();

        $rows = DB::table('expenses as e')
            ->leftJoin('expense_categories as c', 'c.id', '=', 'e.expense_category_id')
            ->where('e.company_id', $t->company_id)
            ->where('e.amount', abs((int) $t->amount))
            ->whereBetween('e.expense_date', [$from, $to])
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('bank_transactions as b')
                    ->whereColumn('b.matched_id', 'e.id')->where('b.matched_type', 'expense')->where('b.status', 'matched');
            })
            ->get(['e.id', 'e.expense_date', 'e.amount', 'e.notes', 'c.name as category']);

        return $rows->map(function ($r) use ($t) {
            [$score, $reasons] = $this->score($t, $r->expense_date, $r->category, null, $r->notes);

            return [
                'type' => 'expense', 'id' => (int) $r->id, 'score' => $score, 'reasons' => $reasons,
                'label' => $r->category ?: 'Expense #'.$r->id, 'date' => $r->expense_date, 'amount' => (int) $r->amount,
                'customer' => null, 'document' => null,
            ];
        })->all();
    }

    /** Amount equality is required by the query; everything else adds confidence. */
    protected function score(BankTransaction $t, string $docDate, ?string $name, ?string $invoiceNumber, ?string $notes): array
    {
        $score = 50;
        $reasons = ['Same amount'];
        $days = abs($t->txn_date->diffInDays(\Carbon\Carbon::parse($docDate), false));

        if ($days === 0) {
            $score += 20;
            $reasons[] = 'Same day';
        } elseif ($days <= 3) {
            $score += 15;
            $reasons[] = $days.' day(s) apart';
        } elseif ($days <= 7) {
            $score += 10;
            $reasons[] = $days.' days apart';
        } else {
            $score += 5;
        }

        $desc = (string) $t->description;
        if ($invoiceNumber && $this->mentionsInvoice($desc, $invoiceNumber)) {
            $score += 40;
            $reasons[] = 'Invoice number '.$invoiceNumber.' in the description';
        }

        $haystack = strtolower($desc);
        $tokens = array_filter(preg_split('/[^a-z0-9]+/', strtolower(trim(($name ?? '').' '.($notes ?? '')))), function ($w) {
            return strlen($w) >= 4 && ! in_array($w, ['limited', 'private', 'solutions', 'services', 'company', 'india', 'payment'], true);
        });
        $hits = array_filter($tokens, function ($w) use ($haystack) {
            return strpos($haystack, $w) !== false;
        });
        if ($tokens && $hits && count($hits) * 2 >= count($tokens)) {
            $score += 15;
            $reasons[] = 'Name appears in the description';
        }

        return [min(100, $score), $reasons];
    }

    protected function mentionsInvoice(string $description, string $invoiceNumber): bool
    {
        if (! preg_match('/^([A-Za-z]+)[-\s]*0*(\d{2,})/', $invoiceNumber, $m)) {
            return false;
        }
        [$prefix, $seq] = [$m[1], $m[2]];

        return (bool) preg_match('/'.preg_quote($prefix, '/').'[\s\-_\/#.]*0*'.$seq.'(?!\d)/i', $description)
            || (bool) preg_match('/(?<!\d)0*'.$seq.'(?!\d)[\s\-_\/]*\d{1,2}[\s\-_\/]+\d{4}/', $description);
    }

    /**
     * Link a statement line to a payment/expense.
     *
     * @throws LedgerException
     */
    public function match(BankTransaction $t, string $type, int $id, ?int $userId = null, bool $force = false): BankTransaction
    {
        if ($t->status !== 'uncategorized') {
            throw new LedgerException('This bank transaction is already '.$t->status.'. Undo it first.');
        }
        if (! in_array($type, ['payment', 'expense'], true)) {
            throw new LedgerException('Match type must be payment or expense.');
        }
        if ($type === 'payment' && $t->amount <= 0) {
            throw new LedgerException('Only deposits can be matched to payments.');
        }
        if ($type === 'expense' && $t->amount >= 0) {
            throw new LedgerException('Only withdrawals can be matched to expenses.');
        }

        $table = $type === 'payment' ? 'payments' : 'expenses';
        $doc = DB::table($table)->where('company_id', $t->company_id)->where('id', $id)->first();
        if (! $doc) {
            throw new LedgerException('That '.$type.' was not found in this company.');
        }
        if (! $force && (int) $doc->amount !== abs((int) $t->amount)) {
            throw new LedgerException('The amounts differ (statement '.number_format(abs($t->amount) / 100, 2).' vs '.$type.' '.number_format($doc->amount / 100, 2).'). Pass force=true to match anyway.');
        }
        $taken = BankTransaction::where('company_id', $t->company_id)->where('matched_type', $type)
            ->where('matched_id', $id)->where('status', 'matched')->where('id', '!=', $t->id)->exists();
        if ($taken) {
            throw new LedgerException('That '.$type.' is already matched to another bank transaction.');
        }

        $bank = $t->bankAccount()->firstOrFail();

        return DB::transaction(function () use ($t, $type, $id, $bank, $userId) {
            $transfer = $this->transferNeeded($t, $type, $id, (int) $bank->account_id);
            $entryId = null;

            if ($transfer) {
                $abs = abs((int) $t->amount);
                $other = $transfer;
                $entry = $this->ledger->post((int) $t->company_id, [
                    'date' => $t->txn_date->format('Y-m-d'),
                    'memo' => 'Bank match '.$type.' #'.$id,
                    'source_type' => 'bank_transaction',
                    'source_id' => $t->id,
                    'creator_id' => $userId,
                    'lines' => $t->amount > 0
                        ? [['account_id' => $bank->account_id, 'debit' => $abs], ['account_id' => $other, 'credit' => $abs]]
                        : [['account_id' => $other, 'debit' => $abs], ['account_id' => $bank->account_id, 'credit' => $abs]],
                ]);
                $entryId = $entry->id;
            }

            $t->update([
                'status' => 'matched',
                'matched_type' => $type,
                'matched_id' => $id,
                'journal_entry_id' => $entryId,
                'suggested_account_id' => null,
                'suggestion_reason' => null,
                'confidence' => null,
            ]);

            return $t->fresh();
        });
    }

    /**
     * The ledger account the document's own journal used on the bank side, when it is not this bank
     * account's ledger account. Null when there is no journal yet (documents not posted) or it already agrees.
     */
    protected function transferNeeded(BankTransaction $t, string $type, int $id, int $bankLedgerId): ?int
    {
        $entry = JournalEntry::where('company_id', $t->company_id)->where('source_type', $type)->where('source_id', $id)
            ->where('status', 'posted')->first();
        if (! $entry) {
            return null;
        }

        $side = $t->amount > 0 ? 'debit' : 'credit';
        $line = DB::table('journal_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('l.journal_entry_id', $entry->id)->where('l.'.$side, '>', 0)->where('a.type', 'asset')
            ->whereIn('a.subtype', ['bank', 'cash', 'other_current_asset'])
            ->orderByDesc('l.'.$side)->first(['l.account_id']);

        if (! $line || (int) $line->account_id === $bankLedgerId) {
            return null;
        }

        return (int) $line->account_id;
    }
}
