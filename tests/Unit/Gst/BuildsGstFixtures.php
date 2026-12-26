<?php

namespace Tests\Unit\Gst;

use Crater\Services\Accounting\PostingService;
use Crater\Support\Gst\Gstin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hand-built sqlite schema (no production DB, no full migration chain) + a small set of GST invoices.
 * All money in minor units. Supplier: company 1 in Tamil Nadu (state 33).
 */
trait BuildsGstFixtures
{
    protected $ledgerIds = [];

    /** A valid GSTIN for a state: 2 digit state + PAN-like body + entity + Z + check char. */
    protected function gstin(string $state, string $pan = 'ABCDE1234F', string $entity = '1'): string
    {
        $first14 = $state.$pan.$entity.'Z';

        return $first14.Gstin::checkChar($first14);
    }

    protected function buildSchema(): void
    {
        Schema::create('companies', function ($t) {
            $t->increments('id');
            $t->string('name')->nullable();
            $t->string('gstin', 15)->nullable();
            $t->string('state_code', 2)->nullable();
            $t->timestamps();
        });
        Schema::create('company_settings', function ($t) {
            $t->increments('id');
            $t->string('option');
            $t->text('value')->nullable();
            $t->integer('company_id')->nullable();
            $t->timestamps();
        });
        Schema::create('customers', function ($t) {
            $t->increments('id');
            $t->integer('company_id');
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('password')->nullable();
            $t->string('remember_token')->nullable();
            $t->string('facebook_id')->nullable();
            $t->string('google_id')->nullable();
            $t->string('github_id')->nullable();
            $t->string('contact_name')->nullable();
            $t->string('company_name')->nullable();
            $t->string('website')->nullable();
            $t->boolean('enable_portal')->nullable();
            $t->string('document_type', 20)->default('INVOICE');
            $t->string('gstin', 15)->nullable();
            $t->string('state_code', 2)->nullable();
            $t->string('gst_treatment', 20)->nullable();
            $t->timestamp('anonymised_at')->nullable();
            $t->timestamps();
        });
        Schema::create('addresses', function ($t) {
            $t->increments('id');
            $t->integer('customer_id')->nullable();
            $t->string('name')->nullable();
            $t->string('address_street_1')->nullable();
            $t->string('address_street_2')->nullable();
            $t->string('city')->nullable();
            $t->string('state')->nullable();
            $t->integer('country_id')->nullable();
            $t->string('zip')->nullable();
            $t->string('phone')->nullable();
            $t->string('fax')->nullable();
            $t->string('type')->nullable();
            $t->timestamps();
        });
        Schema::create('units', function ($t) {
            $t->increments('id');
            $t->string('name');
        });
        Schema::create('items', function ($t) {
            $t->increments('id');
            $t->string('name');
            $t->integer('unit_id')->nullable();
            $t->string('hsn_sac', 10)->nullable();
            $t->integer('company_id')->nullable();
        });
        Schema::create('invoices', function ($t) {
            $t->increments('id');
            $t->integer('company_id');
            $t->string('invoice_number');
            $t->date('invoice_date');
            $t->string('status')->default('SENT');
            $t->integer('customer_id');
            $t->bigInteger('sub_total')->default(0);
            $t->bigInteger('discount_val')->default(0);
            $t->bigInteger('tax')->default(0);
            $t->bigInteger('total')->default(0);
            $t->decimal('exchange_rate', 15, 6)->default(1);
            $t->bigInteger('base_total')->default(0);
            $t->bigInteger('base_sub_total')->default(0);
            $t->bigInteger('base_discount_val')->default(0);
            $t->string('place_of_supply', 2)->nullable();
            $t->boolean('reverse_charge')->default(false);
            $t->timestamps();
        });
        Schema::create('invoice_items', function ($t) {
            $t->increments('id');
            $t->integer('invoice_id');
            $t->integer('company_id')->nullable();
            $t->integer('item_id')->nullable();
            $t->string('name');
            $t->decimal('quantity', 15, 2)->default(1);
            $t->bigInteger('price')->default(0);
            $t->bigInteger('discount_val')->default(0);
            $t->bigInteger('total')->default(0);
            $t->bigInteger('base_total')->default(0);
            $t->string('hsn_sac', 10)->nullable();
        });
        Schema::create('taxes', function ($t) {
            $t->increments('id');
            $t->integer('invoice_id')->nullable();
            $t->integer('invoice_item_id')->nullable();
            $t->integer('company_id')->nullable();
            $t->integer('tax_type_id')->nullable(); // real schema has it (NOT NULL); PostingService selects it for tax-account mapping
            $t->string('name');
            $t->decimal('percent', 5, 2)->default(0);
            $t->bigInteger('amount')->default(0);
            $t->bigInteger('base_amount')->default(0);
        });
        Schema::create('accounts', function ($t) {
            $t->increments('id');
            $t->integer('company_id');
            $t->string('code');
            $t->string('name');
            $t->string('type');
            $t->string('subtype')->nullable();
        });
        Schema::create('journal_entries', function ($t) {
            $t->increments('id');
            $t->integer('company_id');
            $t->date('entry_date');
            $t->string('number');
            $t->text('memo')->nullable();
            $t->string('source_type')->nullable();
            $t->integer('source_id')->nullable();
            $t->string('status')->default('posted');
        });
        Schema::create('journal_lines', function ($t) {
            $t->increments('id');
            $t->integer('journal_entry_id');
            $t->integer('company_id');
            $t->integer('account_id');
            $t->bigInteger('debit')->default(0);
            $t->bigInteger('credit')->default(0);
            $t->integer('customer_id')->nullable();
            $t->integer('line_no')->default(1);
        });
        Schema::create('payments', function ($t) {
            $t->increments('id');
            $t->integer('company_id');
            $t->string('payment_number');
            $t->integer('customer_id');
            $t->integer('invoice_id')->nullable();
            $t->bigInteger('amount')->default(0);
            $t->date('payment_date');
        });

        foreach ([['1100', 'Cash', 'asset', 'cash'], ['1110', 'Bank', 'asset', 'bank'], ['1200', 'Accounts Receivable', 'asset', 'accounts_receivable'],
            ['2200', 'CGST Payable', 'liability', null], ['2210', 'SGST Payable', 'liability', null], ['2220', 'IGST Payable', 'liability', null],
            ['2240', 'Other Taxes Payable', 'liability', null], ['4100', 'Sales', 'income', null], ['4950', 'Rounding', 'income', null]] as [$code, $name, $type, $sub]) {
            $this->ledgerIds[$code] = DB::table('accounts')->insertGetId(['company_id' => 1, 'code' => $code, 'name' => $name, 'type' => $type, 'subtype' => $sub]);
        }

        DB::table('companies')->insert(['id' => 1, 'name' => 'TUC Test Co', 'gstin' => $this->gstin('33', 'AAACT1234F'), 'state_code' => '33']);
    }

