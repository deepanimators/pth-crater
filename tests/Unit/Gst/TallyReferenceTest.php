<?php

namespace Tests\Unit\Gst;

use Crater\Models\TaxType;
use Crater\Services\Accounting\PostingService;
use Crater\Services\Accounting\SalesNotePostingService;
use Crater\Services\Gst\GstContext;
use Crater\Services\Gst\Gstr1Service;
use Crater\Services\Purchases\BillCalculator;
use Crater\Services\ServiceApi\GstInvoiceCalculator;
use Crater\Support\Gst\PlaceOfSupply;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Runs docs/fixtures/tally-gst-cases.json (Tally Prime reference corpus, see
 * docs/enterprise-platform/22-gst-vs-tally-verification.md) through the SERVER engines:
 *   - BillCalculator (authoritative bill / vendor estimate arithmetic), item mode and document mode
 *   - GstInvoiceCalculator (service API / Hub contract arithmetic)
 *   - PostingService (ledger journal of an invoice) and SalesNotePostingService (credit note)
 *   - Gstr1Service (GSTR-1 section placement and amounts)
 * sqlite :memory: only. Known, documented deviations are listed in $known* and asserted exactly (a deviation that
 * disappears fails the test, so the doc cannot go stale).
 */
class TallyReferenceTest extends TestCase
{
    use BuildsGstFixtures;

    /** GstInvoiceCalculator rounds the TOTAL tax of a line then splits CGST floor / SGST remainder (the Hub contract in
     *  docs/fixtures/gst-cases.json), Tally rounds each component on its own: they differ by one paisa on odd totals. */
    private $knownServiceDeviations = ['intra_3_gold', 'multi_rate_intra', 'roundoff_down', 'roundoff_up', 'edge_half_paise', 'edge_odd_paise_split', 'edge_fractional_qty_price'];

    private static function corpus(): array
    {
        return json_decode(file_get_contents(dirname(__DIR__, 3).'/docs/fixtures/tally-gst-cases.json'), true)['cases'];
    }

    public function caseProvider(): array
    {
        $out = [];
        foreach (self::corpus() as $c) {
            $out[$c['id']] = [$c];
        }

        return $out;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', config('database.default'));
        $this->buildSchema();
        $this->buildNoteSchema();
        Schema::create('tax_types', function ($t) {
            $t->increments('id');
            $t->string('name');
            $t->decimal('percent', 10, 4)->default(0);
            $t->boolean('compound_tax')->default(false);
            $t->integer('company_id');
            $t->string('type')->nullable();
            $t->timestamps();
        });
        request()->headers->set('company', '1');
    }

    private function record(string $engine, array $c, bool $ok, string $detail = ''): void
    {
        $file = getenv('TALLY_RESULTS_FILE');
        if ($file) {
            file_put_contents($file, json_encode(['engine' => $engine, 'case' => $c['id'], 'ok' => $ok, 'detail' => $detail])."\n", FILE_APPEND);
        }
    }

    // ------------------------------------------------------------------ BillCalculator

