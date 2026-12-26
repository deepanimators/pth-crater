<?php

namespace Crater\Services\Accounting;

use Carbon\Carbon;
use Crater\Models\Account;
use Crater\Models\Company;
use Crater\Models\CompanySetting;
use Crater\Models\Currency;
use Illuminate\Support\Facades\DB;

/**
 * Financial reports computed from the general ledger (journal_lines of posted entries).
 * All money is in minor units. Every report is built from a handful of set-based queries.
 */
class ReportService
{
    public const REPORTS = [
        'trial-balance', 'balance-sheet', 'income-statement', 'cash-flow', 'general-ledger', 'ar-aging',
    ];

    /** keys that get a `<key>_formatted` sibling in the JSON output */
    private const AMOUNT_KEYS = [
        'debit', 'credit', 'balance', 'amount', 'compare_balance', 'compare_amount', 'opening_balance',
        'closing_balance', 'running_balance', 'total_debit', 'total_credit', 'total', 'bucket_0_30',
        'bucket_31_60', 'bucket_61_90', 'bucket_90_plus', 'total_assets', 'total_liabilities',
        'total_equity', 'total_liabilities_and_equity', 'total_income', 'total_expenses', 'net_income',
        'gross_profit', 'net_operating', 'net_investing', 'net_financing', 'net_change', 'opening_cash',
        'closing_cash', 'ledger_closing_cash', 'check_difference', 'ledger_ar_balance', 'difference',
        'outstanding', 'total_operating_income', 'total_other_income', 'total_cost_of_goods',
        'total_operating_expenses', 'compare_total', 'compare_net_income',
    ];

    /** @var int */
    private $companyId;

    /** @var Currency|null */
    private $currency;

    /** @var \Illuminate\Support\Collection|null */
    private $accounts;

    public function __construct(int $companyId)
    {
        $this->companyId = $companyId;
    }

    // ------------------------------------------------------------------ helpers

    public function company(): Company
    {
        return Company::findOrFail($this->companyId);
    }

    public function currency(): Currency
    {
        if (! $this->currency) {
            $this->currency = Currency::findOrFail(CompanySetting::getSetting('currency', $this->companyId));
        }

        return $this->currency;
    }

    /** Format minor units for display (negative amounts in brackets). */
    public function money($minor, bool $symbol = true): string
    {
        $c = $this->currency();
        $minor = (int) $minor;
        $text = number_format(abs($minor) / 100, (int) $c->precision, $c->decimal_separator, $c->thousand_separator);

        if ($symbol) {
            $text = $c->swap_currency_symbol ? $text.$c->symbol : $c->symbol.$text;
        }

        return $minor < 0 ? '('.$text.')' : $text;
    }

    public function dateFormat(): string
    {
        return CompanySetting::getSetting('carbon_date_format', $this->companyId) ?: 'Y-m-d';
    }

    public function fiscalStart(Carbon $on): Carbon
    {
        $setting = (string) CompanySetting::getSetting('fiscal_year', $this->companyId);
        $month = (int) (explode('-', $setting)[0] ?? 1);
        $month = ($month >= 1 && $month <= 12) ? $month : 1;

        $start = Carbon::create($on->year, $month, 1)->startOfDay();

        return $start->gt($on) ? $start->subYear() : $start;
    }

    /** @return array{0: Carbon, 1: Carbon} current fiscal year */
    public function defaultRange(?Carbon $today = null): array
    {
        $today = $today ?: Carbon::today();
        $from = $this->fiscalStart($today);

        return [$from, $from->copy()->addYear()->subDay()];
    }

    private function accounts()
    {
        if (! $this->accounts) {
            $this->accounts = Account::where('company_id', $this->companyId)->orderBy('code')->get()->keyBy('id');
        }

        return $this->accounts;
    }

    private function isDebitNormal(Account $a): bool
    {
        return in_array($a->type, ['asset', 'expense'], true);
    }

    /** Σ debit / credit per account for posted entries within [from, to] (null = unbounded). */
    private function totals(?string $from, ?string $to, ?int $accountId = null, ?int $customerId = null): array
    {
        $q = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.company_id', $this->companyId)
            ->where('je.status', 'posted')
            ->selectRaw('jl.account_id, SUM(jl.debit) as debit, SUM(jl.credit) as credit')
            ->groupBy('jl.account_id');

        if ($from) {
            $q->where('je.entry_date', '>=', $from);
        }
        if ($to) {
            $q->where('je.entry_date', '<=', $to);
        }
        if ($accountId) {
            $q->where('jl.account_id', $accountId);
        }
        if ($customerId) {
            $q->where('jl.customer_id', $customerId);
        }

        $out = [];
        foreach ($q->get() as $row) {
            $out[(int) $row->account_id] = ['debit' => (int) $row->debit, 'credit' => (int) $row->credit];
        }

        return $out;
    }