    protected function customer(int $id, string $name, array $extra = []): int
    {
        DB::table('customers')->insert(array_merge(['id' => $id, 'company_id' => 1, 'name' => $name, 'email' => strtolower(str_replace(' ', '', $name)).'@example.test',
            'phone' => '9999999999', 'password' => 'hash', 'created_at' => now(), 'updated_at' => now()], $extra));

        return $id;
    }

    /**
     * @param  array  $items  [name, qty, price, item_discount, hsn, [[taxName, percent, amount], ...]]
     * @param  array  $taxes  invoice level [[taxName, percent, amount], ...]
     */
    protected function invoice(int $id, string $number, string $date, int $customerId, array $items, array $taxes = [], int $discount = 0, string $status = 'SENT', array $extra = []): int
    {
        $sub = 0;
        $taxSum = 0;
        foreach ($items as $it) {
            $sub += $it[1] * $it[2] - $it[3];
            foreach ($it[5] ?? [] as $t) {
                $taxSum += $t[2];
            }
        }
        foreach ($taxes as $t) {
            $taxSum += $t[2];
        }
        $total = $sub - $discount + $taxSum;

        DB::table('invoices')->insert(array_merge(['id' => $id, 'company_id' => 1, 'invoice_number' => $number, 'invoice_date' => $date, 'status' => $status,
            'customer_id' => $customerId, 'sub_total' => $sub, 'discount_val' => $discount, 'tax' => $taxSum, 'total' => $total, 'exchange_rate' => 1,
            'base_total' => $total, 'base_sub_total' => $sub, 'base_discount_val' => $discount], $extra));

        foreach ($items as $it) {
            $itemId = DB::table('invoice_items')->insertGetId(['invoice_id' => $id, 'company_id' => 1, 'name' => $it[0], 'quantity' => $it[1], 'price' => $it[2],
                'discount_val' => $it[3], 'total' => $it[1] * $it[2] - $it[3], 'base_total' => $it[1] * $it[2] - $it[3], 'hsn_sac' => $it[4]]);
            foreach ($it[5] ?? [] as $t) {
                DB::table('taxes')->insert(['invoice_item_id' => $itemId, 'company_id' => 1, 'name' => $t[0], 'percent' => $t[1], 'amount' => $t[2], 'base_amount' => $t[2]]);
            }
        }
        foreach ($taxes as $t) {
            DB::table('taxes')->insert(['invoice_id' => $id, 'company_id' => 1, 'name' => $t[0], 'percent' => $t[1], 'amount' => $t[2], 'base_amount' => $t[2]]);
        }

        return $id;
    }

