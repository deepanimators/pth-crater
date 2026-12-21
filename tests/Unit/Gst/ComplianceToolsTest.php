<?php

namespace Tests\Unit\Gst;

use Crater\Http\Middleware\EnsureReadOnlyRole;
use Crater\Services\Privacy\CustomerEraser;
use Crater\Services\Privacy\TenantExporter;
use Crater\Services\Tally\TallyExporter;
use Crater\Services\Tax\TaxDeductionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use ZipArchive;

/** Tally XML, TDS/TCS masters, DPDP export + erasure, Auditor read-only middleware. sqlite :memory: only. */
class ComplianceToolsTest extends TestCase
{
    use BuildsGstFixtures;

    protected $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->buildSchema();
        $this->seedScenario();
        $this->dir = storage_path('framework/testing/gst-'.uniqid());
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            foreach (glob($this->dir.'/*') as $f) {
                @unlink($f);
            }
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------------ B7 Tally

    public function test_tally_masters_and_vouchers_are_well_formed_and_balanced()
    {
        $t = new TallyExporter(1);

        $masters = $t->masters('TUC Test Co', '2026-12-01', '2026-12-31');
        $xml = simplexml_load_string($masters);
        $this->assertNotFalse($xml);
        $this->assertSame('All Masters', (string) $xml->BODY->IMPORTDATA->REQUESTDESC->REPORTNAME);
        $ledgers = [];
        foreach ($xml->BODY->IMPORTDATA->REQUESTDATA->TALLYMESSAGE as $m) {
            $ledgers[(string) $m->LEDGER['NAME']] = (string) $m->LEDGER->PARENT;
        }
        $this->assertSame('Sundry Debtors', $ledgers['Intra Registered Ltd']);
        $this->assertSame('Sales Accounts', $ledgers['Sales']);
        $this->assertSame('Duties & Taxes', $ledgers['IGST Payable']);
        $this->assertArrayNotHasKey('Accounts Receivable', $ledgers);               // booked on customer ledgers
        $this->assertStringContainsString('<PARTYGSTIN>'.$this->gstin('33', 'AABCI1111A').'</PARTYGSTIN>', $masters);

        $r = $t->vouchers('TUC Test Co', '2026-12-01', '2026-12-31');
        $this->assertSame(7, $r['count']);                                         // 7 non-draft invoices in December (draft + January excluded)
        $this->assertFalse($r['truncated']);
        $v = simplexml_load_string($r['xml']);
        $this->assertNotFalse($v);

        $grand = 0;
        foreach ($v->BODY->IMPORTDATA->REQUESTDATA->TALLYMESSAGE as $m) {
            $sum = 0.0;
            foreach ($m->VOUCHER->{'ALLLEDGERENTRIES.LIST'} as $line) {
                $amount = (float) $line->AMOUNT;
                $sum += $amount;
                // debit lines are negative with ISDEEMEDPOSITIVE Yes
                $this->assertSame($amount < 0 ? 'Yes' : 'No', (string) $line->ISDEEMEDPOSITIVE);
                $this->assertContains((string) $line->LEDGERNAME, array_merge(array_keys($ledgers), ['Local Consumer']));
            }
            $this->assertEquals(0.0, round($sum, 2), 'voucher '.$m->VOUCHER->VOUCHERNUMBER.' does not balance');
            $this->assertSame('Sales', (string) $m->VOUCHER->VOUCHERTYPENAME);
            $grand++;
        }
        $this->assertSame(7, $grand);
        $this->assertStringContainsString('<DATE>20261205</DATE>', $r['xml']);
        $this->assertStringContainsString('<VOUCHERNUMBER>INV-000001/12/2026</VOUCHERNUMBER>', $r['xml']);
    }

