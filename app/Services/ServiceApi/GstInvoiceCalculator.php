<?php

namespace Crater\Services\ServiceApi;

use Crater\Support\Gst\PlaceOfSupply;

/**
 * Pure, authoritative GST arithmetic of service-created documents (minor units, no database).
 *
 * Rules (shared with the Hub through docs/fixtures/gst-cases.json):
 *   line          = round_half_up(quantity * unit_price)
 *   line tax      = round_half_up(line * rate_bp / 10000)           (integer arithmetic, no floats)
 *   supply INTRA  -> CGST = floor(line tax / 2) at rate_bp / 2, SGST = line tax - CGST (rate_bp must be even)
 *   supply INTER / EXPORT -> IGST = line tax at rate_bp
 * (the Hub splits odd tax the same way: CGST floor, SGST remainder)
 *   sub_total = sum(lines); tax_total = sum(all component taxes); total = sub_total + tax_total
 * Bill of Supply documents carry no tax at all.
 */
class GstInvoiceCalculator
{
    /** largest invoice / line in minor units (3 crore rupees): keeps every integer product far below PHP_INT_MAX and bigint */
    public const MAX_TOTAL = 3000000000;

    /**
     * @param  array<int,array{quantity:float|int,unit_price:int,tax_rate_bp?:int|null}>  $items
     * @param  string  $supply  PlaceOfSupply::INTRA | INTER | EXPORT
     * @return array{lines:array,taxes:array,sub_total:int,tax_total:int,total:int}
     */
    public static function calculate(array $items, string $supply, bool $billOfSupply, int $defaultRateBp = 0): array
    {
        if (! $billOfSupply && ! in_array($supply, [PlaceOfSupply::INTRA, PlaceOfSupply::INTER, PlaceOfSupply::EXPORT], true) && self::anyTax($items, $defaultRateBp)) {
            throw new ServiceApiException(422, 'place_of_supply_undetermined', 'The place of supply could not be determined (is the company GSTIN/state set?).');
        }

        $lines = [];
        $agg = [];
        $sub = 0;
        $taxTotal = 0;

        foreach (array_values($items) as $i => $item) {
            $line = self::money((float) $item['quantity'] * (int) $item['unit_price']);
            $rate = $billOfSupply ? 0 : (int) ($item['tax_rate_bp'] ?? $defaultRateBp);
            $taxes = [];

            $lineTax = self::percentOf($line, $rate);
            foreach (self::components($supply, $rate) as $kind => $bp) {
                $amount = $kind === 'SGST' ? $lineTax - intdiv($lineTax, 2) : ($kind === 'CGST' ? intdiv($lineTax, 2) : $lineTax);
                $taxes[] = ['kind' => $kind, 'rate_bp' => $bp, 'amount' => $amount];
                $taxTotal += $amount;
                $key = $kind.'|'.$bp;
                $agg[$key] = ['kind' => $kind, 'rate_bp' => $bp, 'amount' => ($agg[$key]['amount'] ?? 0) + $amount];
            }

            $lines[] = ['line_total' => $line, 'rate_bp' => $rate, 'taxes' => $taxes];
            $sub += $line;
        }

        if ($sub + $taxTotal > self::MAX_TOTAL) {
            throw self::outOfRange();
        }

        $order = ['CGST' => 0, 'SGST' => 1, 'IGST' => 2];
        uasort($agg, function ($a, $b) use ($order) {
            return [$order[$a['kind']], $a['rate_bp']] <=> [$order[$b['kind']], $b['rate_bp']];
        });

        return ['lines' => $lines, 'taxes' => array_values($agg), 'sub_total' => $sub, 'tax_total' => $taxTotal, 'total' => $sub + $taxTotal];
    }

