<?php

namespace Modules\GstCompliance\Tds;

use Crater\Models\CompanySetting;
use Illuminate\Support\Facades\DB;
use Modules\GstCompliance\Support\Audit;

/**
 * Data for TDS return 26Q (non-salary, residents) and Form 16A, built from tds_deductions / tds_challans.
 *
 * This produces the DATA and a CSV pack (deductor, challan, deductee annexures) with a readiness check. The NSDL/Protean FVU
 * text file and the digital-signature / TRACES filing are NOT generated here: feed the CSVs to the NSDL RPU or a
 * return-preparation tool (CA step). Form 16A itself is issued by TRACES after the 26Q is processed; the data below is for
 * the vendor certificate request and for reconciling what TRACES shows. Company settings used: tds_tan, tds_pan.
 */
class Form26Q
{
    public const NO_PAN = 'PANNOTAVBL';

    /** @return array{deductor:array,challans:array,deductees:array,totals:array,issues:array,ready:bool} */
    public function build(int $companyId, string $fy, int $quarter): array
    {
        $deductions = DB::table('tds_deductions')->where('company_id', $companyId)->where('fy', $fy)->where('quarter', $quarter)->orderBy('section_code')->orderBy('deduction_date')->orderBy('id')->get();
        $challanIds = $deductions->pluck('challan_id')->filter()->unique()->all();
        $challans = $challanIds ? DB::table('tds_challans')->where('company_id', $companyId)->whereIn('id', $challanIds)->orderBy('deposit_date')->get()->keyBy('id') : collect();

        $tan = strtoupper((string) CompanySetting::getSetting('tds_tan', $companyId));
        $pan = strtoupper((string) CompanySetting::getSetting('tds_pan', $companyId));
        $deductor = ['name' => (string) DB::table('companies')->where('id', $companyId)->value('name'), 'tan' => $tan, 'pan' => $pan, 'fy' => $fy, 'quarter' => $quarter,
            'assessment_year' => $this->assessmentYear($fy), 'form' => '26Q'];

        $issues = [];
        if (! preg_match('/^[A-Z]{4}[0-9]{5}[A-Z]$/', $tan)) {
            $issues[] = ['code' => 'deductor_tan_invalid', 'detail' => 'Set the company TAN (setting tds_tan).'];
        }
        if (! TdsService::validPan($pan)) {
            $issues[] = ['code' => 'deductor_pan_invalid', 'detail' => 'Set the company PAN (setting tds_pan).'];
        }
        if ($deductions->isEmpty()) {
            $issues[] = ['code' => 'no_deductions', 'detail' => 'No TDS deductions recorded for the quarter.'];
        }

        $deductees = [];
        $deducted = 0;
        $n = 0;
        foreach ($deductions as $d) {
            $n++;
            $c = $d->challan_id ? ($challans[$d->challan_id] ?? null) : null;
            $hasPan = TdsService::validPan($d->deductee_pan);
            if (! $hasPan && $d->deductee_pan) {
                $issues[] = ['code' => 'deductee_pan_invalid', 'detail' => 'Deduction '.$d->id.' has an invalid PAN.'];
            }
            if (! $c) {
                $issues[] = ['code' => 'deduction_without_challan', 'detail' => 'Deduction '.$d->id.' ('.$d->deductee_name.') is not linked to a challan.'];
            }
            $deducted += (int) $d->tds_amount;
            $deductees[] = [
                'sr_no' => $n, 'deduction_id' => (int) $d->id, 'deductee_code' => $d->deductee_company ? '01' : '02',
                'pan' => $hasPan ? strtoupper($d->deductee_pan) : self::NO_PAN, 'name' => $d->deductee_name, 'section' => $d->section_code,
                'payment_date' => $d->payment_date, 'amount_paid' => (int) $d->amount_paid, 'tds_deducted' => (int) $d->tds_amount,
                'deduction_date' => $d->deduction_date, 'rate_bp' => (int) $d->rate_bp,
                'bsr_code' => $c->bsr_code ?? null, 'challan_serial' => $c->challan_serial ?? null, 'deposit_date' => $c->deposit_date ?? null,
                'deposited_late' => $c && $c->deposit_date ? $c->deposit_date > TdsService::depositDueDate($d->deduction_date) : null,
            ];
        }

        $challanRows = [];
        $deposited = 0;
        foreach ($challans as $c) {
            if (! $c->bsr_code || ! $c->challan_serial || ! $c->deposit_date) {
                $issues[] = ['code' => 'challan_incomplete', 'detail' => 'Challan '.$c->id.' needs BSR code, serial number and deposit date.'];
            }
            $linked = (int) $deductions->where('challan_id', $c->id)->sum('tds_amount');
            if ($linked !== (int) $c->tds_amount) {
                $issues[] = ['code' => 'challan_amount_differs', 'detail' => 'Challan '.$c->id.': TDS '.$c->tds_amount.' vs linked deductions '.$linked.'.'];
            }
            $deposited += (int) $c->tds_amount;
            $challanRows[] = ['challan_id' => (int) $c->id, 'section' => $c->section_code, 'bsr_code' => $c->bsr_code, 'challan_serial' => $c->challan_serial, 'deposit_date' => $c->deposit_date,
                'tds' => (int) $c->tds_amount, 'surcharge' => (int) $c->surcharge, 'cess' => (int) $c->cess, 'interest' => (int) $c->interest, 'fee' => (int) $c->fee, 'total' => (int) $c->total,
                'status' => $c->status, 'deductees' => (int) $deductions->where('challan_id', $c->id)->count()];
        }

        return ['deductor' => $deductor, 'challans' => $challanRows, 'deductees' => $deductees,
            'totals' => ['tds_deducted' => $deducted, 'tds_deposited' => $deposited, 'amount_paid' => (int) $deductions->sum('amount_paid'), 'short_deposit' => $deducted - $deposited],
            'issues' => $issues, 'ready' => $issues === []];
    }

