<?php

namespace Crater\Services\ServiceApi;

use Carbon\Carbon;
use Crater\Models\Customer;
use Crater\Models\Invoice;
use Crater\Models\SalesNote;
use Crater\Services\Accounting\AccountingRuleException;
use Crater\Services\Accounting\CreditSettlementService;
use Crater\Support\Gst\PlaceOfSupply;
use Illuminate\Support\Facades\DB;

/**
 * POST /credit-notes — a GST credit note against a service-created invoice, plus the refund settlement.
 *
 * Works through the existing sales-notes domain logic (SalesNoteService / CreditSettlementService). The
 * `module:accounting` licence gate lives on the admin ROUTES only, so a service call never meets it: credit notes are
 * statutory tax documents the seller must be able to issue, and they post to the ledger whenever the company's
 * `accounting_enabled` setting is not NO (the same switch invoices and payments follow). Nothing here is paywalled.
 */
class CreditNoteService
{
    public const REASONS = [
        'SERVICE_CANCELLED' => 'sales_return',
        'DUPLICATE' => 'correction_in_invoice',
        'GOODWILL' => 'post_sale_discount',
        'CHARGEBACK' => 'sales_return',
        'OTHER' => 'others',
    ];

    /** products above this many minor units would overflow the pro-rata integer arithmetic (3 crore rupees) */
    protected const MAX_TOTAL = GstInvoiceCalculator::MAX_TOTAL;

    /** @var ServiceSalesNotes */
    protected $notes;

    /** @var CreditSettlementService */
    protected $settlements;

    /** @var InvoiceService */
    protected $invoices;

    /** @var PaymentService */
    protected $payments;

    public function __construct(ServiceSalesNotes $notes, CreditSettlementService $settlements, InvoiceService $invoices, PaymentService $payments)
    {
        $this->notes = $notes;
        $this->settlements = $settlements;
        $this->invoices = $invoices;
        $this->payments = $payments;
    }

    /**
     * Check + issue + refund run in ONE transaction that takes `companies FOR UPDATE` first (the order LedgerService and
     * SalesNoteService use: companies -> invoice -> settlement) and then locks the invoice row, so two parallel credit
     * notes with different external_refs can never both pass the "still creditable / refundable" checks.
     */
    public function create(int $companyId, int $userId, string $ref, array $d): SalesNote
    {
        return DB::transaction(function () use ($companyId, $userId, $ref, $d) {
            NumberAllocator::lockCompany($companyId);

            $invoice = Invoice::where('company_id', $companyId)->where('external_ref', $d['invoice_ref'])->lockForUpdate()->first();
            if (! $invoice) {
                throw new ServiceApiException(404, 'invoice_not_found', 'No invoice with this invoice_ref.', ['invoice_ref' => $d['invoice_ref']]);
            }
            if ($invoice->status === Invoice::STATUS_DRAFT) {
                throw new ServiceApiException(422, 'invoice_not_issued', 'The invoice is still a draft.');
            }

            $customer = Customer::where('company_id', $companyId)->findOrFail($invoice->customer_id);

            // retry of a half-finished attempt: the note exists, only the refund may still be missing
            $note = SalesNote::where('company_id', $companyId)->where('external_ref', $ref)->first();

            if (! $note) {
                $calc = ! empty($d['items'])
                    ? $this->fromItems($companyId, $invoice, $d['items'], $customer)
                    : $this->proRata($companyId, $invoice, (int) $d['amount']);

                $this->assertWithinInvoice($companyId, $invoice, $calc['total']);
                if (! empty($d['refund'])) {
                    $this->assertRefundable($companyId, $invoice, $calc['total'], (int) $d['refund']['amount']);
                }

                $note = $this->issue($companyId, $userId, $ref, $invoice, $customer, $d, $calc);
            }

            if (! empty($d['refund'])) {
                $this->refund($companyId, $userId, $note, $invoice, $d['refund']);
            }

            return SalesNote::find($note->id);
        });
    }

    // ------------------------------------------------------------------ steps

    protected function issue(int $companyId, int $userId, string $ref, Invoice $invoice, Customer $customer, array $d, array $calc): SalesNote
    {
        $reasonCode = self::REASONS[$d['reason_code']];
        $date = ! empty($d['refund']['refunded_at'])
            ? Carbon::parse($d['refund']['refunded_at'])->setTimezone('Asia/Kolkata')->toDateString()
            : Carbon::now('Asia/Kolkata')->toDateString();

        $data = [
            'customer_id' => $customer->id,
            'invoice_id' => $invoice->id,
            'note_date' => $date,
            'reason_code' => $reasonCode,
            'reason' => mb_substr('['.$d['reason_code'].'] '.($d['reason'] ?? ''), 0, 500),
            'place_of_supply' => $invoice->place_of_supply,
            'recipient_gstin' => $customer->gstin ?: null,
            'external_ref' => $ref,
            // with a cash refund the credit is settled by the refund below, never silently applied to an open balance first
            'apply_to_invoice' => empty($d['refund']),
            'items' => $calc['input'],
            '_precomputed' => $calc['calc'],
        ];

        try {
            return $this->notes->create($companyId, $userId, 'CREDIT', $data);
        } catch (AccountingRuleException $e) {
            throw new ServiceApiException(422, 'accounting_rule', $e->getMessage());
        }
    }

