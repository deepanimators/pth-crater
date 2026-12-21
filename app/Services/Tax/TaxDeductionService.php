<?php

namespace Crater\Services\Tax;

use Illuminate\Support\Facades\DB;

/**
 * TDS / TCS masters (B6). Seeds a company's section tables from config/tax_india.php and computes the tax on an amount.
 * No GL posting yet: postings (Dr expense / Cr TDS payable, Dr TDS receivable) are the follow-up in docs/general-ledger/06-roadmap.md.
 */
class TaxDeductionService
{
    public const TABLES = ['tds' => 'tds_sections', 'tcs' => 'tcs_sections'];

    /** @return array{tds:int,tcs:int} rows inserted (existing code+effective_from rows are never overwritten) */
    public function seedCompany(int $companyId): array
    {
        $inserted = ['tds' => 0, 'tcs' => 0];
        $from = (string) config('tax_india.effective_from');
        $noPan = (int) round(((float) config('tax_india.no_pan_rate')) * 100);

        foreach (self::TABLES as $kind => $table) {
            foreach ((array) config('tax_india.'.$kind) as $code => $def) {
                $exists = DB::table($table)->where('company_id', $companyId)->where('code', $code)->where('effective_from', $from)->exists();
                if ($exists) {
                    continue;
                }

                DB::table($table)->insert([
                    'company_id' => $companyId,
                    'code' => $code,
                    'description' => $def['description'],
                    'rate_individual_bp' => (int) round($def['rate_individual'] * 100),
                    'rate_other_bp' => (int) round($def['rate_other'] * 100),
                    'rate_no_pan_bp' => $noPan,
                    'threshold_single' => (int) round($def['threshold_single'] * 100),
                    'threshold_annual' => (int) round($def['threshold_annual'] * 100),
                    'is_active' => true,
                    'source' => 'config',
                    'effective_from' => $from,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $inserted[$kind]++;
            }
        }

        return $inserted;
    }

    /**
     * @param  string  $kind  tds|tcs
     * @param  int  $amount  payment / sale value, minor units
     * @param  int  $ytdAmount  value already paid / sold to the same party in the financial year, minor units
     * @return array{tax:int,rate_bp:int,base:int,reason:string}
     */
    public function compute(string $kind, int $companyId, string $code, int $amount, bool $payeeIsIndividual, bool $hasPan, string $on, int $ytdAmount = 0): array
    {
        $table = self::TABLES[$kind] ?? null;
        if (! $table) {
            throw new \InvalidArgumentException('kind must be tds or tcs');
        }

        $s = DB::table($table)->where('company_id', $companyId)->where('code', $code)->where('is_active', true)
            ->where('effective_from', '<=', $on)
            ->where(function ($q) use ($on) {
                $q->whereNull('effective_to')->orWhere('effective_to', '>=', $on);
            })
            ->orderByDesc('effective_from')->first();

        if (! $s) {
            return ['tax' => 0, 'rate_bp' => 0, 'base' => 0, 'reason' => 'section_not_found'];
        }

        $rate = $payeeIsIndividual ? (int) $s->rate_individual_bp : (int) $s->rate_other_bp;
        if (! $hasPan) {
            $rate = max($rate, (int) $s->rate_no_pan_bp);
        }

        $base = $amount;
        if ((int) $s->threshold_annual > 0) {
            $cumulative = $ytdAmount + $amount;
            $single = (int) $s->threshold_single > 0 && $amount >= (int) $s->threshold_single;

            if ($cumulative <= (int) $s->threshold_annual && ! $single) {
                return ['tax' => 0, 'rate_bp' => $rate, 'base' => 0, 'reason' => 'below_threshold'];
            }
            // the payment that crosses the annual threshold carries tax on the cumulative value
            if ($ytdAmount <= (int) $s->threshold_annual && $cumulative > (int) $s->threshold_annual && ! $single) {
                $base = $cumulative;
            }
        } elseif ((int) $s->threshold_single > 0 && $amount < (int) $s->threshold_single) {
            return ['tax' => 0, 'rate_bp' => $rate, 'base' => 0, 'reason' => 'below_threshold'];
        }

        return ['tax' => (int) round($base * $rate / 10000), 'rate_bp' => $rate, 'base' => $base, 'reason' => 'ok'];
    }
}
