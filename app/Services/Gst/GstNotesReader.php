<?php

namespace Crater\Services\Gst;

use Crater\Support\Gst\Gstin;
use Crater\Support\Gst\GstSchema;
use Crater\Support\Gst\PlaceOfSupply;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reads the credit / debit notes issued to customers (tables sales_notes, sales_note_items, sales_note_taxes, the same notes
 * SalesNotePostingService posts to the ledger) for a period and decides where GSTR-1 reports each one (G4):
 *
 *   cdnr        registered recipient: table 9B CDNR, whatever the original invoice was
 *   cdnur       unregistered recipient and the original invoice is an inter-state B2CL invoice or an export: table 9B CDNUR
 *                 (typ B2CL / EXPWP / EXPWOP)
 *   b2cs_adjust unregistered recipient and the original invoice is a B2CS invoice: no CDNUR row; the note is netted in the
 *                 B2CS table 7 (credit note = negative, debit note = positive) of the period the note is dated in
 *   nil_adjust  the same for a note without tax (Bill of Supply / nil rated): netted in table 8
 *
 * Source of the rule: GSTR-1 instructions on the GST portal (table 7 "B2CS ... net of debit/credit notes", table 9B "CDNUR is for
 * B2CL and export invoices only") read together with s.34 CGST Act and Rule 53 CGST Rules. The text of the instructions was
 * not fetched in this environment (no portal access): the reading is flagged for CA review in
 * docs/enterprise-platform/22-gst-vs-tally-verification.md.
 *
 * Money is minor units in the company base currency (notes carry only an exchange_rate: amounts are converted with it).
 * Credit notes are reported with POSITIVE values and ntty = C; the sign is applied only when netting into B2CS / nil.
 */
class GstNotesReader
{
    /** @var GstContext */
    private $ctx;

    public function __construct(GstContext $ctx)
    {
        $this->ctx = $ctx;
    }

    /** @return array<int,array> */
    public function notes(string $from, string $to): array
    {
        if (! Schema::hasTable('sales_notes')) {
            return [];
        }

        $q = DB::table('sales_notes')
            ->leftJoin('customers', 'customers.id', '=', 'sales_notes.customer_id')
            ->where('sales_notes.company_id', $this->ctx->companyId)
            ->where('sales_notes.note_date', '>=', $from)
            ->where('sales_notes.note_date', '<=', $to)
            ->orderBy('sales_notes.note_date')->orderBy('sales_notes.id')
            ->select('sales_notes.*', 'customers.name as customer_name', 'customers.document_type as customer_document_type')
            ->selectRaw($this->customerColumn('gstin', 'customer_gstin'))
            ->selectRaw($this->customerColumn('state_code', 'customer_state_code'))
            ->selectRaw($this->customerColumn('gst_treatment', 'customer_treatment'));

        if ($this->ctx->filterByGstin) {
            $q->where('sales_notes.supplier_gstin', $this->ctx->gstin);
        }

        $notes = $q->get();
        if ($notes->isEmpty()) {
            return [];
        }

        $ids = $notes->pluck('id')->all();
        $items = $this->items($ids);
        $taxes = $this->taxes($ids);
        $states = $this->billingStates($notes->pluck('customer_id')->filter()->unique()->all());
        $reader = new GstSalesReader($this->ctx);
        $originals = $reader->invoicesByIds($notes->pluck('invoice_id')->all());

        $out = [];
        foreach ($notes as $note) {
            $out[] = $this->build($note, $items[$note->id] ?? [], $taxes[$note->id] ?? ['invoice' => [], 'item' => []], $states[$note->customer_id] ?? null,
                $note->invoice_id ? ($originals[(int) $note->invoice_id] ?? null) : null, $reader);
        }

        return $out;
    }

    private function build(object $note, array $items, array $taxes, ?string $billingState, ?array $orig, GstSalesReader $reader): array
    {
        $rate = (float) ($note->exchange_rate ?: 1);
        $convert = abs($rate - 1) > 1e-9 && $rate > 0;
        $conv = function ($v) use ($rate, $convert) {
            return $convert ? (int) round($v * $rate) : (int) $v;
        };
        $warnings = [];

        $total = $conv((int) $note->total);
        $net = $conv((int) ($note->taxable_value ?: ((int) $note->sub_total - (int) $note->discount_val)));
        $isBos = ($note->document_type ?? '') === 'BILL_OF_SUPPLY' || ($note->customer_document_type ?? '') === 'BILL_OF_SUPPLY';

        // lines: the discounted note value allocated over the items by value (same rule as invoices), taxes exact / pro rata
        $lines = [];
        $sumItems = 0;
        foreach ($items as $it) {
            $sumItems += $conv((int) $it->total);
        }
        $allocated = 0;
        $count = count($items);
        foreach ($items as $i => $it) {
            $raw = $conv((int) $it->total);
            $taxable = $sumItems > 0 ? ($i === $count - 1 ? $net - $allocated : (int) round($raw * $net / $sumItems)) : ($i === 0 ? $net : 0);
            $allocated += $taxable;
            $lines[$i] = [
                'item_id' => $it->item_id, 'description' => (string) $it->name, 'hsn' => (string) ($it->hsn_sac ?: ($it->item_hsn ?? '')),
                'uqc' => $this->uqc($it->unit_name ?? null), 'qty' => (float) $it->quantity, 'taxable' => $taxable, 'rate' => 0.0,
                'iamt' => 0, 'camt' => 0, 'samt' => 0, 'csamt' => 0, 'other_tax' => 0, '_item_id' => $it->id,
            ];
        }
        if (! $lines && $net !== 0) {
            $lines[0] = ['item_id' => null, 'description' => 'Note '.$note->note_number, 'hsn' => '', 'uqc' => 'OTH', 'qty' => 1.0, 'taxable' => $net,
                'rate' => 0.0, 'iamt' => 0, 'camt' => 0, 'samt' => 0, 'csamt' => 0, 'other_tax' => 0, '_item_id' => null];
        }

        $conv2 = function (array $rows) use ($conv) {
            foreach ($rows as $r) {
                $r->base_amount = $conv((int) $r->amount);
            }

            return $rows;
        };
        $taxes['invoice'] = $conv2($taxes['invoice']);
        foreach ($taxes['item'] as $k => $rows) {
            $taxes['item'][$k] = $conv2($rows);
        }
        $reader->applyTaxes($lines, $taxes, true);

        $hasIgst = array_sum(array_column($lines, 'iamt')) !== 0;
        $hasSplit = array_sum(array_column($lines, 'camt')) + array_sum(array_column($lines, 'samt')) !== 0;
        $taxed = $hasIgst || $hasSplit || array_sum(array_column($lines, 'csamt')) !== 0;

        // recipient and place of supply: the note's own fields, then the original invoice, then the customer
        $gstin = Gstin::normalize($note->recipient_gstin) ?: Gstin::normalize($note->customer_gstin) ?: ($orig['ctin'] ?? null);
        $recipient = ['gstin' => $gstin, 'state_code' => $note->customer_state_code, 'state_name' => $billingState, 'gst_treatment' => $note->customer_treatment];
        $explicitPos = ! empty($note->place_of_supply) ? $note->place_of_supply : ($orig['pos'] ?? null);
        $expected = PlaceOfSupply::resolve($this->ctx->stateCode, $recipient, $explicitPos);

        $supply = $expected['supply'];
        if ($hasIgst && $supply !== PlaceOfSupply::EXPORT) {
            $supply = PlaceOfSupply::INTER;
        } elseif ($hasSplit) {
            $supply = PlaceOfSupply::INTRA;
        } elseif ($supply === PlaceOfSupply::UNDETERMINED) {
            $supply = $orig['supply'] ?? PlaceOfSupply::INTRA;
        }
        $pos = $explicitPos ? Gstin::canonicalState($explicitPos) : $expected['pos'];
        $pos = $pos ?: $this->ctx->stateCode;

        $treatment = $expected['treatment'];
        $registered = in_array($treatment, ['REGISTERED', 'COMPOSITION', 'SEZ'], true) && $gstin;
        if (in_array($treatment, ['REGISTERED', 'COMPOSITION', 'SEZ'], true) && ! $gstin) {
            $warnings[] = 'registered_customer_without_gstin';
            $treatment = 'UNREGISTERED';
        }

        $limit = (string) $note->note_date < (string) config('gst.b2cl_threshold_changed_on', '2024-08-01')
            ? (int) config('gst.b2cl_threshold_before', 25000000) : (int) config('gst.b2cl_threshold');

        $section = null;
        $cdnurType = null;
        if ($registered) {
            $section = 'cdnr';
        } elseif ($orig && $orig['category'] === 'B2B' && $orig['ctin']) {
            $section = 'cdnr';
            $gstin = $orig['ctin'];
        } elseif ($orig) {
            if ($orig['category'] === 'EXP') {
                $section = 'cdnur';
            } elseif ($orig['category'] === 'B2CL') {
                $section = 'cdnur';
                $cdnurType = 'B2CL';
            } else {
                $section = $taxed ? 'b2cs_adjust' : 'nil_adjust';
            }
        } elseif ($treatment === 'OVERSEAS' || $supply === PlaceOfSupply::EXPORT) {
            $section = 'cdnur';
        } elseif ($supply === PlaceOfSupply::INTER && $total > $limit) {
            $section = 'cdnur';
            $cdnurType = 'B2CL';
        } else {
            $section = $taxed ? 'b2cs_adjust' : 'nil_adjust';
        }
        if ($section === 'cdnur' && $cdnurType === null) {
            $cdnurType = $hasIgst ? 'EXPWP' : 'EXPWOP';
        }

        $origNumber = $orig['number'] ?? (string) $note->original_invoice_number;
        $origDate = $orig['date'] ?? ($note->original_invoice_date ? substr((string) $note->original_invoice_date, 0, 10) : '');
        if (in_array($section, ['cdnr', 'cdnur'], true) && ($origNumber === '' || $origDate === '')) {
            $warnings[] = 'note_without_original_invoice';
        }
        foreach ($lines as $l) {
            if ($l['other_tax'] !== 0) {
                $warnings[] = 'non_gst_tax_present';
                break;
            }
        }

        foreach ($lines as &$l) {
            unset($l['_item_id']);
            $l['nil'] = ($l['rate'] <= 0.0 && $l['iamt'] === 0 && $l['camt'] === 0 && $l['samt'] === 0 && $l['csamt'] === 0);
            $l['nil_kind'] = $isBos ? config('gst.bill_of_supply_as', 'exempt') : 'nil';
        }
        unset($l);

        return [
            'id' => (int) $note->id,
            'number' => (string) $note->note_number,
            'date' => (string) $note->note_date,
            'note_type' => $note->note_type === 'DEBIT' ? 'D' : 'C',
            'total' => $total,
            'net' => $net,
            'ctin' => $gstin,
            'treatment' => $treatment,
            'pos' => $pos,
            'supply' => $supply,
            'section' => $section,
            'cdnur_type' => $cdnurType,
            'reverse_charge' => false,
            'bill_of_supply' => $isBos,
            'pre_gst' => ! empty($note->pre_gst) && $note->pre_gst !== 'f' && $note->pre_gst !== '0',
            'original_number' => $origNumber,
            'original_date' => $origDate,
            'original_category' => $orig['category'] ?? null,
            'customer_name' => $note->customer_name,
            'lines' => array_values($lines),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    // ------------------------------------------------------------------ queries

    private function items(array $ids): array
    {
        $out = [];
        $hasItemHsn = GstSchema::has('items', 'hsn_sac');
        foreach (array_chunk($ids, 400) as $chunk) {
            $q = DB::table('sales_note_items')->leftJoin('items', 'items.id', '=', 'sales_note_items.item_id')
                ->whereIn('sales_note_items.sales_note_id', $chunk)->orderBy('sales_note_items.id')->select('sales_note_items.*');
            if ($hasItemHsn) {
                $q->addSelect('items.hsn_sac as item_hsn');
            }
            foreach ($q->get() as $row) {
                $out[$row->sales_note_id][] = $row;
            }
        }

        return $out;
    }

    private function taxes(array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 400) as $chunk) {
            foreach (DB::table('sales_note_taxes')->whereIn('sales_note_id', $chunk)->orderBy('id')->get(['id', 'sales_note_id', 'sales_note_item_id', 'name', 'percent', 'amount']) as $t) {
                if ($t->sales_note_item_id) {
                    $out[$t->sales_note_id]['item'][$t->sales_note_item_id][] = $t;
                } else {
                    $out[$t->sales_note_id]['invoice'][] = $t;
                }
            }
        }
        foreach ($out as &$o) {
            $o += ['invoice' => [], 'item' => []];
        }

        return $out;
    }

    private function billingStates(array $customerIds): array
    {
        $out = [];
        foreach (array_chunk($customerIds, 400) as $chunk) {
            foreach (DB::table('addresses')->whereIn('customer_id', $chunk)->where('type', 'billing')->get(['customer_id', 'state']) as $a) {
                $out[$a->customer_id] = $a->state;
            }
        }

        return $out;
    }

    private function uqc($unit): string
    {
        $unit = strtolower(trim((string) $unit));

        return $unit === '' ? 'OTH' : (string) config('gst.uqc.'.$unit, 'OTH');
    }

    private function customerColumn(string $col, string $alias): string
    {
        return (GstSchema::has('customers', $col) ? 'customers.'.$col : 'NULL').' as '.$alias;
    }
}