    protected function refund(int $companyId, int $userId, SalesNote $note, Invoice $invoice, array $r): void
    {
        $amount = (int) $r['amount'];

        $done = DB::table('credit_settlements')->where('company_id', $companyId)->where('source_type', 'credit_note')
            ->where('source_id', $note->id)->where('kind', 'REFUND')->where('reference', $r['gateway_refund_id'])->exists();

        if (! $done) {
            $method = $this->payments->method($companyId, $r['method']);

            try {
                $this->settlements->create($companyId, $userId, [
                    'source_type' => 'credit_note', 'source_id' => $note->id, 'kind' => 'REFUND', 'amount' => $amount,
                    'settle_date' => Carbon::parse($r['refunded_at'])->setTimezone('Asia/Kolkata')->toDateString(),
                    'payment_method_id' => $method->id, 'reference' => $r['gateway_refund_id'],
                ]);
            } catch (AccountingRuleException $e) {
                throw new ServiceApiException(422, 'exceeds_invoice', $e->getMessage());
            }
        }

        // what the refund did not consume reduces an open balance of the same invoice
        $balance = (int) DB::table('sales_notes')->where('id', $note->id)->value('balance');
        $due = (int) DB::table('invoices')->where('id', $invoice->id)->value('due_amount');
        $apply = min($balance, $due);
        if ($apply > 0) {
            try {
                $this->settlements->create($companyId, $userId, [
                    'source_type' => 'credit_note', 'source_id' => $note->id, 'kind' => 'APPLY', 'invoice_id' => $invoice->id,
                    'amount' => $apply, 'settle_date' => (string) $note->note_date,
                ]);
            } catch (AccountingRuleException $e) {
                throw new ServiceApiException(422, 'accounting_rule', $e->getMessage());
            }
        }
    }

    // ------------------------------------------------------------------ limits

    protected function assertWithinInvoice(int $companyId, Invoice $invoice, int $total): void
    {
        $already = (int) DB::table('sales_notes')->where('company_id', $companyId)->where('invoice_id', $invoice->id)->where('note_type', 'CREDIT')->sum('total');

        if ($total <= 0 || $already + $total > (int) $invoice->total) {
            throw new ServiceApiException(422, 'exceeds_invoice', 'The credit note would exceed what remains creditable on the invoice.', [
                'invoice_total' => (int) $invoice->total, 'already_credited' => $already, 'requested' => $total,
                'creditable' => max(0, (int) $invoice->total - $already),
            ]);
        }
    }

    /** the cash refunded can never exceed the cash received (minus refunds already made) nor the credit note itself */
    protected function assertRefundable(int $companyId, Invoice $invoice, int $noteTotal, int $refund): void
    {
        $paid = (int) DB::table('payments')->where('company_id', $companyId)->where('invoice_id', $invoice->id)->sum('amount');
        $noteIds = DB::table('sales_notes')->where('company_id', $companyId)->where('invoice_id', $invoice->id)->where('note_type', 'CREDIT')->pluck('id');
        $refunded = (int) DB::table('credit_settlements')->where('company_id', $companyId)->where('source_type', 'credit_note')
            ->whereIn('source_id', $noteIds)->where('kind', 'REFUND')->sum('amount');

        if ($refund > $noteTotal || $refund > $paid - $refunded) {
            throw new ServiceApiException(422, 'exceeds_invoice', 'The refund is larger than the credit note or than what was paid and not yet refunded.', [
                'refund' => $refund, 'credit_note_total' => $noteTotal, 'paid' => $paid, 'already_refunded' => $refunded,
            ]);
        }
    }

    // ------------------------------------------------------------------ figures

