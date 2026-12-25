<?php

namespace Crater\Http\Controllers\V1\Admin\Accounting;

use Crater\Models\Account;
use Crater\Models\BankAccount;
use Crater\Models\BankTransaction;
use Crater\Services\Accounting\AccountResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * "Transaction Categories": the accounts a user can assign to a bank line, presented as a simple list.
 * Backed by chart accounts (leaf accounts of type income, expense, liability, equity; asset accounts only with
 * include_assets=1) so every categorisation is a real journal entry. Creating a category creates an account
 * under the right parent in the chart.
 */
class TransactionCategoriesController extends AccountingController
{
    protected function module(): string
    {
        return 'banking';
    }

    protected const PARENT = ['expense' => '5200', 'income' => '4000', 'liability' => '2000', 'equity' => '3000'];
    protected const START = ['expense' => 5330, 'income' => 4200, 'liability' => 2310, 'equity' => 3300];
    protected const END = ['expense' => 5890, 'income' => 4890, 'liability' => 2390, 'equity' => 3890];

    public function index(Request $request)
    {
        $this->guard();

        $types = ['income', 'expense', 'liability', 'equity'];
        if (filter_var($request->get('include_assets'), FILTER_VALIDATE_BOOLEAN)) {
            $types[] = 'asset';
        }
        if ($request->get('type') && in_array($request->get('type'), $types, true)) {
            $types = [$request->get('type')];
        }

        $parents = Account::where('company_id', $this->companyId())->whereNotNull('parent_id')->pluck('parent_id')->all();
        $bankLedger = BankAccount::where('company_id', $this->companyId())->pluck('account_id')->all();

        $accounts = Account::where('company_id', $this->companyId())
            ->whereIn('type', $types)
            ->where('is_active', true)
            ->whereNotIn('id', array_merge($parents, $bankLedger) ?: [0])
            ->whereNotIn(DB::raw("coalesce(subtype,'')"), ['accounts_receivable', 'accounts_payable', 'bank', 'cash', 'group'])
            ->when($request->search, function ($q, $s) {
                $q->where(function ($w) use ($s) {
                    $w->where('name', like_op(), '%'.$s.'%')->orWhere('code', like_op(), '%'.$s.'%');
                });
            })
            ->orderBy('code')->get();

        $usage = BankTransaction::where('company_id', $this->companyId())->whereNotNull('category_account_id')
            ->groupBy('category_account_id')->selectRaw('category_account_id, count(*) as n')->pluck('n', 'category_account_id');

        return response()->json(['data' => $accounts->map(function ($a) use ($usage) {
            return $this->present($a, (int) ($usage[$a->id] ?? 0));
        })->values()]);
    }

    public function store(Request $request)
    {
        $this->guard();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(array_keys(self::PARENT))],
            'parent_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $this->companyId())],
            'code' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9._-]+$/'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $companyId = $this->companyId();
        $parent = ! empty($data['parent_id'])
            ? Account::where('company_id', $companyId)->findOrFail($data['parent_id'])
            : AccountResolver::byCode($companyId, self::PARENT[$data['type']]);

        if ($parent->type !== $data['type']) {
            return $this->fail('The parent must be of the same type ('.$data['type'].').', 'invalid_parent');
        }
        if (Account::where('company_id', $companyId)->whereRaw('lower(name) = ?', [strtolower($data['name'])])->where('type', $data['type'])->exists()) {
            return $this->fail('A category with this name already exists.', 'duplicate_name');
        }

        $code = $data['code'] ?? $this->nextCode($companyId, $data['type']);
        if (! $code || Account::where('company_id', $companyId)->where('code', $code)->exists()) {
            return $this->fail($code ? 'This account code is already in use.' : 'No free account code in the range; pass a code.', 'invalid_code');
        }

        $account = Account::create([
            'company_id' => $companyId,
            'parent_id' => $parent->id,
            'code' => $code,
            'name' => $data['name'],
            'type' => $data['type'],
            'subtype' => $data['type'] === 'expense' ? 'operating_expense' : ($data['type'] === 'income' ? 'other_income' : ($data['type'] === 'liability' ? 'other_current_liability' : 'equity')),
            'is_system' => false,
            'is_active' => true,
            'description' => $data['description'] ?? null,
        ]);

        return response()->json(['data' => $this->present($account, 0)], 201);
    }

    public function update($id, Request $request)
    {
        $this->guard();

        $account = Account::where('company_id', $this->companyId())->findOrFail($id);
        if ($account->is_system) {
            return $this->fail('System accounts cannot be edited as categories.', 'system_account');
        }

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        $account->update($data);

        return response()->json(['data' => $this->present($account->fresh(), BankTransaction::where('category_account_id', $account->id)->count())]);
    }

    public function destroy($id)
    {
        $this->guard();

        $account = Account::where('company_id', $this->companyId())->findOrFail($id);
        if ($account->is_system) {
            return $this->fail('System accounts cannot be deleted.', 'system_account');
        }
        if ($account->lines()->exists() || BankTransaction::where('category_account_id', $account->id)->exists()) {
            return $this->fail('This category has transactions. Make it inactive instead.', 'category_in_use');
        }
        if (DB::table('categorization_rules')->where('account_id', $account->id)->exists()) {
            return $this->fail('A categorisation rule uses this category. Delete or change the rule first.', 'category_in_use');
        }
        $account->delete();

        return response()->json(['success' => true]);
    }

    protected function present(Account $a, int $usage): array
    {
        return [
            'id' => $a->id, 'name' => $a->name, 'code' => $a->code, 'type' => $a->type, 'subtype' => $a->subtype,
            'parent_id' => $a->parent_id, 'is_system' => (bool) $a->is_system, 'is_active' => (bool) $a->is_active,
            'usage_count' => $usage,
        ];
    }

    protected function nextCode(int $companyId, string $type): ?string
    {
        $used = Account::where('company_id', $companyId)->pluck('code')->flip();
        for ($c = self::START[$type]; $c <= self::END[$type]; $c += 10) {
            if (! $used->has((string) $c)) {
                return (string) $c;
            }
        }

        return null;
    }
}
