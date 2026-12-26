<?php

namespace Crater\Services\Gst;

use Crater\Support\Gst\Gstin;
use Crater\Support\Gst\PlaceOfSupply;
use Illuminate\Support\Facades\DB;

/**
 * Reads issued (non-draft) invoices of a company for a date range and normalises them into GST lines.
 *
 * Money is minor units (x100) in the company base currency (base_* columns are used when the invoice was raised at an
 * exchange rate other than 1, exactly like PostingService, so the totals tie to the ledger).
 *
 * The GST components actually charged are taken from `taxes.name` (CGST / SGST / UTGST / IGST / CESS), the same
 * convention the ledger uses to pick accounts 2200 / 2210 / 2220. Manual tax types therefore keep working: the report
 * reflects what was charged and raises a warning when it differs from what place-of-supply logic would have chosen.
 */
class GstSalesReader
{
    /** @var GstContext */
    private $ctx;

    public function __construct(GstContext $ctx)
    {
        $this->ctx = $ctx;
    }

    /**
     * @return array<int,array> invoices, each with `lines` and `warnings`
     */
    public function invoices(string $from, string $to): array
    {
        $query = $this->baseQuery()
            ->where('invoices.status', '!=', 'DRAFT')
            ->where('invoices.invoice_date', '>=', $from)
            ->where('invoices.invoice_date', '<=', $to)
            ->orderBy('invoices.invoice_date')
            ->orderBy('invoices.id');

        if ($this->ctx->filterByGstin) {
            $query->whereIn('invoices.id', function ($q) {
                $q->select('custom_field_values.custom_field_valuable_id')
                    ->from('custom_field_values')
                    ->join('custom_fields', 'custom_fields.id', '=', 'custom_field_values.custom_field_id')
                    ->where('custom_fields.company_id', $this->ctx->companyId)
                    ->where('custom_fields.slug', 'CUSTOM_INVOICE_GST_NO')
                    ->where('custom_field_values.custom_field_valuable_type', 'Crater\\Models\\Invoice')
                    ->where('custom_field_values.string_answer', $this->ctx->gstin);
            });
        }

        return $this->hydrate($query->get());
    }

    /**
     * The same normalised invoices for explicit ids (any date): used to find out where an invoice a credit/debit note
     * refers to was reported (B2B / B2CL / B2CS / export). Never filters by status or period.
     *
     * @return array<int,array> keyed by invoice id
     */
    public function invoicesByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (! $ids) {
            return [];
        }
        $out = [];
        foreach ($this->hydrate($this->baseQuery()->whereIn('invoices.id', $ids)->orderBy('invoices.id')->get()) as $inv) {
            $out[$inv['id']] = $inv;
        }

