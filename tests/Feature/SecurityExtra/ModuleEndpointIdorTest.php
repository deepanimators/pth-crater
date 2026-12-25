<?php

namespace Tests\Feature\SecurityExtra;

use Crater\Models\BankTransaction;
use Crater\Models\CategorizationRule;
use Crater\Models\Customer;
use Crater\Models\Expense;
use Crater\Models\SalesNote;
use Crater\Services\Accounting\AccountResolver;
use Crater\Services\Accounting\BankAccountService;
use Crater\Services\Accounting\BankImportService;
use Crater\Services\Accounting\LedgerService;
use Crater\Services\Purchases\BillService;
use Crater\Services\Purchases\VendorEstimateService;
use Crater\Services\Purchases\VendorService;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Unit\ModulesExtra\Support\PlatformTestCase;

/**
 * (g) Tenant isolation (IDOR) for EVERY route of the accounting/banking/purchases/audit-log modules.
 * Company 1 owns one record of each type, tagged with a marker; the owner of company 2 (grandfathered here so that the licence gate does
 * not mask the check) calls every route with company 1's ids, with both company headers. 2xx on a route bound to a record of company 1,
 * a marker in any body, or a changed company 1 record = leak. Seeds on sqlite :memory: (see PgShimConnection for the gaps).
 */
class ModuleEndpointIdorTest extends PlatformTestCase
{
    const MARK = 'TENANT-A-SECRET-MARKER';

    protected function seedCompanyA(): array
    {
        $r = [];
        $acct = AccountResolver::byCode(1, '1110');
        $r['account'] = \Crater\Models\Account::create(['company_id' => 1, 'code' => '5999', 'name' => self::MARK.' acct', 'type' => 'expense', 'subtype' => 'operating_expense', 'is_active' => true]);
        $r['journal_entry'] = (new LedgerService())->post(1, ['date' => '2026-04-10', 'memo' => self::MARK, 'lines' => [['account_id' => $acct->id, 'debit' => 100], ['account_id' => $r['account']->id, 'credit' => 100]]]);
        $r['bank_account'] = app(BankAccountService::class)->create(1, ['name' => self::MARK.' bank']);
        app(BankImportService::class)->import($r['bank_account'], [['date' => '2026-04-01', 'description' => self::MARK.' txn', 'amount' => '5.00']], 'csv', 1, false);
        $r['bank_transaction'] = BankTransaction::first();
        $r['rule'] = CategorizationRule::create(['company_id' => 1, 'name' => self::MARK, 'match_type' => 'contains', 'pattern' => 'zzz', 'direction' => 'any', 'account_id' => $acct->id, 'priority' => 5, 'is_active' => true]);
        $r['vendor'] = app(VendorService::class)->create(1, 1, ['name' => self::MARK.' vendor']);
        $r['bill'] = app(BillService::class)->receive(app(BillService::class)->create(1, 1, ['vendor_id' => $r['vendor']->id, 'bill_date' => '2026-04-10', 'notes' => self::MARK, 'items' => [['name' => 'x', 'quantity' => 1, 'price' => 1000]]]));
        $r['bill_payment'] = app(BillService::class)->createPayment(1, 1, $r['bill'], ['amount' => 100, 'notes' => self::MARK]);
        $r['vendor_estimate'] = app(VendorEstimateService::class)->create(1, 1, ['vendor_id' => $r['vendor']->id, 'estimate_date' => '2026-04-01', 'notes' => self::MARK, 'items' => [['name' => 'x', 'quantity' => 1, 'price' => 100]]]);
        $cust = Customer::factory()->create(['company_id' => 1, 'name' => self::MARK.' customer']);
        $r['expense'] = Expense::factory()->create(['company_id' => 1, 'notes' => self::MARK]);
        $r['sales_note'] = SalesNote::create(['company_id' => 1, 'customer_id' => $cust->id, 'note_type' => 'CREDIT', 'note_number' => 'CN-1', 'note_date' => '2026-04-01', 'reason' => self::MARK, 'total' => 100, 'balance' => 100, 'unique_hash' => 'h1']);
        \DB::table('credit_settlements')->get(); // table exists; rows need invoices, skip (route bound with an unknown id)
        \Crater\Services\Audit\AuditService::event('created', 1, 'Customer', $cust->id, self::MARK, null, ['n' => 1]);
        $r['audit_log'] = \Crater\Models\AuditLog::where('company_id', 1)->first();
        \Crater\Services\Accounting\PostingQueue::flush(); // post the expense now so it does not happen mid-matrix

        return $r;
    }

    protected function company1Counts(): array
    {
        $out = [];
        foreach (['vendors', 'bills', 'bill_payments', 'vendor_estimates', 'journal_entries', 'journal_lines', 'accounts', 'bank_accounts', 'bank_transactions', 'categorization_rules', 'sales_notes', 'credit_settlements', 'audit_logs'] as $t) {
            $out[$t] = \DB::table($t)->where('company_id', 1)->count();
        }

        return $out;
    }