    /** @dataProvider caseProvider */
    public function test_bill_calculator_matches_tally($c)
    {
        if (! in_array('item', $c['modes'] ?? []) || ($c['engines'] ?? null) === ['reference'] || ! empty($c['note_type']) || $c['doc_type'] === 'BILL_OF_SUPPLY') {
            $this->record('server-bill', $c, true, 'n/a');
            $this->markTestSkipped('not applicable to purchase bills');
        }

        $types = [];
        $typeId = function (string $name, float $percent) use (&$types) {
            $k = $name.'|'.$percent;
            if (! isset($types[$k])) {
                $types[$k] = DB::table('tax_types')->insertGetId(['name' => $name, 'percent' => $percent, 'company_id' => 1, 'compound_tax' => 0]);
            }

            return $types[$k];
        };

        foreach ($c['modes'] as $mode) {
            $items = [];
            foreach ($c['items'] as $i => $it) {
                $row = ['quantity' => $it['qty'], 'price' => $it['price'], 'name' => 'L'.$i, 'discount_type' => $it['disc']['type'] ?? 'fixed', 'discount' => $it['disc']['value'] ?? 0, 'taxes' => []];
                if ($mode === 'item') {
                    foreach ($c['expected']['lines'][$i]['components'] as $comp) {
                        $row['taxes'][] = ['tax_type_id' => $typeId($comp['name'], $comp['percent'])];
                    }
                }
                $items[] = $row;
            }
            $payload = ['items' => $items, 'tax_per_item' => $mode === 'item' ? 'YES' : 'NO', 'discount_type' => $c['doc_discount']['type'] ?? 'fixed', 'discount' => $c['doc_discount']['value'] ?? 0, 'taxes' => []];
            if ($mode === 'doc') {
                foreach ($c['expected']['lines'][0]['components'] as $comp) {
                    $payload['taxes'][] = ['tax_type_id' => $typeId($comp['name'], $comp['percent'])];
                }
            }

            $r = BillCalculator::calculate(1, $payload);
            $e = $c['expected'];
            $tax = $mode === 'item' ? $e['tax'] : $e['doc_tax'];
            $total = $mode === 'item' ? $e['total'] : $e['doc_total'];

            $got = ['sub_total' => $r['sub_total'], 'discount_val' => $r['discount_val'], 'tax' => $r['tax'], 'total' => $r['total']];
            $want = ['sub_total' => $e['sub_total'], 'discount_val' => $e['discount_val'], 'tax' => $tax, 'total' => $total];

            if ($mode === 'item') {
                foreach ($e['lines'] as $i => $l) {
                    $got['line'.$i] = [$r['items'][$i]['total'], collect($r['items'][$i]['taxes'])->pluck('amount', 'name')->all()];
                    $want['line'.$i] = [$l['line_total'], $l['taxes']];
                    ksort($got['line'.$i][1]);
                    ksort($want['line'.$i][1]);
                }
            }

            $this->record('server-bill-'.$mode, $c, $got === $want, $got === $want ? '' : json_encode(['got' => $got, 'want' => $want]));
            $this->assertEquals($want, $got, $c['id'].' ['.$mode.']');
        }
    }

    // ------------------------------------------------------------------ service calculator (Hub contract)

    /** @dataProvider caseProvider */
    public function test_service_calculator_vs_tally($c)
    {
        $simple = empty($c['doc_discount']) && empty($c['note_type']) && ($c['engines'] ?? null) !== ['reference']
            && collect($c['items'])->every(function ($i) { return empty($i['disc']) && empty($i['cess']) && (int) round($i['rate'] * 100) % 2 === 0; });
        if (! $simple) {
            $this->record('server-service', $c, true, 'n/a');
            $this->markTestSkipped('service calculator has no discount / cess / odd-bp rates');
        }

        $supply = $c['buyer']['treatment'] === 'OVERSEAS' ? PlaceOfSupply::EXPORT : ($c['supply'] === 'intra' ? PlaceOfSupply::INTRA : PlaceOfSupply::INTER);
        $items = array_map(function ($i) { return ['quantity' => $i['qty'], 'unit_price' => $i['price'], 'tax_rate_bp' => (int) round($i['rate'] * 100)]; }, $c['items']);
        $r = GstInvoiceCalculator::calculate($items, $supply, $c['doc_type'] === 'BILL_OF_SUPPLY');

        $e = $c['expected'];
        $same = $r['sub_total'] === $e['sub_total'] && $r['tax_total'] === $e['tax'] && $r['total'] === $e['total'];
        foreach ($e['lines'] as $i => $l) {
            $same = $same && $r['lines'][$i]['line_total'] === $l['line_total']
                && collect($r['lines'][$i]['taxes'])->pluck('amount', 'kind')->all() === array_filter($l['taxes'], function ($k) { return $k !== 'CESS'; }, ARRAY_FILTER_USE_KEY);
        }

        $this->record('server-service', $c, $same, $same ? '' : 'tax total rounded before the CGST/SGST split (Hub contract)');
        if (in_array($c['id'], $this->knownServiceDeviations, true)) {
            $this->assertFalse($same, $c['id'].' is a documented deviation from Tally; if it now matches, update the doc and this list');

            return;
        }
        $this->assertTrue($same, $c['id'].' '.json_encode($r));
    }

