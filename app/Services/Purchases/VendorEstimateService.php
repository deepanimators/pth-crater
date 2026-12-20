<?php

namespace Crater\Services\Purchases;

use Carbon\Carbon;
use Crater\Models\Bill;
use Crater\Models\CompanySetting;
use Crater\Models\Vendor;
use Crater\Models\VendorEstimate;
use Illuminate\Support\Facades\DB;

/** "Estimates (Received)": quotations from vendors; accepted ones convert into a draft/received bill. */
class VendorEstimateService
{
    /** @var BillService */
    protected $bills;

    public function __construct(BillService $bills)
    {
        $this->bills = $bills;
    }

    public function create(int $companyId, ?int $userId, array $data): VendorEstimate
    {
        $vendor = Vendor::where('company_id', $companyId)->findOrFail($data['vendor_id']);

        $estimate = DB::transaction(function () use ($companyId, $userId, $data, $vendor) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('id');

            $calc = BillCalculator::calculate($companyId, ['tax_per_item' => 'YES'] + $data);

            [$number, $sequence] = ! empty($data['estimate_number'])
                ? [(string) $data['estimate_number'], (int) DB::table('vendor_estimates')->where('company_id', $companyId)->max('sequence_number') + 1]
                : PurchaseNumbers::next('vendor_estimate', $companyId);

            $estimate = VendorEstimate::create($this->header($companyId, $userId, $vendor, $data, $calc) + [
                'estimate_number' => $number,
                'sequence_number' => $sequence,
                'unique_hash' => bin2hex(random_bytes(16)),
            ]);

            $this->writeItems($estimate, $calc);

            return $estimate;
        });

        return $this->fresh($estimate);
    }

    public function update(VendorEstimate $estimate, array $data): VendorEstimate
    {
        if ($estimate->status === VendorEstimate::STATUS_CONVERTED) {
            throw new PurchaseException('A converted estimate can no longer be edited.');
        }

        $companyId = (int) $estimate->company_id;
        $vendor = Vendor::where('company_id', $companyId)->findOrFail($data['vendor_id'] ?? $estimate->vendor_id);

        DB::transaction(function () use ($estimate, $data, $vendor, $companyId) {
            $calc = BillCalculator::calculate($companyId, ['tax_per_item' => 'YES'] + $data);
            $header = $this->header($companyId, null, $vendor, $data, $calc);
            unset($header['creator_id']);

            if (! empty($data['estimate_number'])) {
                $header['estimate_number'] = $data['estimate_number'];
            }

            $estimate->update($header);
            $estimate->items()->delete();
            $this->writeItems($estimate, $calc);
        });

        return $this->fresh($estimate);
    }

    public function convertToBill(VendorEstimate $estimate, ?int $userId): Bill
    {
        if ($estimate->status === VendorEstimate::STATUS_CONVERTED && $estimate->converted_bill_id) {
            throw new PurchaseException('This estimate has already been converted to a bill.');
        }

        $estimate->load('items');

        $bill = $this->bills->create((int) $estimate->company_id, $userId, [
            'vendor_id' => $estimate->vendor_id,
            'vendor_bill_number' => $estimate->vendor_reference,
            'bill_date' => Carbon::today()->toDateString(),
            'tax_per_item' => 'YES',
            'discount_type' => $estimate->discount_type,
            'discount' => $estimate->discount,
            'notes' => $estimate->notes,
            'currency_id' => $estimate->currency_id,
            'exchange_rate' => $estimate->exchange_rate,
            'items' => $estimate->items->map(function ($i) {
                return [
                    'item_id' => $i->item_id, 'expense_category_id' => $i->expense_category_id,
                    'name' => $i->name, 'description' => $i->description, 'unit_name' => $i->unit_name,
                    'quantity' => $i->quantity, 'price' => $i->price,
                    'taxes' => collect($i->taxes ?: [])->map(function ($t) {
                        return ['tax_type_id' => $t['tax_type_id'] ?? null, 'name' => $t['name'] ?? null, 'percent' => $t['percent'] ?? 0, 'itc_eligible' => $t['itc_eligible'] ?? true];
                    })->all(),
                ];
            })->all(),
        ]);

        $bill->update(['vendor_estimate_id' => $estimate->id]);
        $estimate->update(['status' => VendorEstimate::STATUS_CONVERTED, 'converted_bill_id' => $bill->id]);

        return $this->bills->fresh($bill);
    }

    public function fresh(VendorEstimate $estimate): VendorEstimate
    {
        return VendorEstimate::with('vendor.billingAddress.country', 'vendor.currency', 'items', 'currency')->find($estimate->id);
    }

    protected function header(int $companyId, ?int $userId, Vendor $vendor, array $data, array $calc): array
    {
        $companyCurrency = CompanySetting::getSetting('currency', $companyId);
        $currencyId = $data['currency_id'] ?? $vendor->currency_id ?? $companyCurrency;
        $rate = ((string) $currencyId !== (string) $companyCurrency) ? (float) ($data['exchange_rate'] ?? 1) : 1.0;

        $status = $data['status'] ?? VendorEstimate::STATUS_DRAFT;
        if (! in_array($status, [VendorEstimate::STATUS_DRAFT, VendorEstimate::STATUS_RECEIVED, VendorEstimate::STATUS_ACCEPTED, VendorEstimate::STATUS_REJECTED], true)) {
            $status = VendorEstimate::STATUS_DRAFT;
        }

        return [
            'company_id' => $companyId,
            'vendor_id' => $vendor->id,
            'vendor_reference' => $data['vendor_reference'] ?? null,
            'estimate_date' => $data['estimate_date'] ?? Carbon::today()->toDateString(),
            'expiry_date' => $data['expiry_date'] ?? null,
            'status' => $status,
            'discount_type' => $calc['discount_type'],
            'discount' => $calc['discount'],
            'discount_val' => $calc['discount_val'],
            'sub_total' => $calc['sub_total'],
            'tax' => $calc['tax'],
            'total' => $calc['total'],
            'exchange_rate' => $rate > 0 ? $rate : 1,
            'currency_id' => $currencyId ?: null,
            'notes' => $data['notes'] ?? null,
            'creator_id' => $userId,
        ];
    }

    protected function writeItems(VendorEstimate $estimate, array $calc): void
    {
        foreach ($calc['items'] as $row) {
            $estimate->items()->create([
                'company_id' => $estimate->company_id,
                'item_id' => $row['item_id'],
                'expense_category_id' => $row['expense_category_id'],
                'name' => $row['name'],
                'description' => $row['description'],
                'unit_name' => $row['unit_name'],
                'quantity' => $row['quantity'],
                'price' => $row['price'],
                'total' => $row['total'],
                'tax' => $row['tax'],
                'taxes' => $row['taxes'],
            ]);
        }
    }
}
