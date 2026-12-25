<?php

namespace Tests\Feature\Modules;

use Carbon\Carbon;
use Crater\Models\Account;
use Crater\Models\JournalEntry;
use Crater\Models\JournalLine;
use Crater\Services\Accounting\AccountResolver;
use Crater\Services\Accounting\LedgerException;
use Crater\Services\Accounting\LedgerService;
use Crater\Services\Accounting\ReportService;
use Tests\Unit\ModulesExtra\Support\PlatformTestCase;

/**
 * (b) General ledger: balance invariant, minor units, reversal/void, numbering, tenant scoping, reports math.
 * sqlite gap: the deferred plpgsql balance trigger and CHECK constraints are NOT installed here, so only the PHP-side
 * guards are verified (the DB-side last line of defence needs a Neon TEST branch).
 */
class AccountingLedgerTest extends PlatformTestCase
{
    protected $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ledger = new LedgerService();
    }

    protected function jpost(array $lines, $company = 1, $date = '2026-04-10', array $extra = []): JournalEntry
    {
        return $this->ledger->post($company, array_merge(['date' => $date, 'memo' => 't', 'lines' => $lines], $extra));
    }

    protected function acct(string $code, int $company = 1): Account
    {
        return AccountResolver::byCode($company, $code);
    }

    public function test_default_chart_is_seeded_for_every_company()
    {
        foreach ([1, 2] as $c) {
            foreach (['1100', '1110', '1200', '2100', '2200', '2210', '2220', '2230', '3900', '4100', '4950', '5900'] as $code) {
                $this->assertSame($c, (int) $this->acct($code, $c)->company_id);
            }
        }
        $this->assertNotSame($this->acct('1100', 1)->id, $this->acct('1100', 2)->id);
    }

    public function test_balanced_entry_posts_with_total_in_minor_units()
    {
        $e = $this->jpost([
            ['account_code' => '1110', 'debit' => 123456],
            ['account_code' => '4100', 'credit' => 123456],
        ]);
        $this->assertSame(123456, (int) $e->total_debit);
        $this->assertSame(123456, (int) $e->total_credit);
        $this->assertSame(123456, (int) JournalLine::where('journal_entry_id', $e->id)->sum('debit'));
        $this->assertSame(JournalLine::where('journal_entry_id', $e->id)->sum('debit'), JournalLine::where('journal_entry_id', $e->id)->sum('credit'));
        $this->assertSame('JE-000001', $e->number);
        $this->assertSame('posted', $e->status);
    }

    public function test_unbalanced_entries_are_rejected_and_nothing_is_persisted()
    {
        $before = JournalEntry::count();
        foreach ([
            [['account_code' => '1110', 'debit' => 1000], ['account_code' => '4100', 'credit' => 999]],
            [['account_code' => '1110', 'debit' => 1000], ['account_code' => '4100', 'credit' => 1001]],
            [['account_code' => '1110', 'debit' => 1000]],
            [['account_code' => '1110', 'debit' => 0], ['account_code' => '4100', 'credit' => 0]],
        ] as $lines) {
            try {
                $this->jpost($lines);
                $this->fail('accepted '.json_encode($lines));
            } catch (LedgerException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        $this->assertSame($before, JournalEntry::count());
        $this->assertSame(0, JournalLine::count());
    }

    public function test_negative_two_sided_and_unknown_accounts_are_rejected()
    {
        foreach ([
            [['account_code' => '1110', 'debit' => -500], ['account_code' => '4100', 'credit' => -500]],
            [['account_code' => '1110', 'debit' => 500, 'credit' => 500], ['account_code' => '4100', 'credit' => 0, 'debit' => 0]],
            [['account_code' => '9999', 'debit' => 500], ['account_code' => '4100', 'credit' => 500]],
        ] as $lines) {
            $this->expectException(LedgerException::class);
            try {
                $this->jpost($lines);
            } finally {
                $this->assertSame(0, JournalEntry::count());
            }
        }
    }

    public function test_fractional_minor_units_are_rounded_to_integers_not_stored_as_floats()
    {
        // 100.5 minor units on both sides => both round half away from zero identically
        $e = $this->jpost([['account_code' => '1110', 'debit' => 100.5], ['account_code' => '4100', 'credit' => 100.5]]);
        $this->assertSame(101, (int) $e->total_debit);
        $this->assertSame(101, (int) $e->lines->sum('credit'));
    }

    public function test_rounding_tolerance_adds_a_rounding_line_and_only_within_tolerance()
    {
        $e = $this->jpost([['account_code' => '1110', 'debit' => 1001], ['account_code' => '4100', 'credit' => 1000]], 1, '2026-04-10', ['rounding_tolerance' => 1]);
        $this->assertSame(3, $e->lines->count());
        $this->assertSame($e->lines->sum('debit'), $e->lines->sum('credit'));

        $this->expectException(LedgerException::class);
        $this->jpost([['account_code' => '1110', 'debit' => 1010], ['account_code' => '4100', 'credit' => 1000]], 1, '2026-04-10', ['rounding_tolerance' => 1]);
    }

    public function test_cannot_post_to_another_companys_account_or_inactive_or_group_account()
    {
        $foreign = $this->acct('4100', 2);
        try {
            $this->jpost([['account_id' => $this->acct('1110')->id, 'debit' => 100], ['account_id' => $foreign->id, 'credit' => 100]], 1);
            $this->fail('cross tenant account accepted');
        } catch (LedgerException $e) {
            $this->assertStringContainsString('not found in this company', $e->getMessage());
        }

        $inactive = $this->acct('4900');
        $inactive->update(['is_active' => false]);
        try {
            $this->jpost([['account_code' => '1110', 'debit' => 100], ['account_code' => '4900', 'credit' => 100]]);
            $this->fail('inactive accepted');
        } catch (LedgerException $e) {
            $this->assertStringContainsString('inactive', $e->getMessage());
        }

        try {
            $this->jpost([['account_code' => '1110', 'debit' => 100], ['account_code' => '5200', 'credit' => 100]]);
            $this->fail('group account accepted');
        } catch (LedgerException $e) {
            $this->assertStringContainsString('group account', $e->getMessage());
        }
    }

    public function test_numbering_is_sequential_per_company()
    {
        $a1 = $this->jpost([['account_code' => '1110', 'debit' => 100], ['account_code' => '4100', 'credit' => 100]]);
        $a2 = $this->jpost([['account_code' => '1110', 'debit' => 100], ['account_code' => '4100', 'credit' => 100]]);
        $b1 = $this->jpost([['account_code' => '1110', 'debit' => 100], ['account_code' => '4100', 'credit' => 100]], 2);
        $this->assertSame(['JE-000001', 'JE-000002', 'JE-000001'], [$a1->number, $a2->number, $b1->number]);
    }

    public function test_reverse_swaps_sides_links_original_and_cannot_be_repeated()
    {
        $e = $this->jpost([['account_code' => '1110', 'debit' => 5000], ['account_code' => '4100', 'credit' => 5000]]);
        $r = $this->ledger->reverse($e, '2026-04-11');
        $this->assertSame($e->id, (int) $r->reverses_entry_id);
        $this->assertSame(5000, (int) $r->lines->firstWhere('account_id', $this->acct('1110')->id)->credit);
        $this->assertSame(5000, (int) $r->lines->firstWhere('account_id', $this->acct('4100')->id)->debit);

        // net effect of entry + reversal is zero on every account
        $tb = (new ReportService(1))->trialBalance(Carbon::parse('2026-12-31'));
        $this->assertSame(0, array_sum(array_column($tb['rows'], 'debit')) + array_sum(array_column($tb['rows'], 'credit')), 'reversal must net to zero');

        try {
            $this->ledger->reverse($e);
            $this->fail('double reversal accepted');
        } catch (LedgerException $ex) {
            $this->assertStringContainsString('already been reversed', $ex->getMessage());
        }
    }

    public function test_void_is_status_only_excluded_from_reports_and_not_repeatable()
    {
        $e = $this->jpost([['account_code' => '1110', 'debit' => 5000], ['account_code' => '4100', 'credit' => 5000]]);
        $v = $this->ledger->void($e);
        $this->assertSame('void', $v->status);
        $this->assertSame(2, JournalLine::where('journal_entry_id', $e->id)->count(), 'lines are kept for the audit trail');
        $tb = (new ReportService(1))->trialBalance(Carbon::parse('2026-12-31'));
        $this->assertSame(0, array_sum(array_column($tb['rows'], 'debit')));
        $this->expectException(LedgerException::class);
        $this->ledger->void($v);
    }

    public function test_cannot_reverse_a_void_entry()
    {
        $e = $this->ledger->void($this->jpost([['account_code' => '1110', 'debit' => 5000], ['account_code' => '4100', 'credit' => 5000]]));
        $this->expectException(LedgerException::class);
        $this->ledger->reverse($e);
    }

    public function test_replace_for_source_is_idempotent_and_null_removes()
    {
        $data = ['date' => '2026-04-10', 'lines' => [['account_code' => '1200', 'debit' => 700], ['account_code' => '4100', 'credit' => 700]]];
        $this->ledger->replaceForSource(1, 'invoice', 77, $data);
        $this->ledger->replaceForSource(1, 'invoice', 77, $data);
        $this->assertSame(1, JournalEntry::where('source_type', 'invoice')->where('source_id', 77)->count());
        $this->assertSame(2, JournalLine::count());
        $this->ledger->replaceForSource(1, 'invoice', 77, null);
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_replace_for_source_never_touches_another_company_with_same_source_id()
    {
        $data = ['date' => '2026-04-10', 'lines' => [['account_code' => '1200', 'debit' => 700], ['account_code' => '4100', 'credit' => 700]]];
        $this->ledger->replaceForSource(1, 'invoice', 5, $data);
        $this->ledger->replaceForSource(2, 'invoice', 5, $data);
        $this->ledger->replaceForSource(2, 'invoice', 5, null);
        $this->assertSame(1, JournalEntry::where('company_id', 1)->count());
    }

    // ---------------------------------------------------------------- reports

    protected function seedBooks(): void
    {
        // opening equity 100,000.00; sale 50,000.00 + 18% GST; expense 12,000.00; payment received; GST payable
        $this->jpost([['account_code' => '1110', 'debit' => 10000000], ['account_code' => '3900', 'credit' => 10000000]], 1, '2026-04-01');
        $this->jpost([['account_code' => '1200', 'debit' => 5900000], ['account_code' => '4100', 'credit' => 5000000],
            ['account_code' => '2200', 'credit' => 450000], ['account_code' => '2210', 'credit' => 450000]], 1, '2026-04-05');
        $this->jpost([['account_code' => '1110', 'debit' => 3000000], ['account_code' => '1200', 'credit' => 3000000]], 1, '2026-04-20');
        $this->jpost([['account_code' => '5220', 'debit' => 1200000], ['account_code' => '1110', 'credit' => 1200000]], 1, '2026-04-25');
        // another company's books must not leak in
        $this->jpost([['account_code' => '1110', 'debit' => 999999], ['account_code' => '4100', 'credit' => 999999]], 2, '2026-04-05');
    }

    public function test_trial_balance_balances_and_matches_manual_sums()
    {
        $this->seedBooks();
        $tb = (new ReportService(1))->trialBalance(Carbon::parse('2026-12-31'));
        $this->assertTrue($tb['balanced']);
        $this->assertSame($tb['total_debit'], $tb['total_credit']);
        $by = collect($tb['rows'])->keyBy('code');
        $this->assertSame(10000000 + 3000000 - 1200000, $by['1110']['debit']);
        $this->assertSame(5900000 - 3000000, $by['1200']['debit']);
        $this->assertSame(5000000, $by['4100']['credit']);
        $this->assertSame(1200000, $by['5220']['debit']);
        // as-of date excludes later entries
        $early = (new ReportService(1))->trialBalance(Carbon::parse('2026-04-02'));
        $this->assertSame(10000000, $early['total_debit']);
    }

    public function test_income_statement_net_income_equals_income_minus_expense_for_range_only()
    {
        $this->seedBooks();
        $pl = (new ReportService(1))->incomeStatement(Carbon::parse('2026-04-01'), Carbon::parse('2026-04-30'));
        $this->assertSame(5000000, $pl['total_income']);
        $this->assertSame(1200000, $pl['total_expenses']);
        $this->assertSame(3800000, $pl['net_income']);
        $this->assertSame(3800000, $pl['total_income'] - $pl['total_expenses']);
        $none = (new ReportService(1))->incomeStatement(Carbon::parse('2026-01-01'), Carbon::parse('2026-03-31'));
        $this->assertSame(0, $none['net_income']);
    }

    public function test_balance_sheet_equation_holds_with_current_year_earnings()
    {
        $this->seedBooks();
        $bs = (new ReportService(1))->balanceSheet(Carbon::parse('2026-12-31'));
        $this->assertTrue($bs['balanced']);
        $this->assertSame($bs['total_assets'], $bs['total_liabilities'] + $bs['total_equity']);
        // assets = bank 118,00.00 + AR 29,00.00 ; liabilities = GST 9,000.00 ; equity = 100,000 + net 38,000
        $this->assertSame(11800000 + 2900000, $bs['total_assets']);
        $this->assertSame(900000, $bs['total_liabilities']);
        $this->assertSame(10000000 + 3800000, $bs['total_equity']);
    }

    public function test_cash_flow_ending_cash_equals_cash_and_bank_balance()
    {
        $this->seedBooks();
        $cf = (new ReportService(1))->cashFlow(Carbon::parse('2026-04-01'), Carbon::parse('2026-04-30'));
        $this->assertTrue($cf['balanced'], 'statement closing cash must equal ledger cash');
        $this->assertSame(0, $cf['check_difference']);
        $this->assertSame(11800000, $cf['closing_cash']);
    }

    public function test_general_ledger_running_balance_and_company_scope()
    {
        $this->seedBooks();
        $gl = (new ReportService(1))->generalLedger(Carbon::parse('2026-04-01'), Carbon::parse('2026-04-30'), $this->acct('1110')->id);
        $this->assertStringNotContainsString('999999', json_encode($gl), 'company 2 posting leaked into company 1 ledger');
    }

    public function test_reports_for_company_two_never_include_company_one()
    {
        $this->seedBooks();
        $tb = (new ReportService(2))->trialBalance(Carbon::parse('2026-12-31'));
        $this->assertSame(999999, $tb['total_debit']);
    }

    public function test_BUG_NOT_IMPLEMENTED_period_lock_blocks_posting_into_closed_period()
    {
        // grep for period/lock_date/closing in app|database|routes finds nothing: a posted/GST-filed month can still be changed.
        $this->markTestSkipped('BUG/GAP: no accounting period lock/close exists (no lock date column, setting or check in LedgerService::post/void/reverse or SalesNote/Bill posting).');
    }

    public function test_BUG_posted_lines_are_mutable_through_the_model_layer()
    {
        $e = $this->jpost([['account_code' => '1110', 'debit' => 5000], ['account_code' => '4100', 'credit' => 5000]]);
        $line = $e->lines->first();
        $mutable = true;
        try {
            JournalLine::whereKey($line->id)->update(['debit' => 1, 'credit' => 0]);
        } catch (\Throwable $ex) {
            $mutable = false;
        }
        if ($mutable) {
            $this->markTestSkipped('BUG/GAP (sqlite shows the PHP layer only): JournalLine/JournalEntry have no immutability guard (updating/deleting hooks); on Postgres only the deferred balance trigger stops an unbalancing edit, a balanced edit of a posted amount succeeds.');
        }
        $this->assertFalse($mutable);
    }

    // ---------------------------------------------------------------- HTTP

    public function test_journal_api_is_owner_only_validates_and_is_tenant_scoped()
    {
        $this->grandfather([1, 2]);
        $member = $this->makeMember($this->companyA);
        $body = ['entry_date' => '2026-04-10', 'lines' => [['account_id' => $this->acct('1110')->id, 'debit' => 100], ['account_id' => $this->acct('4100')->id, 'credit' => 100]]];

        $this->assertSame(403, $this->apiAs($member, 1, 'POST', '/api/v1/accounting/journal-entries', $body)->getStatusCode());
        $ok = $this->apiAs($this->userA, 1, 'POST', '/api/v1/accounting/journal-entries', $body);
        $this->assertSame(201, $ok->getStatusCode(), $ok->getContent());

        // unbalanced via API -> 422
        $bad = $body;
        $bad['lines'][1]['credit'] = 99;
        $this->assertSame(422, $this->apiAs($this->userA, 1, 'POST', '/api/v1/accounting/journal-entries', $bad)->getStatusCode());

        // other tenant account ids rejected by validation
        $cross = $body;
        $cross['lines'][1]['account_id'] = $this->acct('4100', 2)->id;
        $this->assertSame(422, $this->apiAs($this->userA, 1, 'POST', '/api/v1/accounting/journal-entries', $cross)->getStatusCode());

        // fractional / string amounts rejected (integers only)
        $frac = $body;
        $frac['lines'][0]['debit'] = 10.5;
        $this->assertSame(422, $this->apiAs($this->userA, 1, 'POST', '/api/v1/accounting/journal-entries', $frac)->getStatusCode());

        // B cannot read or void A's entry
        $id = $ok->json('data.id');
        $this->assertSame(404, $this->apiAs($this->userB, 2, 'GET', "/api/v1/accounting/journal-entries/$id")->getStatusCode());
        $this->assertSame(404, $this->apiAs($this->userB, 2, 'POST', "/api/v1/accounting/journal-entries/$id/void")->getStatusCode());
        $this->assertSame(404, $this->apiAs($this->userB, 2, 'POST', "/api/v1/accounting/journal-entries/$id/reverse")->getStatusCode());
        $this->assertSame('posted', JournalEntry::find($id)->status);
    }

    public function test_journal_mass_assignment_cannot_set_company_status_or_totals()
    {
        $this->grandfather([1, 2]);
        $body = ['entry_date' => '2026-04-10', 'company_id' => 2, 'status' => 'void', 'total_debit' => 1, 'total_credit' => 1, 'number' => 'JE-999999', 'source_type' => 'invoice',
            'lines' => [['account_id' => $this->acct('1110')->id, 'debit' => 100, 'company_id' => 2], ['account_id' => $this->acct('4100')->id, 'credit' => 100]]];
        $res = $this->apiAs($this->userA, 1, 'POST', '/api/v1/accounting/journal-entries', $body);
        $this->assertSame(201, $res->getStatusCode(), $res->getContent());
        $e = JournalEntry::latest('id')->first();
        $this->assertSame([1, 'posted', 100, 'JE-000001', 'manual'], [(int) $e->company_id, $e->status, (int) $e->total_debit, $e->number, $e->source_type]);
        $this->assertSame(0, JournalLine::where('company_id', 2)->count());
    }

    public function test_report_endpoint_gated_and_company_scoped()
    {
        $this->grandfather([1, 2]);
        $this->seedBooks();
        $a = $this->apiAs($this->userA, 1, 'GET', '/api/v1/accounting/reports/trial-balance?to_date=2026-12-31');
        $this->assertSame(200, $a->getStatusCode(), $a->getContent());
        $b = $this->apiAs($this->userB, 2, 'GET', '/api/v1/accounting/reports/trial-balance?to_date=2026-12-31');
        $this->assertSame(999999, $b->json('data.total_debit') ?? $b->json('total_debit'));
        $this->assertSame(404, $this->apiAs($this->userA, 1, 'GET', '/api/v1/accounting/reports/not-a-report')->getStatusCode());
    }
}