    // ------------------------------------------------------------------ ledger + GSTR-1

    private function buildInvoice(array $c): array
    {
        $e = $c['expected'];
        $t = $c['buyer']['treatment'];
        $state = $c['buyer']['state'] ?? ($c['supply'] === 'intra' ? '33' : '27');
        $extra = ['document_type' => $c['doc_type']];
        if ($t === 'REGISTERED') {
            $extra += ['gstin' => $this->gstin($state, 'AABCB5555E'), 'gst_treatment' => 'REGISTERED'];
        } elseif ($t === 'SEZ') {
            $extra += ['gstin' => $this->gstin($state, 'AABCS6666F'), 'gst_treatment' => 'SEZ'];
        } elseif ($t === 'OVERSEAS') {
            $extra += ['gst_treatment' => 'OVERSEAS'];
        } else {
            $extra += ['gst_treatment' => 'UNREGISTERED', 'state_code' => $state];
        }
        $cust = $this->customer(1 + 100, 'Buyer '.$c['id'], $extra);

        $number = ($c['doc_type'] === 'BILL_OF_SUPPLY' ? 'BOS' : 'INV').'-000001/12/2026';
        $items = [];
        foreach ($c['items'] as $i => $it) {
            $l = $e['lines'][$i];
            $taxes = [];
            foreach ($l['components'] as $comp) {
                $taxes[] = [$comp['name'].' '.$comp['percent'].'%', $comp['percent'], $l['taxes'][$comp['name']]];
            }
            // invoice() computes line total as qty * price - discount: feed the stored (rounded) amount as price with qty 1
            $items[] = ['L'.$i, 1, $l['gross'], $l['item_discount'], '8471', $taxes];
        }

        $extraInv = ['total' => $e['grand_total'], 'base_total' => $e['grand_total']];
        if (! empty($c['rcm'])) {
            $extraInv['reverse_charge'] = true;
        }
        $pos = $c['supply'] === 'inter' && $t !== 'OVERSEAS' && $t !== 'SEZ' ? $state : null;
        if ($pos) {
            $extraInv['place_of_supply'] = $pos;
        }

        $id = $this->invoice(1, $number, $c['date'], $cust, $items, [], $e['discount_val'], 'SENT', $extraInv);

        return [$id, $number];
    }

