<?php

namespace Modules\AiAssistant\Services\Tools;

use Illuminate\Support\Facades\DB;

class ExplainLedgerBalanceTool extends Tool
{
    public function name(): string
    {
        return 'explain_ledger_balance';
    }

    public function description(): string
    {
        return 'Explain the balance of one ledger account of this company: balance as of a date, totals by source (invoices, payments, bills, manual ...) and the 10 most recent posted lines. Pass the account code (e.g. 1200) or part of its name.';
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'properties' => [
            'account' => ['type' => 'string', 'description' => 'Account code or part of the account name'],
            'as_of' => ['type' => 'string', 'description' => 'YYYY-MM-DD, default today'],
        ], 'required' => ['account'], 'additionalProperties' => false];
    }

    public function rules(): array
    {
        return ['account' => 'required|string|min:1|max:60', 'as_of' => 'nullable|date'];
    }

    public function run(ToolContext $ctx, array $args): array
    {
        $term = trim($args['account']);
        $account = DB::table('accounts')->where('company_id', $ctx->companyId)
            ->where(function ($q) use ($term) {
                $q->where('code', $term)->orWhereRaw('LOWER(name) LIKE ?', [$this->like($term)]);
            })
            ->orderByRaw('CASE WHEN code = ? THEN 0 ELSE 1 END', [$term])->orderBy('code')->first();

        if (! $account) {
            return ['error' => 'account_not_found', 'message' => 'No account in this company matches "'.mb_substr($term, 0, 60).'".'];
        }

        $asOf = $args['as_of'] ?? now()->toDateString();
        $base = function () use ($ctx, $account, $asOf) {
            return DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
                ->where('l.company_id', $ctx->companyId)->where('e.company_id', $ctx->companyId)
                ->where('l.account_id', $account->id)->where('e.status', 'posted')->where('e.entry_date', '<=', $asOf);
        };

        $totals = $base()->selectRaw('COALESCE(SUM(l.debit),0) AS d, COALESCE(SUM(l.credit),0) AS c, COUNT(*) AS n')->first();
        $debitNormal = in_array($account->type, ['asset', 'expense'], true);
        $balance = $debitNormal ? (int) $totals->d - (int) $totals->c : (int) $totals->c - (int) $totals->d;

        $bySource = $base()->groupBy('e.source_type')->selectRaw('e.source_type, COALESCE(SUM(l.debit),0) AS d, COALESCE(SUM(l.credit),0) AS c, COUNT(*) AS n')->get();
        $recent = $base()->orderByDesc('e.entry_date')->orderByDesc('e.id')->limit(10)
            ->select('e.entry_date', 'e.number', 'e.memo', 'e.source_type', 'l.debit', 'l.credit')->get();

        return [
            'account' => ['code' => $account->code, 'name' => $account->name, 'type' => $account->type, 'normal_side' => $debitNormal ? 'debit' : 'credit'],
            'as_of' => $asOf,
            'balance' => $balance, 'balance_formatted' => $this->money($balance),
            'total_debit' => (int) $totals->d, 'total_credit' => (int) $totals->c, 'lines' => (int) $totals->n,
            'by_source' => $bySource->map(function ($r) {
                return ['source' => $r->source_type ?: 'manual', 'debit' => (int) $r->d, 'credit' => (int) $r->c, 'lines' => (int) $r->n];
            })->all(),
            'recent_lines' => $recent->map(function ($r) {
                return ['date' => (string) $r->entry_date, 'entry' => $r->number, 'memo' => $r->memo, 'source' => $r->source_type ?: 'manual', 'debit' => (int) $r->debit, 'credit' => (int) $r->credit];
            })->all(),
        ];
    }
}
