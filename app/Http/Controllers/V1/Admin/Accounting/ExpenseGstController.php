<?php

namespace Crater\Http\Controllers\V1\Admin\Accounting;

use Crater\Models\Expense;
use Crater\Services\Accounting\AccountingRuleException;
use Crater\Services\Accounting\ExpenseGstService;
use Illuminate\Http\Request;

/**
 * Optional GST split of an expense (tax-inclusive amount) so Input GST is posted (module accounting).
 */
class ExpenseGstController extends AccountingController
{
    public function show($id, ExpenseGstService $service)
    {
        $this->guard();

        return response()->json(['data' => $service->show($this->expense($id))]);
    }

    public function update(Request $request, $id, ExpenseGstService $service)
    {
        $this->guard();

        $data = $request->validate([
            'taxes' => ['present', 'array'],
            'taxes.*.tax_type_id' => ['required', 'integer'],
            'taxes.*.itc_eligible' => ['nullable', 'boolean'],
        ]);

        try {
            return response()->json(['data' => $service->set($this->expense($id), $data['taxes'])]);
        } catch (AccountingRuleException $e) {
            return $this->fail($e->getMessage(), 'accounting_rule');
        }
    }

    protected function expense($id): Expense
    {
        return Expense::where('company_id', $this->companyId())->findOrFail($id);
    }
}