    public function export(int $companyId, string $fy, int $quarter): array
    {
        $d = $this->build($companyId, $fy, $quarter);
        Audit::log('exported', $companyId, 'TdsReport', null, '26Q '.$fy.' Q'.$quarter, [], ['deductees' => count($d['deductees']), 'ready' => $d['ready']]);

        return $d + ['csv' => ['challans' => $this->csv($d['challans']), 'deductees' => $this->csv($d['deductees'])]];
    }

    /**
     * Form 16A data for one deductee (by PAN or, without PAN, by exact name) for a quarter or the whole year.
     *
     * @return array{deductor:array,deductee:array,rows:array,totals:array,challans:array,certificate_no:?string}
     */
    public function form16a(int $companyId, string $fy, ?int $quarter, string $deducteePanOrName): array
    {
        $q = DB::table('tds_deductions')->where('company_id', $companyId)->where('fy', $fy);
        if ($quarter) {
            $q->where('quarter', $quarter);
        }
        $key = strtoupper(trim($deducteePanOrName));
        $q->where(function ($w) use ($key, $deducteePanOrName) {
            $w->where('deductee_pan', $key)->orWhere('deductee_name', $deducteePanOrName);
        });
        $rows = $q->orderBy('deduction_date')->get();

        $challanIds = $rows->pluck('challan_id')->filter()->unique()->all();
        $challans = $challanIds ? DB::table('tds_challans')->where('company_id', $companyId)->whereIn('id', $challanIds)->get()->keyBy('id') : collect();

        $out = [];
        foreach ($rows as $r) {
            $c = $r->challan_id ? ($challans[$r->challan_id] ?? null) : null;
            $out[] = ['quarter' => (int) $r->quarter, 'section' => $r->section_code, 'payment_date' => $r->payment_date, 'amount_paid' => (int) $r->amount_paid, 'tds_deducted' => (int) $r->tds_amount,
                'deduction_date' => $r->deduction_date, 'tds_deposited' => $c ? (int) $r->tds_amount : 0, 'bsr_code' => $c->bsr_code ?? null, 'challan_serial' => $c->challan_serial ?? null, 'deposit_date' => $c->deposit_date ?? null];
        }

        $first = $rows->first();

        return [
            'deductor' => ['name' => (string) DB::table('companies')->where('id', $companyId)->value('name'), 'tan' => strtoupper((string) CompanySetting::getSetting('tds_tan', $companyId)),
                'pan' => strtoupper((string) CompanySetting::getSetting('tds_pan', $companyId))],
            'deductee' => ['name' => $first->deductee_name ?? null, 'pan' => $first->deductee_pan ?? null, 'fy' => $fy, 'assessment_year' => $this->assessmentYear($fy)],
            'rows' => $out,
            'totals' => ['amount_paid' => (int) $rows->sum('amount_paid'), 'tds_deducted' => (int) $rows->sum('tds_amount'), 'tds_deposited' => (int) array_sum(array_column($out, 'tds_deposited'))],
            'challans' => $challans->map(function ($c) {
                return ['bsr_code' => $c->bsr_code, 'challan_serial' => $c->challan_serial, 'deposit_date' => $c->deposit_date, 'tds' => (int) $c->tds_amount, 'status' => $c->status];
            })->values()->all(),
            'certificate_no' => $rows->pluck('certificate_no')->filter()->first(),
        ];
    }

    private function assessmentYear(string $fy): string
    {
        $start = (int) substr($fy, 0, 4);

        return ($start + 1).'-'.substr((string) ($start + 2), 2);
    }

    private function csv(array $rows): string
    {
        if (! $rows) {
            return '';
        }
        $out = fopen('php://temp', 'r+');
        fputcsv($out, array_keys($rows[0]));
        $money = ['amount_paid', 'tds_deducted', 'tds', 'surcharge', 'cess', 'interest', 'fee', 'total'];
        foreach ($rows as $r) {
            foreach ($money as $k) {
                if (isset($r[$k])) {
                    $r[$k] = number_format($r[$k] / 100, 2, '.', ''); // CSV is in rupees; rate_bp stays basis points
                }
            }
            fputcsv($out, array_map(function ($v) {
                return is_bool($v) ? ($v ? 'Y' : 'N') : $v;
            }, $r));
        }
        rewind($out);

        return stream_get_contents($out);
    }
}