    public function test_tally_vouchers_paginate_by_size_without_duplicates_or_gaps()
    {
        $t = new TallyExporter(1);
        $seen = [];
        $after = 0;
        $parts = 0;
        do {
            $r = $t->vouchers('X', '2026-12-01', '2026-12-31', $after, 2500);        // tiny cap forces several parts
            preg_match_all('#<VOUCHERNUMBER>([^<]+)</VOUCHERNUMBER>#', $r['xml'], $m);
            $seen = array_merge($seen, $m[1]);
            $after = $r['next_after_id'];
            $parts++;
        } while ($r['truncated'] && $parts < 20);

        $this->assertGreaterThan(1, $parts);
        $this->assertCount(7, $seen);
        $this->assertCount(7, array_unique($seen));
    }

    public function test_tally_xml_escapes_hostile_names()
    {
        DB::table('customers')->where('id', 7)->update(['name' => 'Acme & "Sons" <b>'."\x01".'</b>']);
        $masters = (new TallyExporter(1))->masters('A&B', '2026-12-01', '2026-12-31');
        $this->assertNotFalse(simplexml_load_string($masters));
        $this->assertStringNotContainsString("\x01", $masters);
    }

    // ------------------------------------------------------------------ B6 TDS / TCS

    public function test_tds_sections_seed_from_config_and_compute()
    {
        (include_once base_path('database/migrations/2026_12_26_110000_create_tds_tcs_tables.php'));
        (new \CreateTdsTcsTables())->up();

        $svc = new TaxDeductionService();
        $first = $svc->seedCompany(1);
        $this->assertSame(count(config('tax_india.tds')), $first['tds']);
        $this->assertSame(['tds' => 0, 'tcs' => 0], $svc->seedCompany(1));              // idempotent

        $row = DB::table('tds_sections')->where('code', '194J-B')->first();
        $this->assertSame(1000, (int) $row->rate_individual_bp);                         // 10% read from config

        // change the rate in config only: new companies pick it up, no code change
        config(['tax_india.tds.194J-B.rate_other' => 12]);
        DB::table('companies')->insert(['id' => 2, 'name' => 'Other']);
        $svc->seedCompany(2);
        $this->assertSame(1200, (int) DB::table('tds_sections')->where('company_id', 2)->where('code', '194J-B')->value('rate_other_bp'));
        $this->assertSame(1000, (int) DB::table('tds_sections')->where('company_id', 1)->where('code', '194J-B')->value('rate_other_bp'));

        // 194J-B, company 1: annual threshold INR 50,000
        $this->assertSame('below_threshold', $svc->compute('tds', 1, '194J-B', 3000000, false, true, '2026-12-10')['reason']);
        $crossing = $svc->compute('tds', 1, '194J-B', 3000000, false, true, '2026-12-10', 3000000);   // 30,000 + 30,000 crosses 50,000
        $this->assertSame([6000000, 600000], [$crossing['base'], $crossing['tax']]);                  // tax on the cumulative value
        $later = $svc->compute('tds', 1, '194J-B', 1000000, false, true, '2026-12-11', 6000000);
        $this->assertSame(100000, $later['tax']);
        $noPan = $svc->compute('tds', 1, '194J-B', 1000000, false, false, '2026-12-11', 6000000);
        $this->assertSame(2000, $noPan['rate_bp']);                                                   // 20% without PAN
        $this->assertSame('section_not_found', $svc->compute('tds', 1, '999', 100, true, true, '2026-12-11')['reason']);
        $this->assertSame('section_not_found', $svc->compute('tds', 1, '194J-B', 100, true, true, '2020-01-01')['reason']);   // before effective_from
    }

    // ------------------------------------------------------------------ B8 DPDP

