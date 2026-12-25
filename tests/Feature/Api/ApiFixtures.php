<?php

namespace Tests\Feature\Api;

use Crater\Models\CompanySetting;

/** Payload builders; money in minor units. Customers use the company currency so no exchange rate is required. */
trait ApiFixtures
{
    protected function companyCurrency($company): int
    {
        return (int) CompanySetting::getSetting('currency', $company->id);
    }

    protected function makeCustomer($h, $company, string $name, string $doc = 'INVOICE'): int
    {
        return $h->postJson('api/v1/customers', [
            'name' => $name,
            'email' => strtolower(preg_replace('/\W/', '', $name)).uniqid().'@example.com',
            'document_type' => $doc,
            'currency_id' => $this->companyCurrency($company),
        ])->assertSuccessful()->json('data.id');
    }

    protected function makeTaxType($h, string $name = 'GST5', int $pct = 5): int
    {
        return $h->postJson('api/v1/tax-types', ['name' => $name.uniqid(), 'percent' => $pct])->assertSuccessful()->json('data.id');
    }

    protected function docPayload($company, int $customerId, string $numberKey, string $number, int $sub = 10000, ?int $taxTypeId = null): array
    {
        $tax = $taxTypeId ? (int) round($sub * 0.05) : 0;
        $taxes = $taxTypeId ? [['tax_type_id' => $taxTypeId, 'name' => 'GST', 'percent' => 5, 'amount' => $tax]] : [];

        return [
            $numberKey => $number,
            'customer_id' => $customerId,
            'discount' => 0, 'discount_val' => 0, 'discount_type' => 'fixed',
            'sub_total' => $sub, 'total' => $sub + $tax, 'tax' => $tax,
            'template_name' => 'invoice1',
            'exchange_rate' => 1,
            'currency_id' => $this->companyCurrency($company),
            'items' => [[
                'name' => 'Thing', 'description' => 'd', 'quantity' => 1, 'price' => $sub,
                'discount' => 0, 'discount_val' => 0, 'discount_type' => 'fixed',
                'tax' => $tax, 'total' => $sub, 'taxes' => $taxes,
            ]],
            'taxes' => $taxes,
        ];
    }

    protected function invoicePayload($company, int $customerId, string $number, int $sub = 10000, ?int $taxTypeId = null): array
    {
        return ['invoice_date' => '2026-12-01', 'due_date' => '2026-12-31'] + $this->docPayload($company, $customerId, 'invoice_number', $number, $sub, $taxTypeId);
    }

    protected function estimatePayload($company, int $customerId, string $number, int $sub = 10000, ?int $taxTypeId = null): array
    {
        return ['estimate_date' => '2026-12-01', 'expiry_date' => '2026-12-31'] + $this->docPayload($company, $customerId, 'estimate_number', $number, $sub, $taxTypeId);
    }

    protected function nextNumber($h, string $key, int $customerId): string
    {
        return $h->getJson("api/v1/next-number?key=$key&customer_id=$customerId")->assertOk()->json('nextNumber');
    }
}