    /** @dataProvider caseProvider */
    public function test_ledger_posting_matches_tally($c)
    {
        if (($c['engines'] ?? null) === ['reference']) {
            $this->record('ledger', $c, true, 'n/a');
            $this->markTestSkipped('tax-inclusive input is a feature the app does not have');
        }
        $e = $c['expected'];

        if (! empty($c['note_type'])) {
            // credit note: exact reverse of the invoice (Dr Sales, Dr tax, Cr AR)
            $rows = collect();
            foreach ($e['lines'] as $l) {
                foreach ($l['taxes'] as $name => $amt) {
                    $rows->push((object) ['name' => $name, 'amount' => $amt, 'tax_type_id' => null, 'gst_component' => in_array($name, ['CGST', 'SGST', 'IGST'], true) ? $name : null]);
                }
            }
            $note = (object) ['company_id' => 1, 'note_type' => 'CREDIT', 'total' => $e['total'], 'exchange_rate' => 1, 'base_total' => $e['total'], 'note_number' => 'CN-1', 'note_date' => $c['date'], 'customer_id' => 1, 'customer_name' => 'X'];
            $entry = (new SalesNotePostingService())->buildNoteEntry($note, $rows);
            $dr = collect($entry['lines'])->where('debit', '>', 0)->pluck('debit', 'account_code')->all();
            $cr = collect($entry['lines'])->where('credit', '>', 0)->pluck('credit', 'account_code')->all();
            $ok = ($dr['4100'] ?? null) === $e['sub_total'] - $e['discount_val'] && ($cr['1200'] ?? null) === $e['total']
                && ($dr['2200'] ?? 0) === ($e['lines'][0]['taxes']['CGST'] ?? 0);
            $this->record('ledger', $c, $ok);
            $this->assertTrue($ok, json_encode($entry));

            return;
        }

        [$id] = $this->buildInvoice($c);
        $inv = DB::table('invoices')->where('id', $id)->first();
        $inv->customer_name = 'B';
        $posting = new PostingService();
        $entry = $posting->buildInvoiceEntry($inv, $posting->invoiceTaxRows([$id])->get($id, collect()))['entry'];

        $want = ['1200' => ['d' => $e['grand_total'], 'c' => 0]];
        $net = $e['sub_total'] - $e['discount_val'];
        if ($net) {
            $want['4100'] = ['d' => 0, 'c' => $net];
        }
        $codes = ['CGST' => '2200', 'SGST' => '2210', 'IGST' => '2220', 'CESS' => '2240'];
        foreach ($e['lines'] as $l) {
            foreach ($l['taxes'] as $name => $amt) {
                $k = $codes[$name];
                $want[$k] = ['d' => 0, 'c' => ($want[$k]['c'] ?? 0) + $amt];
            }
        }
        if ($e['round_off']) {
            $want['4950'] = ['d' => $e['round_off'] < 0 ? -$e['round_off'] : 0, 'c' => $e['round_off'] > 0 ? $e['round_off'] : 0];
        }
        $got = [];
        foreach ($entry['lines'] as $l) {
            $got[$l['account_code']] = ['d' => $l['debit'], 'c' => $l['credit']];
        }
        ksort($want);
        ksort($got);
        $this->assertSame(array_sum(array_column($entry['lines'], 'debit')), array_sum(array_column($entry['lines'], 'credit')), 'journal balances');
        $this->record('ledger', $c, $want === $got, $want === $got ? '' : json_encode(['got' => $got, 'want' => $want]));
        $this->assertEquals($want, $got, $c['id']);
    }

