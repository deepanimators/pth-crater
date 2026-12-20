<?php

namespace Crater\Support;

/**
 * Relation sets mirroring what the API resources serialize, so list endpoints
 * load them in a handful of queries instead of lazily once per row.
 */
class EagerLoads
{
    public static function customer(string $prefix = 'customer'): array
    {
        return [
            $prefix.'.currency',
            $prefix.'.billingAddress.country',
            $prefix.'.shippingAddress.country',
            $prefix.'.fields.customField',
            $prefix.'.media',
            $prefix.'.contacts',
        ];
    }

    public static function invoice(string $prefix = 'invoice'): array
    {
        return array_merge([
            $prefix.'.items.taxes.taxType',
            $prefix.'.items.taxes.currency',
            $prefix.'.items.fields.customField',
            $prefix.'.creator',
            $prefix.'.taxes.taxType',
            $prefix.'.taxes.currency',
            $prefix.'.fields.customField',
            $prefix.'.currency',
        ], self::customer($prefix.'.customer'));
    }

    public static function invoiceDetail(): array
    {
        return array_merge([
            'items.taxes.taxType', 'items.taxes.currency', 'items.fields.customField',
            'taxes.taxType', 'taxes.currency', 'fields.customField', 'creator', 'currency', 'company.address',
        ], self::customer());
    }

    public static function estimateDetail(): array
    {
        return self::invoiceDetail();
    }

    public static function paymentDetail(): array
    {
        return array_merge([
            'paymentMethod', 'fields.customField', 'company.address', 'currency', 'transaction',
        ], self::customer(), self::invoice());
    }

    public static function expenseDetail(): array
    {
        return array_merge([
            'category', 'creator', 'fields.customField', 'company.address', 'currency', 'paymentMethod', 'media',
        ], self::customer());
    }

    public static function customerDetail(): array
    {
        return [
            'creator', 'billingAddress.country', 'shippingAddress.country', 'fields.customField',
            'company.address', 'currency', 'media', 'contacts',
        ];
    }

    public static function recurringInvoiceDetail(): array
    {
        return array_merge([
            'fields.customField', 'items.taxes.taxType', 'items.fields.customField', 'invoices',
            'taxes.taxType', 'creator', 'currency', 'company.address',
        ], self::customer());
    }
}
