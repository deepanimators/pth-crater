<?php

namespace Crater\Services\ServiceApi;

use Crater\Models\CompanySetting;
use Crater\Models\Currency;
use Crater\Models\Customer;
use Crater\Models\CustomField;
use Crater\Models\Invoice;
use Crater\Models\TaxType;
use Crater\Services\Gst\GstContext;
use Crater\Support\Gst\GstSchema;
use Crater\Support\Gst\PlaceOfSupply;
use Illuminate\Support\Facades\DB;
use Vinkla\Hashids\Facades\Hashids;

/**
 * POST /invoices. The Hub's figures are never trusted: lines, GST split and totals are recomputed here
 * (GstInvoiceCalculator + the company's own tax types) and any drift is 422 total_mismatch. The invoice number is
 * assigned under the company row lock, inside the same transaction as the insert.
 */
class InvoiceService
{
    /** @var PaymentService */
    protected $payments;

    public function __construct(PaymentService $payments)
    {
        $this->payments = $payments;
    }

    /**
     * Recompute and compare. Pure over (request, customer, company tax types): no writes.
     *
     * @return array{calc:array,supply:array,tax_types:array<string,array>,bill_of_supply:bool}
     */
    public function prepare(int $companyId, Customer $customer, array $d): array
    {
        $billOfSupply = $customer->document_type === Customer::DOCUMENT_TYPE_BILL_OF_SUPPLY;

        $ctx = GstContext::for($companyId);
        $recipient = [
            'gstin' => $customer->gstin ?? null,
            'state_code' => $customer->state_code ?? null,
            'gst_treatment' => $customer->gst_treatment ?? null,
            'state_name' => DB::table('addresses')->where('customer_id', $customer->id)->where('type', 'billing')->value('state'),
        ];
        $supply = PlaceOfSupply::resolve($ctx->stateCode, $recipient, $d['place_of_supply']);

        // the combined rate the Hub applied to items that carry no rate of their own
        $default = 0;
        foreach ($d['taxes'] ?? [] as $t) {
            if (in_array($t['kind'], ['CGST', 'SGST'], true)) {
                $default += (int) $t['rate_bp'];
            } elseif ($t['kind'] === 'IGST') {
                $default = max($default, (int) $t['rate_bp']);
            }
        }

        $items = array_map(function ($i) {
            return ['quantity' => $i['quantity'], 'unit_price' => $i['unit_price'], 'tax_rate_bp' => $i['tax_rate_bp'] ?? null];
        }, $d['items']);

        $calc = GstInvoiceCalculator::calculate($items, $supply['supply'], $billOfSupply, $default);

        // decision: a zero-value invoice is refused (the Hub issues no invoice for free orders); a payment of 0 is impossible anyway
        if ($calc['total'] <= 0) {
            throw new ServiceApiException(422, 'zero_total_invoice', 'An invoice with a total of zero is not accepted.');
        }

        $sent = [];
        foreach ($d['taxes'] ?? [] as $t) {
            if ($t['kind'] !== 'NONE' && (int) $t['amount'] !== 0) {
                $sent[$t['kind']] = ($sent[$t['kind']] ?? 0) + (int) $t['amount'];
            }
        }

        $received = ['sub_total' => (int) $d['sub_total'], 'tax_total' => (int) $d['tax_total'], 'total' => (int) $d['total']];
        $expected = ['sub_total' => $calc['sub_total'], 'tax_total' => $calc['tax_total'], 'total' => $calc['total']];
        $adjust = 0;

        if ($received !== $expected) {
            // tax-inclusive prices: accept the Hub's tax when it is within 1 paisa per tax line (see reconcile())
            $ok = GstInvoiceCalculator::reconcile($calc, $sent, $received['sub_total'], $received['tax_total'], $received['total'], isset($d['paid']) ? (int) $d['paid']['amount'] : null);

            if (! $ok) {
                throw new ServiceApiException(422, 'total_mismatch', 'The recomputed totals differ from the totals sent.', [
                    'expected' => $expected + ['taxes' => $calc['taxes']],
                    'received' => $received,
                    'supply' => $supply['supply'],
                ]);
            }

            $calc = $ok['calc'];
            $adjust = $ok['adjust'];
            if (function_exists('request') && request()) {
                request()->attributes->set('tax_rounding_adjust', $adjust);
            }
        }

        // same total but a different CGST/SGST/IGST split (e.g. the Hub treated an inter-state sale as intra-state)
        $mine = [];
        foreach ($calc['taxes'] as $t) {
            if ($t['amount'] !== 0) {
                $mine[$t['kind']] = ($mine[$t['kind']] ?? 0) + $t['amount'];
            }
        }
        ksort($sent);
        ksort($mine);
        if ($sent !== $mine) {
            throw new ServiceApiException(422, 'tax_split_mismatch', 'The tax split (CGST/SGST/IGST) differs from the place-of-supply decision of TUC Book.', [
                'expected' => $calc['taxes'], 'received' => $d['taxes'] ?? [], 'supply' => $supply['supply'],
            ]);
        }

        return [
            'calc' => $calc,
            'supply' => $supply,
            'tax_types' => $this->resolveTaxTypes($companyId, $calc),
            'bill_of_supply' => $billOfSupply,
        ];
    }

