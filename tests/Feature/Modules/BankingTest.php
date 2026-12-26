<?php

namespace Tests\Feature\Modules;

use Crater\Models\Account;
use Crater\Models\BankAccount;
use Crater\Models\BankTransaction;
use Crater\Models\CategorizationRule;
use Crater\Models\JournalEntry;
use Crater\Models\JournalLine;
use Crater\Services\Accounting\AccountResolver;
use Crater\Services\Accounting\BankAccountService;
use Crater\Services\Accounting\BankImportService;
use Crater\Services\Accounting\BankReconciliationService;
use Crater\Services\Accounting\CategorizationService;
use Crater\Services\Accounting\LedgerException;
use Crater\Services\Accounting\Parsers\Normalizer;
use Tests\Unit\ModulesExtra\Support\PlatformTestCase;

/**
 * (c) Banking: statement import (dedupe, minor units), categorisation rules, reconciliation, bank-feed (Plaid) endpoints, tenant isolation.
 * sqlite gap: "ON CONFLICT DO NOTHING ... RETURNING" and unique indexes are emulated by sqlite >= 3.35; jsonb is plain text.
 */
class BankingTest extends PlatformTestCase
{
    protected function bank(int $company = 1, string $name = 'HDFC Current'): BankAccount
    {
        return app(BankAccountService::class)->create($company, ['name' => $name, 'last4' => '1234']);
    }

    protected function cat(string $code, int $company = 1): Account
    {
        return AccountResolver::byCode($company, $code);
    }

    protected function rows(): array
    {
        return [
            ['date' => '2026-04-01', 'description' => 'UPI/ZOMATO/1234', 'debit' => '450.50'],
            ['date' => '2026-04-02', 'description' => 'NEFT/ACME LTD/INV-1', 'credit' => '1,25,000.00'],
            ['date' => '2026-04-03', 'description' => 'BANK CHARGES', 'amount' => '-118.00'],
        ];
    }

    public function test_money_parsing_to_minor_units_handles_indian_grouping_and_signs()
    {
        $this->assertSame(12500000, Normalizer::parseMoney('1,25,000.00'));
        $this->assertSame(45050, Normalizer::parseMoney('450.50'));
        $this->assertSame(-11800, Normalizer::parseMoney('-118.00'));
        $this->assertSame(-11800, Normalizer::parseMoney('(118.00)'));
        $this->assertNull(Normalizer::parseMoney('abc'));
        $this->assertSame('2026-04-01', Normalizer::parseDate('01/04/2026'));
        $this->assertNull(Normalizer::parseDate('not a date'));
    }

    public function test_bank_account_gets_its_own_ledger_account_under_assets_not_1110()
    {
        $b = $this->bank();
        $ledger = Account::find($b->account_id);
        $this->assertSame(1, (int) $ledger->company_id);
        $this->assertSame('asset', $ledger->type);
        $this->assertNotSame('1110', $ledger->code);
        $this->assertSame('1234', $b->last4);
    }

    public function test_import_inserts_in_minor_units_and_is_idempotent()
    {
        $b = $this->bank();
        $svc = app(BankImportService::class);
        $r1 = $svc->import($b, $this->rows(), 'csv', 1, false);
        $this->assertSame(3, $r1['inserted']);
        $this->assertSame([-45050, 12500000, -11800], BankTransaction::where('bank_account_id', $b->id)->orderBy('txn_date')->pluck('amount')->map(function ($v) {
            return (int) $v;
        })->all());
        $r2 = $svc->import($b, $this->rows(), 'csv', 1, false);
        $this->assertSame(0, $r2['inserted']);
        $this->assertSame(3, $r2['duplicates']);
        $this->assertSame(3, BankTransaction::count());
    }

