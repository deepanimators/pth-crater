<?php

namespace Crater\Support;

use Crater\Models\Customer;
use Illuminate\Http\Request;

/**
 * A Bill of Supply never carries tax. The server is authoritative: whatever the client (web, mobile,
 * API) sends for a Bill of Supply customer is normalised here and the save never fails because of it.
 */
class BillOfSupply
{
    const WARNING = 'taxes_removed_bill_of_supply';

    public static function isBillOfSupplyCustomer($customerId): bool
    {
        if (! $customerId) {
            return false;
        }

        return RequestMemo::remember('bos_customer.'.$customerId, function () use ($customerId) {
            return Customer::where('id', $customerId)->value('document_type') === 'BILL_OF_SUPPLY';
        });
    }

    /**
     * Pure function over a document payload (invoice / estimate / recurring invoice).
     * Strips invoice-level and item-level taxes, zeroes tax and recomputes the totals:
     * item `total` excludes tax in this app, so total = sub_total - discount_val.
     */
    public static function strip(array $payload): array
    {
        $rate = isset($payload['exchange_rate']) && is_numeric($payload['exchange_rate']) ? $payload['exchange_rate'] : 1;

        if (isset($payload['items']) && is_array($payload['items'])) {
            $payload['items'] = array_map(function ($item) {
                if (! is_array($item)) {
                    return $item;
                }

                $item['tax'] = 0;
                $item['base_tax'] = 0;
                $item['taxes'] = [];

                return $item;
            }, $payload['items']);
        }

        if (array_key_exists('taxes', $payload)) {
            $payload['taxes'] = [];
        }

        if (array_key_exists('tax', $payload)) {
            $payload['tax'] = 0;
            $payload['base_tax'] = 0;
        }

        if (isset($payload['sub_total']) && is_numeric($payload['sub_total'])) {
            $discount = isset($payload['discount_val']) && is_numeric($payload['discount_val']) ? $payload['discount_val'] : 0;
            $total = (int) round($payload['sub_total'] - $discount);

            $payload['total'] = $total;

            if (array_key_exists('base_total', $payload)) {
                $payload['base_total'] = $total * $rate;
            }

            if (array_key_exists('due_amount', $payload)) {
                $payload['due_amount'] = $total;

                if (array_key_exists('base_due_amount', $payload)) {
                    $payload['base_due_amount'] = $total * $rate;
                }
            }
        }

        return $payload;
    }

    /** For item arrays copied from another document (clone, convert, recurring). */
    public static function stripItems(array $items): array
    {
        return self::strip(['items' => $items])['items'];
    }

    /**
     * Form-request hook: normalises the incoming request for a Bill of Supply customer.
     * Returns true when taxes had to be removed (the controller reports it as a warning).
     */
    public static function applyToRequest(Request $request): bool
    {
        if (! self::isBillOfSupplyCustomer($request->input('customer_id'))) {
            return false;
        }

        $input = $request->all();
        $hadTax = ! empty($input['taxes']) || (isset($input['tax']) && (float) $input['tax'] != 0);

        foreach (($input['items'] ?? []) as $item) {
            if (! empty($item['taxes']) || (isset($item['tax']) && (float) $item['tax'] != 0)) {
                $hadTax = true;
            }
        }

        $request->replace(self::strip($input));

        if ($hadTax) {
            $request->attributes->set('bos_taxes_removed', true);
        }

        return $hadTax;
    }

    public static function warnings(Request $request): array
    {
        return $request->attributes->get('bos_taxes_removed') ? [self::WARNING] : [];
    }
}