    /**
     * Every CGST/SGST/IGST rate used must exist as a tax type of THIS company ("taxes in the row = taxes in the total").
     *
     * @return array<string,array{id:int,name:string,percent:float}> keyed "KIND|rate_bp"
     */
    public function resolveTaxTypes(int $companyId, array $calc): array
    {
        $found = [];
        $missing = [];

        foreach ($calc['taxes'] as $t) {
            $key = $t['kind'].'|'.$t['rate_bp'];
            $type = TaxType::where('company_id', $companyId)
                ->whereRaw('UPPER(name) LIKE ?', ['%'.$t['kind'].'%'])
                ->whereRaw('ABS(percent - ?) < 0.005', [$t['rate_bp'] / 100])
                ->orderBy('id')->first(['id', 'name', 'percent']);

            if ($type) {
                $found[$key] = ['id' => (int) $type->id, 'name' => $type->name, 'percent' => (float) $type->percent];
            } else {
                $missing[] = ['kind' => $t['kind'], 'percent' => $t['rate_bp'] / 100];
            }
        }

        if ($missing) {
            throw new ServiceApiException(422, 'tax_type_missing', 'The company has no matching GST tax type (Settings > Tax Types) for: '
                .implode(', ', array_map(function ($m) {
                    return $m['kind'].' '.$m['percent'].'%';
                }, $missing)), ['missing' => $missing]);
        }

        return $found;
    }