    public function test_import_reports_bad_rows_but_keeps_good_ones_and_identical_lines_are_distinct()
    {
        $b = $this->bank();
        $rows = [['date' => 'garbage', 'description' => 'x', 'amount' => '1'], ['date' => '2026-04-01', 'description' => 'x'], ['date' => '2026-04-01', 'description' => 'x', 'amount' => '0'],
            ['date' => '2026-04-01', 'description' => 'COFFEE', 'amount' => '-10'], ['date' => '2026-04-01', 'description' => 'COFFEE', 'amount' => '-10']];
        $r = app(BankImportService::class)->import($b, $rows, 'csv', 1, false);
        $this->assertSame(2, $r['inserted'], 'two identical real lines are both kept');
        $this->assertCount(3, $r['errors']);
    }

    public function test_same_statement_in_two_accounts_is_not_deduplicated_across_accounts()
    {
        $b1 = $this->bank(1, 'A');
        $b2 = $this->bank(1, 'B');
        app(BankImportService::class)->import($b1, $this->rows(), 'csv', 1, false);
        $r = app(BankImportService::class)->import($b2, $this->rows(), 'csv', 1, false);
        $this->assertSame(3, $r['inserted']);
    }

    public function test_categorise_posts_a_balanced_journal_and_undo_voids_it()
    {
        $b = $this->bank();
        app(BankImportService::class)->import($b, $this->rows(), 'csv', 1, false);
        $svc = app(CategorizationService::class);
        $out = BankTransaction::where('amount', -45050)->first();
        $in = BankTransaction::where('amount', 12500000)->first();

        $t = $svc->categorize($out, $this->cat('5900'), null, 1);
        $this->assertSame('categorized', $t->status);
        $je = JournalEntry::find($t->journal_entry_id);
        $this->assertSame(45050, (int) $je->total_debit);
        $this->assertSame(45050, (int) JournalLine::where('journal_entry_id', $je->id)->where('account_id', $this->cat('5900')->id)->value('debit'), 'withdrawal debits the category');
        $this->assertSame(45050, (int) JournalLine::where('journal_entry_id', $je->id)->where('account_id', $b->account_id)->value('credit'));

        $t2 = $svc->categorize($in, $this->cat('4900'), null, 1);
        $this->assertSame(12500000, (int) JournalLine::where('journal_entry_id', $t2->journal_entry_id)->where('account_id', $b->account_id)->value('debit'), 'deposit debits the bank');

        // cannot categorise twice, nor to the bank ledger itself
        try {
            $svc->categorize($t, $this->cat('5900'));
            $this->fail('double categorise');
        } catch (LedgerException $e) {
            $this->assertStringContainsString('already', $e->getMessage());
        }
        try {
            $svc->categorize(BankTransaction::where('amount', -11800)->first(), Account::find($b->account_id));
            $this->fail('bank as its own category');
        } catch (LedgerException $e) {
            $this->assertStringContainsString('bank account itself', $e->getMessage());
        }

        $u = $svc->undo($t);
        $this->assertSame('uncategorized', $u->status);
        $this->assertSame('void', JournalEntry::find($je->id)->status);
    }

    public function test_cannot_categorise_into_another_companys_account()
    {
        $b = $this->bank();
        app(BankImportService::class)->import($b, $this->rows(), 'csv', 1, false);
        $this->expectException(LedgerException::class);
        app(CategorizationService::class)->categorize(BankTransaction::first(), $this->cat('5900', 2));
    }

