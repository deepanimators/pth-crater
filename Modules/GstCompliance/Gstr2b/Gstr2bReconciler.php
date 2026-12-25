<?php

namespace Modules\GstCompliance\Gstr2b;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reconciles imported GSTR-2B entries against purchase bills (Modules/Purchases tables: bills, vendors, bill_taxes).
 * Strictly per company: bills and entries are always filtered by company_id.
 *
 * Match levels (best first; a bill is used at most once, and exact beats tolerance beats fuzzy globally):
 *   exact      same supplier GSTIN, same normalised document number, same date, taxable and every tax component equal
 *   tolerance  same supplier + number, every amount within gst_compliance.gstr2b.tolerance_minor (default Rs 1.00)
 *   fuzzy      same supplier, amounts within tolerance, and EITHER numbers differ by <= N edits / leading zeros / prefix,
 *              OR numbers differ completely but the date is within N days (typo or re-keyed number)
 *   mismatch   same supplier + number, amounts differ by more than the tolerance (needs a human)
 *   missing_in_books   2B has a document that no bill matches (also credit/debit notes: there is no vendor credit-note record yet)
 * Plus the reverse list `books_not_in_2b`: bills of the period with supplier GSTIN and tax that the supplier has not reported.
 *
 * ITC decision per entry (stored in match_diff.itc): eligible | ineligible_2b | rcm | blocked_in_books | hold | pending_booking | reversal.
 */
class Gstr2bReconciler
{
    private const COMPONENTS = ['taxable', 'igst', 'cgst', 'sgst', 'cess'];

    public function reconcile(int $companyId, string $gstin, string $period): array
    {
        $entries = DB::table('gst_gstr2b_entries')->where('company_id', $companyId)->where('gstin', $gstin)->where('period', $period)->orderBy('id')->get();
        $bills = $this->bills($companyId, $period);

        $match = []; // entry id => [level, bill, diff]
        $used = [];

        foreach (['exact', 'tolerance', 'fuzzy', 'mismatch'] as $level) {
            foreach ($entries as $e) {
                if (isset($match[$e->id]) || $e->doc_type !== 'INV') {
                    continue;
                }
                $best = null;
                foreach ($bills as $b) {
                    if (isset($used[$b['id']]) || $b['gstin'] !== $e->supplier_gstin) {
                        continue;
                    }
                    $diff = $this->diff($e, $b);
                    if ($this->level($e, $b, $diff) === $level) {
                        $score = $diff['abs_total'];
                        if ($best === null || $score < $best[2]) {
                            $best = [$b, $diff, $score];
                        }
                    }
                }
                if ($best) {
                    $match[$e->id] = [$level, $best[0], $best[1]];
                    $used[$best[0]['id']] = true;
                }
            }
        }

        $summary = ['exact' => 0, 'tolerance' => 0, 'fuzzy' => 0, 'mismatch' => 0, 'missing_in_books' => 0];
        foreach ($entries as $e) {
            [$level, $bill, $diff] = $match[$e->id] ?? ['missing_in_books', null, null];
            $itc = $this->itc($e, $level, $bill);
            DB::table('gst_gstr2b_entries')->where('id', $e->id)->update([
                'match_status' => $level, 'bill_id' => $bill['id'] ?? null,
                'match_diff' => json_encode(['diff' => $diff ? array_diff_key($diff, ['abs_total' => 1]) : null, 'itc' => $itc, 'suggested_action' => $this->suggest($level, $e)]),
                'updated_at' => now(),
            ]);
            $summary[$level]++;
        }

        return ['period' => $period, 'entries' => count($entries), 'summary' => $summary,
            'books_not_in_2b' => count($this->booksNotIn2b($companyId, $gstin, $period))];
    }

    // ------------------------------------------------------------------ books