    private function privacySchema(): void
    {
        Schema::create('customer_contacts', function ($t) {
            $t->increments('id');
            $t->integer('customer_id');
            $t->integer('company_id')->nullable();
            $t->string('name');
            $t->string('email');
        });
        Schema::create('email_logs', function ($t) {
            $t->increments('id');
            $t->string('from');
            $t->string('to');
            $t->string('subject');
            $t->text('body');
            $t->string('mailable_type');
            $t->string('mailable_id');
            $t->string('token')->nullable();
            $t->timestamps();
        });
        Schema::create('custom_field_values', function ($t) {
            $t->increments('id');
            $t->string('custom_field_valuable_type');
            $t->integer('custom_field_valuable_id');
            $t->text('string_answer')->nullable();
            $t->integer('company_id')->nullable();
        });
        Schema::create('privacy_requests', function ($t) {
            $t->increments('id');
            $t->integer('company_id');
            $t->string('subject_type');
            $t->integer('subject_id')->nullable();
            $t->string('type');
            $t->string('status');
            $t->text('summary')->nullable();
            $t->timestamp('requested_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
        });
    }

    public function test_erasure_dry_run_then_anonymise_keeps_accounting_records()
    {
        $this->privacySchema();
        DB::table('customer_contacts')->insert(['customer_id' => 7, 'company_id' => 1, 'name' => 'Asha', 'email' => 'asha@example.test']);
        DB::table('addresses')->where('customer_id', 7)->update(['address_street_1' => '12 Main Rd', 'zip' => '600001', 'phone' => '123']);
        DB::table('email_logs')->insert(['from' => 'a@b.c', 'to' => 'localconsumer@example.test', 'subject' => 's', 'body' => 'Dear Local Consumer', 'mailable_type' => 'Crater\\Models\\Invoice', 'mailable_id' => '8']);
        DB::table('custom_field_values')->insert(['custom_field_valuable_type' => 'Crater\\Models\\Customer', 'custom_field_valuable_id' => 7, 'string_answer' => 'PAN123']);
        $invoiceTotal = DB::table('invoices')->where('customer_id', 7)->sum('total');
        $ledgerBefore = DB::table('journal_lines')->count();

        $eraser = new CustomerEraser();
        $dry = $eraser->run(1, 7, false);
        $this->assertFalse($dry['executed']);
        $this->assertSame(1, $dry['actions']['contacts_deleted']);
        $this->assertSame('Local Consumer', DB::table('customers')->where('id', 7)->value('name'));     // untouched

        $done = $eraser->run(1, 7, true, false, 'ticket-42');
        $this->assertTrue($done['executed']);

        $c = DB::table('customers')->where('id', 7)->first();
        $this->assertSame('Erased customer #7', $c->name);
        $this->assertNull($c->email);
        $this->assertNull($c->phone);
        $this->assertNull($c->password);
        $this->assertNotNull($c->anonymised_at);
        $this->assertSame(0, DB::table('customer_contacts')->where('customer_id', 7)->count());
        $a = DB::table('addresses')->where('customer_id', 7)->first();
        $this->assertNull($a->address_street_1);
        $this->assertSame('Tamil Nadu', $a->state);                                                    // place-of-supply evidence kept
        $this->assertSame('erased@invalid', DB::table('email_logs')->value('to'));
        $this->assertSame(0, DB::table('custom_field_values')->count());
        $this->assertSame('ERASURE', DB::table('privacy_requests')->value('type'));

        // statutory records untouched
        $this->assertEquals($invoiceTotal, DB::table('invoices')->where('customer_id', 7)->sum('total'));
        $this->assertSame($ledgerBefore, DB::table('journal_lines')->count());

        // idempotent
        $this->assertFalse($eraser->run(1, 7, true)['executed']);

        // another tenant's customer id is not reachable
        $this->expectException(\InvalidArgumentException::class);
        $eraser->run(2, 7, true);
    }

    public function test_tenant_export_is_batched_below_the_response_limit_and_leaks_no_secrets()
    {
        $this->privacySchema();
        Schema::create('users', function ($t) {
            $t->increments('id');
            $t->string('name');
            $t->string('email');
            $t->string('phone')->nullable();
            $t->string('role')->nullable();
            $t->string('password');
            $t->string('remember_token')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('user_company', function ($t) {
            $t->integer('user_id');
            $t->integer('company_id');
        });
        DB::table('users')->insert(['id' => 1, 'name' => 'Owner', 'email' => 'o@example.test', 'password' => 'SECRET-HASH', 'remember_token' => 'RT']);
        DB::table('user_company')->insert(['user_id' => 1, 'company_id' => 1]);
        DB::table('company_settings')->insert([['option' => 'currency', 'value' => '1', 'company_id' => 1], ['option' => 'smtp_password', 'value' => 'SMTP-SECRET', 'company_id' => 1]]);
        DB::table('customers')->insert(['id' => 99, 'company_id' => 2, 'name' => 'Other tenant customer']);

        $cap = 6000;
        $manifest = (new TenantExporter(1, $this->dir, $cap))->export();

        $this->assertGreaterThan(1, count($manifest['parts']));                                       // batched into several ZIPs
        $all = '';
        foreach ($manifest['parts'] as $p) {
            $this->assertLessThanOrEqual(4400000, $p['bytes']);
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($this->dir.'/'.$p['file']));
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $all .= $zip->getFromIndex($i);
            }
            $zip->close();
            $this->assertSame($p['sha256'], hash_file('sha256', $this->dir.'/'.$p['file']));
        }

        $this->assertSame(7, $manifest['row_counts']['customers']);
        $this->assertSame(9, $manifest['row_counts']['invoices']);
        $this->assertStringNotContainsString('SECRET-HASH', $all);
        $this->assertStringNotContainsString('SMTP-SECRET', $all);
        $this->assertStringNotContainsString('"remember_token"', $all);
        $this->assertStringNotContainsString('Other tenant customer', $all);                          // tenant scoped
        $this->assertStringContainsString('"name":"Intra Registered Ltd"', $all);
        $this->assertStringContainsString('[withheld]', $all);
    }

    public function test_customer_scoped_export()
    {
        $this->privacySchema();
        $manifest = (new TenantExporter(1, $this->dir))->export(1);

        $this->assertSame(1, $manifest['row_counts']['customers']);
        $this->assertSame(3, $manifest['row_counts']['invoices']);                                    // INV-1, draft INV-7 and INV-9 belong to customer 1
    }

    // ------------------------------------------------------------------ B12 Auditor

    public function test_auditor_is_read_only_but_owner_and_others_are_not_restricted()
    {
        $mw = new EnsureReadOnlyRole();
        $next = function () {
            return response('ok');
        };
        $user = function (bool $owner, bool $auditor) {
            return new class($owner, $auditor) {
                public function __construct($o, $a)
                {
                    $this->o = $o;
                    $this->a = $a;
                }

                public function isOwner()
                {
                    return $this->o;
                }

                public function isA($role)
                {
                    return $this->a && $role === 'auditor';
                }
            };
        };
        $req = function (string $method, string $uri, $u) {
            $r = Request::create($uri, $method);
            $r->setUserResolver(function () use ($u) {
                return $u;
            });

            return $r;
        };

        $aud = $user(false, true);
        $this->assertSame(200, $mw->handle($req('GET', '/api/v1/invoices', $aud), $next)->getStatusCode());
        $this->assertSame(200, $mw->handle($req('GET', '/api/v1/gst/reports/gstr1', $aud), $next)->getStatusCode());
        foreach (['POST' => '/api/v1/invoices', 'PUT' => '/api/v1/invoices/1', 'DELETE' => '/api/v1/customers/delete', 'PATCH' => '/api/v1/settings'] as $m => $uri) {
            $res = $mw->handle($req($m, $uri, $aud), $next);
            $this->assertSame(403, $res->getStatusCode(), "$m $uri");
            $this->assertSame('read_only_role', json_decode($res->getContent())->error);
        }
        $this->assertSame(200, $mw->handle($req('POST', '/api/v1/auth/logout', $aud), $next)->getStatusCode());
        $this->assertSame(200, $mw->handle($req('POST', '/api/v1/invoices', $user(true, false)), $next)->getStatusCode());
        $this->assertSame(200, $mw->handle($req('POST', '/api/v1/invoices', $user(false, false)), $next)->getStatusCode());
    }
}