    /**
     * Split a tax-inclusive amount over the original invoice lines and tax rows in proportion to their value, with the
     * largest-remainder method so the parts add up to exactly $amount.
     *
     * @return array{calc:array,input:array,total:int}
     */
    public function proRata(int $companyId, Invoice $invoice, int $amount): array
    {
        $items = DB::table('invoice_items')->where('invoice_id', $invoice->id)->orderBy('id')->get();
        $taxRows = DB::table('taxes')->where('company_id', $companyId)->where(function ($q) use ($invoice, $items) {
            $q->where('invoice_id', $invoice->id)->orWhereIn('invoice_item_id', $items->pluck('id'));
        })->orderBy('id')->get();

        $parts = [];
        foreach ($items as $i => $item) {
            $parts[] = ['kind' => 'line', 'item' => $i, 'weight' => (int) $item->total];
        }
        foreach ($taxRows as $t) {
            $index = $t->invoice_item_id ? $items->search(function ($it) use ($t) {
                return $it->id == $t->invoice_item_id;
            }) : null;
            $parts[] = ['kind' => 'tax', 'item' => $index === false ? null : $index, 'row' => $t, 'weight' => (int) $t->amount];
        }

        $weight = array_sum(array_column($parts, 'weight'));
        if ($weight !== (int) $invoice->total || (int) $invoice->discount_val !== 0) {
            throw new ServiceApiException(422, 'unsupported_invoice', 'The invoice carries a discount or inconsistent totals and cannot be credited by amount.');
        }
        if ($weight > self::MAX_TOTAL) {
            throw new ServiceApiException(422, 'amount_too_large', 'The invoice is too large for pro-rata credit by amount.');
        }

        $shares = self::allocate($amount, array_column($parts, 'weight'));

        $rows = [];
        $input = [];
        foreach ($items as $i => $item) {
            $rows[$i] = [
                'item_id' => null, 'expense_category_id' => null, 'account_id' => null, 'name' => $item->name, 'description' => $item->description,
                'unit_name' => $item->unit_name ?? null, 'quantity' => 1.0, 'price' => 0, 'discount_type' => 'fixed', 'discount' => 0.0,
                'discount_val' => 0, 'tax' => 0, 'total' => 0, 'taxes' => [],
            ];
            $input[$i] = ['name' => $item->name, 'hsn_sac' => $item->hsn_sac ?? null];
        }

        $invoiceTaxes = [];
        foreach ($parts as $k => $part) {
            $share = $shares[$k];
            if ($part['kind'] === 'line') {
                $rows[$part['item']]['price'] = $share;
                $rows[$part['item']]['total'] = $share;

                continue;
            }

            $t = $part['row'];
            $tax = ['tax_type_id' => $t->tax_type_id, 'name' => $t->name, 'percent' => (float) $t->percent, 'compound_tax' => (int) $t->compound_tax, 'amount' => $share];
            if ($part['item'] === null) {
                $invoiceTaxes[] = $tax;
            } else {
                $rows[$part['item']]['taxes'][] = $tax;
                $rows[$part['item']]['tax'] += $share;
            }
        }

        // a line whose whole share is zero (tiny credit) is dropped; input stays aligned with the calc rows
        $keep = array_keys(array_filter($rows, function ($r) {
            return $r['total'] > 0 || $r['tax'] > 0;
        }));
        $rows = array_values(array_intersect_key($rows, array_flip($keep)));
        $input = array_values(array_intersect_key($input, array_flip($keep)));

        return $this->wrap($invoice, $rows, $invoiceTaxes, $input, $amount);
    }

    /** @param  array<int,array{name:string,quantity:float|int,unit_price:int,sac_hsn?:string,description?:string,tax_rate_bp?:int}>  $items */
    public function fromItems(int $companyId, Invoice $invoice, array $items, ?Customer $customer = null): array
    {
        $names = DB::table('taxes')->where('company_id', $companyId)->where(function ($q) use ($invoice) {
            $q->where('invoice_id', $invoice->id)->orWhereIn('invoice_item_id', DB::table('invoice_items')->where('invoice_id', $invoice->id)->select('id'));
        })->pluck('name')->map(function ($n) {
            return strtoupper($n);
        });

        $customer = $customer ?: Customer::where('company_id', $companyId)->find($invoice->customer_id);
        $billOfSupply = $customer && $customer->document_type === Customer::DOCUMENT_TYPE_BILL_OF_SUPPLY;
        $supply = $names->contains(function ($n) {
            return strpos($n, 'IGST') !== false;
        }) ? PlaceOfSupply::INTER : ($names->isNotEmpty() ? PlaceOfSupply::INTRA : PlaceOfSupply::INTER);

        $calc = GstInvoiceCalculator::calculate(array_map(function ($i) {
            return ['quantity' => $i['quantity'], 'unit_price' => $i['unit_price'], 'tax_rate_bp' => $i['tax_rate_bp'] ?? 0];
        }, $items), $supply, $billOfSupply, 0);

        $this->assertTaxWithinInvoice($companyId, $invoice, $calc);

        $types = $this->invoices->resolveTaxTypes($companyId, $calc);

        $rows = [];
        $input = [];
        foreach (array_values($items) as $i => $item) {
            $line = $calc['lines'][$i];
            $taxes = [];
            foreach ($line['taxes'] as $t) {
                $type = $types[$t['kind'].'|'.$t['rate_bp']];
                $taxes[] = ['tax_type_id' => $type['id'], 'name' => $type['name'], 'percent' => $type['percent'], 'compound_tax' => 0, 'amount' => $t['amount']];
            }
            $rows[] = [
                'item_id' => null, 'expense_category_id' => null, 'account_id' => null, 'name' => $item['name'], 'description' => $item['description'] ?? null,
                'unit_name' => null, 'quantity' => (float) $item['quantity'], 'price' => (int) $item['unit_price'], 'discount_type' => 'fixed', 'discount' => 0.0,
                'discount_val' => 0, 'tax' => array_sum(array_column($taxes, 'amount')), 'total' => $line['line_total'], 'taxes' => $taxes,
            ];
            $input[] = ['name' => $item['name'], 'hsn_sac' => $item['sac_hsn'] ?? null];
        }

        return $this->wrap($invoice, $rows, [], $input, $calc['total']);
    }

