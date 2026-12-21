<?php

namespace Crater\Services\Accounting;

use Crater\Models\Expense;
use Crater\Models\ExpenseTax;
use Crater\Models\TaxType;
use Illuminate\Support\Facades\DB;

/**
 * Optional GST split of an expense. The expense amount (what was paid) is tax-INCLUSIVE; the split states
 * how much of it is GST so the ledger can post Dr Expense (net) + Dr 1300 Input GST (eligible) / Cr bank.
 * Taxes come from the company's own tax types (non-compound), the rounding remainder goes to the last tax
 * so net + GST always equals the amount paid.
 */
class ExpenseGstService
{
    /**
     * @param array<int,array{tax_type_id:int,itc_eligible?:bool}> $requested
     * @return array{expense_id:int,amount:int,net:int,gst:int,taxes:array}
     */
    public function set(Expense $expense, array $requested): array
    {
        $companyId = (int) $expense->company_id;
        $amount = (int) $expense->amount;

        $types = [];
        foreach ($requested as $r) {
            $type = TaxType::where('company_id', $companyId)->find($r['tax_type_id'] ?? 0);
            if (! $type) {
                throw new AccountingRuleException('Choose tax types of this company.');
            }
            if ((int) $type->compound_tax === 1) {
                throw new AccountingRuleException('Compound taxes cannot be split out of an expense.');
            }
            $types[] = [$type, array_key_exists('itc_eligible', $r) ? filter_var($r['itc_eligible'], FILTER_VALIDATE_BOOLEAN) : true];
        }

        $percentSum = array_sum(array_map(function ($t) {
            return (float) $t[0]->percent;
        }, $types));

        $rows = [];
        if ($types && $percentSum > 0 && $amount > 0) {
            $net = (int) round($amount / (1 + $percentSum / 100));
            $gst = $amount - $net;
            $given = 0;
            foreach ($types as $i => [$type, $eligible]) {
                $part = $i === count($types) - 1 ? $gst - $given : (int) round($gst * (float) $type->percent / $percentSum);
                $given += $part;
                $rows[] = ['tax_type_id' => $type->id, 'name' => $type->name, 'percent' => $type->percent, 'amount' => $part, 'itc_eligible' => $eligible];
            }
        }

        DB::transaction(function () use ($expense, $companyId, $rows) {
            DB::table('expense_taxes')->where('expense_id', $expense->id)->delete();
            foreach ($rows as $row) {
                ExpenseTax::create($row + ['company_id' => $companyId, 'expense_id' => $expense->id]);
            }
        });

        $this->repost($expense);

        return $this->show($expense);
    }

    public function show(Expense $expense): array
    {
        $taxes = ExpenseTax::where('expense_id', $expense->id)->orderBy('id')->get();
        $gst = (int) $taxes->sum('amount');

        return [
            'expense_id' => (int) $expense->id,
            'amount' => (int) $expense->amount,
            'net' => (int) $expense->amount - $gst,
            'gst' => $gst,
            'input_gst' => (int) $taxes->where('itc_eligible', true)->sum('amount'),
            'taxes' => $taxes->values()->all(),
        ];
    }

    protected function repost(Expense $expense): void
    {
        try {
            $posting = app(PostingService::class);
            if ($posting->enabled((int) $expense->company_id)) {
                $posting->syncExpense((int) $expense->id, (int) $expense->company_id);
            }
        } catch (\Throwable $e) {
            \Log::channel('stderr')->error('expense GST posting failed', ['expense_id' => $expense->id, 'error' => $e->getMessage()]);
        }
    }
}