    /**
     * Tax-inclusive prices can leave gross - taxable one paisa away from round(taxable * rate). The customer paid the
     * Hub's figure, so it is accepted when ALL hold: every tax kind differs by at most 1 minor unit, the kinds are the
     * same, sub_total is exact, total == sub_total + tax_total (client figures) and total equals what the gateway
     * charged (paid.amount, when present). Returns the calc carrying the client's tax, or null = real mismatch.
     *
     * @param  array<string,int>  $sentByKind  kind => amount the client sent (zero kinds omitted)
     * @return array{calc:array,adjust:int}|null
     */
    public static function reconcile(array $calc, array $sentByKind, int $subTotal, int $taxTotal, int $total, ?int $paidAmount): ?array
    {
        $mine = [];
        foreach ($calc['taxes'] as $t) {
            $mine[$t['kind']] = ($mine[$t['kind']] ?? 0) + $t['amount'];
        }
        $mine = array_filter($mine);

        ksort($mine);
        ksort($sentByKind);

        if ($subTotal !== $calc['sub_total'] || $total !== $subTotal + $taxTotal || $taxTotal !== array_sum($sentByKind)
            || ($paidAmount !== null && $paidAmount !== $total) || array_keys($sentByKind) !== array_keys($mine)) {
            return null;
        }

        $adjust = 0;
        foreach ($mine as $kind => $amount) {
            $delta = $sentByKind[$kind] - $amount;
            if (abs($delta) > 1) {
                return null;
            }
            if ($delta === 0) {
                continue;
            }
            foreach ($calc['lines'] as $i => $line) {
                foreach ($line['taxes'] as $j => $t) {
                    if ($t['kind'] === $kind && $t['amount'] + $delta >= 0) {
                        $calc['lines'][$i]['taxes'][$j]['amount'] += $delta;
                        foreach ($calc['taxes'] as $k => $agg) {
                            if ($agg['kind'] === $kind && $agg['rate_bp'] === $t['rate_bp']) {
                                $calc['taxes'][$k]['amount'] += $delta;
                            }
                        }
                        $adjust += abs($delta);

                        continue 3;
                    }
                }
            }

            return null;
        }

        $calc['tax_total'] = $taxTotal;
        $calc['total'] = $total;

        return ['calc' => $calc, 'adjust' => $adjust];
    }

    /** @return array<string,int> kind => rate_bp */
    public static function components(string $supply, int $rateBp): array
    {
        if ($rateBp <= 0) {
            return [];
        }

        if ($supply === PlaceOfSupply::INTRA) {
            if ($rateBp % 2 !== 0) {
                throw new ServiceApiException(422, 'invalid_tax_rate', 'An intra-state GST rate must split evenly into CGST and SGST (even number of basis points).', ['tax_rate_bp' => $rateBp]);
            }

            return ['CGST' => intdiv($rateBp, 2), 'SGST' => intdiv($rateBp, 2)];
        }

        return ['IGST' => $rateBp];
    }

    /** round half up of amount * bp / 10000 using integers only (amount >= 0) */
    public static function percentOf(int $amount, int $bp): int
    {
        return intdiv(2 * $amount * $bp + 10000, 20000);
    }

    public static function money(float $value): int
    {
        if (! is_finite($value) || $value < 0 || $value > self::MAX_TOTAL) {
            throw self::outOfRange();
        }

        return (int) round(round($value, 6), 0, PHP_ROUND_HALF_UP);
    }

    public static function outOfRange(): ServiceApiException
    {
        return new ServiceApiException(422, 'amount_out_of_range', 'An amount is outside the supported range (max '.self::MAX_TOTAL.' minor units per line and per document).', ['max' => self::MAX_TOTAL]);
    }

    /** base-currency conversion of a minor-unit amount: half-up rounded integer (base_* columns are bigint) */
    public static function base(int $minor, float $rate): int
    {
        return (int) round($minor * $rate, 0, PHP_ROUND_HALF_UP);
    }

    protected static function anyTax(array $items, int $defaultRateBp): bool
    {
        foreach ($items as $item) {
            if ((int) ($item['tax_rate_bp'] ?? $defaultRateBp) > 0) {
                return true;
            }
        }

        return false;
    }
}
