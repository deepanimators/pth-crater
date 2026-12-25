<?php

namespace Crater\Http\Controllers\V1\Admin\RecurringInvoice;

use Crater\Support\EagerLoads;
use Crater\Http\Controllers\Controller;
use Crater\Http\Requests\RecurringInvoiceRequest;
use Crater\Http\Resources\RecurringInvoiceResource;
use Crater\Models\RecurringInvoice;
use Crater\Http\Requests\DeleteRecurringInvoicesRequest;
use Illuminate\Http\Request;

class RecurringInvoiceController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', RecurringInvoice::class);

        $limit = $request->has('limit') ? $request->limit : 10;

        $recurringInvoices = RecurringInvoice::whereCompany()
            ->with([
                'fields.customField', 'items.taxes.taxType', 'items.taxes.currency', 'items.fields.customField', 'customer.currency', 'customer.billingAddress.country', 'customer.shippingAddress.country', 'customer.fields.customField', 'company.address',
                'invoices', 'taxes.taxType', 'taxes.currency', 'creator', 'currency',
            ])
            ->applyFilters($request->all())
            ->paginateData($limit);

        return (RecurringInvoiceResource::collection($recurringInvoices))
            ->additional(['meta' => [
                'recurring_invoice_total_count' => RecurringInvoice::whereCompany()->count(),
            ]]);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(RecurringInvoiceRequest $request)
    {
        $this->authorize('create', RecurringInvoice::class);

        $recurringInvoice = RecurringInvoice::createFromRequest($request);

        return (new RecurringInvoiceResource($recurringInvoice))->additional(['warnings' => \Crater\Support\BillOfSupply::warnings($request)]);
    }

    /**
     * Display the specified resource.
     *
     * @param  \Crater\Models\RecurringInvoice  $recurringInvoice
     * @return \Illuminate\Http\Response
     */
    public function show(RecurringInvoice $recurringInvoice)
    {
        $this->authorize('view', $recurringInvoice);

        return new RecurringInvoiceResource($recurringInvoice->load(EagerLoads::recurringInvoiceDetail()));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Crater\Models\RecurringInvoice  $recurringInvoice
     * @return \Illuminate\Http\Response
     */
    public function update(RecurringInvoiceRequest $request, RecurringInvoice $recurringInvoice)
    {
        $this->authorize('update', $recurringInvoice);

        $recurringInvoice->updateFromRequest($request);

        return (new RecurringInvoiceResource($recurringInvoice))->additional(['warnings' => \Crater\Support\BillOfSupply::warnings($request)]);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \Crater\Models\RecurringInvoice  $recurringInvoice
     * @return \Illuminate\Http\Response
     */
    public function delete(DeleteRecurringInvoicesRequest $request)
    {
        $this->authorize('delete multiple recurring invoices');

        RecurringInvoice::deleteRecurringInvoice($request->ids);

        return response()->json([
            'success' => true,
        ]);
    }
}
