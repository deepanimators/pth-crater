<?php

namespace Crater\Http\Controllers\V1\Admin\Accounting;

use Crater\Models\CreditSettlement;
use Crater\Services\Accounting\AccountingRuleException;
use Crater\Services\Accounting\CreditSettlementService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Apply / refund / receive against credit notes, customer advances and debit notes (module accounting).
 */
class CreditSettlementsController extends AccountingController
{
    public function index(Request $request)
    {
        $this->guard();

        $rows = CreditSettlement::with('invoice:id,invoice_number', 'paymentMethod:id,name')->whereCompany()
            ->when($request->get('source_type'), function ($q, $v) {
                $q->where('credit_settlements.source_type', $v);
            })
            ->when($request->get('source_id'), function ($q, $v) {
                $q->where('credit_settlements.source_id', $v);
            })
            ->when($request->get('customer_id'), function ($q, $v) {
                $q->where('credit_settlements.customer_id', $v);
            })
            ->orderByDesc('credit_settlements.id')->limit(500)->get();

        return response()->json(['data' => $rows]);
    }

    /** open credit notes, advances and debit notes (optionally of one customer) */
    public function open(Request $request, CreditSettlementService $service)
    {
        $this->guard();

        return response()->json(['data' => $service->openItems($this->companyId(), $request->get('customer_id') ? (int) $request->get('customer_id') : null)]);
    }

    /** ledger AR against the sub-ledger (open invoices - credits - advances + debit notes) */
    public function reconciliation(Request $request, CreditSettlementService $service)
    {
        $this->guard();

        $request->validate(['as_of' => ['nullable', 'date']]);

        return response()->json(['data' => $service->reconcileAr($this->companyId(), $request->get('as_of'))]);
    }

    public function store(Request $request, CreditSettlementService $service)
    {
        $this->guard();

        $company = $this->companyId();
        $data = $request->validate([
            'source_type' => ['required', Rule::in(['credit_note', 'debit_note', 'payment'])],
            'source_id' => ['required', 'integer'],
            'kind' => ['required', Rule::in(['APPLY', 'REFUND', 'RECEIPT'])],
            'invoice_id' => ['nullable', 'integer'],
            'amount' => ['required', 'integer', 'min:1'],
            'settle_date' => ['nullable', 'date'],
            'payment_method_id' => ['nullable', Rule::exists('payment_methods', 'id')->where('company_id', $company)],
            'account_id' => ['nullable', 'integer'],
            'reference' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            return response()->json(['data' => $service->create($company, $request->user()->id, $data)], 201);
        } catch (AccountingRuleException $e) {
            return $this->fail($e->getMessage(), 'accounting_rule');
        }
    }

    public function destroy($id, CreditSettlementService $service)
    {
        $this->guard();

        $settlement = CreditSettlement::whereCompany()->findOrFail($id);
        $service->undo($settlement);

        return response()->json(['success' => true]);
    }
}