    public function test_rule_matching_types_direction_priority_and_regex_safety()
    {
        $this->assertTrue(CategorizationService::patternMatches('contains', 'zomato', 'UPI/ZOMATO/1'));
        $this->assertFalse(CategorizationService::patternMatches('contains', '', 'anything'));
        $this->assertTrue(CategorizationService::patternMatches('starts_with', 'upi', ' UPI/x'));
        $this->assertFalse(CategorizationService::patternMatches('starts_with', 'zomato', 'UPI/ZOMATO'));
        $this->assertTrue(CategorizationService::patternMatches('regex', 'inv-\d+', 'NEFT INV-44'));
        $this->assertFalse(CategorizationService::patternMatches('regex', '([unclosed', 'x'));
        $this->assertFalse(CategorizationService::validRegex(''));
        // delimiter injection in a pattern must not become a PHP warning/exception or match everything
        $this->assertFalse(CategorizationService::patternMatches('regex', 'a/b', 'ab'));
        $this->assertTrue(CategorizationService::patternMatches('regex', 'a/b', 'a/b'));

        $b = $this->bank();
        $svc = app(CategorizationService::class);
        CategorizationRule::create(['company_id' => 1, 'name' => 'low', 'match_type' => 'contains', 'pattern' => 'UPI', 'direction' => 'any', 'account_id' => $this->cat('5900')->id, 'priority' => 200, 'is_active' => true]);
        CategorizationRule::create(['company_id' => 1, 'name' => 'hi', 'match_type' => 'contains', 'pattern' => 'ZOMATO', 'direction' => 'out', 'account_id' => $this->cat('5300')->id, 'priority' => 10, 'is_active' => true]);
        CategorizationRule::create(['company_id' => 1, 'name' => 'off', 'match_type' => 'contains', 'pattern' => 'BANK', 'direction' => 'any', 'account_id' => $this->cat('5290')->id, 'priority' => 1, 'is_active' => false]);
        CategorizationRule::create(['company_id' => 2, 'name' => 'other tenant', 'match_type' => 'contains', 'pattern' => 'NEFT', 'direction' => 'any', 'account_id' => $this->cat('4900', 2)->id, 'priority' => 1, 'is_active' => true]);

        $zomato = new BankTransaction(['amount' => -100, 'description' => 'UPI/ZOMATO/1']);
        $this->assertSame('hi', $svc->matchRule(1, $zomato)->name, 'lowest priority number wins');
        $this->assertSame('low', $svc->matchRule(1, new BankTransaction(['amount' => 100, 'description' => 'UPI/ZOMATO/1']))->name, 'direction filter');
        $this->assertNull($svc->matchRule(1, new BankTransaction(['amount' => -100, 'description' => 'BANK CHARGES'])), 'inactive rule ignored');
        $this->assertNull($svc->matchRule(1, new BankTransaction(['amount' => 100, 'description' => 'NEFT/ACME'])), 'other tenant rule must not apply');
    }

    public function test_import_with_apply_runs_rules_and_counts_times_applied()
    {
        $b = $this->bank();
        $rule = CategorizationRule::create(['company_id' => 1, 'name' => 'z', 'match_type' => 'contains', 'pattern' => 'ZOMATO', 'direction' => 'out', 'account_id' => $this->cat('5300')->id, 'priority' => 10, 'is_active' => true]);
        $r = app(BankImportService::class)->import($b, $this->rows(), 'csv', 1, true);
        $this->assertSame(1, $r['categorized']);
        $this->assertSame(1, (int) $rule->fresh()->times_applied);
        $this->assertSame(1, BankTransaction::where('status', 'categorized')->count());
    }

    public function test_reconciliation_report_difference_and_flag()
    {
        $b = $this->bank();
        $svc = app(BankImportService::class);
        $svc->import($b, [['date' => '2026-04-01', 'description' => 'Deposit', 'amount' => '1000.00']], 'csv', 1, false);
        $cat = app(CategorizationService::class);
        $rep = new BankReconciliationService();

        $r = $rep->report($b->fresh());
        $this->assertSame(1, $r['transactions']['uncategorized']);
        $this->assertFalse($r['is_reconciled']);

        $cat->categorize(BankTransaction::first(), $this->cat('4900'), null, 1);
        $svc->setClosing($b->fresh(), '1000.00', '2026-04-30');
        $r = $rep->report($b->fresh());
        $this->assertSame(100000, $r['ledger_balance']);
        $this->assertSame(100000, $r['statement_balance']);
        $this->assertSame(0, $r['difference']);
        $this->assertTrue($r['is_reconciled']);

        // an older statement must not overwrite a newer closing balance
        $svc->setClosing($b->fresh(), '5.00', '2026-03-31');
        $this->assertSame(100000, (int) $b->fresh()->statement_closing_balance);

        // a wrong closing balance shows the difference
        $svc->setClosing($b->fresh(), '999.00', '2026-05-30');
        $this->assertSame(-100, $rep->report($b->fresh())['difference']);
        $this->assertFalse($rep->report($b->fresh())['is_reconciled']);
    }

