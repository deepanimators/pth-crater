<?php

namespace Modules\GstCompliance\Tds;

use Crater\Services\Tax\TaxDeductionService;
use Illuminate\Support\Facades\DB;
use Modules\GstCompliance\Support\Audit;

/**
 * TDS records for the 26Q return (non-salary payments to residents): deductions, challans and the link between them.
 * Rates/thresholds come from the company's tds_sections masters through TaxDeductionService (never hard-coded here).
 * All money in minor units; every query is scoped by company_id.
 */
class TdsService
{
    private $tax;

    public function __construct(TaxDeductionService $tax)
    {
        $this->tax = $tax;
    }

    public static function fy(string $date): string
    {
        $t = strtotime($date);
        $y = (int) date('Y', $t);
        $start = (int) date('n', $t) >= 4 ? $y : $y - 1;

        return $start.'-'.substr((string) ($start + 1), 2);
    }

    public static function quarter(string $date): int
    {
        $m = (int) date('n', strtotime($date));

        return $m >= 4 && $m <= 6 ? 1 : ($m >= 7 && $m <= 9 ? 2 : ($m >= 10 ? 3 : 4));
    }

    /** Challan due date: 7th of the following month; March deductions by 30 April. */
    public static function depositDueDate(string $deductionDate): string
    {
        $t = strtotime($deductionDate);
        if ((int) date('n', $t) === 3) {
            return date('Y', $t).'-04-30';
        }

        return date('Y-m-', strtotime('first day of next month', $t)).str_pad((string) (int) config('gst_compliance.tds.due_day', 7), 2, '0', STR_PAD_LEFT);
    }

    public static function validPan(?string $pan): bool
    {
        return (bool) preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', strtoupper((string) $pan));
    }

    /**
     * @param  array  $d  section_code, amount_paid (minor), payment_date, [vendor_id|bill_id], [deductee_name, deductee_pan, deductee_individual, deductee_company], [tds_amount], [deduction_date]
     *
     * @throws \InvalidArgumentException
     */
    public function recordDeduction(int $companyId, array $d): object
    {
        foreach (['section_code', 'amount_paid', 'payment_date'] as $k) {
            if (empty($d[$k])) {
                throw new \InvalidArgumentException("$k is required.");
            }
        }
        $amount = (int) $d['amount_paid'];
        if ($amount <= 0) {
            throw new \InvalidArgumentException('amount_paid must be positive (minor units).');
        }

        $vendor = null;
        if (! empty($d['vendor_id'])) {
            $vendor = DB::table('vendors')->where('company_id', $companyId)->where('id', $d['vendor_id'])->first();
            if (! $vendor) {
                throw new \InvalidArgumentException('Vendor not found.');
            }
        }
        if (! empty($d['bill_id'])) {
            $bill = DB::table('bills')->where('company_id', $companyId)->where('id', $d['bill_id'])->first();
            if (! $bill) {
                throw new \InvalidArgumentException('Bill not found.');
            }
            $vendor = $vendor ?: DB::table('vendors')->where('company_id', $companyId)->where('id', $bill->vendor_id)->first();
            $dup = DB::table('tds_deductions')->where('company_id', $companyId)->where('bill_id', $bill->id)->where('section_code', $d['section_code'])->exists();
            if ($dup) {
                throw new \InvalidArgumentException('TDS is already recorded for this bill and section.');
            }
        }

        $name = $d['deductee_name'] ?? ($vendor->name ?? null);
        $pan = strtoupper((string) ($d['deductee_pan'] ?? ($vendor->pan ?? '')));
        if (! $name) {
            throw new \InvalidArgumentException('deductee_name is required.');
        }
        if ($pan !== '' && ! self::validPan($pan)) {
            throw new \InvalidArgumentException('Deductee PAN is not in the PAN format.');
        }

        $deductionDate = $d['deduction_date'] ?? $d['payment_date'];
        $fy = self::fy($deductionDate);
        $individual = ! empty($d['deductee_individual']);

        if (isset($d['tds_amount'])) {
            $tds = (int) $d['tds_amount'];
            $rate = (int) round($amount > 0 ? $tds * 10000 / $amount : 0);
        } else {
            $ytd = (int) DB::table('tds_deductions')->where('company_id', $companyId)->where('section_code', $d['section_code'])->where('fy', $fy)
                ->where('deductee_pan', $pan ?: null)->where('deductee_name', $name)->sum('amount_paid');
            $calc = $this->tax->compute('tds', $companyId, $d['section_code'], $amount, $individual, $pan !== '', $deductionDate, $ytd);
            if ($calc['reason'] === 'section_not_found') {
                throw new \InvalidArgumentException('TDS section '.$d['section_code'].' is not configured for this company.');
            }
            $tds = $calc['tax'];
            $rate = $calc['rate_bp'];
        }

        $id = DB::table('tds_deductions')->insertGetId([
            'company_id' => $companyId, 'vendor_id' => $vendor->id ?? null, 'bill_id' => $d['bill_id'] ?? null, 'section_code' => $d['section_code'],
            'deductee_name' => $name, 'deductee_pan' => $pan ?: null, 'deductee_individual' => $individual, 'deductee_company' => ! empty($d['deductee_company']),
            'amount_paid' => $amount, 'tds_amount' => $tds, 'rate_bp' => $rate, 'payment_date' => $d['payment_date'], 'deduction_date' => $deductionDate,
            'fy' => $fy, 'quarter' => self::quarter($deductionDate), 'created_at' => now(), 'updated_at' => now(),
        ]);
        Audit::log('created', $companyId, 'TdsDeduction', $id, $d['section_code'].' '.$name, [], ['tds_amount' => $tds, 'amount_paid' => $amount]);

        return DB::table('tds_deductions')->where('id', $id)->first();
    }