        return $out;
    }

    private function baseQuery()
    {
        return DB::table('invoices')
            ->leftJoin('customers', 'customers.id', '=', 'invoices.customer_id')
            ->where('invoices.company_id', $this->ctx->companyId)
            ->select('invoices.*', 'customers.name as customer_name', 'customers.document_type as customer_document_type')
            ->selectRaw($this->customerColumn('customers', 'gstin', 'customer_gstin'))
            ->selectRaw($this->customerColumn('customers', 'state_code', 'customer_state_code'))
            ->selectRaw($this->customerColumn('customers', 'gst_treatment', 'customer_treatment'));
    }

    private function hydrate($invoices): array
    {
        if ($invoices->isEmpty()) {
            return [];
        }

        $ids = $invoices->pluck('id')->all();
        $items = $this->itemsByInvoice($ids);
        $taxes = $this->taxesByInvoice($ids);
        $states = $this->billingStates($invoices->pluck('customer_id')->filter()->unique()->all());

        $out = [];
        foreach ($invoices as $inv) {
            $out[] = $this->build($inv, $items[$inv->id] ?? [], $taxes[$inv->id] ?? ['invoice' => [], 'item' => []], $states[$inv->customer_id] ?? null);
        }

        return $out;
    }

    // ------------------------------------------------------------------ build

    private function build(object $inv, array $items, array $taxes, ?string $billingState): array
    {
        $base = abs((float) ($inv->exchange_rate ?? 1) - 1) > 1e-9 && (float) $inv->exchange_rate > 0;
        $warnings = [];

        $total = (int) ($base ? $inv->base_total : $inv->total);
        $net = (int) ($base ? $inv->base_sub_total : $inv->sub_total) - (int) ($base ? $inv->base_discount_val : $inv->discount_val);
        $isBos = strpos((string) $inv->invoice_number, 'BOS-') === 0 || ($inv->customer_document_type ?? '') === 'BILL_OF_SUPPLY';
        $reverse = ! empty($inv->reverse_charge) && $inv->reverse_charge !== 'f' && $inv->reverse_charge !== '0';

        $recipient = [
            'gstin' => Gstin::normalize($inv->customer_gstin),
            'state_code' => $inv->customer_state_code,
            'state_name' => $billingState,
            'gst_treatment' => $inv->customer_treatment,
        ];
        $explicitPos = ! empty($inv->place_of_supply) ? $inv->place_of_supply : null;
        $expected = PlaceOfSupply::resolve($this->ctx->stateCode, $recipient, $explicitPos);

        // allocate the net sales value over the lines
        $lines = [];
        $sumItems = 0;
        foreach ($items as $it) {
            $sumItems += (int) ($base ? $it->base_total : $it->total);
        }

        $allocated = 0;
        $count = count($items);
        foreach ($items as $i => $it) {
            $raw = (int) ($base ? $it->base_total : $it->total);
            if ($sumItems > 0) {
                $taxable = ($i === $count - 1) ? $net - $allocated : (int) round($raw * $net / $sumItems);
            } else {
                $taxable = ($i === 0) ? $net : 0;
            }
            $allocated += $taxable;

            $lines[$i] = [
                'item_id' => $it->item_id,
                'description' => (string) $it->name,
                'hsn' => (string) ($it->hsn_sac ?? $it->item_hsn ?? ''),
                'uqc' => $this->uqc($it->unit_name ?? null),
                'qty' => (float) $it->quantity,
                'taxable' => $taxable,
                'rate' => 0.0,
                'iamt' => 0, 'camt' => 0, 'samt' => 0, 'csamt' => 0,
                'other_tax' => 0,
                '_item_id' => $it->id,
            ];
        }

        if (! $lines && $net !== 0) {
            // an invoice without lines (should not happen): keep the money visible
            $lines[0] = ['item_id' => null, 'description' => 'Invoice '.$inv->invoice_number, 'hsn' => '', 'uqc' => 'OTH', 'qty' => 1.0,
                'taxable' => $net, 'rate' => 0.0, 'iamt' => 0, 'camt' => 0, 'samt' => 0, 'csamt' => 0, 'other_tax' => 0, '_item_id' => null];
            $warnings[] = 'invoice_without_lines';
        }

        $this->applyTaxes($lines, $taxes, $base);

        $hasIgst = array_sum(array_column($lines, 'iamt')) !== 0;
        $hasSplit = array_sum(array_column($lines, 'camt')) + array_sum(array_column($lines, 'samt')) !== 0;
        $chargedSupply = $hasIgst ? PlaceOfSupply::INTER : ($hasSplit ? PlaceOfSupply::INTRA : null);

        $supply = $expected['supply'];
        if ($chargedSupply !== null) {
            if ($supply === PlaceOfSupply::EXPORT) {
                // export with IGST (WPAY) stays an export
            } elseif ($supply !== $chargedSupply && $supply !== PlaceOfSupply::UNDETERMINED) {
                $warnings[] = 'tax_type_differs_from_place_of_supply';
                $supply = $chargedSupply;
            } elseif ($supply === PlaceOfSupply::UNDETERMINED) {
                $supply = $chargedSupply;
            }
        }
        if ($supply === PlaceOfSupply::UNDETERMINED) {
            $warnings[] = 'supplier_state_unknown';
            $supply = PlaceOfSupply::INTRA;
        }

        $pos = $explicitPos ? Gstin::canonicalState($explicitPos) : $expected['pos'];
        if (! $pos) {
            $pos = $this->ctx->stateCode;
        }

        $treatment = $expected['treatment'];
        if (in_array($treatment, ['REGISTERED', 'COMPOSITION', 'SEZ'], true) && ! $recipient['gstin']) {
            $warnings[] = 'registered_customer_without_gstin';
            $treatment = 'UNREGISTERED';
        }

        foreach ($lines as $l) {
            if ($l['other_tax'] !== 0) {
                $warnings[] = 'non_gst_tax_present';
                break;
            }
        }
        foreach ($lines as $l) {
            if ($l['taxable'] !== 0 && $l['rate'] > 0 && $l['hsn'] === '') {
                $warnings[] = 'missing_hsn_sac';
                break;
            }
        }

        // category of the invoice
        if ($supply === PlaceOfSupply::EXPORT || $treatment === 'OVERSEAS') {
            $category = 'EXP';
        } elseif (in_array($treatment, ['REGISTERED', 'COMPOSITION', 'SEZ'], true)) {
            $category = 'B2B';
        } else {
            // the B2CL limit was Rs 2.5 lakh until 31-Jul-2024 and Rs 1 lakh from 1-Aug-2024 (Notification 12/2024-CT)
            $limit = (string) $inv->invoice_date < (string) config('gst.b2cl_threshold_changed_on', '2024-08-01')
                ? (int) config('gst.b2cl_threshold_before', 25000000)
                : (int) config('gst.b2cl_threshold');
            $category = ($supply === PlaceOfSupply::INTER && $total > $limit) ? 'B2CL' : 'B2CS';
        }

        foreach ($lines as &$l) {
            unset($l['_item_id']);
            $l['nil'] = ($l['rate'] <= 0.0 && $l['iamt'] === 0 && $l['camt'] === 0 && $l['samt'] === 0 && $l['csamt'] === 0);
            $l['nil_kind'] = $isBos ? config('gst.bill_of_supply_as', 'exempt') : 'nil';
        }
        unset($l);

        return [
            'id' => (int) $inv->id,
            'number' => (string) $inv->invoice_number,
            'date' => (string) $inv->invoice_date,
            'total' => $total,
            'net' => $net,
            'customer_id' => $inv->customer_id,
            'customer_name' => $inv->customer_name,
            'ctin' => $recipient['gstin'],
            'treatment' => $treatment,
            'pos' => $pos,
            'supply' => $supply,
            'category' => $category,
            'reverse_charge' => $reverse,
            'bill_of_supply' => $isBos,
            'currency_converted' => $base,
            'lines' => array_values($lines),
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /** Attach tax amounts + rate to the lines (item taxes exactly; invoice-level taxes pro rata, remainder on the last line). */
    public function applyTaxes(array &$lines, array $taxes, bool $base): void
    {
        $marks = (array) config('gst.component_markers');

        // item level: exact
        foreach ($lines as $i => &$l) {
            foreach ($taxes['item'][$l['_item_id']] ?? [] as $t) {
                $this->addTax($l, $t, (int) ($base ? $t->base_amount : $t->amount), $marks, true);
            }
        }
        unset($l);

        // invoice level: allocate on taxable value
        $keys = array_keys($lines);
        $sumTaxable = array_sum(array_column($lines, 'taxable'));
        foreach ($taxes['invoice'] as $t) {
            $amount = (int) ($base ? $t->base_amount : $t->amount);
            $left = $amount;
            foreach ($keys as $n => $k) {
                $share = ($n === count($keys) - 1) ? $left
                    : ($sumTaxable > 0 ? (int) round($amount * $lines[$k]['taxable'] / $sumTaxable) : 0);
                $left -= $share;
                $this->addTax($lines[$k], $t, $share, $marks, $lines[$k]['taxable'] !== 0);
            }
        }
    }

    private function addTax(array &$line, object $tax, int $amount, array $marks, bool $countRate): void
    {
        $name = strtoupper((string) $tax->name);
        $field = null;
        foreach ($marks as $marker => $f) {
            if (strpos($name, $marker) !== false) {
                $field = $f;
                break;
            }
        }

        if ($field === null) {
            $line['other_tax'] += $amount;

            return;
        }

        $line[$field] += $amount;

        if ($field !== 'csamt' && $countRate) {
            $line['rate'] = round($line['rate'] + (float) $tax->percent, 2);
        }
    }

    // ------------------------------------------------------------------ queries

    private function itemsByInvoice(array $ids): array
    {
        $hasHsn = \Crater\Support\Gst\GstSchema::has('invoice_items', 'hsn_sac');
        $hasItemHsn = \Crater\Support\Gst\GstSchema::has('items', 'hsn_sac');
        $out = [];

        foreach (array_chunk($ids, 400) as $chunk) {
            $q = DB::table('invoice_items')
                ->leftJoin('items', 'items.id', '=', 'invoice_items.item_id')
                ->leftJoin('units', 'units.id', '=', 'items.unit_id')
                ->whereIn('invoice_items.invoice_id', $chunk)
                ->orderBy('invoice_items.id')
                ->select('invoice_items.*', 'units.name as unit_name');
            if ($hasItemHsn) {
                $q->addSelect('items.hsn_sac as item_hsn');
            }
            foreach ($q->get() as $row) {
                if (! $hasHsn) {
                    $row->hsn_sac = null;
                }
                $row->hsn_sac = $row->hsn_sac ?: ($row->item_hsn ?? null);
                $out[$row->invoice_id][] = $row;
            }
        }

        return $out;
    }

    private function taxesByInvoice(array $ids): array
    {
        $out = [];

        foreach (array_chunk($ids, 400) as $chunk) {
            $rows = DB::table('taxes')
                ->leftJoin('invoice_items', 'invoice_items.id', '=', 'taxes.invoice_item_id')
                ->where(function ($q) use ($chunk) {
                    $q->whereIn('taxes.invoice_id', $chunk)->orWhereIn('invoice_items.invoice_id', $chunk);
                })
                ->orderBy('taxes.id')
                ->get(['taxes.id', 'taxes.name', 'taxes.percent', 'taxes.amount', 'taxes.base_amount', 'taxes.invoice_id',
                    'taxes.invoice_item_id', DB::raw('invoice_items.invoice_id as item_invoice_id')]);

            foreach ($rows as $t) {
                if ($t->invoice_id) {
                    $out[$t->invoice_id]['invoice'][] = $t;
                } else {
                    $out[$t->item_invoice_id]['item'][$t->invoice_item_id][] = $t;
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

    /** `customers.col` when the GST migration has run, else NULL (code ships before DDL). */
    private function customerColumn(string $table, string $col, string $alias): string
    {
        return (\Crater\Support\Gst\GstSchema::has($table, $col) ? $table.'.'.$col : 'NULL').' as '.$alias;
    }
}