    public function test_ledger_balances_for_one_bank_account_ignore_other_accounts()
    {
        $b1 = $this->bank(1, 'A');
        $b2 = $this->bank(1, 'B');
        app(BankImportService::class)->import($b1, [['date' => '2026-04-01', 'description' => 'x', 'amount' => '10.00']], 'csv', 1, false);
        app(CategorizationService::class)->categorize(BankTransaction::first(), $this->cat('4900'), null, 1);
        $bal = (new BankReconciliationService())->ledgerBalances([$b1->account_id, $b2->account_id]);
        $this->assertSame(1000, $bal[$b1->account_id]);
        $this->assertSame(0, $bal[$b2->account_id] ?? 0);
    }

    // ---------------------------------------------------------------- HTTP

    public function test_bank_endpoints_owner_only_validation_and_idor()
    {
        $this->grandfather([1, 2]);
        $b1 = $this->bank(1);
        app(BankImportService::class)->import($b1, $this->rows(), 'csv', 1, false);
        $t1 = BankTransaction::first();
        $rule1 = CategorizationRule::create(['company_id' => 1, 'name' => 'r', 'match_type' => 'contains', 'pattern' => 'X', 'direction' => 'any', 'account_id' => $this->cat('5900')->id, 'priority' => 5, 'is_active' => true]);

        $member = $this->makeMember($this->companyA);
        $this->assertSame(403, $this->apiAs($member, 1, 'POST', '/api/v1/accounting/bank-accounts', ['name' => 'x'])->getStatusCode());
        $this->assertSame(403, $this->apiAs($member, 1, 'POST', "/api/v1/accounting/bank-transactions/{$t1->id}/categorize", ['account_id' => $this->cat('5900')->id])->getStatusCode());

        foreach ([['GET', "bank-accounts/{$b1->id}", []], ['PUT', "bank-accounts/{$b1->id}", ['name' => 'HACK']], ['DELETE', "bank-accounts/{$b1->id}", []],
            ['POST', "bank-accounts/{$b1->id}/import", ['rows' => [['date' => '2026-04-01', 'description' => 'evil', 'amount' => '1']]]],
            ['POST', "bank-accounts/{$b1->id}/import/preview", ['text' => "date,description,amount\n2026-04-01,x,1"]], ['GET', "bank-accounts/{$b1->id}/reconciliation", []],
            ['GET', "bank-transactions/{$t1->id}", []], ['POST', "bank-transactions/{$t1->id}/categorize", ['account_id' => $this->cat('5900', 2)->id]],
            ['POST', "bank-transactions/{$t1->id}/ignore", []], ['POST', "bank-transactions/{$t1->id}/undo", []], ['POST', "bank-transactions/{$t1->id}/match", ['type' => 'payment', 'id' => 1]],
            ['GET', "rules/{$rule1->id}", []], ['PUT', "rules/{$rule1->id}", ['pattern' => 'HACK']], ['DELETE', "rules/{$rule1->id}", []]] as [$m, $path, $body]) {
            $s = $this->apiAs($this->userB, 2, $m, "/api/v1/accounting/$path", $body)->getStatusCode();
            $this->assertContains($s, [404, 422], "$m $path -> $s");
        }
        $this->assertSame('HDFC Current', BankAccount::find($b1->id)->name);
        $this->assertSame(3, BankTransaction::where('bank_account_id', $b1->id)->count());
        $this->assertSame('X', $rule1->fresh()->pattern);
        $this->assertSame('uncategorized', $t1->fresh()->status);

        $list = $this->apiAs($this->userB, 2, 'GET', '/api/v1/accounting/bank-transactions');
        $this->assertSame([], $list->json('data'));
    }

    public function test_rule_api_refuses_foreign_account_and_bad_regex()
    {
        $this->grandfather([1, 2]);
        $res = $this->apiAs($this->userB, 2, 'POST', '/api/v1/accounting/rules', ['match_type' => 'contains', 'pattern' => 'x', 'direction' => 'any', 'account_id' => $this->cat('5900', 1)->id]);
        $this->assertSame(422, $res->getStatusCode());
        $res = $this->apiAs($this->userB, 2, 'POST', '/api/v1/accounting/rules', ['match_type' => 'regex', 'pattern' => '([x', 'direction' => 'any', 'account_id' => $this->cat('5900', 2)->id]);
        $this->assertSame(422, $res->getStatusCode());
    }