    /** sales_notes / sales_note_items / sales_note_taxes as the real migration creates them (columns the GST reports read) */
    protected function buildNoteSchema(): void
    {
        Schema::create('sales_notes', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedInteger('company_id');
            $t->unsignedBigInteger('customer_id');
            $t->unsignedInteger('invoice_id')->nullable();
            $t->string('note_type', 10);
            $t->string('document_type', 20)->default('INVOICE');
            $t->string('note_number', 100);
            $t->date('note_date');
            $t->string('place_of_supply', 2)->nullable();
            $t->string('supplier_gstin', 15)->nullable();
            $t->string('recipient_gstin', 15)->nullable();
            $t->string('original_invoice_number', 100)->nullable();
            $t->date('original_invoice_date')->nullable();
            $t->boolean('pre_gst')->default(false);
            $t->bigInteger('discount_val')->default(0);
            $t->bigInteger('sub_total')->default(0);
            $t->bigInteger('taxable_value')->default(0);
            $t->bigInteger('tax')->default(0);
            $t->bigInteger('total')->default(0);
            $t->decimal('exchange_rate', 20, 6)->default(1);
            $t->timestamps();
        });
        Schema::create('sales_note_items', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sales_note_id');
            $t->unsignedInteger('company_id');
            $t->unsignedInteger('item_id')->nullable();
            $t->string('name');
            $t->string('hsn_sac', 20)->nullable();
            $t->string('unit_name')->nullable();
            $t->decimal('quantity', 20, 4)->default(1);
            $t->bigInteger('price')->default(0);
            $t->bigInteger('discount_val')->default(0);
            $t->bigInteger('tax')->default(0);
            $t->bigInteger('total')->default(0);
        });
        Schema::create('sales_note_taxes', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sales_note_id');
            $t->unsignedBigInteger('sales_note_item_id')->nullable();
            $t->unsignedInteger('company_id');
            $t->unsignedInteger('tax_type_id')->nullable();
            $t->string('name');
            $t->decimal('percent', 10, 4)->default(0);
            $t->bigInteger('amount')->default(0);
            $t->string('gst_component', 10)->default('OTHER');
        });
    }

    /**
     * @param  array  $items  [name, qty, price, hsn, [[taxName, percent, amount], ...]] (item-level taxes)
     * @param  array  $taxes  note-level [[taxName, percent, amount], ...]
     */
    protected function note(int $id, string $number, string $date, int $customerId, ?int $invoiceId, string $type, array $items, array $taxes = [], int $discount = 0, array $extra = []): int
    {
        $sub = 0;
        $taxSum = 0;
        foreach ($items as $it) {
            $sub += $it[1] * $it[2];
            foreach ($it[4] ?? [] as $t) {
                $taxSum += $t[2];
            }
        }
        foreach ($taxes as $t) {
            $taxSum += $t[2];
        }
        $net = $sub - $discount;

        DB::table('sales_notes')->insert(array_merge(['id' => $id, 'company_id' => 1, 'customer_id' => $customerId, 'invoice_id' => $invoiceId, 'note_type' => $type,
            'note_number' => $number, 'note_date' => $date, 'discount_val' => $discount, 'sub_total' => $sub, 'taxable_value' => $net, 'tax' => $taxSum,
            'total' => $net + $taxSum, 'exchange_rate' => 1], $extra));
        foreach ($items as $it) {
            $iid = DB::table('sales_note_items')->insertGetId(['sales_note_id' => $id, 'company_id' => 1, 'name' => $it[0], 'quantity' => $it[1], 'price' => $it[2],
                'total' => $it[1] * $it[2], 'hsn_sac' => $it[3]]);
            foreach ($it[4] ?? [] as $t) {
                DB::table('sales_note_taxes')->insert(['sales_note_id' => $id, 'sales_note_item_id' => $iid, 'company_id' => 1, 'name' => $t[0], 'percent' => $t[1], 'amount' => $t[2]]);
            }
        }
        foreach ($taxes as $t) {
            DB::table('sales_note_taxes')->insert(['sales_note_id' => $id, 'company_id' => 1, 'name' => $t[0], 'percent' => $t[1], 'amount' => $t[2]]);
        }

        return $id;
    }

    /** Post journals for every non-draft invoice exactly like PostingService does. */
    protected function postLedger(): void
    {
        $posting = new PostingService();
        $n = 1;

        foreach (DB::table('invoices')->where('status', '!=', 'DRAFT')->orderBy('id')->get() as $inv) {
            $inv->customer_name = DB::table('customers')->where('id', $inv->customer_id)->value('name');
            $entry = $posting->buildInvoiceEntry($inv, $posting->invoiceTaxRows([$inv->id])->get($inv->id, collect()))['entry'];
            if (! $entry) {
                continue;
            }
            $eid = DB::table('journal_entries')->insertGetId(['company_id' => 1, 'entry_date' => $entry['date'], 'number' => 'JE-'.$n++, 'memo' => $entry['memo'],
                'source_type' => 'invoice', 'source_id' => $inv->id, 'status' => 'posted']);
            foreach ($entry['lines'] as $i => $l) {
                DB::table('journal_lines')->insert(['journal_entry_id' => $eid, 'company_id' => 1, 'account_id' => $this->ledgerIds[$l['account_code']],
                    'debit' => $l['debit'], 'credit' => $l['credit'], 'customer_id' => $l['customer_id'] ?? null, 'line_no' => $i + 1]);
            }
        }
    }

    /** The reference data set used by the GSTR tests. Returns the GSTINs used. */
    protected function seedScenario(): array
    {
        $g = ['intra' => $this->gstin('33', 'AABCI1111A'), 'inter' => $this->gstin('27', 'AABCM2222B')];

        $this->customer(1, 'Intra Registered Ltd', ['gstin' => $g['intra'], 'gst_treatment' => 'REGISTERED']);
        $this->customer(2, 'Inter Registered Pvt', ['gstin' => $g['inter']]); // treatment inferred
        $this->customer(3, 'Walk-in Karnataka', ['state_code' => '29', 'gst_treatment' => 'UNREGISTERED']);
        $this->customer(4, 'Big Delhi Retail', ['state_code' => '07']);
        $this->customer(5, 'Overseas Client Inc', ['gst_treatment' => 'OVERSEAS']);
        $this->customer(6, 'BoS Exempt Trader', ['gstin' => $g['intra'], 'document_type' => 'BILL_OF_SUPPLY']);
        $this->customer(7, 'Local Consumer', []);
        DB::table('addresses')->insert(['customer_id' => 7, 'type' => 'billing', 'state' => 'Tamil Nadu', 'city' => 'Chennai']);

        // A intra B2B: invoice-level CGST+SGST 9% each
        $this->invoice(1, 'INV-000001/12/2026', '2026-12-05', 1, [['Consulting', 1, 100000, 0, '998311']], [['CGST 9%', 9, 9000], ['SGST 9%', 9, 9000]]);
        // B inter B2B: item level IGST 18% and 5%
        $this->invoice(2, 'INV-000002/12/2026', '2026-12-06', 2, [
            ['Widget', 2, 100000, 0, '8471', [['IGST 18%', 18, 36000]]],
            ['Book', 1, 100000, 0, '4901', [['IGST 5%', 5, 5000]]],
        ]);
        // C inter B2C small -> B2CS
        $this->invoice(3, 'INV-000003/12/2026', '2026-12-07', 3, [['Service', 1, 50000, 0, '998311']], [['IGST 18%', 18, 9000]]);
        // D inter B2C large -> B2CL (invoice value 236,000.00 > 100,000.00)
        $this->invoice(4, 'INV-000004/12/2026', '2026-12-08', 4, [['Equipment', 1, 20000000, 0, '8471']], [['IGST 18%', 18, 3600000]]);
        // E export without payment of tax
        $this->invoice(5, 'INV-000005/12/2026', '2026-12-09', 5, [['Software service', 1, 1000000, 0, '998314']]);
        // F bill of supply to a registered person (nil/exempt table)
        $this->invoice(6, 'BOS-000006/12/2026', '2026-12-10', 6, [['Exempt service', 1, 30000, 0, '9999']]);
        // G draft: never reported
        $this->invoice(7, 'INV-000007/12/2026', '2026-12-11', 1, [['Draft', 1, 99999, 0, '998311']], [['CGST 9%', 9, 9000], ['SGST 9%', 9, 9000]], 0, 'DRAFT');
        // H intra B2C with an invoice level discount allocated pro rata
        $this->invoice(8, 'INV-000008/12/2026', '2026-12-12', 7, [['Item one', 1, 100000, 0, '1001'], ['Item two', 1, 50000, 0, '1002']],
            [['CGST 2.5%', 2.5, 3375], ['SGST 2.5%', 2.5, 3375]], 15000);
        // I outside the reporting month
        $this->invoice(9, 'INV-000009/01/2027', '2027-01-03', 1, [['Next month', 1, 70000, 0, '998311']], [['CGST 9%', 9, 6300], ['SGST 9%', 9, 6300]]);

        $this->postLedger();

        return $g;
    }
}
