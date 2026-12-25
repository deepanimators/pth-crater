<?php

namespace Crater\Http\Controllers\V1\Admin\Purchases;

use Crater\Http\Requests\BillRequest;
use Crater\Http\Resources\BillResource;
use Crater\Models\Bill;
use Crater\Services\Purchases\BillService;
use Illuminate\Http\Request;

class BillsController extends PurchasesController
{
    public function index(Request $request)
    {
        $this->guard();

        $limit = $request->has('limit') ? $request->limit : 10;

        $bills = Bill::with('vendor.currency', 'currency')
            ->whereCompany()
            ->applyFilters($request->all())
            ->paginateData($limit);

        return BillResource::collection($bills)->additional(['meta' => [
            'bill_total_count' => Bill::whereCompany()->count(),
        ]]);
    }

    public function store(BillRequest $request, BillService $service)
    {
        $this->guard();

        return $this->attempt(function () use ($request, $service) {
            return new BillResource($service->create($this->companyId(), $request->user()->id, $request->all()));
        });
    }

    public function show($id, BillService $service)
    {
        $this->guard();

        $bill = Bill::with(BillService::detailRelations())->whereCompany()->findOrFail($id);

        return new BillResource($bill);
    }

    public function update(BillRequest $request, $id, BillService $service)
    {
        $this->guard();

        $bill = Bill::whereCompany()->findOrFail($id);

        return $this->attempt(function () use ($bill, $request, $service) {
            return new BillResource($service->update($bill, $request->user()->id, $request->all()));
        });
    }

    public function destroy($id, BillService $service)
    {
        $this->guard();

        $service->delete(Bill::whereCompany()->findOrFail($id));

        return response()->json(['success' => true]);
    }

    public function receive($id, BillService $service)
    {
        $this->guard();

        return new BillResource($service->receive(Bill::whereCompany()->findOrFail($id)));
    }

    public function clone($id, Request $request, BillService $service)
    {
        $this->guard();

        $bill = Bill::whereCompany()->findOrFail($id);

        return $this->attempt(function () use ($bill, $request, $service) {
            return new BillResource($service->clone($bill, $request->user()->id));
        });
    }

    public function addAttachment($id, Request $request)
    {
        $this->guard();

        $bill = Bill::whereCompany()->findOrFail($id);

        $request->validate(['file' => ['required', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:48']]);   // KB: the hosting edge rejects larger bodies

        $media = $bill->addMediaFromRequest('file')->toMediaCollection('attachments');

        return response()->json(['success' => true, 'attachment' => [
            'id' => $media->id, 'name' => $media->file_name, 'size' => $media->size, 'mime_type' => $media->mime_type, 'url' => $media->getFullUrl(),
        ]]);
    }

    public function removeAttachment($id, $mediaId)
    {
        $this->guard();

        $bill = Bill::whereCompany()->findOrFail($id);
        $media = $bill->media()->where('collection_name', 'attachments')->findOrFail($mediaId);
        $media->delete();

        return response()->json(['success' => true]);
    }
}