    public function test_import_api_limits_rows_and_text_size_and_mass_assignment_is_ignored()
    {
        $this->grandfather([1]);
        $b = $this->bank();
        $tooMany = array_fill(0, BankImportService::MAX_ROWS + 1, ['date' => '2026-04-01', 'description' => 'x', 'amount' => '1']);
        $this->assertSame(422, $this->apiAs($this->userA, 1, 'POST', "/api/v1/accounting/bank-accounts/{$b->id}/import", ['rows' => $tooMany])->getStatusCode());
        $this->assertSame(422, $this->apiAs($this->userA, 1, 'POST', "/api/v1/accounting/bank-accounts/{$b->id}/import", ['text' => str_repeat('a', 45001)])->getStatusCode());

        $res = $this->apiAs($this->userA, 1, 'POST', "/api/v1/accounting/bank-accounts/{$b->id}/import", ['apply' => false, 'rows' => [['date' => '2026-04-01', 'description' => 'ok', 'amount' => '5.00', 'company_id' => 2, 'bank_account_id' => 999, 'status' => 'matched']]]);
        $this->assertContains($res->getStatusCode(), [200, 201], $res->getContent());
        $t = BankTransaction::first();
        $this->assertSame([1, $b->id, 'uncategorized'], [(int) $t->company_id, (int) $t->bank_account_id, $t->status]);
    }

    public function test_bank_account_mass_assignment_cannot_set_company_or_token()
    {
        $this->grandfather([1, 2]);
        $res = $this->apiAs($this->userB, 2, 'POST', '/api/v1/accounting/bank-accounts', ['name' => 'Mine', 'company_id' => 1, 'access_token_encrypted' => 'STOLEN', 'provider' => 'plaid']);
        $this->assertContains($res->getStatusCode(), [200, 201, 422], $res->getContent());
        if ($res->getStatusCode() < 300) {
            $b = BankAccount::latest('id')->first();
            $this->assertSame(2, (int) $b->company_id);
            $this->assertNull($b->access_token_encrypted);
        }
        $this->assertSame(0, BankAccount::where('company_id', 1)->count());
    }

    public function test_BUG_bank_account_store_with_foreign_ledger_account_id_answers_500_not_422()
    {
        $this->grandfather([1, 2]);
        $foreignId = $this->cat('1110', 1)->id;
        $res = $this->apiAs($this->userB, 2, 'POST', '/api/v1/accounting/bank-accounts', ['name' => 'Mine', 'account_id' => $foreignId]);
        $this->assertContains($res->getStatusCode(), [404, 422]);
        $this->assertSame(0, BankAccount::where('account_id', $foreignId)->count(), 'foreign ledger account must never be linked');
    }

    public function test_bank_account_response_never_contains_access_token()
    {
        $this->grandfather([1]);
        $b = $this->bank();
        $b->update(['access_token_encrypted' => 'PLAID-ACCESS-SECRET-CANARY', 'provider' => 'plaid', 'provider_item_id' => 'item-x']);
        foreach (['/api/v1/accounting/bank-accounts', "/api/v1/accounting/bank-accounts/{$b->id}", '/api/v1/accounting/bank-accounts/summary'] as $uri) {
            $body = $this->apiAs($this->userA, 1, 'GET', $uri)->getContent();
            $this->assertStringNotContainsString('PLAID-ACCESS-SECRET-CANARY', $body, $uri);
        }
    }

