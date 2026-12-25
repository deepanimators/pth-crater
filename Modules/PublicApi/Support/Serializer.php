<?php

namespace Modules\PublicApi\Support;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * The versioned, whitelisted wire format of v1. Internal columns never leak: only fields listed here are
 * serialised. Money is an integer in minor units (x100), quantities are numbers, dates are ISO-8601
 * (`date` fields are Y-m-d). Adding a field is backwards compatible; renaming/removing needs /v2.
 */
class Serializer
{
    /** type: int|float|str|bool|date|ts */
    public const FIELDS = [
        'customer' => [
            'id' => 'int', 'name' => 'str', 'email' => 'str', 'phone' => 'str', 'company_name' => 'str',
            'contact_name' => 'str', 'website' => 'str', 'currency_id' => 'int', 'prefix' => 'str',
            'document_type' => 'str', 'gstin' => 'str', 'created_at' => 'ts', 'updated_at' => 'ts',
        ],
        'item' => [
            'id' => 'int', 'name' => 'str', 'description' => 'str', 'price' => 'int', 'unit_id' => 'int',
            'currency_id' => 'int', 'hsn_sac' => 'str', 'gst_rate' => 'float', 'created_at' => 'ts', 'updated_at' => 'ts',
        ],
        'invoice' => [
            'id' => 'int', 'invoice_number' => 'str', 'reference_number' => 'str', 'status' => 'str', 'paid_status' => 'str',
            'invoice_date' => 'date', 'due_date' => 'date', 'customer_id' => 'int', 'currency_id' => 'int',
            'exchange_rate' => 'float', 'sub_total' => 'int', 'discount' => 'float', 'discount_type' => 'str',
            'discount_val' => 'int', 'tax' => 'int', 'total' => 'int', 'due_amount' => 'int', 'notes' => 'str',
            'created_at' => 'ts', 'updated_at' => 'ts',
        ],
        'estimate' => [
            'id' => 'int', 'estimate_number' => 'str', 'reference_number' => 'str', 'status' => 'str',
            'estimate_date' => 'date', 'expiry_date' => 'date', 'customer_id' => 'int', 'currency_id' => 'int',
            'exchange_rate' => 'float', 'sub_total' => 'int', 'discount' => 'float', 'discount_type' => 'str',
            'discount_val' => 'int', 'tax' => 'int', 'total' => 'int', 'notes' => 'str',
            'created_at' => 'ts', 'updated_at' => 'ts',
        ],
        'payment' => [
            'id' => 'int', 'payment_number' => 'str', 'payment_date' => 'date', 'amount' => 'int', 'invoice_id' => 'int',
            'customer_id' => 'int', 'payment_method_id' => 'int', 'currency_id' => 'int', 'exchange_rate' => 'float',
            'notes' => 'str', 'transaction_id' => 'str', 'created_at' => 'ts', 'updated_at' => 'ts',
        ],
        'expense' => [
            'id' => 'int', 'expense_date' => 'date', 'amount' => 'int', 'expense_category_id' => 'int', 'customer_id' => 'int',
            'payment_method_id' => 'int', 'currency_id' => 'int', 'exchange_rate' => 'float', 'notes' => 'str',
            'created_at' => 'ts', 'updated_at' => 'ts',
        ],
        'line_item' => [
            'id' => 'int', 'item_id' => 'int', 'name' => 'str', 'description' => 'str', 'quantity' => 'float', 'price' => 'int',
            'discount' => 'float', 'discount_val' => 'int', 'tax' => 'int', 'total' => 'int', 'unit_name' => 'str',
        ],
    ];

    public static function resource(string $type, Model $model): array
    {
        $out = self::pick($type, $model);

        if ($type === 'invoice' || $type === 'estimate') {
            $out['items'] = $model->relationLoaded('items')
                ? $model->items->map(function ($i) {
                    return self::pick('line_item', $i);
                })->all()
                : [];
        }

        return $out;
    }

    public static function pick(string $type, Model $model): array
    {
        $out = [];
        $attrs = $model->getAttributes();

        foreach (self::FIELDS[$type] as $field => $cast) {
            if (! array_key_exists($field, $attrs)) {
                continue; // column not present on this deployment (e.g. GST columns)
            }
            $out[$field] = self::cast($model->{$field}, $cast);
        }

        return $out;
    }

    public static function cast($value, string $type)
    {
        if ($value === null) {
            return null;
        }

        switch ($type) {
            case 'int':
                return (int) $value;
            case 'float':
                return (float) $value;
            case 'bool':
                return filter_var($value, FILTER_VALIDATE_BOOLEAN);
            case 'date':
                return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
            case 'ts':
                return $value instanceof \DateTimeInterface ? Carbon::instance($value)->toIso8601String() : (string) $value;
            default:
                return (string) $value;
        }
    }
}