    protected function company1Rows(): int
    {
        return array_sum($this->company1Counts());
    }

    protected function fill($route, array $records): array
    {
        $uri = $route->uri();
        $bound = false;
        foreach ($route->parameterNames() as $name) {
            $rec = $records[Str::snake($name)] ?? ($name === 'id' ? ($records['audit_log'] ?? null) : null);
            if ($name === 'type') {
                $value = 'Customer';
            } else {
                $value = $rec ? $rec->id : 999999;
            }
            $bound = $bound || ($rec && $name !== 'type' && ! Str::contains($uri, '/for/'));
            $uri = preg_replace('/\{'.preg_quote($name, '/').'\??(:[a-z_]+)?\}/', (string) $value, $uri);
        }

        return [$uri, $bound];
    }

    public function test_company_b_owner_cannot_touch_any_company_a_record_through_any_module_route()
    {
        $this->grandfather([1, 2]);
        $records = $this->seedCompanyA();
        $snapshot = $this->company1Counts();

        $leaks = [];
        $created = [];
        $serverErrors = [];
        $checked = 0;
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! preg_match('#^api/v1/(accounting|purchases|audit-logs)#', $uri) || Str::contains($uri, 'plaid/webhook')) {
                continue;
            }
            [$filled, $bound] = $this->fill($route, $records);
            foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                foreach ([1, 2] as $header) {
                    $body = in_array($method, ['POST', 'PUT', 'PATCH'], true) ? ['name' => 'HACK', 'notes' => 'HACK', 'memo' => 'HACK', 'pattern' => 'HACK', 'amount' => 1, 'account_id' => $records['account']->id] : [];
                    $before = $this->company1Rows();
                    $res = $this->apiAs($this->userB, $header, $method, '/'.$filled, $body);
                    if ($before !== $this->company1Rows()) {
                        $created[] = "$method /$filled (header $header) -> ".$res->getStatusCode().' '.substr($res->getContent(), 0, 120);
                    }
                    $status = $res->getStatusCode();
                    $checked++;
                    $text = $res->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $res->streamedContent() : (string) $res->getContent();
                    $tag = "$method /$filled (header $header) -> $status";
                    if ($status >= 500 && $status !== 501) {
                        $serverErrors[] = $tag;
                    }
                    if (strpos($text, self::MARK) !== false) {
                        $leaks[] = "$tag [marker in body]";
                    }
                    if ($bound && $status >= 200 && $status < 300 && $method === 'GET') {
                        $leaks[] = "$tag [2xx on bound GET]";
                    }
                }
            }
        }

        fwrite(STDERR, "\n[module idor matrix] requests: $checked, 5xx: ".count($serverErrors).($serverErrors ? "\n".implode("\n", array_slice($serverErrors, 0, 15)) : '')."\n");
        $this->assertGreaterThan(80, $checked);
        // known low-severity bug (BankingTest::test_BUG_bank_account_store_with_foreign_ledger_account_id...): foreign account_id -> 500 instead of 422
        $unexpected = array_values(array_filter($serverErrors, function ($e) {
            return ! preg_match('#^POST /api/v1/accounting/bank-accounts \(header#', $e);
        }));
        $this->assertSame([], $unexpected, "unexpected 5xx:\n".implode("\n", $unexpected));
        fwrite(STDERR, "\n[rows created by B] ".json_encode($created)."\n");
        $this->assertSame([], $leaks, "Cross-tenant leaks:\n".implode("\n", $leaks));

        // nothing of company 1 was changed or deleted
        $this->assertSame($snapshot, $this->company1Counts(), 'company 1 row counts changed');
        $this->assertSame(self::MARK.' vendor', \DB::table('vendors')->where('id', $records['vendor']->id)->value('name'));
        $this->assertSame('posted', \DB::table('journal_entries')->where('id', $records['journal_entry']->id)->value('status'));
        $this->assertSame('uncategorized', \DB::table('bank_transactions')->where('id', $records['bank_transaction']->id)->value('status'));
        $this->assertSame(1, (int) \DB::table('accounts')->where('id', $records['account']->id)->value('company_id'));
        $this->assertSame(self::MARK.' acct', \DB::table('accounts')->where('id', $records['account']->id)->value('name'));
    }

    public function test_same_matrix_as_company_a_member_without_ability_is_forbidden_everywhere()
    {
        $this->grandfather([1]);
        $records = $this->seedCompanyA();
        $member = $this->makeMember($this->companyA);
        $open = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! preg_match('#^api/v1/(accounting|purchases|audit-logs)#', $uri) || Str::contains($uri, 'plaid/webhook')) {
                continue;
            }
            [$filled] = $this->fill($route, $records);
            foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                $res = $this->apiAs($member, 1, $method, '/'.$filled, []);
                if ($res->getStatusCode() < 400 || $res->getStatusCode() === 404 && false) {
                    $open[] = "$method /$filled -> ".$res->getStatusCode();
                }
            }
        }
        $this->assertSame([], $open, "Non-owner member reached module routes:\n".implode("\n", $open));
    }
}
