<?php

namespace Crater\Services\Accounting;

use Crater\Models\BankAccount;
use Illuminate\Support\Facades\DB;

class BankReconciliationService
{
    /** Posted ledger balance (debit - credit, minor units) of the linked ledger accounts, optionally as of a date. */
    public function ledgerBalances(array $ledgerAccountIds, ?string $asOf = null): array
    {
        if (! $ledgerAccountIds) {
            return [];
        }

        $rows = DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.status', 'posted')
            ->whereIn('l.account_id', $ledgerAccountIds)
            ->when($asOf, function ($q) use ($asOf) {
                $q->where('e.entry_date', '<=', $asOf);
            })
            ->groupBy('l.account_id')
            ->selectRaw('l.account_id, coalesce(sum(l.debit),0) - coalesce(sum(l.credit),0) as balance')
            ->get();

        return $rows->pluck('balance', 'account_id')->map(function ($v) {
            return (int) $v;
        })->all();
    }

    public function report(BankAccount $account, ?string $asOf = null): array
    {
        $ledger = $this->ledgerBalances([$account->account_id], $asOf)[$account->account_id] ?? 0;

        $counts = DB::table('bank_transactions')
            ->where('bank_account_id', $account->id)
            ->when($asOf, function ($q) use ($asOf) {
                $q->where('txn_date', '<=', $asOf);
            })
            ->groupBy('status')
            ->selectRaw('status, count(*) as n, coalesce(sum(amount),0) as total')
            ->get()->keyBy('status');

        $count = function ($status) use ($counts) {
            return (int) ($counts[$status]->n ?? 0);
        };

        [$statement, $statementDate, $source] = $this->statementBalance($account, $asOf);
        $difference = $statement === null ? null : $statement - $ledger;
        $uncategorized = $count('uncategorized');

        return [
            'bank_account_id' => $account->id,
            'name' => $account->name,
            'as_of' => $asOf,
            'ledger_balance' => $ledger,
            'statement_balance' => $statement,
            'statement_balance_date' => $statementDate,
            'statement_balance_source' => $source, // entered | last_transaction | none
            'difference' => $difference,
            'transactions' => [
                'uncategorized' => $uncategorized,
                'categorized' => $count('categorized'),
                'matched' => $count('matched'),
                'ignored' => $count('ignored'),
                'total' => $counts->sum('n'),
            ],
            'unreconciled_amount' => (int) ($counts['uncategorized']->total ?? 0),
            'is_reconciled' => $statement !== null && $difference === 0 && $uncategorized === 0,
        ];
    }

    protected function statementBalance(BankAccount $account, ?string $asOf): array
    {
        if ($account->statement_closing_balance !== null && ! $asOf) {
            return [(int) $account->statement_closing_balance, $account->statement_closing_date ? substr((string) $account->statement_closing_date, 0, 10) : null, 'entered'];
        }

        $last = DB::table('bank_transactions')
            ->where('bank_account_id', $account->id)
            ->whereNotNull('balance')
            ->when($asOf, function ($q) use ($asOf) {
                $q->where('txn_date', '<=', $asOf);
            })
            ->orderBy('txn_date', 'desc')->orderBy('id', 'desc')
            ->first(['balance', 'txn_date']);

        if ($last) {
            return [(int) $last->balance, $last->txn_date, 'last_transaction'];
        }

        return [null, null, 'none'];
    }
}