    /** @return array<int,array> bills with supplier GSTIN, tax components and flags, newest window first */
    private function bills(int $companyId, string $period): array
    {
        if (! Schema::hasTable('bills') || ! Schema::hasTable('vendors')) {
            return [];
        }
        $end = date('Y-m-t', strtotime(substr($period, 2).'-'.substr($period, 0, 2).'-01'));
        $start = date('Y-m-d', strtotime($end.' -'.(int) config('gst_compliance.gstr2b.books_lookback_months', 12).' months'));

        $rows = DB::table('bills')->join('vendors', 'vendors.id', '=', 'bills.vendor_id')
            ->where('bills.company_id', $companyId)->where('vendors.company_id', $companyId)
            ->where('bills.status', '!=', 'DRAFT')->whereNotNull('vendors.gstin')
            ->where('bills.bill_date', '>=', $start)->where('bills.bill_date', '<=', $end)
            ->get(['bills.id', 'bills.bill_number', 'bills.vendor_bill_number', 'bills.bill_date', 'bills.sub_total', 'bills.discount_val', 'bills.total', 'bills.exchange_rate', 'vendors.gstin', 'vendors.name as vendor_name']);

        $taxes = [];
        if ($rows->isNotEmpty() && Schema::hasTable('bill_taxes')) {
            $ids = $rows->pluck('id')->all();
            foreach (array_chunk($ids, 400) as $chunk) {
                foreach (DB::table('bill_taxes')->leftJoin('bill_items', 'bill_items.id', '=', 'bill_taxes.bill_item_id')
                    ->where(function ($q) use ($chunk) {
                        $q->whereIn('bill_taxes.bill_id', $chunk)->orWhereIn('bill_items.bill_id', $chunk);
                    })->get(['bill_taxes.name', 'bill_taxes.amount', 'bill_taxes.itc_eligible', 'bill_taxes.bill_id', DB::raw('bill_items.bill_id as item_bill_id')]) as $t) {
                    $taxes[$t->bill_id ?: $t->item_bill_id][] = $t;
                }
            }
        }

        $marks = (array) config('gst.component_markers');
        $out = [];
        foreach ($rows as $r) {
            $c = ['igst' => 0, 'cgst' => 0, 'sgst' => 0, 'cess' => 0];
            $blocked = false;
            foreach ($taxes[$r->id] ?? [] as $t) {
                $name = strtoupper((string) $t->name);
                foreach ($marks as $marker => $field) {
                    if (strpos($name, $marker) !== false) {
                        $key = ['iamt' => 'igst', 'camt' => 'cgst', 'samt' => 'sgst', 'csamt' => 'cess'][$field];
                        $c[$key] += (int) $t->amount;
                        break;
                    }
                }
                if (! $this->truthy($t->itc_eligible)) {
                    $blocked = true;
                }
            }
            $out[] = [
                'id' => (int) $r->id, 'gstin' => strtoupper(preg_replace('/\s+/', '', (string) $r->gstin)),
                'number' => (string) ($r->vendor_bill_number ?: $r->bill_number), 'norm' => self::normaliseNumber((string) ($r->vendor_bill_number ?: $r->bill_number)),
                'date' => (string) $r->bill_date, 'taxable' => (int) $r->sub_total - (int) $r->discount_val, 'total' => (int) $r->total,
                'vendor_name' => $r->vendor_name, 'blocked' => $blocked,
            ] + $c;
        }

        return $out;
    }

    public function booksNotIn2b(int $companyId, string $gstin, string $period): array
    {
        $matched = DB::table('gst_gstr2b_entries')->where('company_id', $companyId)->where('gstin', $gstin)->whereNotNull('bill_id')->pluck('bill_id')->map(function ($i) {
            return (int) $i;
        })->all();
        $start = date('Y-m-01', strtotime(substr($period, 2).'-'.substr($period, 0, 2).'-01'));
        $end = date('Y-m-t', strtotime($start));

        $out = [];
        foreach ($this->bills($companyId, $period) as $b) {
            if (in_array($b['id'], $matched, true) || $b['date'] < $start || $b['date'] > $end || ($b['igst'] + $b['cgst'] + $b['sgst'] + $b['cess']) === 0) {
                continue;
            }
            $out[] = ['bill_id' => $b['id'], 'supplier_gstin' => $b['gstin'], 'supplier_name' => $b['vendor_name'], 'doc_no' => $b['number'], 'doc_date' => $b['date'],
                'taxable' => $b['taxable'], 'igst' => $b['igst'], 'cgst' => $b['cgst'], 'sgst' => $b['sgst'], 'cess' => $b['cess']];
        }

        return $out;
    }

    // ------------------------------------------------------------------ matching

