<?php

namespace Crater\Services\Accounting;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Accounts payable aging: unpaid bill balances per vendor in buckets of days past due, as of a date,
 * plus a reconciliation to the ledger's Accounts Payable control account.
 */
class ApAgingService
{
    public const BUCKETS = ['current', 'd1_30', 'd31_60', 'd61_90', 'd90_plus'];

    public function report(int $companyId, ?string $asOf = null): array
    {
        $asOf = $asOf ? Carbon::parse($asOf)->toDateString() : Carbon::today()->toDateString();

        $paid = DB::table('bill_payments')
            ->selectRaw('bill_id, sum(base_amount) as paid')
            ->where('company_id', $companyId)
            ->where('payment_date', '<=', $asOf)
            ->groupBy('bill_id');

        $rows = DB::table('bills')
            ->leftJoinSub($paid, 'p', 'p.bill_id', '=', 'bills.id')
            ->join('vendors', 'vendors.id', '=', 'bills.vendor_id')
            ->where('bills.company_id', $companyId)
            ->where('bills.status', '<>', 'DRAFT')
            ->where('bills.bill_date', '<=', $asOf)
            ->selectRaw('bills.id, bills.vendor_id, vendors.name as vendor_name, bills.bill_number, bills.due_date, bills.bill_date,
                (bills.base_total - coalesce(p.paid, 0)) as due')
            ->orderBy('vendors.name')
            ->orderBy('bills.bill_date')
            ->get();

        $vendors = [];
        $totals = array_fill_keys(self::BUCKETS, 0) + ['total' => 0];

        foreach ($rows as $row) {
            $due = (int) $row->due;
            if ($due <= 0) {
                continue;
            }

            $days = $row->due_date ? Carbon::parse($row->due_date)->diffInDays(Carbon::parse($asOf), false) : 0;
            $bucket = $days <= 0 ? 'current' : ($days <= 30 ? 'd1_30' : ($days <= 60 ? 'd31_60' : ($days <= 90 ? 'd61_90' : 'd90_plus')));

            if (! isset($vendors[$row->vendor_id])) {
                $vendors[$row->vendor_id] = array_fill_keys(self::BUCKETS, 0) + [
                    'vendor_id' => (int) $row->vendor_id,
                    'vendor_name' => $row->vendor_name,
                    'total' => 0,
                    'bills' => [],
                ];
            }

            $vendors[$row->vendor_id][$bucket] += $due;
            $vendors[$row->vendor_id]['total'] += $due;
            $vendors[$row->vendor_id]['bills'][] = [
                'bill_id' => (int) $row->id,
                'bill_number' => $row->bill_number,
                'bill_date' => $row->bill_date,
                'due_date' => $row->due_date,
                'days_past_due' => max(0, $days),
                'due_amount' => $due,
                'bucket' => $bucket,
            ];
            $totals[$bucket] += $due;
            $totals['total'] += $due;
        }

        // reconciliation with the ledger control account (2100): bills + payments + vendor opening balances
        $ap = DB::table('accounts')->where('company_id', $companyId)->where('code', '2100')->value('id');
        $ledger = 0;
        if ($ap) {
            $sum = DB::table('journal_lines')
                ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
                ->where('journal_lines.company_id', $companyId)
                ->where('journal_lines.account_id', $ap)
                ->where('journal_entries.status', 'posted')
                ->where('journal_entries.entry_date', '<=', $asOf)
                ->selectRaw('coalesce(sum(journal_lines.credit - journal_lines.debit), 0) as bal')
                ->value('bal');
            $ledger = (int) $sum;
        }

        $opening = (int) DB::table('vendors')->where('company_id', $companyId)
            ->where(function ($q) use ($asOf) {
                $q->whereNull('opening_balance_date')->orWhere('opening_balance_date', '<=', $asOf);
            })->sum('opening_balance');

        return [
            'as_of' => $asOf,
            'buckets' => self::BUCKETS,
            'vendors' => array_values($vendors),
            'totals' => $totals,
            'ledger_ap_balance' => $ledger,
            'vendor_opening_balances' => $opening,
            // bills outstanding + vendor opening balances should equal the ledger's AP balance
            'difference' => $ledger - ($totals['total'] + $opening),
        ];
    }
}
