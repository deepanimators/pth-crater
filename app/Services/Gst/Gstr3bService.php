<?php

namespace Crater\Services\Gst;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * GSTR-3B summary: 3.1 outward supplies, 3.2 inter-state supplies to unregistered / composition persons by place of
 * supply, 4 input tax credit (from received bills, when the purchases module tables exist) and the net liability.
 * Built from the same line reader as GSTR-1 so 3.1 always equals GSTR-1; `reconcile()` ties both to the ledger.
 */
class Gstr3bService
{
    /** @var GstContext */
    private $ctx;

    public function __construct(GstContext $ctx)
    {
        $this->ctx = $ctx;
    }

    public function build(string $from, string $to): array
    {
        $invoices = (new GstSalesReader($this->ctx))->invoices($from, $to);
        $zero = function () {
            return ['txval' => 0, 'iamt' => 0, 'camt' => 0, 'samt' => 0, 'csamt' => 0];
        };

        $osup = $zero();      // 3.1(a) taxable, other than zero rated / nil / exempt
        $zeroRated = $zero(); // 3.1(b) exports and SEZ
        $nil = ['txval' => 0]; // 3.1(c) nil rated + exempted
        $unreg = $comp = [];

        foreach ($invoices as $inv) {
            foreach ($inv['lines'] as $l) {
                $isZeroRated = $inv['category'] === 'EXP' || $inv['treatment'] === 'SEZ';

                if ($isZeroRated) {
                    $this->add($zeroRated, $l);
                } elseif ($l['nil']) {
                    $nil['txval'] += $l['taxable'];
                } else {
                    $this->add($osup, $l);

                    if ($inv['supply'] === 'INTER') {
                        if ($inv['treatment'] === 'COMPOSITION') {
                            $comp[$inv['pos']] = $comp[$inv['pos']] ?? ['pos' => $inv['pos'], 'txval' => 0, 'iamt' => 0];
                            $comp[$inv['pos']]['txval'] += $l['taxable'];
                            $comp[$inv['pos']]['iamt'] += $l['iamt'];
                        } elseif (! in_array($inv['treatment'], ['REGISTERED', 'SEZ'], true)) {
                            $unreg[$inv['pos']] = $unreg[$inv['pos']] ?? ['pos' => $inv['pos'], 'txval' => 0, 'iamt' => 0];
                            $unreg[$inv['pos']]['txval'] += $l['taxable'];
                            $unreg[$inv['pos']]['iamt'] += $l['iamt'];
                        }
                    }
                }
            }
        }

        $itc = $this->itc($from, $to);
        $liability = [];
        foreach (['iamt', 'camt', 'samt', 'csamt'] as $f) {
            $outward = $osup[$f] + $zeroRated[$f];
            $liability[$f] = ['outward' => $outward, 'itc' => $itc[$f], 'net_payable' => $outward - $itc[$f]];
        }

        ksort($unreg);
        ksort($comp);

        return [
            'gstin' => $this->ctx->gstin,
            'period' => ['from' => $from, 'to' => $to],
            'outward_taxable' => $osup,
            'zero_rated' => $zeroRated,
            'nil_exempt' => $nil,
            'inward_reverse_charge' => $zero(),
            'non_gst' => ['txval' => 0],
            'inter_state_unregistered' => array_values($unreg),
            'inter_state_composition' => array_values($comp),
            'itc' => $itc,
            'liability' => $liability,
            'notes' => [
                'itc_from_bills_unreconciled_with_gstr2b',
                'reverse_charge_inward_not_computed',
                'interest_late_fee_not_computed',
            ],
        ];
    }

    private function add(array &$bucket, array $line): void
    {
        $bucket['txval'] += $line['taxable'];
        foreach (['iamt', 'camt', 'samt', 'csamt'] as $f) {
            $bucket[$f] += $line[$f];
        }
    }

    /** ITC 4(A)(5) "all other ITC": GST on bills that are not DRAFT, flagged itc_eligible. Empty when purchases tables are absent. */
    public function itc(string $from, string $to): array
    {
        $itc = ['iamt' => 0, 'camt' => 0, 'samt' => 0, 'csamt' => 0, 'source' => 'none'];

        if (! Schema::hasTable('bills') || ! Schema::hasTable('bill_taxes')) {
            return $itc;
        }

        $itc['source'] = 'bills';
        $rows = DB::table('bill_taxes')
            ->leftJoin('bill_items', 'bill_items.id', '=', 'bill_taxes.bill_item_id')
            ->join('bills', function ($j) {
                $j->on('bills.id', '=', DB::raw('coalesce(bill_taxes.bill_id, bill_items.bill_id)'));
            })
            ->where('bills.company_id', $this->ctx->companyId)
            ->where('bills.status', '!=', 'DRAFT')
            ->where('bills.bill_date', '>=', $from)
            ->where('bills.bill_date', '<=', $to)
            ->where('bill_taxes.itc_eligible', true)
            ->get(['bill_taxes.name', 'bill_taxes.amount', 'bill_taxes.base_amount', 'bills.exchange_rate']);

        $marks = (array) config('gst.component_markers');
        foreach ($rows as $t) {
            $amount = (int) (abs((float) $t->exchange_rate - 1) > 1e-9 && $t->base_amount ? $t->base_amount : $t->amount);
            $name = strtoupper((string) $t->name);
            foreach ($marks as $marker => $field) {
                if (strpos($name, $marker) !== false) {
                    $itc[$field] += $amount;
                    break;
                }
            }
        }

        return $itc;
    }

