<?php

namespace Crater\Services\Accounting;

use Crater\Models\CompanySetting;
use Crater\Models\Customer;
use Crater\Models\Invoice;
use Crater\Models\SalesNote;
use Crater\Services\Purchases\BillCalculator;
use Crater\Services\Purchases\PurchaseNumbers;
use Illuminate\Support\Facades\DB;

/**
 * Writes of sales credit notes and debit notes. Totals are always recomputed server-side from items and tax
 * types of THIS company (same arithmetic as bills/invoices); the ledger is (re)posted after the transaction commits.
 *
 * GST: every tax row is classed CGST / SGST / IGST / CESS / OTHER by name for the GSTR-1 CDNR split.
 * A note on a Bill of Supply (customer document type or BOS- invoice) carries no tax at all.
 */
class SalesNoteService
{
    /** @var SalesNotePostingService */
    protected $posting;

    public function __construct(SalesNotePostingService $posting)
    {
        $this->posting = $posting;
    }

    public function create(int $companyId, ?int $userId, string $type, array $data): SalesNote
    {
        $type = strtoupper($type) === SalesNote::TYPE_DEBIT ? SalesNote::TYPE_DEBIT : SalesNote::TYPE_CREDIT;

        $note = DB::transaction(function () use ($companyId, $userId, $type, $data) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('id');

            [$customer, $invoice] = $this->parties($companyId, $data);
            $header = $this->build($companyId, $type, $customer, $invoice, $data, null);

            if (! empty($data['note_number'])) {
                if (DB::table('sales_notes')->where('company_id', $companyId)->where('note_number', $data['note_number'])->exists()) {
                    throw new AccountingRuleException('The note number '.$data['note_number'].' is already used.');
                }
                $number = (string) $data['note_number'];
                $sequence = (int) DB::table('sales_notes')->where('company_id', $companyId)->max('sequence_number') + 1;
            } else {
                [$number, $sequence] = PurchaseNumbers::next($type === SalesNote::TYPE_DEBIT ? 'debit_note' : 'credit_note', $companyId);
            }

            $note = SalesNote::create($header['note'] + [
                'company_id' => $companyId,
                'customer_id' => $customer->id,
                'note_type' => $type,
                'note_number' => $number,
                'sequence_number' => $sequence,
                'status' => SalesNote::STATUS_ISSUED,
                'balance' => $header['note']['total'],
                'settled_amount' => 0,
                'unique_hash' => bin2hex(random_bytes(16)),
                'creator_id' => $userId,
            ] + (isset($data['external_ref']) ? ['external_ref' => (string) $data['external_ref']] : []));

            $this->writeLines($note, $header['calc'], $data);

            return $note;
        });

        $this->posting->safely('note', $note->id, $companyId);

        // credit note against an open invoice: apply straight away unless told not to
        if ($type === SalesNote::TYPE_CREDIT && $note->invoice_id && ($data['apply_to_invoice'] ?? true) !== false && ! in_array(($data['apply_to_invoice'] ?? true), ['0', 'false', 0], true)) {
            $due = (int) DB::table('invoices')->where('id', $note->invoice_id)->value('due_amount');
            $apply = min((int) $note->total, $due);
            if ($apply > 0 && DB::table('invoices')->where('id', $note->invoice_id)->value('status') !== 'DRAFT') {
                app(CreditSettlementService::class)->create($companyId, $userId, [
                    'source_type' => 'credit_note', 'source_id' => $note->id, 'kind' => 'APPLY',
                    'invoice_id' => $note->invoice_id, 'amount' => $apply, 'settle_date' => (string) $note->note_date,
                ]);
            }
        }