    /** @throws \InvalidArgumentException */
    public function createChallan(int $companyId, array $c): object
    {
        foreach (['section_code', 'deposit_date', 'tds_amount'] as $k) {
            if (! isset($c[$k]) || $c[$k] === '') {
                throw new \InvalidArgumentException("$k is required.");
            }
        }
        if (! empty($c['bsr_code']) && ! preg_match('/^[0-9]{7}$/', $c['bsr_code'])) {
            throw new \InvalidArgumentException('BSR code must be 7 digits.');
        }
        if (! empty($c['challan_serial']) && ! preg_match('/^[0-9]{1,5}$/', $c['challan_serial'])) {
            throw new \InvalidArgumentException('Challan serial number must be up to 5 digits.');
        }

        $parts = ['tds_amount', 'surcharge', 'cess', 'interest', 'fee'];
        $vals = [];
        foreach ($parts as $p) {
            $vals[$p] = (int) ($c[$p] ?? 0);
        }
        $total = array_sum($vals);
        $paid = ! empty($c['bsr_code']) && ! empty($c['challan_serial']);

        $id = DB::table('tds_challans')->insertGetId($vals + [
            'company_id' => $companyId, 'fy' => self::fy($c['deposit_date']), 'quarter' => self::quarter($c['deposit_date']), 'section_code' => $c['section_code'],
            'bsr_code' => $c['bsr_code'] ?? null, 'challan_serial' => $c['challan_serial'] ?? null, 'deposit_date' => $c['deposit_date'],
            'total' => $total, 'status' => $paid ? 'paid' : 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        Audit::log('created', $companyId, 'TdsChallan', $id, $c['section_code'], [], ['total' => $total, 'bsr' => $c['bsr_code'] ?? null]);

        return DB::table('tds_challans')->where('id', $id)->first();
    }

    public function markVerified(int $companyId, int $challanId): bool
    {
        $n = DB::table('tds_challans')->where('company_id', $companyId)->where('id', $challanId)->where('status', 'paid')->update(['status' => 'verified', 'updated_at' => now()]);
        if ($n) {
            Audit::log('status_changed', $companyId, 'TdsChallan', $challanId, null, ['status' => 'paid'], ['status' => 'verified']);
        }

        return (bool) $n;
    }

    /**
     * Link deductions to a challan. The challan must be for the same section and the linked TDS may not exceed the challan's TDS amount.
     *
     * @param  int[]  $deductionIds
     *
     * @throws \InvalidArgumentException
     */
    public function allocate(int $companyId, int $challanId, array $deductionIds): array
    {
        $challan = DB::table('tds_challans')->where('company_id', $companyId)->where('id', $challanId)->first();
        if (! $challan) {
            throw new \InvalidArgumentException('Challan not found.');
        }
        $rows = DB::table('tds_deductions')->where('company_id', $companyId)->whereIn('id', $deductionIds)->get();
        if ($rows->count() !== count(array_unique(array_map('intval', $deductionIds)))) {
            throw new \InvalidArgumentException('Some deductions were not found.');
        }
        foreach ($rows as $r) {
            if ($r->section_code !== $challan->section_code) {
                throw new \InvalidArgumentException('Deduction '.$r->id.' is for section '.$r->section_code.', the challan is for '.$challan->section_code.'.');
            }
            if ($r->challan_id && (int) $r->challan_id !== $challanId) {
                throw new \InvalidArgumentException('Deduction '.$r->id.' is already linked to another challan.');
            }
        }

        $already = (int) DB::table('tds_deductions')->where('company_id', $companyId)->where('challan_id', $challanId)->whereNotIn('id', $deductionIds)->sum('tds_amount');
        $new = (int) $rows->sum('tds_amount');
        if ($already + $new > (int) $challan->tds_amount) {
            throw new \InvalidArgumentException('Linked TDS ('.($already + $new).') exceeds the challan TDS amount ('.$challan->tds_amount.').');
        }

        DB::table('tds_deductions')->where('company_id', $companyId)->whereIn('id', $deductionIds)->update(['challan_id' => $challanId, 'updated_at' => now()]);
        Audit::log('updated', $companyId, 'TdsChallan', $challanId, null, [], ['linked_deductions' => count($deductionIds), 'linked_tds' => $already + $new]);

        return ['linked' => count($deductionIds), 'allocated_tds' => $already + $new, 'challan_tds' => (int) $challan->tds_amount, 'unallocated' => (int) $challan->tds_amount - $already - $new];
    }

    /** Challan tracking: deductions of the period not yet deposited (with due date / lateness) and ALL of the company's challans that are unpaid or not fully allocated. */
    public function outstanding(int $companyId, string $fy, ?int $quarter = null, ?string $today = null): array
    {
        $today = $today ?: date('Y-m-d');
        $q = DB::table('tds_deductions')->where('company_id', $companyId)->where('fy', $fy)->whereNull('challan_id')->where('tds_amount', '>', 0);
        if ($quarter) {
            $q->where('quarter', $quarter);
        }
        $undeposited = [];
        foreach ($q->orderBy('deduction_date')->get() as $r) {
            $due = self::depositDueDate($r->deduction_date);
            $undeposited[] = ['deduction_id' => (int) $r->id, 'deductee_name' => $r->deductee_name, 'section_code' => $r->section_code, 'tds_amount' => (int) $r->tds_amount,
                'deduction_date' => $r->deduction_date, 'due_date' => $due, 'overdue' => $due < $today];
        }

        $challans = [];
        // challans are listed regardless of period: a challan's own fy/quarter follow its deposit date, which can fall after the
        // quarter of the deductions it pays (March tax deposited in April), and an open challan needs attention whenever it is
        foreach (DB::table('tds_challans')->where('company_id', $companyId)->orderBy('deposit_date')->limit(500)->get() as $c) {
            $alloc = (int) DB::table('tds_deductions')->where('company_id', $companyId)->where('challan_id', $c->id)->sum('tds_amount');
            if ($alloc < (int) $c->tds_amount || $c->status === 'pending') {
                $challans[] = ['challan_id' => (int) $c->id, 'section_code' => $c->section_code, 'status' => $c->status, 'tds_amount' => (int) $c->tds_amount, 'allocated' => $alloc, 'unallocated' => (int) $c->tds_amount - $alloc];
            }
        }

        return ['fy' => $fy, 'quarter' => $quarter, 'undeposited_deductions' => $undeposited, 'challans_to_review' => $challans];
    }
}