    /** Creates the invoice (and the inline payment) atomically. Posting to the ledger happens after the response (PostingQueue). */
    public function create(int $companyId, int $userId, string $ref, array $d): Invoice
    {
        $customer = Customer::where('company_id', $companyId)->where('external_ref', $d['customer_ref'])->first();
        if (! $customer) {
            throw new ServiceApiException(404, 'customer_not_found', 'No customer with this customer_ref. Upsert the customer first.', ['customer_ref' => $d['customer_ref']]);
        }

        $currency = Currency::where('code', strtoupper($d['currency']))->first();
        if (! $currency || (int) $currency->id !== (int) $customer->currency_id) {
            throw new ServiceApiException(422, 'currency_mismatch', 'The invoice currency must equal the currency of the customer.', ['currency' => $d['currency']]);
        }
        $companyCurrency = (string) CompanySetting::getSetting('currency', $companyId);
        $rate = 1.0;
        if ($companyCurrency !== '' && (string) $currency->id !== $companyCurrency) {
            if (empty($d['exchange_rate']) || (float) $d['exchange_rate'] <= 0) {
                throw new ServiceApiException(422, 'validation_failed', 'exchange_rate is required when the currency differs from the company currency.', ['exchange_rate' => ['required']]);
            }
            $rate = (float) $d['exchange_rate'];
        }

        $p = $this->prepare($companyId, $customer, $d);
        $calc = $p['calc'];

        return DB::transaction(function () use ($companyId, $userId, $ref, $d, $customer, $p, $calc, $rate) {
            NumberAllocator::lockCompany($companyId);

            $n = NumberAllocator::next(new Invoice(), $companyId, (int) $customer->id, 'invoice_number');
            $hasTax = $calc['tax_total'] > 0;

            $payload = GstSchema::only('invoices', [
                'invoice_date' => $d['invoice_date'],
                'due_date' => $d['due_date'] ?? null,
                'invoice_number' => $n['number'],
                'sequence_number' => $n['sequence'],
                'customer_sequence_number' => $n['customer_sequence'],
                'status' => Invoice::STATUS_SENT,
                'paid_status' => Invoice::STATUS_UNPAID,
                'sent' => true,
                'tax_per_item' => $hasTax ? 'YES' : 'NO',
                'discount_per_item' => 'NO',
                'notes' => $d['notes'] ?? null,
                'discount_type' => 'fixed',
                'discount' => 0,
                'discount_val' => 0,
                'sub_total' => $calc['sub_total'],
                'tax' => $calc['tax_total'],
                'total' => $calc['total'],
                'due_amount' => $calc['total'],
                'company_id' => $companyId,
                'creator_id' => $userId,
                'customer_id' => $customer->id,
                'template_name' => CompanySetting::getSetting('invoice_template', $companyId) ?: 'invoice1',
                'exchange_rate' => $rate,
                'base_discount_val' => 0,
                'base_sub_total' => GstInvoiceCalculator::base($calc['sub_total'], $rate),
                'base_total' => GstInvoiceCalculator::base($calc['total'], $rate),
                'base_tax' => GstInvoiceCalculator::base($calc['tax_total'], $rate),
                'base_due_amount' => GstInvoiceCalculator::base($calc['total'], $rate),
                'currency_id' => $customer->currency_id,
                'place_of_supply' => $p['supply']['pos'],
                'reverse_charge' => false,
                'external_ref' => $ref,
            ], ['place_of_supply', 'reverse_charge']);

            $invoice = Invoice::create($payload);
            $invoice->unique_hash = Hashids::connection(Invoice::class)->encode($invoice->id);
            $invoice->save();

            $rows = [];
            foreach (array_values($d['items']) as $i => $item) {
                $line = $calc['lines'][$i];
                $taxes = [];
                foreach ($line['taxes'] as $t) {
                    $type = $p['tax_types'][$t['kind'].'|'.$t['rate_bp']];
                    $taxes[] = ['tax_type_id' => $type['id'], 'name' => $type['name'], 'percent' => $type['percent'], 'compound_tax' => 0, 'amount' => $t['amount']];
                }
                $rows[] = [
                    'name' => $item['name'],
                    'description' => $item['description'] ?? null,
                    'quantity' => $item['quantity'],
                    'price' => (int) $item['unit_price'],
                    'discount_type' => 'fixed',
                    'discount' => 0,
                    'discount_val' => 0,
                    'tax' => array_sum(array_column($taxes, 'amount')),
                    'total' => $line['line_total'],
                    'hsn_sac' => $item['sac_hsn'] ?? null,
                    'taxes' => $taxes,
                ];
            }
            // G1: cross-check with the shared DocumentTotalsRecomputer. Warn-only here (never_enforce): the Hub contract
            // (GstInvoiceCalculator, docs/fixtures/gst-cases.json) is authoritative and differs by 1 paisa on odd tax totals (G2).
            $check = \Crater\Services\Documents\DocumentTotalsRecomputer::apply(
                'invoice',
                $companyId,
                $payload + ['customer_id' => $customer->id],
                $rows,
                [],
                ['source' => 'service_api', 'never_enforce' => true, 'create' => true]
            );
            \Crater\Services\Documents\DocumentTotalsRecomputer::report($check, $invoice, $companyId);

            Invoice::createItems($invoice, $rows);

            $this->sellerGstin($invoice, $companyId);

            if (! empty($d['paid'])) {
                $paymentRef = 'hub:payment:'.$d['paid']['gateway_payment_id'];
                $payment = $this->payments->record($invoice, $d['paid'], $paymentRef, $userId, $companyId);

                // the payment joins the durable external_ref ledger so a later POST /invoices/{id}/payments replays instead of duplicating
                DB::table('service_api_documents')->insertOrIgnore([
                    'company_id' => $companyId, 'external_ref' => $paymentRef, 'kind' => 'payment',
                    'request_hash' => ExternalRefGuard::hash('payment', PaymentService::fingerprint((int) $invoice->id, $d['paid'])),
                    'state' => 'done', 'document_id' => $payment->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            return $invoice->fresh();
        });
    }

    /** the invoice carries the seller GSTIN it was issued under (custom field "GST No") when the company uses it */
    protected function sellerGstin(Invoice $invoice, int $companyId): void
    {
        try {
            DB::transaction(function () use ($invoice, $companyId) { // savepoint: a failure must not poison the outer transaction
                $gstin = GstContext::for($companyId)->gstin;
                $field = $gstin ? CustomField::where('slug', 'CUSTOM_INVOICE_GST_NO')->where('company_id', $companyId)->first() : null;
                if ($field) {
                    $invoice->addCustomFields([['id' => $field->id, 'value' => $gstin]]);
                }
            });
        } catch (\Throwable $e) {
            // optional decoration: the GSTIN is also derivable from the company; never fail an invoice because of it
        }
    }
}
