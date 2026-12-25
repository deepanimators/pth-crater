<?php

namespace Crater\Http\Controllers\V1\Admin\Accounting;

use Crater\Http\Resources\BankTransactionResource;
use Crater\Models\Account;
use Crater\Models\BankTransaction;
use Crater\Services\Accounting\BankImportService;
use Crater\Services\Accounting\BankMatchingService;
use Crater\Services\Accounting\CategorizationService;
use Crater\Services\Accounting\LedgerException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BankTransactionsController extends AccountingController
{
    protected function module(): string
    {
        return 'banking';
    }

    protected const WITH = ['bankAccount:id,name', 'categoryAccount:id,code,name', 'suggestedAccount:id,code,name'];

    public function index(Request $request)
    {
        $this->guard();

        $limit = $request->has('limit') ? $request->limit : 25;

        $items = BankTransaction::with(self::WITH)
            ->whereCompany()
            ->applyFilters($request->all())
            ->paginateData($limit);

        return BankTransactionResource::collection($items);
    }

    /** One line with its match candidates (payments/expenses) and the suggested category. */
    public function show($id, BankMatchingService $matcher)
    {
        $this->guard();

        $t = BankTransaction::with(self::WITH)->whereCompany()->findOrFail($id);

        return (new BankTransactionResource($t))->additional([
            'match_candidates' => $t->status === 'uncategorized' ? $matcher->candidates($t) : [],
        ]);
    }

    public function categorize($id, Request $request, CategorizationService $categorizer)
    {
        $this->guard();

        $t = BankTransaction::whereCompany()->findOrFail($id);
        $data = $request->validate([
            'account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $this->companyId())],
            'memo' => ['nullable', 'string', 'max:255'],
            'create_rule' => ['nullable', 'boolean'],
        ]);

        try {
            $account = Account::where('company_id', $this->companyId())->findOrFail($data['account_id']);
            $t = $categorizer->categorize($t, $account, $data['memo'] ?? null, $request->user()->id);
            $rule = ! empty($data['create_rule']) ? $categorizer->createRuleFrom($t, $account) : null;
        } catch (LedgerException $e) {
            return $this->fail($e->getMessage(), 'cannot_categorize');
        }

        return (new BankTransactionResource($t->load(self::WITH)))->additional(['rule_created' => (bool) $rule, 'rule_id' => $rule->id ?? null]);
    }

    public function match($id, Request $request, BankMatchingService $matcher)
    {
        $this->guard();

        $t = BankTransaction::whereCompany()->findOrFail($id);
        $data = $request->validate([
            'type' => ['required', 'in:payment,expense'],
            'id' => ['required', 'integer'],
            'force' => ['nullable', 'boolean'],
        ]);

        try {
            $t = $matcher->match($t, $data['type'], (int) $data['id'], $request->user()->id, (bool) ($data['force'] ?? false));
        } catch (LedgerException $e) {
            return $this->fail($e->getMessage(), 'cannot_match');
        }

        return new BankTransactionResource($t->load(self::WITH));
    }

    public function ignore($id)
    {
        $this->guard();

        $t = BankTransaction::whereCompany()->findOrFail($id);
        if ($t->status !== 'uncategorized') {
            return $this->fail('Only uncategorised transactions can be ignored. Undo it first.', 'cannot_ignore');
        }
        $t->update(['status' => 'ignored', 'suggested_account_id' => null, 'suggestion_reason' => null, 'confidence' => null]);

        return new BankTransactionResource($t->load(self::WITH));
    }

    public function undo($id, CategorizationService $categorizer)
    {
        $this->guard();

        $t = BankTransaction::whereCompany()->findOrFail($id);

        try {
            $t = $categorizer->undo($t);
        } catch (LedgerException $e) {
            return $this->fail($e->getMessage(), 'cannot_undo');
        }

        return new BankTransactionResource($t->load(self::WITH));
    }

    public function autoCategorize(Request $request, BankImportService $import)
    {
        $this->guard();

        $data = $request->validate([
            'bank_account_id' => ['nullable', 'integer'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'apply_matches' => ['nullable', 'boolean'],
        ]);

        $result = $import->autoCategorize(
            $this->companyId(),
            $data['bank_account_id'] ?? null,
            (int) ($data['limit'] ?? 500),
            $request->user()->id,
            (bool) ($data['apply_matches'] ?? true)
        );

        return response()->json($result);
    }
}