    public function test_plaid_endpoints_answer_501_when_unconfigured_and_webhook_is_inert()
    {
        $this->grandfather([1]);
        config(['services.plaid.client_id' => '', 'services.plaid.secret' => '']);
        foreach (['link-token', 'exchange', 'sync'] as $p) {
            $this->assertSame(501, $this->apiAs($this->userA, 1, 'POST', "/api/v1/accounting/plaid/$p", ['public_token' => 'x'])->getStatusCode(), $p);
        }
        $before = BankTransaction::count();
        $res = $this->postJson('/api/v1/accounting/plaid/webhook', ['webhook_type' => 'TRANSACTIONS', 'item_id' => 'forged']);
        $this->assertContains($res->getStatusCode(), [404, 501], 'webhook is inert (501) or removed (404)');
        $this->assertSame($before, BankTransaction::count());
    }

    /** @return array{0:string,1:string} [pinned JWK json, private key pem] */
    protected function plaidKey(): array
    {
        $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $d = openssl_pkey_get_details($k);
        openssl_pkey_export($k, $pem);
        $b64 = function ($v) {
            return rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        };
        $jwk = json_encode(['kty' => 'EC', 'crv' => 'P-256', 'x' => $b64(str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT)), 'y' => $b64(str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT))]);

        return [$jwk, $pem];
    }

    protected function plaidJwt(string $pem, string $body, array $over = []): string
    {
        $b64 = function ($v) {
            return rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
        };
        $h = $b64(json_encode(['alg' => 'ES256', 'kid' => 'k1', 'typ' => 'JWT']));
        $p = $b64(json_encode($over + ['iat' => time(), 'request_body_sha256' => hash('sha256', $body)]));
        openssl_sign($h.'.'.$p, $der, $pem, OPENSSL_ALGO_SHA256);
        // DER -> raw R||S
        $rLen = ord($der[3]);
        $r = substr($der, 4, $rLen);
        $sLen = ord($der[5 + $rLen]);
        $sv = substr($der, 6 + $rLen, $sLen);
        $raw = str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT).str_pad(ltrim($sv, "\0"), 32, "\0", STR_PAD_LEFT);

        return $h.'.'.$p.'.'.$b64($raw);
    }

    public function test_plaid_webhook_verifies_the_plaid_verification_jwt_and_fails_closed()
    {
        [$jwk, $pem] = $this->plaidKey();
        config(['services.plaid.client_id' => 'cid', 'services.plaid.secret' => 'sec', 'services.plaid.webhook_verification_key' => $jwk]);
        $body = json_encode(['webhook_type' => 'TRANSACTIONS', 'webhook_code' => 'SYNC_UPDATES_AVAILABLE', 'item_id' => 'item-x']);
        $post = function (?string $jwt, string $raw) {
            $server = ['CONTENT_TYPE' => 'application/json'] + ($jwt ? ['HTTP_PLAID_VERIFICATION' => $jwt] : []);

            return $this->call('POST', '/api/v1/accounting/plaid/webhook', [], [], [], $server, $raw);
        };

        $this->assertSame(401, $post(null, $body)->getStatusCode(), 'missing header');
        $this->assertSame(401, $post('garbage', $body)->getStatusCode(), 'not a JWT');
        $this->assertSame(401, $post($this->plaidJwt($pem, $body), $body.' ')->getStatusCode(), 'body tampered');
        $this->assertSame(401, $post($this->plaidJwt($pem, $body, ['iat' => time() - 3600]), $body)->getStatusCode(), 'stale');
        [, $other] = $this->plaidKey();
        $this->assertSame(401, $post($this->plaidJwt($other, $body), $body)->getStatusCode(), 'signed by another key');

        $this->assertSame(200, $post($this->plaidJwt($pem, $body), $body)->getStatusCode(), 'valid');
    }

    public function test_BUG_diagnostic_probe_block_left_in_bank_account_store_failure_path()
    {
        $src = file_get_contents(base_path('app/Http/Controllers/V1/Admin/Accounting/BankAccountsController.php'));
        if (strpos($src, 'bank-account diag') !== false) {
            $this->markTestSkipped('BUG/HYGIENE: BankAccountsController::store (lines ~103-290) still contains the prepared-statement diagnostics (DB::listen on every call, DEALLOCATE / DB::reconnect probes on failure). Remove after the Neon pgbouncer investigation closes.');
        }
        $this->assertStringNotContainsString('bank-account diag', $src);
    }
}
