<?php

namespace Crater\Services\Purchases;

use Crater\Models\CompanySetting;
use Crater\Models\Vendor;
use Crater\Services\Accounting\PurchasePostingService;
use Illuminate\Support\Facades\DB;

class VendorService
{
    /** @var PurchasePostingService */
    protected $posting;

    public function __construct(PurchasePostingService $posting)
    {
        $this->posting = $posting;
    }

    public function create(int $companyId, ?int $userId, array $data): Vendor
    {
        $vendor = DB::transaction(function () use ($companyId, $userId, $data) {
            $vendor = Vendor::create($this->fields($data) + [
                'company_id' => $companyId,
                'creator_id' => $userId,
                'currency_id' => $data['currency_id'] ?? CompanySetting::getSetting('currency', $companyId),
            ]);

            $this->syncAddresses($vendor, $data);

            return $vendor;
        });

        $this->posting->safely('vendor_opening', $vendor->id, $companyId);

        return $this->fresh($vendor);
    }

    public function update(Vendor $vendor, array $data): Vendor
    {
        DB::transaction(function () use ($vendor, $data) {
            $vendor->update($this->fields($data) + (array_key_exists('currency_id', $data) ? ['currency_id' => $data['currency_id']] : []));
            $this->syncAddresses($vendor, $data);
        });

        $this->posting->safely('vendor_opening', $vendor->id, (int) $vendor->company_id);

        return $this->fresh($vendor);
    }

    public function delete(Vendor $vendor): void
    {
        $id = $vendor->id;
        $companyId = (int) $vendor->company_id;
        $vendor->delete();
        $this->posting->safely('vendor_opening', $id, $companyId);
    }

    public function fresh(Vendor $vendor): Vendor
    {
        return Vendor::with('billingAddress.country', 'shippingAddress.country', 'currency')->find($vendor->id);
    }

    protected function fields(array $data): array
    {
        $allowed = ['name', 'contact_name', 'company_name', 'email', 'phone', 'website', 'gstin', 'pan', 'payment_terms_days',
            'opening_balance', 'opening_balance_date', 'is_active', 'notes'];

        $out = array_intersect_key($data, array_flip($allowed));

        if (isset($out['gstin'])) {
            $out['gstin'] = strtoupper(trim($out['gstin'])) ?: null;
        }
        if (isset($out['pan'])) {
            $out['pan'] = strtoupper(trim($out['pan'])) ?: null;
        }
        if (array_key_exists('opening_balance', $out)) {
            $out['opening_balance'] = (int) round((float) $out['opening_balance']);
        }

        return $out;
    }

    protected function syncAddresses(Vendor $vendor, array $data): void
    {
        foreach (['billing', 'shipping'] as $type) {
            if (! array_key_exists($type, $data) || ! is_array($data[$type])) {
                continue;
            }

            $a = $data[$type];
            $fields = array_intersect_key($a, array_flip(['name', 'address_street_1', 'address_street_2', 'city', 'state', 'country_id', 'zip', 'phone']));
            $hasContent = collect($fields)->except('name')->filter(function ($v) {
                return $v !== null && $v !== '';
            })->isNotEmpty();

            $existing = $vendor->addresses()->where('type', $type)->first();

            if (! $hasContent) {
                if ($existing) {
                    $existing->delete();
                }

                continue;
            }

            $fields['name'] = $fields['name'] ?? $vendor->name;
            $row = $fields + ['type' => $type, 'company_id' => $vendor->company_id];

            $existing ? $existing->update($row) : $vendor->addresses()->create($row);
        }
    }
}