    // ------------------------------------------------------------------ ledger tie-out

    /**
     * Compare report totals to the general ledger (journals sourced from invoices, accounts 4100 / 2200 / 2210 / 2220).
     * `difference` is report minus ledger; a non-zero value is explained by: draft/void handling, non-GST taxes (account
     * 2240), rounding (4950), manual journals, or invoices whose ledger posting has not been backfilled.
     */
    public function reconcile(string $from, string $to): array
    {
        $sales = $this->ledgerSum('4100', $from, $to, 'credit');
        $codes = ['camt' => '2200', 'samt' => '2210', 'iamt' => '2220'];
        $ledger = ['sales' => $sales];
        foreach ($codes as $f => $code) {
            $ledger[$f] = $this->ledgerSum($code, $from, $to, 'credit');
        }

        $invoices = (new GstSalesReader($this->ctx))->invoices($from, $to);
        $report = ['sales' => 0, 'camt' => 0, 'samt' => 0, 'iamt' => 0];
        foreach ($invoices as $inv) {
            foreach ($inv['lines'] as $l) {
                $report['sales'] += $l['taxable'];
                foreach (['camt', 'samt', 'iamt'] as $f) {
                    $report[$f] += $l[$f];
                }
            }
        }

        $diff = [];
        foreach ($report as $k => $v) {
            $diff[$k] = $v - $ledger[$k];
        }

        return ['report' => $report, 'ledger' => $ledger, 'difference' => $diff, 'tied' => ! array_filter($diff)];
    }

    /** Net (credit - debit or the reverse) of one account over invoice-sourced journals in the range. */
    private function ledgerSum(string $code, string $from, string $to, string $normal): int
    {
        if (! Schema::hasTable('journal_lines')) {
            return 0;
        }

        $row = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->join('accounts as a', 'a.id', '=', 'jl.account_id')
            ->where('je.company_id', $this->ctx->companyId)
            ->where('je.status', 'posted')
            ->where('je.source_type', 'invoice')
            ->where('a.code', $code)
            ->where('je.entry_date', '>=', $from)
            ->where('je.entry_date', '<=', $to)
            ->selectRaw('COALESCE(SUM(jl.debit),0) as d, COALESCE(SUM(jl.credit),0) as c')
            ->first();

        return $normal === 'credit' ? (int) $row->c - (int) $row->d : (int) $row->d - (int) $row->c;
    }

    // ------------------------------------------------------------------ portal JSON

    public function toPortalJson(array $data): array
    {
        $r = function ($minor) {
            return round($minor / 100, 2);
        };
        $det = function (array $b) use ($r) {
            return ['txval' => $r($b['txval']), 'iamt' => $r($b['iamt']), 'camt' => $r($b['camt']), 'samt' => $r($b['samt']), 'csamt' => $r($b['csamt'])];
        };

        $json = [
            'gstin' => $data['gstin'],
            'ret_period' => date('mY', strtotime($data['period']['from'])),
            'sup_details' => [
                'osup_det' => $det($data['outward_taxable']),
                'osup_zero' => $det($data['zero_rated']),
                'osup_nil_exmp' => ['txval' => $r($data['nil_exempt']['txval'])],
                'isup_rev' => $det($data['inward_reverse_charge']),
                'osup_nongst' => ['txval' => $r($data['non_gst']['txval'])],
            ],
            'inter_sup' => [
                'unreg_details' => array_map(function ($u) use ($r) {
                    return ['pos' => $u['pos'], 'txval' => $r($u['txval']), 'iamt' => $r($u['iamt'])];
                }, $data['inter_state_unregistered']),
                'comp_details' => array_map(function ($u) use ($r) {
                    return ['pos' => $u['pos'], 'txval' => $r($u['txval']), 'iamt' => $r($u['iamt'])];
                }, $data['inter_state_composition']),
                'uin_details' => [],
            ],
        ];

        $i = $data['itc'];
        $oth = ['ty' => 'OTH', 'iamt' => $r($i['iamt']), 'camt' => $r($i['camt']), 'samt' => $r($i['samt']), 'csamt' => $r($i['csamt'])];
        $none = function ($ty) {
            return ['ty' => $ty, 'iamt' => 0, 'camt' => 0, 'samt' => 0, 'csamt' => 0];
        };
        $json['itc_elg'] = [
            'itc_avl' => [$none('IMPG'), $none('IMPS'), $none('ISRC'), $none('ISD'), $oth],
            'itc_rev' => [$none('RUL'), $none('OTH')],
            'itc_net' => ['iamt' => $oth['iamt'], 'camt' => $oth['camt'], 'samt' => $oth['samt'], 'csamt' => $oth['csamt']],
            'itc_inelg' => [$none('RUL'), $none('OTH')],
        ];
        $json['intr_ltfee'] = ['intr_details' => ['iamt' => 0, 'camt' => 0, 'samt' => 0, 'csamt' => 0]];

        return $json;
    }
}
