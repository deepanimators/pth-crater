<?php

namespace Crater\Http\Controllers\V1\Admin\Purchases;

use Crater\Http\Requests\VendorEstimateRequest;
use Crater\Http\Resources\BillResource;
use Crater\Http\Resources\VendorEstimateResource;
use Crater\Models\VendorEstimate;
use Crater\Services\Purchases\VendorEstimateService;
use Illuminate\Http\Request;

class VendorEstimatesController extends PurchasesController
{
    public function index(Request $request)
    {
        $this->guard();

        $limit = $request->has('limit') ? $request->limit : 10;

        $estimates = VendorEstimate::with('vendor.currency', 'currency')
            ->whereCompany()
            ->applyFilters($request->all())
            ->paginateData($limit);

        return VendorEstimateResource::collection($estimates)->additional(['meta' => [
            'estimate_total_count' => VendorEstimate::whereCompany()->count(),
        ]]);
    }

    public function store(VendorEstimateRequest $request, VendorEstimateService $service)
    {
        $this->guard();

        return $this->attempt(function () use ($request, $service) {
            return new VendorEstimateResource($service->create($this->companyId(), $request->user()->id, $request->all()));
        });
    }

    public function show($id)
    {
        $this->guard();

        return new VendorEstimateResource(VendorEstimate::with('vendor.billingAddress.country', 'vendor.currency', 'items', 'currency')->whereCompany()->findOrFail($id));
    }

    public function update(VendorEstimateRequest $request, $id, VendorEstimateService $service)
    {
        $this->guard();

        $estimate = VendorEstimate::whereCompany()->findOrFail($id);

        return $this->attempt(function () use ($estimate, $request, $service) {
            return new VendorEstimateResource($service->update($estimate, $request->all()));
        });
    }

    public function destroy($id)
    {
        $this->guard();

        $estimate = VendorEstimate::whereCompany()->findOrFail($id);
        $estimate->delete();

        return response()->json(['success' => true]);
    }

    public function convert($id, Request $request, VendorEstimateService $service)
    {
        $this->guard();

        $estimate = VendorEstimate::whereCompany()->findOrFail($id);

        return $this->attempt(function () use ($estimate, $request, $service) {
            return new BillResource($service->convertToBill($estimate, $request->user()->id));
        });
    }
}
