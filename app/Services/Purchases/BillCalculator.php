<?php

namespace Crater\Services\Purchases;

use Crater\Models\CompanySetting;
use Crater\Models\TaxType;

/**
 * Server-side, authoritative arithmetic for bills and vendor estimates (minor units). The frontend
 * sends quantities, prices, discounts and tax types; totals sent by the client are ignored.
 *
 *   item.total   = qty*price - item discount           (excludes tax)
 *   sub_total    = sum(item.total)
 *   discount_val = bill discount on sub_total           (fixed or percentage)
 *   taxes        = per item (tax_per_item=YES) on the item's share of (sub_total - discount_val), or bill level on
 *                  sub_total - discount_val (a document discount reduces the taxable value, as in Tally)
 *   total        = sub_total - discount_val + tax
 */
class BillCalculator
{
    /**
     * @return array{items:array,taxes:array,sub_total:int,discount_val:int,discount_type:?string,discount:float,tax:int,total:int,tax_per_item:string}
     */
    public static function calculate(int $companyId, array $payload): array
    {
        $items = array_values($payload['items'] ?? []);
        $itemsHaveTaxes = collect($items)->contains(function ($i) {
            return ! empty($i['taxes']);
        });

        $taxPerItem = $payload['tax_per_item'] ?? null;
        if (! in_array($taxPerItem, ['YES', 'NO'], true)) {
            $taxPerItem = $itemsHaveTaxes ? 'YES' : (! empty($payload['taxes']) ? 'NO' : (CompanySetting::getSetting('tax_per_item', $companyId) === 'YES' ? 'YES' : 'NO'));
        }

        $rows = [];
        $subTotal = 0;
        $itemTax = 0;

        foreach ($items as $item) {
            $qty = (float) ($item['quantity'] ?? 1);
            $price = (int) round((float) ($item['price'] ?? 0));
            $gross = (int) round($qty * $price);
            $discountType = ($item['discount_type'] ?? null) === 'percentage' ? 'percentage' : 'fixed';
            $discount = (float) ($item['discount'] ?? 0);
            $discountVal = $discountType === 'percentage'
                ? (int) round($gross * $discount / 100)
                : (int) min($gross, round($discount));
            $total = $gross - $discountVal;

            // per-item taxes are computed below, once the document discount is known
            $taxes = [];
            $tax = 0;

            $rows[] = [
                'item_id' => $item['item_id'] ?? null,
                'expense_category_id' => $item['expense_category_id'] ?? null,
                'account_id' => $item['account_id'] ?? null,
                'name' => (string) ($item['name'] ?? ''),
                'description' => $item['description'] ?? null,
                'unit_name' => $item['unit_name'] ?? null,
                'quantity' => $qty,
                'price' => $price,
                'discount_type' => $discountType,
                'discount' => $discount,
                'discount_val' => $discountVal,
                'tax' => $tax,
                'total' => $total,
                'taxes' => $taxes,
            ];

            $subTotal += $total;
            $itemTax += $tax;
        }

        $billDiscountType = ($payload['discount_type'] ?? null) === 'percentage' ? 'percentage' : 'fixed';
        $billDiscount = (float) ($payload['discount'] ?? 0);
        $discountVal = $billDiscountType === 'percentage'
            ? (int) round($subTotal * $billDiscount / 100)
            : (int) min($subTotal, round($billDiscount));

        // Tally/GST rule: a discount on the whole document reduces the value the tax is charged on, so per-item taxes
        // use the item's share of the discounted value (same apportioning as the GSTR-1 reader and the web/mobile forms).
        if ($taxPerItem === 'YES') {
            $bases = self::taxableBases(array_column($rows, 'total'), $subTotal - $discountVal);
            foreach ($rows as $i => $row) {
                $taxes = self::taxes($companyId, $items[$i]['taxes'] ?? [], $bases[$i]);
                $rows[$i]['taxes'] = $taxes;
                $rows[$i]['tax'] = array_sum(array_column($taxes, 'amount'));
                $itemTax += $rows[$i]['tax'];
            }
        }

        $billTaxes = [];
        if ($taxPerItem === 'NO') {
            $billTaxes = self::taxes($companyId, $payload['taxes'] ?? [], $subTotal - $discountVal);
        }

        $tax = $itemTax + array_sum(array_column($billTaxes, 'amount'));

        return [
            'items' => $rows,
            'taxes' => $billTaxes,
            'sub_total' => $subTotal,
            'discount_type' => $billDiscountType,
            'discount' => $billDiscount,
            'discount_val' => $discountVal,
            'tax' => $tax,
            'total' => $subTotal - $discountVal + $tax,
            'tax_per_item' => $taxPerItem,
        ];
    }

    /**
     * Apportion the discounted document value ($net) over the lines by value: line i gets round(total_i * net / sum),
     * the last line takes the remainder. Identical to GstSalesReader and to gst-math.js / final-amount-calculation.js.
     *
     * @param  int[]  $totals  line totals (before the document discount)
     * @return int[]
     */
    public static function taxableBases(array $totals, int $net): array
    {
        $totals = array_values($totals);
        $sum = array_sum($totals);
        if ($sum <= 0 || $net === $sum) {
            return $totals;
        }

        $out = [];
        $allocated = 0;
        $last = count($totals) - 1;
        foreach ($totals as $i => $t) {
            $v = $i === $last ? $net - $allocated : (int) round($t * $net / $sum);
            $out[] = $v;
            $allocated += $v;
        }

        return $out;
    }

    /**
     * Resolve each requested tax to a tax type of THIS company (by id, else name + percent) and
     * compute its amount on $base. Compound taxes apply on base + the non-compound taxes.
     */
    public static function taxes(int $companyId, array $requested, int $base): array
    {
        $out = [];
        $nonCompoundSum = 0;

        // Resolve the tax type of THIS company first: whether a tax is compound follows the tax config
        // (tax type) as well as the request flag, and that decides the order (non-compound first).
        $resolved = [];
        foreach ($requested as $tax) {
            $type = null;
            if (! empty($tax['tax_type_id'])) {
                $type = TaxType::where('company_id', $companyId)->find($tax['tax_type_id']);
            }
            if (! $type && ! empty($tax['name'])) {
                $type = TaxType::where('company_id', $companyId)->where('name', $tax['name'])
                    ->when(isset($tax['percent']), function ($q) use ($tax) {
                        $q->where('percent', $tax['percent']);
                    })->first();
            }

            $resolved[] = [$tax, $type, ! empty($tax['compound_tax']) || ($type && $type->compound_tax)];
        }

        usort($resolved, function ($a, $b) {
            return (int) $a[2] <=> (int) $b[2]; // stable: keeps the requested order within each group
        });

        foreach ($resolved as [$tax, $type, $compound]) {
            $percent = (float) ($type ? $type->percent : ($tax['percent'] ?? 0));
            $name = $type ? $type->name : (string) ($tax['name'] ?? 'Tax');
            $taxBase = $compound ? $base + $nonCompoundSum : $base;
            $amount = (int) round($taxBase * $percent / 100);

            if (! $compound) {
                $nonCompoundSum += $amount;
            }

            $out[] = [
                'tax_type_id' => $type ? $type->id : null,
                'name' => $name,
                'percent' => $percent,
                'compound_tax' => $compound ? 1 : 0,
                'amount' => $amount,
                'itc_eligible' => array_key_exists('itc_eligible', $tax) ? filter_var($tax['itc_eligible'], FILTER_VALIDATE_BOOLEAN) : true,
            ];
        }

        return $out;
    }
}
