<?php

namespace Crater\Http\Controllers\V1\Admin\Purchases;

use Crater\Http\Requests\VendorRequest;
use Crater\Http\Resources\VendorResource;
use Crater\Models\Vendor;
use Crater\Services\Purchases\VendorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VendorsController extends PurchasesController
{
    public function index(Request $request)
    {
        $this->guard();

        $limit = $request->has('limit') ? $request->limit : 10;

        $vendors = Vendor::with('billingAddress.country', 'shippingAddress.country', 'currency')
            ->whereCompany()
            ->select('vendors.*')
            ->selectSub(
                DB::table('bills')->selectRaw('coalesce(sum(due_amount), 0)')
                    ->whereColumn('bills.vendor_id', 'vendors.id')->where('bills.status', '<>', 'DRAFT'),
                'due_amount'
            )
            ->selectSub(
                DB::table('bills')->selectRaw('coalesce(sum(total), 0)')
                    ->whereColumn('bills.vendor_id', 'vendors.id')->where('bills.status', '<>', 'DRAFT'),
                'total_billed'
            )
            ->applyFilters($request->all())
            ->paginateData($limit);

        return VendorResource::collection($vendors)->additional(['meta' => [
            'vendor_total_count' => Vendor::whereCompany()->count(),
        ]]);
    }

    public function store(VendorRequest $request, VendorService $service)
    {
        $this->guard();

        return new VendorResource($service->create($this->companyId(), $request->user()->id, $request->validated() + $request->only(['billing', 'shipping'])));
    }

    public function show($id)
    {
        $this->guard();

        $vendor = Vendor::with('billingAddress.country', 'shippingAddress.country', 'currency')->whereCompany()->findOrFail($id);

        return new VendorResource($vendor);
    }

    public function update(VendorRequest $request, $id, VendorService $service)
    {
        $this->guard();

        $vendor = Vendor::whereCompany()->findOrFail($id);

        return new VendorResource($service->update($vendor, $request->validated() + $request->only(['billing', 'shipping'])));
    }

    public function destroy($id, VendorService $service)
    {
        $this->guard();

        $vendor = Vendor::whereCompany()->findOrFail($id);

        if ($vendor->bills()->exists()) {
            return $this->fail('This vendor has bills. Mark the vendor inactive instead of deleting it.', 'vendor_in_use');
        }

        $service->delete($vendor);

        return response()->json(['success' => true]);
    }

    public function stats($id)
    {
        $this->guard();

        $vendor = Vendor::whereCompany()->findOrFail($id);

        $bills = DB::table('bills')->where('vendor_id', $vendor->id)->where('status', '<>', 'DRAFT');
        $today = now()->toDateString();

        return response()->json(['data' => [
            'vendor_id' => $vendor->id,
            'bills_count' => (clone $bills)->count(),
            'total_billed' => (int) (clone $bills)->sum('total'),
            'total_paid' => (int) DB::table('bill_payments')->where('vendor_id', $vendor->id)->sum('amount'),
            'due_amount' => (int) (clone $bills)->sum('due_amount'),
            'overdue_amount' => (int) (clone $bills)->where('due_amount', '>', 0)->whereDate('due_date', '<', $today)->sum('due_amount'),
            'overdue_count' => (clone $bills)->where('due_amount', '>', 0)->whereDate('due_date', '<', $today)->count(),
            'last_payment_date' => DB::table('bill_payments')->where('vendor_id', $vendor->id)->max('payment_date'),
            'opening_balance' => (int) $vendor->opening_balance,
        ]]);
    }
}