    /** a credit note can never carry more CGST/SGST/IGST than the invoice still has (per kind, minus earlier credit notes) */
    protected function assertTaxWithinInvoice(int $companyId, Invoice $invoice, array $calc): void
    {
        $kindOf = function ($name) {
            $n = strtoupper((string) $name);
            foreach (['CGST', 'SGST', 'IGST'] as $k) {
                if (strpos($n, $k) !== false) {
                    return $k;
                }
            }

            return 'OTHER';
        };

        $remaining = [];
        $itemIds = DB::table('invoice_items')->where('invoice_id', $invoice->id)->pluck('id');
        foreach (DB::table('taxes')->where('company_id', $companyId)->where(function ($q) use ($invoice, $itemIds) {
            $q->where('invoice_id', $invoice->id)->orWhereIn('invoice_item_id', $itemIds);
        })->get(['name', 'amount']) as $t) {
            $remaining[$kindOf($t->name)] = ($remaining[$kindOf($t->name)] ?? 0) + (int) $t->amount;
        }

        $noteIds = DB::table('sales_notes')->where('company_id', $companyId)->where('invoice_id', $invoice->id)->where('note_type', 'CREDIT')->pluck('id');
        foreach (DB::table('sales_note_taxes')->whereIn('sales_note_id', $noteIds)->get(['name', 'amount']) as $t) {
            $remaining[$kindOf($t->name)] = ($remaining[$kindOf($t->name)] ?? 0) - (int) $t->amount;
        }

        foreach ($calc['taxes'] as $t) {
            $left = max(0, $remaining[$t['kind']] ?? 0);
            if ($t['amount'] > $left) {
                throw new ServiceApiException(422, 'exceeds_invoice', 'The credit note would carry more '.$t['kind'].' than remains on the invoice.', [
                    'kind' => $t['kind'], 'requested' => $t['amount'], 'creditable_tax' => $left,
                ]);
            }
        }
    }

    protected function wrap(Invoice $invoice, array $rows, array $invoiceTaxes, array $input, int $total): array
    {
        $sub = array_sum(array_column($rows, 'total'));
        $tax = array_sum(array_column($rows, 'tax')) + array_sum(array_column($invoiceTaxes, 'amount'));

        return [
            'total' => $total,
            'input' => $input,
            'calc' => [
                'items' => $rows, 'taxes' => $invoiceTaxes, 'sub_total' => $sub, 'discount_type' => 'fixed', 'discount' => 0.0, 'discount_val' => 0,
                'tax' => $tax, 'total' => $sub + $tax, 'tax_per_item' => $invoiceTaxes ? 'NO' : 'YES',
            ],
        ];
    }

    /**
     * Largest-remainder allocation of $amount in proportion to $weights (integers >= 0); the shares sum to $amount.
     *
     * @param  int[]  $weights
     * @return int[]
     */
    public static function allocate(int $amount, array $weights): array
    {
        $total = array_sum($weights);
        if ($total <= 0) {
            return array_fill(0, count($weights), 0);
        }

        $shares = [];
        $remainders = [];
        $q = intdiv($amount, $total);
        $r = $amount % $total;

        foreach ($weights as $k => $w) {
            $shares[$k] = $q * $w + intdiv($r * $w, $total);
            $remainders[$k] = ($r * $w) % $total;
        }

        $left = $amount - array_sum($shares);
        $order = array_keys($weights);
        usort($order, function ($a, $b) use ($remainders) {
            return [$remainders[$b], $a] <=> [$remainders[$a], $b];
        });
        for ($i = 0; $i < $left; $i++) {
            $shares[$order[$i]]++;
        }

        return $shares;
    }
}