        return $this->fresh($note);
    }

    public function update(SalesNote $note, ?int $userId, array $data): SalesNote
    {
        $companyId = (int) $note->company_id;

        DB::transaction(function () use ($note, $companyId, $data) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('id');
            $note = SalesNote::lockForUpdate()->findOrFail($note->id);

            if (DB::table('credit_settlements')->where('company_id', $companyId)->whereIn('source_type', ['credit_note', 'debit_note'])->where('source_id', $note->id)->exists()) {
                throw new AccountingRuleException('This note was already applied, refunded or settled. Undo those first to edit it.');
            }

            [$customer, $invoice] = $this->parties($companyId, $data + ['customer_id' => $note->customer_id, 'invoice_id' => $note->invoice_id]);
            $header = $this->build($companyId, $note->note_type, $customer, $invoice, $data + ['exchange_rate' => $note->exchange_rate], $note);

            $update = $header['note'] + ['customer_id' => $customer->id, 'balance' => $header['note']['total']];
            if (! empty($data['note_number']) && $data['note_number'] !== $note->note_number) {
                if (DB::table('sales_notes')->where('company_id', $companyId)->where('note_number', $data['note_number'])->where('id', '<>', $note->id)->exists()) {
                    throw new AccountingRuleException('The note number '.$data['note_number'].' is already used.');
                }
                $update['note_number'] = $data['note_number'];
            }

            $note->update($update);
            $note->taxes()->delete();
            $note->items()->delete();
            $this->writeLines($note, $header['calc'], $data);
        });

        $this->posting->safely('note', $note->id, $companyId);

        return $this->fresh($note);
    }

    public function delete(SalesNote $note): void
    {
        $companyId = (int) $note->company_id;
        $id = $note->id;

        DB::transaction(function () use ($note, $companyId) {
            DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('id');

            if (DB::table('credit_settlements')->where('company_id', $companyId)->whereIn('source_type', ['credit_note', 'debit_note'])->where('source_id', $note->id)->exists()) {
                throw new AccountingRuleException('This note was already applied, refunded or settled. Undo those first to delete it.');
            }

            $note->delete();
        });

        $this->posting->safely('note', $id, $companyId);
    }

    // ------------------------------------------------------------------ internals

    /** @return array{0:Customer,1:?Invoice} */
    protected function parties(int $companyId, array $data): array
    {
        $customer = Customer::where('company_id', $companyId)->find($data['customer_id'] ?? 0);
        if (! $customer) {
            throw new AccountingRuleException('Select a customer of this company.');
        }

        $invoice = null;
        if (! empty($data['invoice_id'])) {
            $invoice = Invoice::where('company_id', $companyId)->where('customer_id', $customer->id)->find($data['invoice_id']);
            if (! $invoice) {
                throw new AccountingRuleException('The invoice does not belong to this customer.');
            }
            if ($invoice->status === 'DRAFT') {
                throw new AccountingRuleException('Issue (send) the invoice before raising a note against it.');
            }
        }

        return [$customer, $invoice];
    }

    /** @return array{note:array,calc:array} */
    protected function build(int $companyId, string $type, Customer $customer, ?Invoice $invoice, array $data, ?SalesNote $existing): array
    {
        $billOfSupply = $invoice
            ? strpos((string) $invoice->invoice_number, 'BOS-') === 0
            : $customer->document_type === 'BILL_OF_SUPPLY';

        if ($billOfSupply) {
            // Bill of Supply carries no tax
            $data['taxes'] = [];
            $data['items'] = array_map(function ($i) {
                $i['taxes'] = [];

                return $i;
            }, array_values($data['items'] ?? []));
            $data['tax_per_item'] = 'NO';
        }

        if (empty($data['items'])) {
            throw new AccountingRuleException('Add at least one line.');
        }

        $calc = $this->calculate($companyId, $data);

        if ($calc['total'] <= 0) {
            throw new AccountingRuleException('The note total must be greater than zero.');
        }

        if ($invoice && $type === SalesNote::TYPE_CREDIT) {
            $already = (int) DB::table('sales_notes')->where('company_id', $companyId)->where('invoice_id', $invoice->id)
                ->where('note_type', 'CREDIT')->when($existing, function ($q) use ($existing) {
                    $q->where('id', '<>', $existing->id);
                })->sum('total');

            if ($already + $calc['total'] > (int) $invoice->total) {
                throw new AccountingRuleException('Credit notes against '.$invoice->invoice_number.' would exceed the invoice total ('.number_format($invoice->total / 100, 2).', already credited '.number_format($already / 100, 2).').');
            }
        }

        // GST component split for GSTR-1 CDNR
        $split = ['CGST' => 0, 'SGST' => 0, 'IGST' => 0, 'CESS' => 0, 'OTHER' => 0];
        $allTaxes = $calc['taxes'];
        foreach ($calc['items'] as $row) {
            $allTaxes = array_merge($allTaxes, $row['taxes']);
        }
        foreach ($allTaxes as $t) {
            $split[self::component((string) $t['name'])] += (int) $t['amount'];
        }

        $reason = (string) ($data['reason_code'] ?? 'others');
        $reason = in_array($reason, SalesNote::REASONS, true) ? $reason : 'others';

        $currencyId = $invoice ? $invoice->currency_id : $customer->currency_id;
        $companyCurrency = CompanySetting::getSetting('currency', $companyId);
        $rate = $invoice ? (float) $invoice->exchange_rate
            : ((string) $currencyId !== (string) $companyCurrency ? (float) ($data['exchange_rate'] ?? 1) : 1.0);

        $supplier = isset($data['supplier_gstin']) ? strtoupper(trim((string) $data['supplier_gstin'])) : ($existing->supplier_gstin ?? null);
        if (! $supplier && $invoice) {
            $supplier = $this->invoiceGstin($invoice);
        }

        $note = [
            'invoice_id' => $invoice ? $invoice->id : null,
            'document_type' => $billOfSupply ? 'BILL_OF_SUPPLY' : 'INVOICE',
            'note_date' => $data['note_date'] ?? now()->toDateString(),
            'reason_code' => $reason,
            'reason' => $data['reason'] ?? null,
            'notes' => $data['notes'] ?? null,
            'place_of_supply' => ! empty($data['place_of_supply']) ? str_pad((string) $data['place_of_supply'], 2, '0', STR_PAD_LEFT) : null,
            'supplier_gstin' => $supplier ?: null,
            'recipient_gstin' => ! empty($data['recipient_gstin']) ? strtoupper(trim((string) $data['recipient_gstin'])) : null,
            'original_invoice_number' => $invoice ? $invoice->invoice_number : ($data['original_invoice_number'] ?? null),
            'original_invoice_date' => $invoice ? $invoice->invoice_date : ($data['original_invoice_date'] ?? null),
            'pre_gst' => ! empty($data['pre_gst']) && filter_var($data['pre_gst'], FILTER_VALIDATE_BOOLEAN),
            'tax_per_item' => $calc['tax_per_item'],
            'discount_type' => $calc['discount_type'],
            'discount' => $calc['discount'],
            'discount_val' => $calc['discount_val'],
            'sub_total' => $calc['sub_total'],
            'taxable_value' => $calc['sub_total'] - $calc['discount_val'],
            'tax' => $calc['tax'],
            'cgst_amount' => $split['CGST'],
            'sgst_amount' => $split['SGST'],
            'igst_amount' => $split['IGST'],
            'cess_amount' => $split['CESS'],
            'other_tax_amount' => $split['OTHER'],
            'total' => $calc['total'],
            'currency_id' => $currencyId,
            'exchange_rate' => $rate > 0 ? $rate : 1,
        ];

        return ['note' => $note, 'calc' => $calc];
    }

    /** arithmetic hook: the service API (credit notes split pro-rata of an invoice) supplies exact precomputed figures */
    protected function calculate(int $companyId, array $data): array
    {
        return BillCalculator::calculate($companyId, $data);
    }

    protected function writeLines(SalesNote $note, array $calc, array $data): void
    {
        $now = now();
        $input = array_values($data['items'] ?? []);

        foreach ($calc['items'] as $i => $row) {
            $item = $note->items()->create([
                'company_id' => $note->company_id,
                'item_id' => $row['item_id'],
                'name' => $row['name'],
                'description' => $row['description'],
                'hsn_sac' => isset($input[$i]['hsn_sac']) ? mb_substr((string) $input[$i]['hsn_sac'], 0, 20) : null,
                'unit_name' => $row['unit_name'],
                'quantity' => $row['quantity'],
                'price' => $row['price'],
                'discount_type' => $row['discount_type'],
                'discount' => $row['discount'],
                'discount_val' => $row['discount_val'],
                'tax' => $row['tax'],
                'total' => $row['total'],
            ]);

            foreach ($row['taxes'] as $t) {
                $this->taxRow($note, $item->id, $t, $now);
            }
        }

        foreach ($calc['taxes'] as $t) {
            $this->taxRow($note, null, $t, $now);
        }
    }

    protected function taxRow(SalesNote $note, ?int $itemId, array $t, $now): void
    {
        DB::table('sales_note_taxes')->insert([
            'sales_note_id' => $note->id,
            'sales_note_item_id' => $itemId,
            'company_id' => $note->company_id,
            'tax_type_id' => $t['tax_type_id'],
            'name' => $t['name'],
            'percent' => $t['percent'],
            'compound_tax' => $t['compound_tax'],
            'amount' => $t['amount'],
            'gst_component' => self::component((string) $t['name']),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** CGST | SGST | IGST | CESS | OTHER from a tax name (UTGST counts as SGST) */
    public static function component(string $name): string
    {
        $n = strtoupper($name);

        foreach (['CGST' => 'CGST', 'UTGST' => 'SGST', 'SGST' => 'SGST', 'IGST' => 'IGST', 'CESS' => 'CESS'] as $needle => $component) {
            if (strpos($n, $needle) !== false) {
                return $component;
            }
        }

        return 'OTHER';
    }

    /** the company GST number chosen on the invoice (custom field "GST No") */
    protected function invoiceGstin(Invoice $invoice): ?string
    {
        try {
            $value = DB::table('custom_field_values')
                ->join('custom_fields', 'custom_fields.id', '=', 'custom_field_values.custom_field_id')
                ->where('custom_fields.slug', 'CUSTOM_INVOICE_GST_NO')
                ->where('custom_field_values.company_id', $invoice->company_id)
                ->where('custom_field_values.custom_field_valuable_id', $invoice->id)
                ->where('custom_field_values.custom_field_valuable_type', Invoice::class)
                ->value('custom_field_values.string_answer');
        } catch (\Throwable $e) {
            return null;
        }

        $value = strtoupper(trim((string) $value));

        return preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $value) ? $value : null;
    }

    /**
     * GSTR-1 CDNR (registered recipient) / CDNUR (unregistered) rows: one row per note and GST rate.
     * Amounts are minor units in the company base currency.
     *
     * @return array<int,array<string,mixed>>
     */
    public function cdnrRows(int $companyId, string $from, string $to): array
    {
        $notes = SalesNote::with('customer:id,name', 'items.taxes', 'taxes')
            ->where('company_id', $companyId)->whereBetween('note_date', [$from, $to])
            ->orderBy('note_date')->orderBy('id')->get();

        $rows = [];
        foreach ($notes as $note) {
            $rate = (float) ($note->exchange_rate ?: 1);
            $conv = function ($v) use ($rate) {
                return (int) round($v * $rate);
            };

            // rate (sum of CGST/SGST/IGST percents) => [taxable, cess]
            $groups = [];
            $add = function (float $gstRate, int $taxable, int $cess) use (&$groups) {
                $key = rtrim(rtrim(number_format($gstRate, 2, '.', ''), '0'), '.') ?: '0';
                $groups[$key] = ['taxable' => ($groups[$key]['taxable'] ?? 0) + $taxable, 'cess' => ($groups[$key]['cess'] ?? 0) + $cess];
            };

            if ($note->tax_per_item === 'YES') {
                foreach ($note->items as $item) {
                    $gstRate = (float) $item->taxes->filter(function ($t) {
                        return in_array($t->gst_component, ['CGST', 'SGST', 'IGST'], true);
                    })->sum('percent');
                    $add($gstRate, (int) $item->total, (int) $item->taxes->where('gst_component', 'CESS')->sum('amount'));
                }
            } else {
                $gstRate = (float) $note->taxes->whereNull('sales_note_item_id')->filter(function ($t) {
                    return in_array($t->gst_component, ['CGST', 'SGST', 'IGST'], true);
                })->sum('percent');
                $add($gstRate, (int) $note->taxable_value, (int) $note->taxes->where('gst_component', 'CESS')->sum('amount'));
            }

            foreach ($groups as $gstRate => $g) {
                $rows[] = [
                    'recipient_gstin' => $note->recipient_gstin,
                    'registered' => (bool) $note->recipient_gstin,
                    'receiver_name' => optional($note->customer)->name,
                    'note_number' => $note->note_number,
                    'note_date' => (string) $note->note_date,
                    'note_type' => $note->note_type === SalesNote::TYPE_DEBIT ? 'D' : 'C',
                    'place_of_supply' => $note->place_of_supply,
                    'document_type' => $note->document_type,
                    'note_value' => $conv($note->total),
                    'rate' => (float) $gstRate,
                    'taxable_value' => $conv($g['taxable']),
                    'cess_amount' => $conv($g['cess']),
                    'original_invoice_number' => $note->original_invoice_number,
                    'original_invoice_date' => $note->original_invoice_date ? substr((string) $note->original_invoice_date, 0, 10) : null,
                    'reason' => $note->reason_code,
                    'pre_gst' => (bool) $note->pre_gst,
                ];
            }
        }

        return $rows;
    }

    public function fresh(SalesNote $note): SalesNote
    {
        return SalesNote::with('customer', 'invoice:id,invoice_number,invoice_date,total,due_amount', 'items.taxes', 'taxes', 'currency')->find($note->id);
    }

    /** settled_amount / balance / status from the settlements that exist now */
    public static function recompute(int $noteId): void
    {
        $note = DB::table('sales_notes')->where('id', $noteId)->first(['id', 'total', 'note_type']);
        if (! $note) {
            return;
        }

        $settled = (int) DB::table('credit_settlements')->whereIn('source_type', ['credit_note', 'debit_note'])->where('source_id', $noteId)->sum('amount');
        $balance = max(0, (int) $note->total - $settled);

        DB::table('sales_notes')->where('id', $noteId)->update([
            'settled_amount' => $settled,
            'balance' => $balance,
            'status' => $settled <= 0 ? SalesNote::STATUS_ISSUED : ($balance > 0 ? SalesNote::STATUS_PARTIAL : SalesNote::STATUS_SETTLED),
            'updated_at' => now(),
        ]);
    }
}
