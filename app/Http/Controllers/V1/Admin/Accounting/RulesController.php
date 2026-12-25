<?php

namespace Crater\Http\Controllers\V1\Admin\Accounting;

use Crater\Http\Resources\CategorizationRuleResource;
use Crater\Models\CategorizationRule;
use Crater\Services\Accounting\CategorizationService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class RulesController extends AccountingController
{
    protected function module(): string
    {
        return 'banking';
    }

    public function index(Request $request)
    {
        $this->guard();

        $rules = CategorizationRule::with('account:id,code,name')->whereCompany()
            ->when($request->search, function ($q, $s) {
                $q->where(function ($w) use ($s) {
                    $w->where('name', like_op(), '%'.$s.'%')->orWhere('pattern', like_op(), '%'.$s.'%');
                });
            })
            ->orderBy('priority')->orderBy('id')->get();

        return CategorizationRuleResource::collection($rules);
    }

    public function show($id)
    {
        $this->guard();

        return new CategorizationRuleResource(CategorizationRule::with('account:id,code,name')->whereCompany()->findOrFail($id));
    }

    public function store(Request $request)
    {
        $this->guard();

        $data = $this->validated($request, false);
        $data['name'] = $data['name'] ?? mb_substr('If description '.$data['match_type'].' '.$data['pattern'], 0, 120);
        $rule = CategorizationRule::create($data + ['company_id' => $this->companyId(), 'priority' => $data['priority'] ?? 100]);

        return new CategorizationRuleResource($rule->load('account:id,code,name'));
    }

    public function update($id, Request $request)
    {
        $this->guard();

        $rule = CategorizationRule::whereCompany()->findOrFail($id);
        $rule->update($this->validated($request, true, $rule));

        return new CategorizationRuleResource($rule->fresh('account:id,code,name'));
    }

    public function destroy($id)
    {
        $this->guard();

        CategorizationRule::whereCompany()->findOrFail($id)->delete();

        return response()->json(['success' => true]);
    }

    protected function validated(Request $request, bool $partial, ?CategorizationRule $existing = null): array
    {
        $req = $partial ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'match_type' => [$req, Rule::in(['contains', 'starts_with', 'regex'])],
            'pattern' => [$req, 'string', 'max:255'],
            'direction' => [$req, Rule::in(['any', 'in', 'out'])],
            'account_id' => [$req, 'integer', Rule::exists('accounts', 'id')->where('company_id', $this->companyId())],
            'priority' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $type = $data['match_type'] ?? optional($existing)->match_type;
        $pattern = $data['pattern'] ?? optional($existing)->pattern;
        if ($type === 'regex' && ! CategorizationService::validRegex((string) $pattern)) {
            throw ValidationException::withMessages(['pattern' => ['This is not a valid regular expression.']]);
        }

        return $data;
    }
}