    /** @dataProvider caseProvider */
    public function test_gstr1_placement_matches_tally($c)
    {
        if (($c['engines'] ?? null) === ['reference']) {
            $this->record('gstr1', $c, true, 'n/a');
            $this->markTestSkipped('tax-inclusive input is a feature the app does not have');
        }
        if (! empty($c['note_type'])) {
            // G4: the note reverses the invoice; it must land in CDNR (registered) / CDNUR (B2CL original) with the exact split
            [$invoiceId] = $this->buildInvoice($c);
            $e = $c['expected'];
            $items = [];
            foreach ($e['lines'] as $i => $l) {
                $taxes = [];
                foreach ($l['components'] as $comp) {
                    $taxes[] = [$comp['name'].' '.$comp['percent'].'%', $comp['percent'], $l['taxes'][$comp['name']]];
                }
                $items[] = ['L'.$i, 1, $l['line_total'], '8471', $taxes];
            }
            $this->note(1, 'CN-000001/12/2026', $c['date'], 101, $invoiceId, 'CREDIT', $items);
            $r = (new Gstr1Service(GstContext::for(1)))->build(substr($c['date'], 0, 8).'01', substr($c['date'], 0, 8).'31');
            $sec = $c['gstr1']['section'];

            $note = $sec === 'cdnr' ? array_values($r['cdnr'])[0][0] : $r['cdnur'][0];
            $sum = function (string $n) use ($e) {
                $s = 0;
                foreach ($e['lines'] as $l) {
                    $s += $l['taxes'][$n] ?? 0;
                }

                return $s;
            };
            $got = [$note['total'], array_sum(array_column($note['lines'], 'taxable')), array_sum(array_column($note['lines'], 'camt')), array_sum(array_column($note['lines'], 'samt')), array_sum(array_column($note['lines'], 'iamt')), $note['note_type'], $note['original_number']];
            $want = [$e['total'], $e['sub_total'] - $e['discount_val'], $sum('CGST'), $sum('SGST'), $sum('IGST'), 'C', 'INV-000001/12/2026'];
            $this->record('gstr1', $c, $got === $want, $got === $want ? '' : json_encode(['got' => $got, 'want' => $want, 'section' => $sec]));
            $this->assertSame($want, $got, $c['id'].' section '.$sec);
            $this->assertSame($sec === 'cdnr', $r['cdnr'] !== [], 'CDNR only for the registered recipient');
            $this->assertSame($sec === 'cdnur', $r['cdnur'] !== [], 'CDNUR only for the B2CL original');
            $this->assertSame([], $r['b2cs'], 'a note of a B2CL / B2B invoice never touches B2CS');

            return;
        }

        $this->buildInvoice($c);
        $e = $c['expected'];
        $r = (new Gstr1Service(GstContext::for(1)))->build(substr($c['date'], 0, 8).'01', substr($c['date'], 0, 8).'31');
        $sec = $c['gstr1']['section'];

        $net = $e['sub_total'] - $e['discount_val'];
        $sum = function (string $n) use ($e) {
            $s = 0;
            foreach ($e['lines'] as $l) {
                $s += $l['taxes'][$n] ?? 0;
            }

            return $s;
        };
        $inv = null;
        $got = null;
        switch ($sec) {
            case 'b2b':
                $inv = array_values($r['b2b'])[0][0] ?? null;
                break;
            case 'b2cl':
                $inv = array_values($r['b2cl'])[0][0] ?? null;
                break;
            case 'exp':
                $inv = $r['exp'][0] ?? null;
                break;
        }

        if (in_array($sec, ['b2b', 'b2cl', 'exp'], true)) {
            $this->assertNotNull($inv, $c['id'].' not in '.$sec);
            $taxable = array_sum(array_column($inv['lines'], 'taxable'));
            $got = [$taxable, array_sum(array_column($inv['lines'], 'camt')), array_sum(array_column($inv['lines'], 'samt')), array_sum(array_column($inv['lines'], 'iamt')), array_sum(array_column($inv['lines'], 'csamt')), $inv['reverse_charge']];
            $want = [$net, $sum('CGST'), $sum('SGST'), $sum('IGST'), $sum('CESS'), $c['gstr1']['rchrg']];
        } elseif ($sec === 'b2cs') {
            $this->assertCount(1, array_filter([$r['b2b'], $r['b2cl'], $r['exp']]) ?: [1], 'only B2CS');
            $got = [array_sum(array_column($r['b2cs'], 'taxable')), array_sum(array_column($r['b2cs'], 'camt')), array_sum(array_column($r['b2cs'], 'samt')), array_sum(array_column($r['b2cs'], 'iamt')), array_sum(array_column($r['b2cs'], 'csamt')), false];
            $want = [$net, $sum('CGST'), $sum('SGST'), $sum('IGST'), $sum('CESS'), false];
            $this->assertEmpty($r['b2b'] + $r['b2cl'] + $r['exp'], $c['id'].' must be B2CS only');
        } else { // nil
            $kind = $c['doc_type'] === 'BILL_OF_SUPPLY' ? 'expt_amt' : 'nil_amt';
            $got = [array_sum(array_column($r['nil'], $kind)), 0, 0, 0, 0, false];
            $want = [$net, 0, 0, 0, 0, false];
            $this->assertEmpty($r['b2b'] + $r['b2cl'] + $r['b2cs'] + $r['exp'], $c['id'].' nil only');
        }

        $ok = $got === $want;
        $this->record('gstr1', $c, $ok, $ok ? '' : json_encode(['got' => $got, 'want' => $want, 'section' => $sec]));
        $this->assertSame($want, $got, $c['id'].' section '.$sec);
    }
}
