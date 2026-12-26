<?php

namespace Tests\Unit\Modules\Enterprise;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Modules\TallyImport\Services\ImportService;
use Modules\TallyImport\Support\ImportException;
use Modules\TallyImport\Support\TallyDecimal;
use Modules\TallyImport\Support\TallyParser;

class TallyImportTest extends EnterpriseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateModule('TallyImport', '2026_12_27_000000_create_tally_import_tables.php', \CreateTallyImportTables::class);
        $this->migrateModule('TallyImport', '2026_12_28_000000_create_tally_ledger_lines.php', \CreateTallyLedgerLines::class);
    }

    protected function xml(string $extraVoucher = ''): string
    {
        return <<<XML
<ENVELOPE><BODY><IMPORTDATA><REQUESTDATA>
<TALLYMESSAGE>
 <GROUP NAME="Regional Debtors"><PARENT>Sundry Debtors</PARENT></GROUP>
 <GROUP NAME="Marketing"><PARENT>Indirect Expenses</PARENT></GROUP>
 <LEDGER NAME="Acme Traders"><PARENT>Regional Debtors</PARENT><EMAIL>acme@example.test</EMAIL><PARTYGSTIN>33AAAAA0000A1Z5</PARTYGSTIN><OPENINGBALANCE>-500.00</OPENINGBALANCE></LEDGER>
 <LEDGER NAME="Globex Supplies"><PARENT>Sundry Creditors</PARENT><OPENINGBALANCE>2,000.50</OPENINGBALANCE></LEDGER>
 <LEDGER NAME="Ad Spend"><PARENT>Marketing</PARENT></LEDGER>
 <LEDGER NAME="HDFC Bank"><PARENT>Bank Accounts</PARENT><OPENINGBALANCE>-10000.00</OPENINGBALANCE></LEDGER>
 <LEDGER NAME="Tally Sales"><PARENT>Sales Accounts</PARENT></LEDGER>
 <STOCKITEM NAME="Widget"><BASEUNITS>Nos</BASEUNITS><HSNCODE>8471</HSNCODE><RATE>150.25/Nos</RATE></STOCKITEM>
 <VOUCHER VCHTYPE="Sales"><GUID>g-sale-1</GUID><DATE>20260401</DATE><VOUCHERNUMBER>S1</VOUCHERNUMBER><NARRATION>First sale</NARRATION>
   <ALLLEDGERENTRIES.LIST><LEDGERNAME>Acme Traders</LEDGERNAME><ISDEEMEDPOSITIVE>Yes</ISDEEMEDPOSITIVE><AMOUNT>-1180.00</AMOUNT></ALLLEDGERENTRIES.LIST>
   <ALLLEDGERENTRIES.LIST><LEDGERNAME>Tally Sales</LEDGERNAME><ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE><AMOUNT>1180.00</AMOUNT></ALLLEDGERENTRIES.LIST>
 </VOUCHER>
 <VOUCHER VCHTYPE="Receipt"><GUID>g-rcpt-1</GUID><DATE>20260405</DATE><VOUCHERNUMBER>R1</VOUCHERNUMBER>
   <ALLLEDGERENTRIES.LIST><LEDGERNAME>HDFC Bank</LEDGERNAME><ISDEEMEDPOSITIVE>Yes</ISDEEMEDPOSITIVE><AMOUNT>-500.00</AMOUNT></ALLLEDGERENTRIES.LIST>
   <ALLLEDGERENTRIES.LIST><LEDGERNAME>Acme Traders</LEDGERNAME><ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE><AMOUNT>500.00</AMOUNT></ALLLEDGERENTRIES.LIST>
 </VOUCHER>
 <VOUCHER VCHTYPE="Purchase"><GUID>g-purch-1</GUID><DATE>20260410</DATE><VOUCHERNUMBER>P1</VOUCHERNUMBER>
   <ALLLEDGERENTRIES.LIST><LEDGERNAME>Ad Spend</LEDGERNAME><ISDEEMEDPOSITIVE>Yes</ISDEEMEDPOSITIVE><AMOUNT>-300.00</AMOUNT></ALLLEDGERENTRIES.LIST>
   <ALLLEDGERENTRIES.LIST><LEDGERNAME>Globex Supplies</LEDGERNAME><ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE><AMOUNT>300.00</AMOUNT></ALLLEDGERENTRIES.LIST>
 </VOUCHER>
 <VOUCHER VCHTYPE="Payment"><GUID>g-pay-1</GUID><DATE>20260415</DATE><VOUCHERNUMBER>PM1</VOUCHERNUMBER>
   <ALLLEDGERENTRIES.LIST><LEDGERNAME>Globex Supplies</LEDGERNAME><ISDEEMEDPOSITIVE>Yes</ISDEEMEDPOSITIVE><AMOUNT>-100.00</AMOUNT></ALLLEDGERENTRIES.LIST>
   <ALLLEDGERENTRIES.LIST><LEDGERNAME>HDFC Bank</LEDGERNAME><ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE><AMOUNT>100.00</AMOUNT></ALLLEDGERENTRIES.LIST>
 </VOUCHER>
 <VOUCHER VCHTYPE="Journal"><GUID>g-jv-1</GUID><DATE>20260420</DATE><VOUCHERNUMBER>J1</VOUCHERNUMBER>
   <ALLLEDGERENTRIES.LIST><LEDGERNAME>Ad Spend</LEDGERNAME><ISDEEMEDPOSITIVE>Yes</ISDEEMEDPOSITIVE><AMOUNT>-50.00</AMOUNT></ALLLEDGERENTRIES.LIST>
   <ALLLEDGERENTRIES.LIST><LEDGERNAME>HDFC Bank</LEDGERNAME><ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE><AMOUNT>50.00</AMOUNT></ALLLEDGERENTRIES.LIST>
 </VOUCHER>
 <VOUCHER VCHTYPE="Stock Journal"><GUID>g-sj-1</GUID><DATE>20260421</DATE><VOUCHERNUMBER>SJ1</VOUCHERNUMBER></VOUCHER>
 $extraVoucher
</TALLYMESSAGE>
</REQUESTDATA></IMPORTDATA></BODY></ENVELOPE>
XML;
    }

    protected function batch(int $company, ?string $content = null, ?string $format = null): int
    {
        $svc = app(ImportService::class);
        $id = $svc->createBatch($company, $company, $format, $content ?? $this->xml());
        $svc->parse($company, $id);

        return $id;
    }

    public function test_decimal_and_date_parsing_uses_minor_units_without_floats()
    {
        $this->assertSame(123456, TallyDecimal::minor('1,234.56'));
        $this->assertSame(-5000, TallyDecimal::minor('-50'));
        $this->assertSame(15025, TallyDecimal::minor('150.25/Nos'));
        $this->assertSame(1, TallyDecimal::minor('0.005'));       // half-up
        $this->assertSame('2026-04-01', TallyDecimal::date('20260401'));
        $this->expectException(ImportException::class);
        TallyDecimal::minor('abc');
    }

    public function test_parser_reads_xml_and_flat_json_into_the_same_shape()
    {
        $xml = (new TallyParser())->parse($this->xml());
        $this->assertCount(2, $xml['groups']);
        $this->assertCount(5, $xml['ledgers']);
        $this->assertSame(50000, $xml['ledgers'][0]['opening_dr']);   // Tally -500.00 = debit 500.00
        $this->assertSame(15025, $xml['stock_items'][0]['rate']);
        $this->assertSame('Dr', $xml['vouchers'][0]['entries'][0]['side']);
        $this->assertSame(118000, $xml['vouchers'][0]['entries'][0]['amount']);

        $json = (new TallyParser())->parse(json_encode(['vouchers' => [['guid' => 'x', 'type' => 'Journal', 'number' => '1', 'date' => '2026-04-01',
            'entries' => [['ledger' => 'A', 'amount' => '10.50', 'is_debit' => true], ['ledger' => 'B', 'amount' => '10.50', 'side' => 'Cr']]]]]));
        $this->assertSame([['ledger' => 'A', 'side' => 'Dr', 'amount' => 1050], ['ledger' => 'B', 'side' => 'Cr', 'amount' => 1050]], $json['vouchers'][0]['entries']);
    }

    public function test_xml_external_entities_are_not_resolved()
    {
        $xxe = '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><ENVELOPE><GROUP NAME="&e;"><PARENT>Sundry Debtors</PARENT></GROUP></ENVELOPE>';
        try {
            $parsed = (new TallyParser())->parse($xxe);
            $this->assertStringNotContainsString('root:', json_encode($parsed));
        } catch (ImportException $e) {
            $this->assertStringNotContainsString('root:', $e->getMessage());   // rejected: entity was not resolved
        }
    }

    public function test_dry_run_writes_nothing_and_reports_plan_and_errors()
    {
        $id = $this->batch(1, $this->xml('<VOUCHER VCHTYPE="Journal"><GUID>g-bad</GUID><DATE>20260422</DATE><VOUCHERNUMBER>J9</VOUCHERNUMBER>
          <ALLLEDGERENTRIES.LIST><LEDGERNAME>Ad Spend</LEDGERNAME><ISDEEMEDPOSITIVE>Yes</ISDEEMEDPOSITIVE><AMOUNT>-10.00</AMOUNT></ALLLEDGERENTRIES.LIST>
          <ALLLEDGERENTRIES.LIST><LEDGERNAME>HDFC Bank</LEDGERNAME><ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE><AMOUNT>9.00</AMOUNT></ALLLEDGERENTRIES.LIST></VOUCHER>'));

        $before = [DB::table('accounts')->count(), DB::table('customers')->count(), DB::table('journal_entries')->count()];
        $dry = app(ImportService::class)->run(1, $id, true);

        $this->assertTrue($dry['dry']);
        $this->assertSame($before, [DB::table('accounts')->count(), DB::table('customers')->count(), DB::table('journal_entries')->count()]);
        $this->assertSame(1, $dry['counts']['voucher:error']);
        $this->assertSame(5, $dry['counts']['voucher:imported']);   // 5 valid vouchers planned (create)
        $this->assertSame(1, $dry['counts']['voucher:skipped']);    // stock journal is unsupported
        $this->assertSame(0, DB::table('tally_import_records')->where('status', '!=', 'pending')->count());
        $this->assertStringContainsString('not balanced', collect($dry['results'])->firstWhere('status', 'error')['error']);
    }

    public function test_import_creates_masters_and_balanced_vouchers_and_is_idempotent()
    {
        $svc = app(ImportService::class);
        $id = $this->batch(1);
        $svc->setMapping(1, $id, ['post_opening_balances' => true, 'opening_date' => '2026-04-01']);

        $first = $svc->run(1, $id);
        $this->assertSame(0, $first['remaining']);
        $this->assertArrayNotHasKey('voucher:error', $first['counts']);

        // masters
        $this->assertSame('Acme Traders', DB::table('customers')->where('company_id', 1)->value('name'));
        $this->assertSame(200050, (int) DB::table('vendors')->where('company_id', 1)->value('opening_balance'));
        $this->assertSame(15025, (int) DB::table('items')->where('company_id', 1)->value('price'));
        $this->assertSame('8471', DB::table('items')->where('company_id', 1)->value('hsn_sac'));
        $marketing = DB::table('accounts')->where('company_id', 1)->where('name', 'Marketing')->first();
        $adSpend = DB::table('accounts')->where('company_id', 1)->where('name', 'Ad Spend')->first();
        $this->assertSame('expense', $adSpend->type);
        $this->assertSame((int) $marketing->id, (int) $adSpend->parent_id);

        // vouchers: 5 posted, each balanced; plus opening entries (HDFC Dr 10000 and, since the party-opening import, Acme Dr 500)
        $entries = DB::table('journal_entries')->where('company_id', 1)->get();
        $this->assertSame(5, $entries->where('source_type', 'tally_voucher')->count());
        $this->assertSame(2, $entries->where('source_type', 'tally_opening')->count());
        foreach ($entries as $e) {
            $this->assertSame((int) $e->total_debit, (int) $e->total_credit);
        }
        [$d, $c] = $this->balanceOf(1);
        $this->assertSame($d, $c);
        $this->assertGreaterThan(0, $d);

        // party lines hit the control accounts with the customer tagged
        $sale = $entries->firstWhere('memo', 'Sales S1 (Tally): First sale');
        $line = DB::table('journal_lines')->where('journal_entry_id', $sale->id)->where('debit', 118000)->first();
        $this->assertSame($this->ledgerIds[1]['1200'], (int) $line->account_id);
        $this->assertNotNull($line->customer_id);

        // re-import of the same file: nothing new, everything unchanged
        $second = $this->batch(1);
        $svc->setMapping(1, $second, ['post_opening_balances' => true, 'opening_date' => '2026-04-01']);
        $again = $svc->run(1, $second);
        $this->assertArrayNotHasKey('voucher:imported', $again['counts']);
        $this->assertSame(5, $again['counts']['voucher:unchanged']);
        $this->assertSame(1, DB::table('customers')->where('company_id', 1)->count());
        // 5 vouchers + HDFC opening + Acme opening (opening AR) + the vendor opening balance posted by the purchases service
        $this->assertSame(8, $this->liveJournal(1)->count());
    }

    public function test_changed_voucher_is_replaced_not_duplicated()
    {
        $svc = app(ImportService::class);
        $svc->run(1, $this->batch(1));
        $count = $this->liveJournal(1)->count();

        $changed = str_replace('1180.00', '1200.00', $this->xml());
        $svc->run(1, $this->batch(1, $changed));

        $this->assertSame($count, $this->liveJournal(1)->count());
        $this->assertSame(1, $this->liveJournal(1)->where('total_debit', 120000)->count());
        $this->assertSame(0, $this->liveJournal(1)->where('total_debit', 118000)->count());
    }

    public function test_error_report_and_retry_after_fixing_masters()
    {
        $svc = app(ImportService::class);
        $voucherOnly = '<ENVELOPE><VOUCHER VCHTYPE="Journal"><GUID>late</GUID><DATE>20260501</DATE><VOUCHERNUMBER>J7</VOUCHERNUMBER>
          <ALLLEDGERENTRIES.LIST><LEDGERNAME>Ad Spend</LEDGERNAME><ISDEEMEDPOSITIVE>Yes</ISDEEMEDPOSITIVE><AMOUNT>-10.00</AMOUNT></ALLLEDGERENTRIES.LIST>
          <ALLLEDGERENTRIES.LIST><LEDGERNAME>HDFC Bank</LEDGERNAME><ISDEEMEDPOSITIVE>No</ISDEEMEDPOSITIVE><AMOUNT>10.00</AMOUNT></ALLLEDGERENTRIES.LIST></VOUCHER></ENVELOPE>';
        $b = $this->batch(1, $voucherOnly);

        $run = $svc->run(1, $b);
        $this->assertSame(1, $run['counts']['voucher:error']);
        $report = $svc->errorReport(1, $b);
        $this->assertCount(1, $report);
        $this->assertStringContainsString('import the masters first', $report[0]['message']);

        $svc->run(1, $this->batch(1)); // masters arrive from another file
        $retry = $svc->run(1, $b, false, 200, true);
        $this->assertSame(1, $retry['counts']['voucher:imported']);
        $this->assertSame([], $svc->errorReport(1, $b));
    }

    public function test_chunked_upload_reassembles_and_enforces_limits()
    {
        $svc = app(ImportService::class);
        $xml = $this->xml();
        $id = $svc->createBatch(1, 1, 'xml');
        foreach (str_split($xml, 700) as $i => $part) {
            $svc->addChunk(1, $id, $i, $part);
        }
        $summary = $svc->parse(1, $id);
        $this->assertSame(6, array_sum($summary['voucher']));

        $id2 = $svc->createBatch(1, 1, 'xml');
        $this->expectException(ImportException::class);
        $svc->addChunk(1, $id2, 0, str_repeat('a', ImportService::MAX_CHUNK_BYTES + 1));
    }

    public function test_tenant_isolation_between_companies()
    {
        $svc = app(ImportService::class);
        $a = $this->batch(1);
        $svc->run(1, $a);

        // company 2 cannot see, parse, run or read errors of company 1's batch
        foreach (['batch' => [2, $a], 'run' => [2, $a], 'errorReport' => [2, $a], 'parse' => [2, $a]] as $method => $args) {
            try {
                $svc->$method(...$args);
                $this->fail("$method leaked another tenant's batch");
            } catch (ImportException $e) {
                $this->assertSame(404, $e->getCode());
            }
        }

        // the same file imported by company 2 creates company 2's own rows and never touches company 1
        $svc->run(2, $this->batch(2));
        $this->assertSame(1, DB::table('customers')->where('company_id', 1)->count());
        $this->assertSame(1, DB::table('customers')->where('company_id', 2)->count());
        $this->assertSame(0, DB::table('journal_lines')->where('company_id', 1)->whereIn('account_id', DB::table('accounts')->where('company_id', 2)->pluck('id'))->count());
        $this->assertSame(0, DB::table('journal_lines')->where('company_id', 2)->whereIn('account_id', DB::table('accounts')->where('company_id', 1)->pluck('id'))->count());
        $this->assertSame(0, DB::table('tally_external_ids')->where('company_id', 2)->whereIn('target_id', DB::table('customers')->where('company_id', 1)->pluck('id'))->where('target_type', 'customer')->count());
    }

    public function test_http_endpoints_are_licence_gated_owner_only_and_company_bound()
    {
        Route::middleware('api')->prefix('api/v1')->group(base_path('Modules/TallyImport/routes.php'));

        // create + upload in chunks + parse + dry run + run, as the owner of company 1
        $id = $this->asOwner(1)->postJson('/api/v1/tally-import/batches', ['format' => 'xml'])->assertStatus(201)->json('id');
        foreach (str_split($this->xml(), 900) as $i => $part) {
            $this->asOwner(1)->postJson("/api/v1/tally-import/batches/$id/chunks", ['index' => $i, 'data' => $part])->assertOk();
        }
        $this->asOwner(1)->postJson("/api/v1/tally-import/batches/$id/parse")->assertOk()->assertJsonPath('status', 'parsed');
        $this->asOwner(1)->postJson("/api/v1/tally-import/batches/$id/dry-run")->assertOk()->assertJsonPath('dry', true);
        $this->asOwner(1)->postJson("/api/v1/tally-import/batches/$id/run")->assertOk()->assertJsonPath('remaining', 0);
        $this->asOwner(1)->getJson("/api/v1/tally-import/batches/$id/errors?format=csv")->assertOk();

        // another licensed tenant gets 404 for that batch id
        $this->asOwner(2)->getJson("/api/v1/tally-import/batches/$id")->assertStatus(404);
        $this->asOwner(2)->postJson("/api/v1/tally-import/batches/$id/run")->assertStatus(404);

        // an unlicensed tenant is refused by the module gate
        $this->asOwner(3)->postJson('/api/v1/tally-import/batches', [])->assertStatus(402);

        // a non-owner user of company 1 is forbidden
        DB::table('users')->insert(['id' => 9, 'name' => 'Clerk', 'email' => 'clerk@example.test', 'role' => 'user', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(\Crater\Models\User::find(9))->withHeaders(['company' => '1'])->postJson('/api/v1/tally-import/batches', [])->assertStatus(403);
    }
}
