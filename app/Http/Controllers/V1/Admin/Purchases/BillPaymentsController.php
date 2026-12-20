<?php

namespace Crater\Http\Controllers\V1\Admin\Purchases;

use Crater\Http\Requests\BillPaymentRequest;
use Crater\Http\Resources\BillPaymentResource;
use Crater\Models\Bill;
use Crater\Models\BillPayment;
use Crater\Services\Purchases\BillService;
use Illuminate\Http\Request;

class BillPaymentsController extends PurchasesController
{
    public function index(Request $request)
    {
        $this->guard();

        $limit = $request->has('limit') ? $request->limit : 10;

        $payments = BillPayment::with('bill:id,bill_number,vendor_bill_number,total,due_amount,paid_status', 'vendor:id,name,email', 'paymentMethod', 'currency')
            ->whereCompany()
            ->applyFilters($request->all())
            ->paginateData($limit);

        return BillPaymentResource::collection($payments)->additional(['meta' => [
            'payment_total_count' => BillPayment::whereCompany()->count(),
        ]]);
    }

    public function store(BillPaymentRequest $request, BillService $service)
    {
        $this->guard();

        $bill = Bill::whereCompany()->findOrFail($request->bill_id);

        return $this->attempt(function () use ($request, $bill, $service) {
            return new BillPaymentResource($service->createPayment($this->companyId(), $request->user()->id, $bill, $request->validated()));
        });
    }

    public function show($id)
    {
        $this->guard();

        $payment = BillPayment::with('bill', 'vendor', 'paymentMethod', 'currency')->whereCompany()->findOrFail($id);

        return new BillPaymentResource($payment);
    }

    public function update(BillPaymentRequest $request, $id, BillService $service)
    {
        $this->guard();

        $payment = BillPayment::whereCompany()->findOrFail($id);

        return $this->attempt(function () use ($payment, $request, $service) {
            return new BillPaymentResource($service->updatePayment($payment, $request->validated()));
        });
    }

    public function destroy($id, BillService $service)
    {
        $this->guard();

        $service->deletePayment(BillPayment::whereCompany()->findOrFail($id));

        return response()->json(['success' => true]);
    }
}
