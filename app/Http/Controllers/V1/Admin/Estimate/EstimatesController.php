<?php

namespace Crater\Http\Controllers\V1\Admin\Estimate;

use Crater\Support\EagerLoads;
use Crater\Http\Controllers\Controller;
use Crater\Http\Requests\DeleteEstimatesRequest;
use Crater\Http\Requests\EstimatesRequest;
use Crater\Http\Resources\EstimateResource;
use Crater\Jobs\GenerateEstimatePdfJob;
use Crater\Models\Estimate;
use Illuminate\Http\Request;

class EstimatesController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', Estimate::class);

        $limit = $request->has('limit') ? $request->limit : 10;

        $estimates = Estimate::whereCompany()
            ->with([
                'items.taxes.taxType', 'items.taxes.currency', 'items.fields.customField', 'customer.currency', 'customer.billingAddress.country', 'customer.shippingAddress.country', 'customer.fields.customField', 'creator',
                'taxes.taxType', 'taxes.currency', 'fields.customField', 'company.address', 'currency',
            ])
            ->join('customers', 'customers.id', '=', 'estimates.customer_id')
            ->applyFilters($request->all())
            ->select('estimates.*', 'customers.name')
            ->latest()
            ->paginateData($limit);

        return (EstimateResource::collection($estimates))
            ->additional(['meta' => [
                'estimate_total_count' => Estimate::whereCompany()->count(),
            ]]);
    }

    public function store(EstimatesRequest $request)
    {
        $this->authorize('create', Estimate::class);

        $estimate = Estimate::createEstimate($request);

        if ($request->has('estimateSend')) {
            $estimate->send($request->title, $request->body);
        }

        GenerateEstimatePdfJob::dispatch($estimate);

        return (new EstimateResource($estimate))->additional(['warnings' => \Crater\Support\BillOfSupply::warnings($request)]);
    }

    public function show(Request $request, Estimate $estimate)
    {
        $this->authorize('view', $estimate);

        return new EstimateResource($estimate->load(EagerLoads::estimateDetail()));
    }

    public function update(EstimatesRequest $request, Estimate $estimate)
    {
        $this->authorize('update', $estimate);

        $estimate = $estimate->updateEstimate($request);

        GenerateEstimatePdfJob::dispatch($estimate, true);

        return (new EstimateResource($estimate))->additional(['warnings' => \Crater\Support\BillOfSupply::warnings($request)]);
    }

    public function delete(DeleteEstimatesRequest $request)
    {
        $this->authorize('delete multiple estimates');

        Estimate::whereCompany()->whereIn('id', $request->ids)->get()->each->delete();

        return response()->json([
            'success' => true,
        ]);
    }
}