    public static function normaliseNumber(string $n): string
    {
        $n = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $n));

        return $n;
    }

    private static function stripZeros(string $n): string
    {
        return preg_replace('/(?<![0-9])0+(?=[0-9])/', '', $n);
    }

    /** @return array<string,int> */
    private function diff(object $e, array $b): array
    {
        $d = [];
        $abs = 0;
        foreach (self::COMPONENTS as $c) {
            $d[$c] = (int) $e->{$c} - (int) $b[$c];
            $abs += abs($d[$c]);
        }
        $d['abs_total'] = $abs;

        return $d;
    }

    private function level(object $e, array $b, array $diff): ?string
    {
        $tol = (int) config('gst_compliance.gstr2b.tolerance_minor', 100);
        $eNo = self::normaliseNumber((string) $e->doc_no);
        $sameNo = $eNo !== '' && $eNo === $b['norm'];
        $within = true;
        foreach (self::COMPONENTS as $c) {
            if (abs($diff[$c]) > $tol) {
                $within = false;
            }
        }

        if ($sameNo) {
            if ($diff['abs_total'] === 0 && $e->doc_date === $b['date']) {
                return 'exact';
            }
            if ($within) {
                return 'tolerance';
            }

            return 'mismatch';
        }

        if (! $within) {
            return null;
        }

        $maxDist = (int) config('gst_compliance.gstr2b.fuzzy_distance', 2);
        $a = self::stripZeros($eNo);
        $bb = self::stripZeros($b['norm']);
        $similar = $a !== '' && $bb !== '' && ($a === $bb || levenshtein($a, $bb) <= $maxDist
            || (min(strlen($a), strlen($bb)) >= 4 && (strpos($a, $bb) !== false || strpos($bb, $a) !== false)));
        if ($similar) {
            return 'fuzzy';
        }

        $days = (int) config('gst_compliance.gstr2b.fuzzy_days', 5);
        if ($e->doc_date && abs((strtotime($e->doc_date) - strtotime($b['date'])) / 86400) <= $days && $diff['abs_total'] <= $tol) {
            return 'fuzzy';
        }

        return null;
    }

    // ------------------------------------------------------------------ ITC + IMS

    private function itc(object $e, string $level, ?array $bill): array
    {
        $comp = function ($from) {
            return ['igst' => max(0, $from['igst']), 'cgst' => max(0, $from['cgst']), 'sgst' => max(0, $from['sgst']), 'cess' => max(0, $from['cess'])];
        };
        $twoB = $comp(['igst' => $e->igst, 'cgst' => $e->cgst, 'sgst' => $e->sgst, 'cess' => $e->cess]);
        $zero = ['igst' => 0, 'cgst' => 0, 'sgst' => 0, 'cess' => 0];

        if ($e->doc_type !== 'INV') {
            return ['decision' => 'reversal', 'claimable' => $zero, 'reverse' => $twoB, 'note' => $e->doc_type === 'CRN' ? 'credit note: ITC to be reduced' : 'debit note: additional ITC'];
        }
        if ($e->itc_avail === 'N') {
            return ['decision' => 'ineligible_2b', 'claimable' => $zero, 'note' => (string) $e->itc_reason];
        }
        if ($this->truthy($e->reverse_charge)) {
            return ['decision' => 'rcm', 'claimable' => $zero, 'note' => 'reverse charge: ITC after paying tax under RCM'];
        }
        if ($level === 'missing_in_books') {
            return ['decision' => 'pending_booking', 'claimable' => $zero, 'note' => 'record the bill in Purchases before claiming'];
        }
        if ($bill && $bill['blocked']) {
            return ['decision' => 'blocked_in_books', 'claimable' => $zero, 'note' => 'a tax line on the bill is flagged as not eligible for ITC'];
        }

        $books = ['igst' => $bill['igst'], 'cgst' => $bill['cgst'], 'sgst' => $bill['sgst'], 'cess' => $bill['cess']];
        $min = [];
        foreach ($twoB as $k => $v) {
            $min[$k] = min($v, max(0, $books[$k]));
        }

        if ($level === 'mismatch') {
            return ['decision' => 'hold', 'claimable' => $min, 'note' => 'amounts differ from the books; claim the lower amount until resolved'];
        }

        return ['decision' => 'eligible', 'claimable' => $min, 'note' => ''];
    }

    private function suggest(string $level, object $e): string
    {
        if ($e->doc_type !== 'INV') {
            return 'pending';
        }

        return in_array($level, ['exact', 'tolerance'], true) ? 'accepted' : 'pending';
    }

    private function truthy($v): bool
    {
        return $v === true || $v === 1 || $v === '1' || $v === 't' || $v === 'true';
    }
}
