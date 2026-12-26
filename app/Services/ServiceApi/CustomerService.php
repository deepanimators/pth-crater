<?php

namespace Crater\Services\ServiceApi;

use Crater\Models\Currency;
use Crater\Models\Customer;
use Crater\Support\Gst\Gstin;
use Crater\Support\Gst\GstSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** PUT /customers/by-ref/{external_ref}: idempotent upsert keyed by (company, external_ref). */
class CustomerService
{
    /** @return array{0:Customer,1:bool} [customer, created] */
    public function upsert(int $companyId, ?int $userId, string $ref, array $d): array
    {
        $currency = Currency::where('code', strtoupper($d['currency']))->first();
        if (! $currency) {
            throw new ServiceApiException(422, 'unknown_currency', 'Unknown currency code.', ['currency' => $d['currency']]);
        }

        $gstin = ! empty($d['gstin']) ? Gstin::normalize($d['gstin']) : null;
        if (! empty($d['gstin']) && ! Gstin::isValid($gstin)) {
            throw new ServiceApiException(422, 'validation_failed', 'The GSTIN is not valid.', ['gstin' => ['Invalid GSTIN (format or checksum).']]);
        }

        $state = Gstin::canonicalState($d['state_code'] ?? null) ?: ($gstin ? Gstin::stateCode($gstin) : null);
        $treatment = strtoupper((string) ($d['gst_treatment'] ?? '')) ?: ($gstin ? 'REGISTERED' : 'UNREGISTERED');

        $attrs = GstSchema::only('customers', [
            'name' => $d['name'],
            'email' => $d['email'] ?? null,
            'phone' => $d['phone'] ?? null,
            'currency_id' => $currency->id,
            'document_type' => $d['document_type'],
            'gstin' => $gstin,
            'state_code' => $state,
            'gst_treatment' => $treatment,
        ], ['gstin', 'state_code', 'gst_treatment']);

        for ($try = 0; $try < 2; $try++) {
            try {
                return DB::transaction(function () use ($companyId, $userId, $ref, $attrs, $d) {
                    $customer = Customer::where('company_id', $companyId)->where('external_ref', $ref)->lockForUpdate()->first();
                    $created = ! $customer;

                    if ($created) {
                        $customer = Customer::create($attrs + [
                            'company_id' => $companyId, 'creator_id' => $userId, 'external_ref' => $ref, 'enable_portal' => false,
                        ]);
                    } else {
                        $customer->update($attrs);
                    }

                    $this->address($customer, $companyId, $d['billing'] ?? []);

                    return [$customer->fresh(), $created];
                });
            } catch (QueryException $e) {
                if ($try === 1) {
                    throw $e; // a concurrent upsert of the same ref won the insert race: the retry above updates instead
                }
            }
        }
    }

    protected function address(Customer $customer, int $companyId, array $b): void
    {
        if (! array_filter($b)) {
            return;
        }

        $countryId = ! empty($b['country_code'])
            ? DB::table('countries')->where('code', strtoupper($b['country_code']))->value('id')
            : null;

        $row = [
            'name' => $customer->name,
            'address_street_1' => $b['address_1'] ?? null,
            'address_street_2' => $b['address_2'] ?? null,
            'city' => $b['city'] ?? null,
            'state' => $b['state'] ?? null,
            'zip' => $b['zip'] ?? null,
            'country_id' => $countryId,
            'phone' => $customer->phone,
        ];

        $existing = DB::table('addresses')->where('customer_id', $customer->id)->where('type', 'billing')->first();
        if ($existing) {
            DB::table('addresses')->where('id', $existing->id)->update($row + ['updated_at' => now()]);
        } else {
            DB::table('addresses')->insert($row + ['type' => 'billing', 'customer_id' => $customer->id, 'company_id' => $companyId, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
}
