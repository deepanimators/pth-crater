<?php

namespace Crater\Http\Controllers\V1\Admin\Accounting;

use Crater\Http\Requests\AccountRequest;
use Crater\Http\Resources\AccountResource;
use Crater\Models\Account;
use Crater\Models\BankAccount;
use Crater\Models\CategorizationRule;
use Crater\Models\JournalLine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AccountsController extends AccountingController
{
    public function index(Request $request)
    {
        $this->guard();

        $limit = $request->has('limit') ? $request->limit : 'all';

        $accounts = Account::with('parent:id,code,name')
            ->whereCompany()
            ->applyFilters($request->all())
            ->paginateData($limit);

        return AccountResource::collection($accounts);
    }

    /**
     * Nested chart of accounts; with_balances=1 adds posted debit/credit/balance (rolled up to
     * parents), optionally as of a date.
     */
    public function tree(Request $request)
    {
        $this->guard();

        $accounts = Account::whereCompany()->orderBy('code')->get();
        $withBalances = filter_var($request->get('with_balances'), FILTER_VALIDATE_BOOLEAN);
        $totals = $withBalances ? $this->postedTotals($request->get('as_of')) : [];

        $nodes = [];
        foreach ($accounts as $account) {
            $debit = (int) ($totals[$account->id]['debit'] ?? 0);
            $credit = (int) ($totals[$account->id]['credit'] ?? 0);
            $node = (new AccountResource($account))->resolve();
            $node['children'] = [];
            if ($withBalances) {
                $node['debit'] = $debit;
                $node['credit'] = $credit;
            }
            $nodes[$account->id] = $node;
        }

        $roots = [];
        foreach ($nodes as $id => &$node) {
            if ($node['parent_id'] && isset($nodes[$node['parent_id']])) {
                $nodes[$node['parent_id']]['children'][] = &$node;
            } else {
                $roots[] = &$node;
            }
        }
        unset($node);

        if ($withBalances) {
            $roll = function (array &$n) use (&$roll) {
                foreach ($n['children'] as &$child) {
                    $roll($child);
                    $n['debit'] += $child['debit'];
                    $n['credit'] += $child['credit'];
                }
                unset($child);
                $debitNormal = in_array($n['type'], ['asset', 'expense'], true);
                $n['balance'] = $debitNormal ? $n['debit'] - $n['credit'] : $n['credit'] - $n['debit'];
            };
            foreach ($roots as &$root) {
                $roll($root);
            }
            unset($root);
        }

        return response()->json(['data' => $roots]);
    }

    public function store(AccountRequest $request)
    {
        $this->guard();

        $data = $request->validated();

        if ($error = $this->checkParent($data['parent_id'] ?? null, $data['type'])) {
            return $this->fail($error);
        }

        $account = Account::create([
            'company_id' => $this->companyId(),
            'parent_id' => $data['parent_id'] ?? null,
            'code' => $data['code'],
            'name' => $data['name'],
            'type' => $data['type'],
            'subtype' => $data['subtype'] ?? null,
            'is_system' => false,
            'is_active' => $data['is_active'] ?? true,
            'description' => $data['description'] ?? null,
        ]);

        return new AccountResource($account->load('parent:id,code,name'));
    }

    public function show($id)
    {
        $this->guard();

        return new AccountResource(Account::with('parent:id,code,name')->whereCompany()->findOrFail($id));
    }

    public function update(AccountRequest $request, $id)
    {
        $this->guard();

        $account = Account::whereCompany()->findOrFail($id);
        $data = $request->validated();
        $newType = $data['type'] ?? $account->type;
        $parentId = array_key_exists('parent_id', $data) ? $data['parent_id'] : $account->parent_id;

        if ($account->is_system) {
            if ($newType !== $account->type) {
                return $this->fail('System accounts cannot change type.');
            }
            if (isset($data['code']) && $data['code'] !== $account->code) {
                return $this->fail('System accounts cannot change code.');
            }
            if (array_key_exists('parent_id', $data) && (int) $parentId !== (int) $account->parent_id) {
                return $this->fail('System accounts cannot be moved.');
            }
            if (array_key_exists('is_active', $data) && ! $data['is_active']) {
                return $this->fail('System accounts cannot be deactivated.');
            }
        }

        if ($newType !== $account->type) {
            if ($account->lines()->exists() || $account->children()->exists()) {
                return $this->fail('The type of an account with transactions or sub-accounts cannot be changed.');
            }
        }

        if ($parentId && (int) $parentId === (int) $account->id) {
            return $this->fail('An account cannot be its own parent.');
        }

        if ($error = $this->checkParent($parentId, $newType, $account)) {
            return $this->fail($error);
        }

        if (isset($data['is_active']) && ! $data['is_active'] && $account->children()->where('is_active', true)->exists()) {
            return $this->fail('Deactivate or move the sub-accounts first.');
        }

        $account->update(array_intersect_key($data, array_flip(['code', 'name', 'type', 'subtype', 'parent_id', 'is_active', 'description'])));

        return new AccountResource($account->fresh('parent:id,code,name'));
    }

    public function destroy($id)
    {
        $this->guard();

        $account = Account::whereCompany()->findOrFail($id);

        if ($account->is_system) {
            return $this->fail('System accounts cannot be deleted.');
        }
        if ($account->children()->exists()) {
            return $this->fail('Delete or move the sub-accounts first.');
        }
        if (JournalLine::where('account_id', $account->id)->exists()) {
            return $this->fail('This account has transactions and cannot be deleted. Deactivate it instead.', 'account_in_use');
        }
        if (BankAccount::where('account_id', $account->id)->exists()) {
            return $this->fail('This account is linked to a bank account.', 'account_in_use');
        }
        if (CategorizationRule::where('account_id', $account->id)->exists()) {
            return $this->fail('This account is used by a categorisation rule.', 'account_in_use');
        }

        $account->delete();

        return response()->json(['success' => true]);
    }

    /**
     * Parent must exist in this company, have the same type and must not create a cycle.
     */
    protected function checkParent($parentId, string $type, ?Account $self = null): ?string
    {
        if (! $parentId) {
            return null;
        }

        $parent = Account::whereCompany()->find($parentId);
        if (! $parent) {
            return 'Parent account not found.';
        }
        if ($parent->type !== $type) {
            return 'A sub-account must have the same type as its parent ('.$parent->type.').';
        }

        if ($self) {
            $seen = [];
            $cursor = $parent;
            while ($cursor && ! isset($seen[$cursor->id])) {
                if ((int) $cursor->id === (int) $self->id) {
                    return 'This would make the account a descendant of itself.';
                }
                $seen[$cursor->id] = true;
                $cursor = $cursor->parent_id ? Account::whereCompany()->find($cursor->parent_id) : null;
            }
        }

        return null;
    }

    /**
     * @return array<int, array{debit:int,credit:int}> posted totals per account id
     */
    protected function postedTotals(?string $asOf): array
    {
        $rows = DB::table('journal_lines as l')
            ->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.company_id', $this->companyId())
            ->where('e.status', 'posted')
            ->when($asOf, function ($q) use ($asOf) {
                $q->where('e.entry_date', '<=', $asOf);
            })
            ->groupBy('l.account_id')
            ->selectRaw('l.account_id, sum(l.debit) as debit, sum(l.credit) as credit')
            ->get();

        $totals = [];
        foreach ($rows as $row) {
            $totals[$row->account_id] = ['debit' => (int) $row->debit, 'credit' => (int) $row->credit];
        }

        return $totals;
    }
}