    /** signed balance in the account's normal direction */
    private function normalBalance(Account $a, array $t): int
    {
        $d = (int) ($t['debit'] ?? 0);
        $c = (int) ($t['credit'] ?? 0);

        return $this->isDebitNormal($a) ? $d - $c : $c - $d;
    }

    private function level(Account $a): int
    {
        $level = 0;
        $seen = [];
        while ($a->parent_id && isset($this->accounts()[$a->parent_id]) && ! isset($seen[$a->id])) {
            $seen[$a->id] = true;
            $a = $this->accounts()[$a->parent_id];
            $level++;
        }

        return $level;
    }

    private function base(string $report, string $title): array
    {
        $c = $this->currency();

        return [
            'report' => $report,
            'title' => $title,
            'company' => $this->company()->name,
            'currency' => [
                'code' => $c->code, 'symbol' => $c->symbol, 'precision' => (int) $c->precision,
            ],
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /** add `<key>_formatted` siblings for the amount keys (recursive). */
    public function withFormatted($data)
    {
        if (! is_array($data)) {
            return $data;
        }

        $out = [];
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $out[$k] = $this->withFormatted($v);
            } else {
                $out[$k] = $v;
                if (is_string($k) && in_array($k, self::AMOUNT_KEYS, true) && is_numeric($v)) {
                    $out[$k.'_formatted'] = $this->money((int) $v);
                }
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ trial balance

    public function trialBalance(Carbon $asOf, bool $tree = false, bool $includeZero = false): array
    {
        $totals = $this->totals(null, $asOf->toDateString());
        $rows = [];
        $totalDebit = 0;
        $totalCredit = 0;

        foreach ($this->accounts() as $a) {
            $t = $totals[$a->id] ?? ['debit' => 0, 'credit' => 0];
            $net = $t['debit'] - $t['credit'];

            if (! $includeZero && $net === 0 && $t['debit'] === 0 && $t['credit'] === 0) {
                continue;
            }

            $debit = $net > 0 ? $net : 0;
            $credit = $net < 0 ? -$net : 0;
            $totalDebit += $debit;
            $totalCredit += $credit;

            $rows[] = [
                'account_id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'type' => $a->type,
                'subtype' => $a->subtype, 'parent_id' => $a->parent_id, 'level' => $this->level($a),
                'debit' => $debit, 'credit' => $credit,
            ];
        }

        $data = $this->base('trial-balance', 'Trial Balance') + [
            'as_of' => $asOf->toDateString(),
            'rows' => $rows,
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'balanced' => $totalDebit === $totalCredit,
        ];

        if ($tree) {
            $data['tree'] = $this->trialBalanceTree($totals);
        }

        return $data;
    }

    private function trialBalanceTree(array $totals): array
    {
        $nodes = [];
        foreach ($this->accounts() as $a) {
            $t = $totals[$a->id] ?? ['debit' => 0, 'credit' => 0];
            $nodes[$a->id] = [
                'account_id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'type' => $a->type,
                'parent_id' => $a->parent_id, 'net' => $t['debit'] - $t['credit'], 'children' => [],
            ];
        }

        $roots = [];
        foreach ($nodes as $id => &$n) {
            if ($n['parent_id'] && isset($nodes[$n['parent_id']])) {
                $nodes[$n['parent_id']]['children'][] = &$n;
            } else {
                $roots[] = &$n;
            }
        }
        unset($n);

        $roll = function (array &$n) use (&$roll) {
            foreach ($n['children'] as &$child) {
                $roll($child);
                $n['net'] += $child['debit'] - $child['credit'];
            }
            unset($child);
            $n['debit'] = $n['net'] > 0 ? $n['net'] : 0;
            $n['credit'] = $n['net'] < 0 ? -$n['net'] : 0;
            unset($n['net']);
        };
        foreach ($roots as &$r) {
            $roll($r);
        }
        unset($r);

        return $roots;
    }

    // ------------------------------------------------------------------ balance sheet

    private const CURRENT_ASSET = ['cash', 'bank', 'accounts_receivable', 'other_current_asset'];

    private function liabilitySection(Account $a): string
    {
        $s = (string) $a->subtype;

        return (str_contains($s, 'loan') || str_contains($s, 'long')) ? 'long_term_liabilities' : 'current_liabilities';
    }

    private function sheetFor(Carbon $asOf): array
    {
        $fiscalStart = $this->fiscalStart($asOf);
        $all = $this->totals(null, $asOf->toDateString());
        $current = $this->totals($fiscalStart->toDateString(), $asOf->toDateString());

        $sections = [
            'current_assets' => [], 'fixed_assets' => [], 'current_liabilities' => [],
            'long_term_liabilities' => [], 'equity' => [],
        ];
        $earningsAll = 0;
        $earningsCurrent = 0;

        foreach ($this->accounts() as $a) {
            if ($a->subtype === 'group') {
                continue;
            }
            $t = $all[$a->id] ?? ['debit' => 0, 'credit' => 0];

            if ($a->type === 'income' || $a->type === 'expense') {
                $c = $current[$a->id] ?? ['debit' => 0, 'credit' => 0];
                // earnings = Σ(income credit−debit) − Σ(expense debit−credit) = Σ(credit−debit) over both types
                $earningsAll += $t['credit'] - $t['debit'];
                $earningsCurrent += $c['credit'] - $c['debit'];
                continue;
            }

            $balance = $this->normalBalance($a, $t);
            if ($balance === 0 && $t['debit'] === 0 && $t['credit'] === 0) {
                continue;
            }

            $row = ['key' => 'a'.$a->id, 'account_id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'balance' => $balance];

            if ($a->type === 'asset') {
                $sections[$a->subtype === 'fixed_asset' ? 'fixed_assets' : 'current_assets'][] = $row;
            } elseif ($a->type === 'liability') {
                $sections[$this->liabilitySection($a)][] = $row;
            } else {
                $sections['equity'][] = $row;
            }
        }

        $prior = $earningsAll - $earningsCurrent;
        $sections['equity'][] = ['key' => 'prior', 'account_id' => null, 'code' => '', 'name' => 'Retained earnings (prior years)', 'balance' => $prior];
        $sections['equity'][] = ['key' => 'current', 'account_id' => null, 'code' => '', 'name' => 'Current year earnings', 'balance' => $earningsCurrent];

        $sum = function (array $rows) {
            return array_sum(array_column($rows, 'balance'));
        };

        $totalAssets = $sum($sections['current_assets']) + $sum($sections['fixed_assets']);
        $totalLiabilities = $sum($sections['current_liabilities']) + $sum($sections['long_term_liabilities']);
        $totalEquity = $sum($sections['equity']);

        return [
            'sections' => $sections,
            'total_assets' => $totalAssets,
            'total_liabilities' => $totalLiabilities,
            'total_equity' => $totalEquity,
            'total_liabilities_and_equity' => $totalLiabilities + $totalEquity,
            'balanced' => $totalAssets === $totalLiabilities + $totalEquity,
            'fiscal_year_start' => $fiscalStart->toDateString(),
        ];
    }

    public function balanceSheet(Carbon $asOf, ?Carbon $compareAsOf = null): array
    {
        $sheet = $this->sheetFor($asOf);
        $data = $this->base('balance-sheet', 'Balance Sheet') + [
            'as_of' => $asOf->toDateString(),
            'compare_as_of' => $compareAsOf ? $compareAsOf->toDateString() : null,
        ] + $sheet;

        if ($compareAsOf) {
            $cmp = $this->sheetFor($compareAsOf);
            $data['compare'] = [
                'total_assets' => $cmp['total_assets'], 'total_liabilities' => $cmp['total_liabilities'],
                'total_equity' => $cmp['total_equity'],
                'total_liabilities_and_equity' => $cmp['total_liabilities_and_equity'],
            ];

            $lookup = [];
            foreach ($cmp['sections'] as $name => $rows) {
                foreach ($rows as $r) {
                    $lookup[$r['key']] = $r['balance'];
                }
            }

            foreach ($data['sections'] as $name => &$rows) {
                $seen = [];
                foreach ($rows as &$r) {
                    $r['compare_balance'] = $lookup[$r['key']] ?? 0;
                    $seen[$r['key']] = true;
                }
                unset($r);
                foreach ($cmp['sections'][$name] as $r) {
                    if (! isset($seen[$r['key']])) {
                        $r['compare_balance'] = $r['balance'];
                        $r['balance'] = 0;
                        $rows[] = $r;
                    }
                }
            }
            unset($rows);
        }

        return $data;
    }

    // ------------------------------------------------------------------ income statement

    private function incomeLines(Carbon $from, Carbon $to): array
    {
        $totals = $this->totals($from->toDateString(), $to->toDateString());
        $groups = [
            'operating_income' => [], 'other_income' => [], 'cost_of_goods' => [], 'operating_expenses' => [],
        ];

        foreach ($this->accounts() as $a) {
            if (! in_array($a->type, ['income', 'expense'], true) || $a->subtype === 'group') {
                continue;
            }
            $t = $totals[$a->id] ?? null;
            if (! $t || ($t['debit'] === 0 && $t['credit'] === 0)) {
                continue;
            }

            $row = [
                'key' => 'a'.$a->id, 'account_id' => $a->id, 'code' => $a->code, 'name' => $a->name,
                'amount' => $this->normalBalance($a, $t),
            ];

            if ($a->type === 'income') {
                $groups[in_array($a->subtype, ['sales', 'discounts'], true) ? 'operating_income' : 'other_income'][] = $row;
            } else {
                $groups[$a->subtype === 'cost_of_goods' ? 'cost_of_goods' : 'operating_expenses'][] = $row;
            }
        }

        return $groups;
    }

    private function incomeSummary(array $g): array
    {
        $s = function (array $rows) {
            return array_sum(array_column($rows, 'amount'));
        };

        $opInc = $s($g['operating_income']);
        $otherInc = $s($g['other_income']);
        $cogs = $s($g['cost_of_goods']);
        $opex = $s($g['operating_expenses']);

        return [
            'total_operating_income' => $opInc,
            'total_other_income' => $otherInc,
            'total_income' => $opInc + $otherInc,
            'total_cost_of_goods' => $cogs,
            'gross_profit' => $opInc - $cogs,
            'total_operating_expenses' => $opex,
            'total_expenses' => $cogs + $opex,
            'net_income' => $opInc + $otherInc - $cogs - $opex,
        ];
    }

    public function incomeStatement(Carbon $from, Carbon $to, ?array $compareRange = null): array
    {
        $groups = $this->incomeLines($from, $to);
        $summary = $this->incomeSummary($groups);

        $data = $this->base('income-statement', 'Income Statement') + [
            'from_date' => $from->toDateString(), 'to_date' => $to->toDateString(),
            'compare_from_date' => null, 'compare_to_date' => null,
            'sections' => $groups,
        ] + $summary;

        if ($compareRange) {
            [$cf, $ct] = $compareRange;
            $cg = $this->incomeLines($cf, $ct);
            $cs = $this->incomeSummary($cg);
            $data['compare_from_date'] = $cf->toDateString();
            $data['compare_to_date'] = $ct->toDateString();
            $data['compare'] = $cs;
            $data['compare_net_income'] = $cs['net_income'];

            $lookup = [];
            foreach ($cg as $rows) {
                foreach ($rows as $r) {
                    $lookup[$r['key']] = $r['amount'];
                }
            }
            foreach ($data['sections'] as $name => &$rows) {
                $seen = [];
                foreach ($rows as &$r) {
                    $r['compare_amount'] = $lookup[$r['key']] ?? 0;
                    $seen[$r['key']] = true;
                }
                unset($r);
                foreach ($cg[$name] as $r) {
                    if (! isset($seen[$r['key']])) {
                        $r['compare_amount'] = $r['amount'];
                        $r['amount'] = 0;
                        $rows[] = $r;
                    }
                }
            }
            unset($rows);
        }

        return $data;
    }

    // ------------------------------------------------------------------ cash flow (indirect)

    private function isCash(Account $a): bool
    {
        return in_array($a->subtype, ['cash', 'bank'], true) || ($a->type === 'asset' && $a->code === '1120');
    }

    public function cashFlow(Carbon $from, Carbon $to): array
    {
        $opening = $this->totals(null, $from->copy()->subDay()->toDateString());
        $closing = $this->totals(null, $to->toDateString());

        $net = function (array $t, int $id) {
            $r = $t[$id] ?? ['debit' => 0, 'credit' => 0];

            return $r['debit'] - $r['credit'];
        };

        $netIncome = 0;
        $depreciation = 0;
        $operating = [];
        $investing = [];
        $financing = [];
        $openingCash = 0;
        $closingCash = 0;
        $cashAccounts = [];

        foreach ($this->accounts() as $a) {
            if ($a->subtype === 'group') {
                continue;
            }
            $delta = $net($closing, $a->id) - $net($opening, $a->id);   // change in (debit − credit)

            if ($a->type === 'income' || $a->type === 'expense') {
                // period activity only (income/expense accounts are not cumulative for the statement)
                $period = $this->totals($from->toDateString(), $to->toDateString(), $a->id);
                $p = $period[$a->id] ?? ['debit' => 0, 'credit' => 0];
                $netIncome += $p['credit'] - $p['debit'];
                if ($a->type === 'expense' && stripos($a->name, 'depreciation') !== false) {
                    $depreciation += $p['debit'] - $p['credit'];
                }
                continue;
            }

            if ($this->isCash($a)) {
                $openingCash += $net($opening, $a->id);
                $closingCash += $net($closing, $a->id);
                $cashAccounts[] = ['account_id' => $a->id, 'code' => $a->code, 'name' => $a->name,
                    'opening_balance' => $net($opening, $a->id), 'closing_balance' => $net($closing, $a->id)];
                continue;
            }

            if ($delta === 0) {
                continue;
            }

            $line = ['account_id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'amount' => -$delta];

            if ($a->type === 'asset' && $a->subtype === 'fixed_asset') {
                $investing[] = $line;
            } elseif ($a->type === 'equity') {
                $financing[] = $line;
            } elseif ($a->type === 'liability' && $this->liabilitySection($a) === 'long_term_liabilities') {
                $financing[] = $line;
            } else {
                $operating[] = $line;
            }
        }

        // non-cash depreciation: add back in operating, take out of investing (it reduced fixed assets)
        if ($depreciation !== 0) {
            array_unshift($operating, ['account_id' => null, 'code' => '', 'name' => 'Depreciation (non-cash)', 'amount' => $depreciation]);
            $investing[] = ['account_id' => null, 'code' => '', 'name' => 'Depreciation charged to fixed assets (non-cash)', 'amount' => -$depreciation];
        }

        $sum = function (array $rows) {
            return array_sum(array_column($rows, 'amount'));
        };

        $netOperating = $netIncome + $sum($operating);
        $netInvesting = $sum($investing);
        $netFinancing = $sum($financing);
        $netChange = $netOperating + $netInvesting + $netFinancing;
        $statementClosing = $openingCash + $netChange;

        return $this->base('cash-flow', 'Cash Flow Statement') + [
            'from_date' => $from->toDateString(), 'to_date' => $to->toDateString(),
            'net_income' => $netIncome,
            'operating_adjustments' => $operating,
            'net_operating' => $netOperating,
            'investing' => $investing,
            'net_investing' => $netInvesting,
            'financing' => $financing,
            'net_financing' => $netFinancing,
            'net_change' => $netChange,
            'opening_cash' => $openingCash,
            'closing_cash' => $statementClosing,
            'ledger_closing_cash' => $closingCash,
            'check_difference' => $closingCash - $statementClosing,
            'balanced' => $closingCash === $statementClosing,
            'cash_accounts' => $cashAccounts,
        ];
    }

    // ------------------------------------------------------------------ general ledger

    public function generalLedger(Carbon $from, Carbon $to, ?int $accountId = null, ?int $customerId = null, int $page = 1, int $limit = 500): array
    {
        $limit = max(1, min($limit, 2000));
        $page = max(1, $page);

        $openingTotals = $this->totals(null, $from->copy()->subDay()->toDateString(), $accountId, $customerId);
        $periodTotals = $this->totals($from->toDateString(), $to->toDateString(), $accountId, $customerId);

        $activeIds = array_unique(array_merge(array_keys($openingTotals), array_keys($periodTotals)));
        if ($accountId) {
            $activeIds = [$accountId];
        }

        $inner = DB::table('journal_lines as jl')
            ->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.company_id', $this->companyId)
            ->where('je.status', 'posted')
            ->where('je.entry_date', '>=', $from->toDateString())
            ->where('je.entry_date', '<=', $to->toDateString())
            ->selectRaw('jl.id, jl.account_id, je.entry_date, je.number, je.memo as entry_memo, jl.memo as line_memo, '
                .'je.source_type, je.source_id, jl.customer_id, jl.debit, jl.credit, '
                .'ROW_NUMBER() OVER (PARTITION BY jl.account_id ORDER BY je.entry_date, je.id, jl.id) as rn');

        if ($accountId) {
            $inner->where('jl.account_id', $accountId);
        } elseif ($activeIds) {
            $inner->whereIn('jl.account_id', $activeIds);
        } else {
            $inner->whereRaw('1 = 0');
        }
        if ($customerId) {
            $inner->where('jl.customer_id', $customerId);
        }

        $sorted = DB::query()->fromSub($inner, 'x')
            ->selectRaw('x.*, SUM(x.debit - x.credit) OVER (PARTITION BY x.account_id ORDER BY x.rn) as cum_net')
            ->orderBy('x.account_id')->orderBy('x.rn');

        $total = DB::query()->fromSub($sorted, 'y')->count();
        $lines = DB::query()->fromSub($sorted, 'y')
            ->orderBy('y.account_id')->orderBy('y.rn')
            ->offset(($page - 1) * $limit)->limit($limit)->get();

        $accounts = [];
        foreach ($lines as $l) {
            $a = $this->accounts()[$l->account_id];
            if (! isset($accounts[$a->id])) {
                $ob = $this->normalBalance($a, $openingTotals[$a->id] ?? []);
                $accounts[$a->id] = [
                    'account_id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'type' => $a->type,
                    'opening_balance' => $ob, 'lines' => [], 'total_debit' => 0, 'total_credit' => 0,
                ];
            }
            $ob = $accounts[$a->id]['opening_balance'];
            $running = $this->isDebitNormal($a)
                ? $ob + (int) $l->cum_net
                : $ob - (int) $l->cum_net;

            $accounts[$a->id]['lines'][] = [
                'date' => $l->entry_date, 'number' => $l->number,
                'memo' => $l->line_memo ?: $l->entry_memo, 'source_type' => $l->source_type,
                'source_id' => $l->source_id, 'customer_id' => $l->customer_id,
                'debit' => (int) $l->debit, 'credit' => (int) $l->credit, 'running_balance' => $running,
            ];
            $accounts[$a->id]['total_debit'] += (int) $l->debit;
            $accounts[$a->id]['total_credit'] += (int) $l->credit;
        }

        // accounts with an opening balance but no lines in the range still appear (when not paginating deep)
        if ($page === 1 && ! $customerId) {
            foreach ($activeIds as $id) {
                if (! isset($accounts[$id]) && isset($this->accounts()[$id])) {
                    $a = $this->accounts()[$id];
                    $ob = $this->normalBalance($a, $openingTotals[$id] ?? []);
                    if ($ob !== 0) {
                        $accounts[$id] = ['account_id' => $a->id, 'code' => $a->code, 'name' => $a->name,
                            'type' => $a->type, 'opening_balance' => $ob, 'lines' => [], 'total_debit' => 0, 'total_credit' => 0];
                    }
                }
            }
        }

        // closing balance = opening + movement of the whole range (not just this page)
        foreach ($accounts as $id => &$acct) {
            $a = $this->accounts()[$id];
            $p = $periodTotals[$id] ?? ['debit' => 0, 'credit' => 0];
            $acct['period_debit'] = $p['debit'];
            $acct['period_credit'] = $p['credit'];
            $acct['closing_balance'] = $acct['opening_balance'] + $this->normalBalance($a, $p);
        }
        unset($acct);

        uasort($accounts, function ($x, $y) {
            return strcmp($x['code'], $y['code']);
        });

        return $this->base('general-ledger', 'General Ledger') + [
            'from_date' => $from->toDateString(), 'to_date' => $to->toDateString(),
            'account_id' => $accountId, 'customer_id' => $customerId,
            'page' => $page, 'limit' => $limit, 'total_lines' => $total,
            'has_more' => $page * $limit < $total,
            'accounts' => array_values($accounts),
        ];
    }

    // ------------------------------------------------------------------ AR aging

    public function arAging(Carbon $asOf, bool $detail = false): array
    {
        $outstanding = 'COALESCE(i.base_due_amount, i.due_amount)';
        // imported invoices may lack a due date: age them from the invoice date instead
        $days = DB::connection()->getDriverName() === 'sqlite'
            ? '(julianday(?) - julianday(COALESCE(i.due_date, i.invoice_date)))'
            : '(?::date - COALESCE(i.due_date, i.invoice_date))';

        $rows = DB::table('invoices as i')
            ->leftJoin('customers as c', 'c.id', '=', 'i.customer_id')
            ->where('i.company_id', $this->companyId)
            ->where('i.status', '<>', 'DRAFT')
            ->whereRaw($outstanding.' > 0')
            ->selectRaw("i.customer_id, COALESCE(c.name, 'Unknown customer') as customer_name, "
                ."SUM(CASE WHEN $days <= 30 THEN $outstanding ELSE 0 END) as bucket_0_30, "
                ."SUM(CASE WHEN $days BETWEEN 31 AND 60 THEN $outstanding ELSE 0 END) as bucket_31_60, "
                ."SUM(CASE WHEN $days BETWEEN 61 AND 90 THEN $outstanding ELSE 0 END) as bucket_61_90, "
                ."SUM(CASE WHEN $days > 90 THEN $outstanding ELSE 0 END) as bucket_90_plus, "
                ."SUM($outstanding) as total, COUNT(*) as invoice_count", [
                    $asOf->toDateString(), $asOf->toDateString(), $asOf->toDateString(), $asOf->toDateString(),
                ])
            ->groupBy('i.customer_id', 'c.name')
            ->orderBy('customer_name')
            ->get();

        $customers = [];
        $tot = ['bucket_0_30' => 0, 'bucket_31_60' => 0, 'bucket_61_90' => 0, 'bucket_90_plus' => 0, 'total' => 0];
        foreach ($rows as $r) {
            $row = [
                'customer_id' => $r->customer_id, 'customer_name' => $r->customer_name,
                'bucket_0_30' => (int) $r->bucket_0_30, 'bucket_31_60' => (int) $r->bucket_31_60,
                'bucket_61_90' => (int) $r->bucket_61_90, 'bucket_90_plus' => (int) $r->bucket_90_plus,
                'total' => (int) $r->total, 'invoice_count' => (int) $r->invoice_count,
                'imported_total' => 0,
            ];
            $customers[(int) $r->customer_id] = $row;
        }

        // Tally-imported party balances (journal based, no invoice documents): bill references aged from their due
        // date, the remainder ("on account", e.g. advances and un-referenced lines) counted as not yet due.
        $imported = ImportedPartyBalances::open($this->companyId, 'customer', $asOf->toDateString());
        $importedItems = [];
        if ($imported) {
            $names = DB::table('customers')->where('company_id', $this->companyId)->whereIn('id', array_keys($imported))->pluck('name', 'id');
            foreach ($imported as $customerId => $info) {
                $row = $customers[$customerId] ?? [
                    'customer_id' => $customerId, 'customer_name' => $names[$customerId] ?? 'Unknown customer',
                    'bucket_0_30' => 0, 'bucket_31_60' => 0, 'bucket_61_90' => 0, 'bucket_90_plus' => 0,
                    'total' => 0, 'invoice_count' => 0, 'imported_total' => 0,
                ];
                $add = function (int $amount, int $days) use (&$row) {
                    $bucket = $days <= 30 ? 'bucket_0_30' : ($days <= 60 ? 'bucket_31_60' : ($days <= 90 ? 'bucket_61_90' : 'bucket_90_plus'));
                    $row[$bucket] += $amount;
                    $row['total'] += $amount;
                    $row['imported_total'] += $amount;
                };
                foreach ($info['items'] as $item) {
                    $d = ImportedPartyBalances::daysPastDue($item['due_date'], $asOf->toDateString());
                    $add($item['amount'], $d);
                    $importedItems[] = $item + ['customer_id' => $customerId, 'customer_name' => $row['customer_name'], 'days_past_due' => max(0, $d)];
                }
                if ($info['on_account'] !== 0) {
                    $add($info['on_account'], 0);
                }
                $customers[$customerId] = $row;
            }
        }

        uasort($customers, function ($a, $b) {
            return strcmp((string) $a['customer_name'], (string) $b['customer_name']);
        });
        $customers = array_values($customers);
        foreach ($customers as $row) {
            foreach ($tot as $k => $_) {
                $tot[$k] += $row[$k];
            }
        }

        $arIds = $this->accounts()->filter(function ($a) {
            return $a->subtype === 'accounts_receivable';
        })->keys()->all();
        $ledgerAr = 0;
        $totals = $this->totals(null, $asOf->toDateString());
        foreach ($arIds as $id) {
            $ledgerAr += $this->normalBalance($this->accounts()[$id], $totals[$id] ?? []);
        }

        $data = $this->base('ar-aging', 'Accounts Receivable Aging') + [
            'as_of' => $asOf->toDateString(),
            'customers' => $customers,
            'totals' => $tot,
            'total' => $tot['total'],
            'ledger_ar_balance' => $ledgerAr,
            'difference' => $ledgerAr - $tot['total'],
            'reconciled' => $ledgerAr === $tot['total'],
            'note' => 'Outstanding amounts are the current invoice balances plus Tally-imported party balances (bill references aged from their due date; on-account amounts count as not yet due); buckets are days past the due date at the as-of date (not yet due counts in 0-30).',
        ];

        if ($detail) {
            $inv = DB::table('invoices as i')
                ->leftJoin('customers as c', 'c.id', '=', 'i.customer_id')
                ->where('i.company_id', $this->companyId)
                ->where('i.status', '<>', 'DRAFT')
                ->whereRaw($outstanding.' > 0')
                ->selectRaw("i.id, i.invoice_number, i.invoice_date, i.due_date, i.customer_id, c.name as customer_name, "
                    ."$outstanding as outstanding, ($days) as days_past_due", [$asOf->toDateString()])
                ->orderBy('c.name')->orderByRaw('COALESCE(i.due_date, i.invoice_date)')
                ->get();

            $data['invoices'] = $inv->map(function ($r) {
                return [
                    'invoice_id' => $r->id, 'invoice_number' => $r->invoice_number, 'invoice_date' => $r->invoice_date,
                    'due_date' => $r->due_date ?: $r->invoice_date, 'customer_id' => $r->customer_id, 'customer_name' => $r->customer_name,
                    'outstanding' => (int) $r->outstanding, 'days_past_due' => (int) $r->days_past_due,
                ];
            })->all();
            $data['imported_items'] = $importedItems;
        }

        return $data;
    }

    // ------------------------------------------------------------------ CSV

    /** Flatten a report array to CSV rows (header row first). */
    public function csvRows(array $r): array
    {
        $m = function ($v) {
            return number_format(((int) $v) / 100, (int) $this->currency()->precision, '.', '');
        };
        $out = [[$r['company'], $r['title']]];

        switch ($r['report']) {
            case 'trial-balance':
                $out[] = ['As of', $r['as_of']];
                $out[] = ['Code', 'Account', 'Type', 'Debit', 'Credit'];
                foreach ($r['rows'] as $x) {
                    $out[] = [$x['code'], $x['name'], $x['type'], $m($x['debit']), $m($x['credit'])];
                }
                $out[] = ['', 'Total', '', $m($r['total_debit']), $m($r['total_credit'])];
                break;

            case 'balance-sheet':
                $out[] = ['As of', $r['as_of']];
                $cmp = ! empty($r['compare_as_of']);
                $out[] = array_merge(['Section', 'Code', 'Account', $r['as_of']], $cmp ? [$r['compare_as_of']] : []);
                foreach ($r['sections'] as $name => $rows) {
                    foreach ($rows as $x) {
                        $out[] = array_merge([$name, $x['code'], $x['name'], $m($x['balance'])], $cmp ? [$m($x['compare_balance'] ?? 0)] : []);
                    }
                }
                $out[] = ['', '', 'Total assets', $m($r['total_assets'])];
                $out[] = ['', '', 'Total liabilities', $m($r['total_liabilities'])];
                $out[] = ['', '', 'Total equity', $m($r['total_equity'])];
                $out[] = ['', '', 'Total liabilities and equity', $m($r['total_liabilities_and_equity'])];
                break;

            case 'income-statement':
                $out[] = ['Period', $r['from_date'], $r['to_date']];
                $cmp = ! empty($r['compare_from_date']);
                $out[] = array_merge(['Section', 'Code', 'Account', 'Amount'], $cmp ? ['Compare'] : []);
                foreach ($r['sections'] as $name => $rows) {
                    foreach ($rows as $x) {
                        $out[] = array_merge([$name, $x['code'], $x['name'], $m($x['amount'])], $cmp ? [$m($x['compare_amount'] ?? 0)] : []);
                    }
                }
                foreach (['total_income' => 'Total income', 'total_cost_of_goods' => 'Cost of goods sold', 'gross_profit' => 'Gross profit',
                    'total_operating_expenses' => 'Operating expenses', 'total_expenses' => 'Total expenses', 'net_income' => 'Net income'] as $k => $label) {
                    $out[] = array_merge(['', '', $label, $m($r[$k])], $cmp ? [$m($r['compare'][$k] ?? 0)] : []);
                }
                break;

            case 'cash-flow':
                $out[] = ['Period', $r['from_date'], $r['to_date']];
                $out[] = ['Section', 'Account', 'Amount'];
                $out[] = ['Operating', 'Net income', $m($r['net_income'])];
                foreach ($r['operating_adjustments'] as $x) {
                    $out[] = ['Operating', $x['name'], $m($x['amount'])];
                }
                $out[] = ['Operating', 'Net cash from operating activities', $m($r['net_operating'])];
                foreach ($r['investing'] as $x) {
                    $out[] = ['Investing', $x['name'], $m($x['amount'])];
                }
                $out[] = ['Investing', 'Net cash from investing activities', $m($r['net_investing'])];
                foreach ($r['financing'] as $x) {
                    $out[] = ['Financing', $x['name'], $m($x['amount'])];
                }
                $out[] = ['Financing', 'Net cash from financing activities', $m($r['net_financing'])];
                $out[] = ['', 'Net change in cash', $m($r['net_change'])];
                $out[] = ['', 'Opening cash', $m($r['opening_cash'])];
                $out[] = ['', 'Closing cash', $m($r['closing_cash'])];
                $out[] = ['', 'Closing cash per ledger', $m($r['ledger_closing_cash'])];
                $out[] = ['', 'Difference', $m($r['check_difference'])];
                break;

            case 'general-ledger':
                $out[] = ['Period', $r['from_date'], $r['to_date']];
                $out[] = ['Account', 'Date', 'Entry', 'Memo', 'Debit', 'Credit', 'Balance'];
                foreach ($r['accounts'] as $a) {
                    $out[] = [$a['code'].' '.$a['name'], '', '', 'Opening balance', '', '', $m($a['opening_balance'])];
                    foreach ($a['lines'] as $l) {
                        $out[] = [$a['code'].' '.$a['name'], $l['date'], $l['number'], $l['memo'], $m($l['debit']), $m($l['credit']), $m($l['running_balance'])];
                    }
                    $out[] = [$a['code'].' '.$a['name'], '', '', 'Closing balance', $m($a['period_debit'] ?? 0), $m($a['period_credit'] ?? 0), $m($a['closing_balance'] ?? 0)];
                }
                break;

            case 'ar-aging':
                $out[] = ['As of', $r['as_of']];
                $out[] = ['Customer', '0-30', '31-60', '61-90', '90+', 'Total'];
                foreach ($r['customers'] as $x) {
                    $out[] = [$x['customer_name'], $m($x['bucket_0_30']), $m($x['bucket_31_60']), $m($x['bucket_61_90']), $m($x['bucket_90_plus']), $m($x['total'])];
                }
                $t = $r['totals'];
                $out[] = ['Total', $m($t['bucket_0_30']), $m($t['bucket_31_60']), $m($t['bucket_61_90']), $m($t['bucket_90_plus']), $m($t['total'])];
                $out[] = ['Ledger AR balance', '', '', '', '', $m($r['ledger_ar_balance'])];
                $out[] = ['Difference', '', '', '', '', $m($r['difference'])];
                if (! empty($r['invoices'])) {
                    $out[] = [];
                    $out[] = ['Invoice', 'Customer', 'Due date', 'Days past due', 'Outstanding'];
                    foreach ($r['invoices'] as $x) {
                        $out[] = [$x['invoice_number'], $x['customer_name'], $x['due_date'], $x['days_past_due'], $m($x['outstanding'])];
                    }
                }
                break;
        }

        return $out;
    }
}
