<?php

namespace Tests\Unit\Modules\Enterprise;

use Carbon\Carbon;
use Crater\Services\Accounting\ApAgingService;
use Crater\Services\Accounting\LedgerService;
use Crater\Services\Accounting\ReportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\TallyImport\Services\ImportService;
use Modules\TallyImport\Support\TallyParser;

/**
 * Importer fidelity (docs/enterprise-platform/23, section 9): sign convention, opening AR/AP with bill-wise
 * outstandings, Duties & Taxes mapping onto system accounts, credit/debit notes, skipped-voucher report, aging tie-out
 * and the trial-balance tie-out. The fixture follows the TallyPrime XML layout from Tally's integration docs (no live Tally
 * was available to export from; see the doc for sources).
 */
class TallyImportFidelityTest extends EnterpriseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateModule('TallyImport', '2026_12_27_000000_create_tally_import_tables.php', \CreateTallyImportTables::class);
        $this->migrateModule('TallyImport', '2026_12_28_000000_create_tally_ledger_lines.php', \CreateTallyLedgerLines::class);

        // system accounts the Duties & Taxes mapping resolves to (the base fixture only seeds a few)
        foreach ([1, 2, 3] as $id) {
            foreach ([['1300', 'Input GST', 'asset'], ['2200', 'CGST Payable', 'liability'], ['2210', 'SGST Payable', 'liability'],
                ['2220', 'IGST Payable', 'liability'], ['2230', 'TDS Payable', 'liability'], ['2240', 'Other Taxes Payable', 'liability']] as [$code, $name, $type]) {
                $this->ledgerIds[$id][$code] = DB::table('accounts')->insertGetId(['company_id' => $id, 'code' => $code, 'name' => $name, 'type' => $type, 'is_system' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('accounts')->where('id', $this->ledgerIds[$id]['1200'])->update(['subtype' => 'accounts_receivable']);
        }
    }

    protected function fixture(): string
    {
        return file_get_contents(base_path('tests/Fixtures/tally/tallyprime-masters-vouchers.xml'));
    }

    protected function imported(int $company = 1, array $mapping = ['post_opening_balances' => true], ?string $xml = null, bool $run = true): int
    {
        $svc = app(ImportService::class);
        $id = $svc->createBatch($company, $company, 'xml');
        foreach (str_split($xml ?? $this->fixture(), 30000) as $i => $part) {
            $svc->addChunk($company, $id, $i, $part);
        }
        $svc->parse($company, $id);
        $svc->setMapping($company, $id, $mapping);
        if ($run) {
            $r = $svc->run($company, $id);
            $this->assertSame(0, $r['remaining']);
            $this->assertArrayNotHasKey('voucher:error', $r['counts'], json_encode($r['results']));
            $this->assertArrayNotHasKey('ledger:error', $r['counts'], json_encode($r['results']));
        }

        return $id;
    }

    protected function glBalance(int $company, string $code, bool $creditNormal = false): int
    {
        $id = $this->ledgerIds[$company][$code];
        $row = DB::table('journal_lines as jl')->join('journal_entries as je', 'je.id', '=', 'jl.journal_entry_id')
            ->where('je.company_id', $company)->where('jl.account_id', $id)->where('je.status', 'posted')
            ->selectRaw('coalesce(sum(jl.debit),0) d, coalesce(sum(jl.credit),0) c')->first();

        return $creditNormal ? (int) $row->c - (int) $row->d : (int) $row->d - (int) $row->c;
    }

    // ------------------------------------------------------------------ (a) sign convention

    public function test_real_format_sign_convention_debit_is_negative_in_tally()
    {
        $p = (new TallyParser())->parse($this->fixture());
        $ledgers = collect($p['ledgers'])->keyBy('name');

        // Tally writes a debit opening as negative: Dr 11,800.00 debtor, Cr 5,900.00 creditor, Dr 200.00 input tax
        $this->assertSame(1180000, $ledgers['Acme Traders']['opening_dr']);
        $this->assertSame(-590000, $ledgers['Globex Supplies']['opening_dr']);
        $this->assertSame(20000, $ledgers['Input CGST']['opening_dr']);
        $this->assertSame(5000000, $ledgers['HDFC Bank']['opening_dr']);   // Dr 50,000.00
        $this->assertSame('2026-04-01', $p['books_from']);

        // bill-wise opening: same sign rule, date and credit period parsed
        $this->assertSame([['ref' => 'INV-101', 'date' => '2026-02-15', 'credit_days' => 30, 'amount_dr' => 708000],
            ['ref' => 'INV-102', 'date' => '2026-03-20', 'credit_days' => 15, 'amount_dr' => 472000]], $ledgers['Acme Traders']['bills']);
        $this->assertSame(-590000, $ledgers['Globex Supplies']['bills'][0]['amount_dr']);

        // voucher: ISDEEMEDPOSITIVE=Yes / negative amount = Dr; No / positive = Cr; the bill allocation keeps its entry's sign
        $sale = collect($p['vouchers'])->firstWhere('number', 'S-001');
        $this->assertSame(['ledger' => 'Beta Retail', 'side' => 'Dr', 'amount' => 1180000], array_intersect_key($sale['entries'][0], array_flip(['ledger', 'side', 'amount'])));
        $this->assertSame('Cr', $sale['entries'][1]['side']);
        $this->assertSame([['name' => 'S-001', 'type' => 'New Ref', 'amount_dr' => 1180000, 'credit_days' => 30]], $sale['entries'][0]['bills']);
        $receipt = collect($p['vouchers'])->firstWhere('number', 'R-001');
        $this->assertSame(-708000, $receipt['entries'][0]['bills'][0]['amount_dr']);   // Cr receipt reduces the bill

        // every supported voucher balances once the signs are read this way
        foreach ($p['vouchers'] as $v) {
            $net = 0;
            foreach ($v['entries'] as $e) {
                $net += $e['side'] === 'Dr' ? $e['amount'] : -$e['amount'];
            }
            $this->assertSame(0, $net, $v['number']);
        }
    }

    // ------------------------------------------------------------------ dry-run preview (b, c, d)

    public function test_dry_run_previews_opening_totals_tax_mapping_notes_and_skipped_types_without_writing()
    {
        $id = $this->imported(1, ['post_opening_balances' => true], null, false);
        $before = [DB::table('accounts')->count(), DB::table('customers')->count(), DB::table('journal_entries')->count(), DB::table('tally_ledger_lines')->count()];

        $dry = app(ImportService::class)->run(1, $id, true);
        $pv = $dry['preview'];

        $this->assertSame($before, [DB::table('accounts')->count(), DB::table('customers')->count(), DB::table('journal_entries')->count(), DB::table('tally_ledger_lines')->count()]);
        $this->assertSame('2026-04-01', $pv['opening_date']);   // the books' opening date from the export
        $this->assertSame(1, $pv['opening']['customers']['count']);
        $this->assertSame(1180000, $pv['opening']['customers']['dr']);
        $this->assertSame(2, $pv['opening']['customers']['bills']);
        $this->assertSame(1180000, $pv['opening']['customers']['bills_dr']);
        $this->assertSame(0, $pv['opening']['customers']['on_account']);
        $this->assertSame(2, $pv['opening']['vendors']['count']);
        $this->assertSame(690000, $pv['opening']['vendors']['cr']);   // Globex 5,900.00 + Delta 1,000.00
        $this->assertSame(1, $pv['opening']['vendors']['bills']);
        $this->assertSame(-100000, $pv['opening']['vendors']['on_account']);   // Delta has no bill breakup

        $map = collect($pv['tax_mapping'])->keyBy('ledger');
        $this->assertSame('cgst_payable', $map['Output CGST']['effective']);
        $this->assertSame('2200', $map['Output CGST']['account_code']);
        $this->assertSame('sgst_payable', $map['Output SGST']['effective']);
        $this->assertSame('igst_payable', $map['Output IGST']['effective']);
        $this->assertSame('input_gst', $map['Input CGST']['effective']);
        $this->assertSame('input_gst', $map['Input SGST']['effective']);
        $this->assertSame('other_tax_payable', $map['GST Cess']['effective']);
        $this->assertSame('tds_payable', $map['TDS Payable - 194C']['effective']);
        $this->assertSame('rounding', $map['Round Off']['effective']);
        $this->assertArrayNotHasKey('Professional Tax Payable', $map->all());   // unknown duty: stays a plain liability account

        $this->assertSame(1, $pv['note_vouchers']['credit note']);
        $this->assertSame(1, $pv['note_vouchers']['debit note']);
        // stock / order documents are never imported but always listed with counts
        $this->assertSame(['delivery note' => 2, 'stock journal' => 1], $pv['skipped']);
        $this->assertSame(['delivery note' => 2, 'stock journal' => 1], $dry['skipped']);
        $this->assertSame(3, $dry['counts']['voucher:skipped']);
    }

    // ------------------------------------------------------------------ (b) opening AR / AP

    public function test_opening_ar_ap_is_posted_dated_at_books_from_with_bill_references_and_is_idempotent()
    {
        $this->imported();

        $acme = DB::table('customers')->where('company_id', 1)->where('name', 'Acme Traders')->first();
        $open = DB::table('journal_entries')->where('company_id', 1)->where('source_type', 'tally_opening')->where('memo', 'Opening balance of Acme Traders (Tally)')->first();
        $this->assertSame('2026-04-01', substr($open->entry_date, 0, 10));
        $line = DB::table('journal_lines')->where('journal_entry_id', $open->id)->where('account_id', $this->ledgerIds[1]['1200'])->first();
        $this->assertSame(1180000, (int) $line->debit);
        $this->assertSame((int) $acme->id, (int) $line->customer_id);
        $this->assertSame(1180000, (int) DB::table('journal_lines')->where('journal_entry_id', $open->id)->where('account_id', $this->ledgerIds[1]['3900'])->value('credit'));

        // vendor with bill-wise detail: journal Cr AP against equity (no vendors.opening_balance, that would double count)
        $globex = DB::table('vendors')->where('name', 'Globex Supplies')->first();
        $this->assertSame(0, (int) $globex->opening_balance);
        $gl = DB::table('journal_entries')->where('memo', 'Opening balance of Globex Supplies (Tally)')->first();
        $this->assertSame(590000, (int) DB::table('journal_lines')->where('journal_entry_id', $gl->id)->where('account_id', $this->ledgerIds[1]['2100'])->value('credit'));
        // vendor without bills keeps the earlier route
        $this->assertSame(100000, (int) DB::table('vendors')->where('name', 'Delta Parts')->value('opening_balance'));

        $refs = DB::table('tally_ledger_lines')->where('company_id', 1)->where('source', 'opening')->where('ledger_key', 'acme traders')->orderBy('bill_ref')->get();
        $this->assertSame(['INV-101', 'INV-102'], $refs->pluck('bill_ref')->all());
        $this->assertSame(['2026-03-17', '2026-04-04'], $refs->pluck('due_date')->all());   // bill date + credit period
        $this->assertSame(1180000, (int) $refs->sum('amount'));

        // re-import (same file, new batch): nothing new in the GL, no duplicate bill lines
        $journals = $this->liveJournal(1)->count();
        $lines = DB::table('tally_ledger_lines')->count();
        $again = $this->imported();
        $this->assertSame($journals, $this->liveJournal(1)->count());
        $this->assertSame($lines, DB::table('tally_ledger_lines')->count());
        $this->assertSame(0, DB::table('tally_import_records')->where('batch_id', $again)->where('status', 'imported')->count());

        [$d, $c] = $this->balanceOf(1);
        $this->assertSame($d, $c);
    }

    public function test_opening_is_not_posted_unless_the_owner_opts_in()
    {
        $this->imported(1, ['post_opening_balances' => false]);

        $this->assertSame(0, DB::table('journal_entries')->where('source_type', 'tally_opening')->count());
        $this->assertSame(0, DB::table('tally_ledger_lines')->where('source', 'opening')->count());
    }

    // ------------------------------------------------------------------ (c) Duties & Taxes -> system accounts

    public function test_duties_and_taxes_ledgers_map_onto_system_accounts_and_override_works()
    {
        $this->imported();

        // none of the mapped ledgers became a plain account
        foreach (['Output CGST', 'Output SGST', 'Input CGST', 'GST Cess', 'TDS Payable - 194C', 'Round Off'] as $name) {
            $this->assertSame(0, DB::table('accounts')->where('company_id', 1)->where('name', $name)->count(), $name);
        }
        $ext = function (string $name) {
            return (int) DB::table('tally_external_ids')->where('company_id', 1)->where('kind', 'ledger')->where('external_id', mb_strtolower($name))->value('target_id');
        };
        $this->assertSame($this->ledgerIds[1]['2200'], $ext('Output CGST'));
        $this->assertSame($this->ledgerIds[1]['2210'], $ext('Output SGST'));
        $this->assertSame($this->ledgerIds[1]['1300'], $ext('Input CGST'));
        $this->assertSame($this->ledgerIds[1]['1300'], $ext('Input SGST'));
        $this->assertSame($this->ledgerIds[1]['2240'], $ext('GST Cess'));
        $this->assertSame($this->ledgerIds[1]['2230'], $ext('TDS Payable - 194C'));
        $this->assertSame($this->ledgerIds[1]['4950'], $ext('Round Off'));
        $this->assertSame('liability', DB::table('accounts')->where('company_id', 1)->where('name', 'Professional Tax Payable')->value('type'));

        // output tax collected on S-001 + S-002 (900 + 90), less credit note CN-001 (180)
        $this->assertSame(90000 + 9000 - 18000, $this->glBalance(1, '2200', true));
        // input tax (Input CGST + Input SGST share 1300): opening Dr 200 + P-001 2 x 1,800 - DN-001 2 x 90
        $this->assertSame(20000 + 360000 - 18000, $this->glBalance(1, '1300'));
        $this->assertSame(40, $this->glBalance(1, '4950', true));   // round off credit 0.40

        // user override in the dry run: Output IGST is kept as its own account, the unknown duty goes to Other Taxes
        $svc = app(ImportService::class);
        $b = $this->imported(2, ['post_opening_balances' => true, 'tax_map' => ['Output CGST' => 'none', 'Professional Tax Payable' => 'other_tax_payable', 'Output SGST' => 'bogus']], null, false);
        $map = collect($svc->run(2, $b, true)['preview']['tax_mapping'])->keyBy('ledger');
        $this->assertNull($map['Output CGST']['effective']);
        $this->assertSame('cgst_payable', $map['Output CGST']['suggested']);
        $this->assertSame('other_tax_payable', $map['Professional Tax Payable']['effective']);
        $this->assertSame('sgst_payable', $map['Output SGST']['effective']);   // invalid override dropped
        $svc->run(2, $b);
        $this->assertSame(1, DB::table('accounts')->where('company_id', 2)->where('name', 'Output CGST')->count());
        $this->assertSame(0, DB::table('accounts')->where('company_id', 2)->where('name', 'Professional Tax Payable')->count());
    }

    public function test_party_lines_use_the_ar_ap_system_accounts_not_hard_coded_codes()
    {
        // renumber nothing, but prove the resolver is what decides: point the 'ar' key's account elsewhere is not possible,
        // so assert the lines land on the resolver's accounts for the right company only
        $this->imported();
        $this->imported(2);

        foreach ([1, 2] as $c) {
            $sale = DB::table('journal_entries')->where('company_id', $c)->where('memo', 'like', 'Sales S-001%')->first();
            $accounts = DB::table('journal_lines')->where('journal_entry_id', $sale->id)->pluck('account_id')->all();
            $this->assertContains($this->ledgerIds[$c]['1200'], $accounts);
            $this->assertNotContains($this->ledgerIds[$c === 1 ? 2 : 1]['1200'], $accounts);
        }
    }

    // ------------------------------------------------------------------ (d) credit / debit notes

    public function test_credit_and_debit_notes_post_like_the_apps_notes_and_stock_documents_stay_skipped()
    {
        $svc = app(ImportService::class);
        $id = $this->imported();

        $cn = DB::table('journal_entries')->where('company_id', 1)->where('memo', 'like', 'Credit note CN-001%')->first();
        $lines = DB::table('journal_lines')->where('journal_entry_id', $cn->id)->get();
        // the app's credit note: Dr Sales (return) / Dr tax payable, Cr AR (customer tagged)
        $ar = $lines->firstWhere('account_id', $this->ledgerIds[1]['1200']);
        $this->assertSame(236000, (int) $ar->credit);
        $this->assertNotNull($ar->customer_id);
        $this->assertSame(36000, (int) $lines->firstWhere('account_id', $this->ledgerIds[1]['2200'])->debit + (int) $lines->firstWhere('account_id', $this->ledgerIds[1]['2210'])->debit);
        $this->assertSame(236000, (int) $lines->sum('debit'));
        $this->assertSame('credit', $this->direction($lines, $this->ledgerIds[1]['1200']));

        $dn = DB::table('journal_entries')->where('company_id', 1)->where('memo', 'like', 'Debit note DN-001%')->first();
        $dl = DB::table('journal_lines')->where('journal_entry_id', $dn->id)->get();
        $this->assertSame(118000, (int) $dl->firstWhere('account_id', $this->ledgerIds[1]['2100'])->debit);   // Dr vendor, Cr purchases / input tax
        $this->assertSame(9000 + 9000, (int) $dl->where('account_id', $this->ledgerIds[1]['1300'])->sum('credit'));

        // stock journal and delivery notes: no entries, listed as skipped, never errors
        $this->assertSame(3, DB::table('tally_import_records')->where('batch_id', $id)->where('kind', 'voucher')->where('status', 'skipped')->count());
        $this->assertSame(['delivery note' => 2, 'stock journal' => 1], $svc->skippedReport(1, $id));
        $vouchers = array_values(array_filter($svc->errorReport(1, $id), function ($r) {
            return $r['kind'] === 'voucher';
        }));
        $this->assertCount(3, $vouchers);
        $this->assertStringContainsString('no ledger postings', $vouchers[0]['message']);

        // the same direction as SalesNotePostingService (the app's own credit note builder)
        $entry = app(\Crater\Services\Accounting\SalesNotePostingService::class)->buildNoteEntry(
            (object) ['company_id' => 1, 'note_type' => 'CREDIT', 'total' => 236000, 'exchange_rate' => 1, 'note_number' => 'X', 'note_date' => '2026-04-25', 'customer_id' => 1, 'customer_name' => 'A'],
            collect([])
        );
        $appAr = collect($entry['lines'])->firstWhere('account_code', '1200');
        $this->assertSame(236000, $appAr['credit']);
        $this->assertSame(0, $appAr['debit']);
    }

    protected function direction($lines, int $accountId): string
    {
        $l = $lines->firstWhere('account_id', $accountId);

        return (int) $l->credit > 0 ? 'credit' : 'debit';
    }

    // ------------------------------------------------------------------ (e) AR / AP aging tie to the GL

    protected function reportSchema(): void
    {
        Schema::table('currencies', function ($t) {
            $t->string('code')->nullable();
            $t->string('symbol')->nullable();
            $t->integer('precision')->default(2);
            $t->string('thousand_separator')->default(',');
            $t->string('decimal_separator')->default('.');
            $t->boolean('swap_currency_symbol')->default(false);
        });
        DB::table('currencies')->insert(['id' => 1, 'name' => 'Rupee', 'code' => 'INR', 'symbol' => 'Rs', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('company_settings')->insert(['option' => 'currency', 'value' => '1', 'company_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('invoices', function ($t) {
            $t->increments('id');
            $t->integer('company_id');
            $t->integer('customer_id')->nullable();
            $t->string('invoice_number')->nullable();
            $t->string('status')->default('SENT');
            $t->date('invoice_date')->nullable();
            $t->date('due_date')->nullable();
            $t->bigInteger('due_amount')->default(0);
            $t->bigInteger('base_due_amount')->nullable();
        });
        Schema::create('bills', function ($t) {
            $t->increments('id');
            $t->integer('company_id');
            $t->integer('vendor_id');
            $t->string('bill_number')->nullable();
            $t->string('status')->default('SENT');
            $t->date('bill_date')->nullable();
            $t->date('due_date')->nullable();
            $t->bigInteger('base_total')->default(0);
        });
        Schema::create('bill_payments', function ($t) {
            $t->increments('id');
            $t->integer('company_id');
            $t->integer('bill_id');
            $t->date('payment_date');
            $t->bigInteger('base_amount')->default(0);
        });
    }

    public function test_gl_ar_and_ap_equal_the_aging_reports_after_import()
    {
        $this->reportSchema();
        $this->imported();

        // a native invoice (document based) next to the imported journal balances
        $beta = (int) DB::table('customers')->where('name', 'Beta Retail')->value('id');
        DB::table('invoices')->insert(['company_id' => 1, 'customer_id' => $beta, 'invoice_number' => 'INV-000001', 'invoice_date' => '2026-05-01', 'due_date' => '2026-05-31', 'due_amount' => 500000, 'base_due_amount' => 500000]);
        app(LedgerService::class)->post(1, ['date' => '2026-05-01', 'memo' => 'native invoice', 'lines' => [
            ['account_id' => $this->ledgerIds[1]['1200'], 'debit' => 500000, 'customer_id' => $beta],
            ['account_id' => $this->ledgerIds[1]['4100'], 'credit' => 500000],
        ]]);

        $ar = (new ReportService(1))->arAging(Carbon::parse('2026-06-30'), true);
        // Acme 5,900.40 (INV-102 4,720.00 + S-002 1,180.40) + Beta 9,440.00 (S-001 less CN-001) + native 5,000.00
        $this->assertSame(590040 + 944000 + 500000, $ar['total']);
        $this->assertSame($ar['ledger_ar_balance'], $ar['total']);
        $this->assertTrue($ar['reconciled']);
        $this->assertSame(0, $ar['difference']);
        $this->assertSame($this->glBalance(1, '1200'), $ar['total']);

        $rows = collect($ar['customers'])->keyBy('customer_name');
        $this->assertSame(590040, $rows['Acme Traders']['total']);
        $this->assertSame(472000, $rows['Acme Traders']['bucket_61_90']);   // INV-102 due 2026-04-04: 87 days
        $this->assertSame(118040, $rows['Acme Traders']['bucket_31_60']);   // S-002 due 2026-05-28: 33 days
        $this->assertSame(944000 + 500000, $rows['Beta Retail']['total']);
        $this->assertSame(944000, $rows['Beta Retail']['imported_total']);
        $this->assertContains('INV-102', array_column($ar['imported_items'], 'ref'));
        $this->assertNotContains('INV-101', array_column($ar['imported_items'], 'ref'));   // settled by R-001 (Agst Ref)

        $ap = app(ApAgingService::class)->report(1, '2026-06-30');
        $this->assertSame(0, $ap['difference']);
        $this->assertSame(2832000, $ap['totals']['total']);   // Globex 28,320.00 (PUR-9 5,900.00 + GX-77 22,420.00)
        $this->assertSame(100000, $ap['vendor_opening_balances']);   // Delta (legacy route) still counted once
        $this->assertSame($this->glBalance(1, '2100', true), $ap['totals']['total'] + $ap['vendor_opening_balances']);
        $refs = collect($ap['vendors'][0]['bills'])->keyBy('bill_number');
        $this->assertSame(590000, $refs['PUR-9']['due_amount']);
        $this->assertSame(2242000, $refs['GX-77']['due_amount']);

        // another tenant's aging is untouched by company 1's import
        $this->assertSame([], \Crater\Services\Accounting\ImportedPartyBalances::open(2, 'customer', '2026-06-30'));
    }

    // ------------------------------------------------------------------ tie-out report

    public function test_tie_out_report_matches_tally_balances_and_lists_differences_for_unfinished_runs()
    {
        $svc = app(ImportService::class);
        $id = $this->imported();
        $t = $svc->tieOut(1, $id);

        $this->assertSame([], $t['differences']);
        $this->assertSame(0, $t['totals']['difference']);
        $this->assertSame(0, $t['gl_difference_count']);
        $this->assertSame([], $t['unposted_voucher_types']);   // stock documents carry no ledger entries
        $rows = collect($t['ledgers'])->keyBy('ledger');
        // Acme: opening Dr 11,800.00 - receipt 7,080.00 + S-002 1,180.40
        $this->assertSame(590040, $rows['Acme Traders']['tally_balance']);
        $this->assertSame(590040, $rows['Acme Traders']['imported_balance']);
        $this->assertSame(-2832000 - 100000, $rows['Globex Supplies']['tally_balance'] + $rows['Delta Parts']['tally_balance']);
        $this->assertSame(20000 + 180000 - 9000, $rows['Input CGST']['tally_balance']);   // opening Dr 200 + P-001 1,800 - DN-001 90
        $this->assertSame($rows['Input CGST']['tally_balance'], $rows['Input CGST']['imported_balance']);

        // unfinished run: vouchers still pending are in the Tally figure but not imported -> listed, never plugged
        $b = $this->imported(2, ['post_opening_balances' => true], null, false);
        $svc->run(2, $b, false, 20);   // the masters (19 records) and the first voucher only
        $t2 = $svc->tieOut(2, $b);
        $this->assertNotEmpty($t2['differences']);
        $this->assertContains('Beta Retail', array_column($t2['differences'], 'ledger'));
        $beta = collect($t2['differences'])->firstWhere('ledger', 'Beta Retail');
        $this->assertSame(-236000, $beta['difference']);   // CN-001 (Cr 2,360.00) not imported yet

        // the other tenant's batch is a 404
        $this->expectException(\Modules\TallyImport\Support\ImportException::class);
        $svc->tieOut(1, $b);
    }

    public function test_tie_out_endpoint_is_company_bound()
    {
        \Illuminate\Support\Facades\Route::middleware('api')->prefix('api/v1')->group(base_path('Modules/TallyImport/routes.php'));
        $id = $this->imported();

        $this->asOwner(1)->getJson("/api/v1/tally-import/batches/$id/tie-out")->assertOk()->assertJsonPath('totals.difference', 0);
        $this->asOwner(2)->getJson("/api/v1/tally-import/batches/$id/tie-out")->assertStatus(404);
        $this->asOwner(1)->putJson("/api/v1/tally-import/batches/$id/mapping", ['tax_map' => ['Output CGST' => 'none']])->assertOk()->assertJsonPath('mapping.tax_map.output cgst', 'none');
    }

    public function test_tenant_isolation_of_ledger_lines()
    {
        $this->imported(1);
        $this->imported(2);

        $this->assertSame(DB::table('tally_ledger_lines')->where('company_id', 1)->count(), DB::table('tally_ledger_lines')->where('company_id', 2)->count());
        $ids2 = DB::table('customers')->where('company_id', 2)->pluck('id')->all();
        $this->assertSame(0, DB::table('tally_ledger_lines')->where('company_id', 1)->where('target_type', 'customer')->whereIn('target_id', $ids2)->count());
    }
}
