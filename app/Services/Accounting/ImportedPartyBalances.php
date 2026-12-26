<?php

namespace Crater\Services\Accounting;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Party balances that exist in the general ledger because of a Tally import (journal based, no invoice / bill
 * documents). The importer records every party line in `tally_ledger_lines`; this reads them back so the AR / AP aging
 * reports can show them and tie to the ledger control accounts.
 *
 *   open():  per party, the open bill references (grouped by reference, New Ref + Agst Ref + Advance + opening bills
 *            netted) and the "on account" remainder (lines without a bill reference).
 *
 * Amounts are positive when the party owes us (customer) / we owe the party (vendor) and negative otherwise.
 * Lines flagged `legacy` (vendor credit openings kept in vendors.opening_balance) are excluded: the AP aging already
 * counts them through that column.
 */
class ImportedPartyBalances
{
    /** @return array<int, array{items: array<int, array{ref:string,date:string,due_date:string,amount:int}>, on_account:int}> */
    public static function open(int $companyId, string $kind, string $asOf): array
    {
        if (! Schema::hasTable('tally_ledger_lines')) {
            return [];
        }

        $rows = DB::table('tally_ledger_lines')
            ->where('company_id', $companyId)
            ->where('target_type', $kind)
            ->whereNotNull('target_id')
            ->whereNotNull('journal_entry_id')
            ->where(function ($q) {
                $q->whereNull('bill_type')->orWhere('bill_type', '<>', 'legacy');
            })
            ->where('entry_date', '<=', $asOf)
            ->orderBy('entry_date')->orderBy('id')
            ->get();

        $sign = $kind === 'customer' ? 1 : -1;   // lines are Dr +
        $out = [];

        foreach ($rows as $r) {
            $party = (int) $r->target_id;
            $out[$party] = $out[$party] ?? ['items' => [], 'on_account' => 0];
            $amount = $sign * (int) $r->amount;

            if ($r->bill_ref === null || $r->bill_ref === '') {
                $out[$party]['on_account'] += $amount;
                continue;
            }

            $key = mb_strtolower($r->bill_ref);
            $item = $out[$party]['items'][$key] ?? ['ref' => $r->bill_ref, 'date' => $r->entry_date, 'due_date' => null, 'amount' => 0];
            $item['amount'] += $amount;
            if ($r->due_date && ! $item['due_date']) {
                $item['due_date'] = $r->due_date;
            }
            $out[$party]['items'][$key] = $item;
        }

        foreach ($out as $party => &$data) {
            $data['items'] = array_values(array_filter(array_map(function ($i) {
                $i['due_date'] = $i['due_date'] ?: $i['date'];

                return $i;
            }, $data['items']), function ($i) {
                return $i['amount'] !== 0;
            }));
        }
        unset($data);

        return $out;
    }

    /** days past due at $asOf (<= 0 = not yet due) */
    public static function daysPastDue(string $dueDate, string $asOf): int
    {
        return Carbon::parse($dueDate)->diffInDays(Carbon::parse($asOf), false);
    }
}
