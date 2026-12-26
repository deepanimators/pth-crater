<?php

namespace Modules\PublicApi\Http\Controllers\PublicV1;

use Crater\Http\Controllers\Controller;
use Crater\Http\Requests\CustomerRequest;
use Crater\Http\Requests\EstimatesRequest;
use Crater\Http\Requests\ExpenseRequest;
use Crater\Http\Requests\InvoicesRequest;
use Crater\Http\Requests\ItemsRequest;
use Crater\Http\Requests\PaymentRequest;
use Crater\Models\Customer;
use Crater\Models\Estimate;
use Crater\Models\Expense;
use Crater\Models\Invoice;
use Crater\Models\Item;
use Crater\Models\Payment;
use Crater\Services\Accounting\AccountingRuleException;
use Crater\Services\SerialNumberFormatter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Modules\PublicApi\Support\ApiException;
use Modules\PublicApi\Support\Serializer;

/**
 * /api/public/v1/{customers,items,invoices,estimates,payments,expenses}
 *
 * EVERY query is pinned to the API key's company (`company_id = key.company_id`); a record id of another tenant is
 * a plain 404. Writes reuse the internal FormRequests + model methods so validation, numbering and observers
 * (audit log, webhooks) behave exactly like the app.
 */
class ResourceController extends Controller
{
    /** resource => [model, serializer type, eager loads, allowed equality filters] */
    protected const RESOURCES = [
        'customers' => [Customer::class, 'customer', [], ['email']],
        'items' => [Item::class, 'item', [], ['name']],
        'invoices' => [Invoice::class, 'invoice', ['items'], ['customer_id', 'status', 'paid_status']],
        'estimates' => [Estimate::class, 'estimate', ['items'], ['customer_id', 'status']],
        'payments' => [Payment::class, 'payment', [], ['customer_id', 'invoice_id']],
        'expenses' => [Expense::class, 'expense', [], ['customer_id', 'expense_category_id']],
    ];

    // -- reads -----------------------------------------------------------------------------------

    public function index(Request $request)
    {
        [$class, $type, $with, $filters] = $this->resource($request);
        $companyId = $this->companyId($request);

        $limit = $this->limit($request);
        $table = (new $class)->getTable();

        $query = $class::query()->where($table.'.company_id', $companyId)->with($with)->orderBy($table.'.id');

        foreach ($filters as $filter) {
            if ($request->filled($filter)) {
                $query->where($table.'.'.$filter, (string) $request->query($filter));
            }
        }

        if ($cursor = $request->query('cursor')) {
            $query->where($table.'.id', '>', $this->decodeCursor((string) $cursor));
        }

        $rows = $query->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'data' => $rows->map(function ($m) use ($type) {
                return Serializer::resource($type, $m);
            })->values(),
            'has_more' => $hasMore,
            'next_cursor' => $hasMore ? $this->encodeCursor((int) $rows->last()->id) : null,
        ]);
    }

    public function show(Request $request, $id)
    {
        [, $type] = $this->resource($request);

        return response()->json(['data' => Serializer::resource($type, $this->find($request, $id))]);
    }

    // -- writes (customers, items, expenses) -----------------------------------------------------

    public function storeCustomer(Request $request)
    {
        $customer = Customer::createCustomer($this->form(CustomerRequest::class, $request));

        return response()->json(['data' => Serializer::resource('customer', $customer)], 201);
    }

    public function updateCustomer(Request $request, $id)
    {
        $customer = $this->find($request, $id, 'customers');
        $request->route()->setParameter('customer', $customer); // CustomerRequest's unique-email rule ignores this record

        $updated = Customer::updateCustomer($this->form(CustomerRequest::class, $request), $customer);

        if (is_string($updated)) {
            throw new ApiException(409, 'currency_locked', 'The currency cannot be changed once documents exist for this customer.');
        }

        return response()->json(['data' => Serializer::resource('customer', $updated)]);
    }

    public function storeItem(Request $request)
    {
        $item = Item::createItem($this->form(ItemsRequest::class, $request));

        return response()->json(['data' => Serializer::resource('item', $item)], 201);
    }

    public function updateItem(Request $request, $id)
    {
        $item = $this->find($request, $id, 'items');

        $updated = $item->updateItem($this->form(ItemsRequest::class, $request));

        return response()->json(['data' => Serializer::resource('item', $updated)]);
    }

    public function storeExpense(Request $request)
    {
        $expense = Expense::createExpense($this->form(ExpenseRequest::class, $request));

        return response()->json(['data' => Serializer::resource('expense', $expense)], 201);
    }

    public function updateExpense(Request $request, $id)
    {
        $expense = $this->find($request, $id, 'expenses');
        $expense->updateExpense($this->form(ExpenseRequest::class, $request));

        return response()->json(['data' => Serializer::resource('expense', $expense->fresh())]);
    }

    // -- writes (invoices, estimates, payments) ---------------------------------------------------
    // Same FormRequests + model methods as the admin app, so numbering (INV-/BOS- per customer document type), tax rules,
    // payment application / advances, period locks, ledger posting observers, audit log and webhooks behave identically.
    // Never sends e-mail and never lets the client set status / company / creator. POST needs an Idempotency-Key.

    public function storeInvoice(Request $request)
    {
        $this->prepareWrite($request, 'invoice_number', Invoice::class, ['discount_type' => 'fixed', 'discount' => 0, 'discount_val' => 0, 'template_name' => 'invoice1'], ['invoiceSend', 'subject', 'body'], null, true);

        $invoice = $this->guarded(function () use ($request) {
            return Invoice::createInvoice($this->form(InvoicesRequest::class, $request));
        });

        return response()->json(['data' => Serializer::resource('invoice', $invoice)], 201);
    }

    public function updateInvoice(Request $request, $id)
    {
        $invoice = $this->find($request, $id, 'invoices');
        $this->prepareWrite($request, 'invoice_number', Invoice::class, ['discount_type' => 'fixed', 'discount' => 0, 'discount_val' => 0, 'template_name' => 'invoice1'], ['invoiceSend', 'subject', 'body'], $invoice, false);
        $request->route()->setParameter('invoice', $invoice); // InvoicesRequest's unique-number rule ignores this record

        $updated = $this->guarded(function () use ($request, $invoice) {
            return $invoice->updateInvoice($this->form(InvoicesRequest::class, $request));
        });

        if (is_string($updated)) {
            throw new ApiException(409, $updated, 'The invoice cannot be changed this way: '.str_replace('_', ' ', $updated).'.');
        }

        return response()->json(['data' => Serializer::resource('invoice', $this->find($request, $invoice->id, 'invoices'))]);
    }

    public function storeEstimate(Request $request)
    {
        $this->prepareWrite($request, 'estimate_number', Estimate::class, ['discount_type' => 'fixed', 'discount' => 0, 'discount_val' => 0, 'template_name' => 'estimate1'], ['estimateSend', 'title', 'body'], null, true);

        $estimate = $this->guarded(function () use ($request) {
            return Estimate::createEstimate($this->form(EstimatesRequest::class, $request));
        });

        return response()->json(['data' => Serializer::resource('estimate', $estimate)], 201);
    }

    public function updateEstimate(Request $request, $id)
    {
        $estimate = $this->find($request, $id, 'estimates');
        $this->prepareWrite($request, 'estimate_number', Estimate::class, ['discount_type' => 'fixed', 'discount' => 0, 'discount_val' => 0, 'template_name' => 'estimate1'], ['estimateSend', 'title', 'body'], $estimate, false);
        $request->route()->setParameter('estimate', $estimate);

        $updated = $this->guarded(function () use ($request, $estimate) {
            return $estimate->updateEstimate($this->form(EstimatesRequest::class, $request));
        });

        return response()->json(['data' => Serializer::resource('estimate', $this->find($request, $updated->id, 'estimates'))]);
    }

    public function storePayment(Request $request)
    {
        $this->prepareWrite($request, 'payment_number', Payment::class, [], [], null, true);

        $payment = $this->guarded(function () use ($request) {
            return Payment::createPayment($this->form(PaymentRequest::class, $request));
        });

        return response()->json(['data' => Serializer::resource('payment', $payment)], 201);
    }

    public function updatePayment(Request $request, $id)
    {
        $payment = $this->find($request, $id, 'payments');
        $this->prepareWrite($request, 'payment_number', Payment::class, [], [], $payment, false);
        $request->route()->setParameter('payment', $payment);

        $updated = $this->guarded(function () use ($request, $payment) {
            return $payment->updatePayment($this->form(PaymentRequest::class, $request));
        });

        return response()->json(['data' => Serializer::resource('payment', $this->find($request, $updated->id, 'payments'))]);
    }

    /**
     * Normalise a document write before the FormRequest runs: drop client-controlled send/e-mail keys, apply safe defaults,
     * and number it with the app's own formatter when the client gave no number (on update an omitted number keeps the
     * existing one: numbers never change on edit).
     */
    protected function prepareWrite(Request $request, string $numberKey, string $modelClass, array $defaults, array $strip, $existing, bool $creating): void
    {
        if ($creating && ! $request->headers->get('Idempotency-Key')) {
            throw new ApiException(422, 'idempotency_key_required', 'Creating invoices, estimates and payments requires an Idempotency-Key header.');
        }

        foreach ($strip as $key) {
            $request->request->remove($key);
            $request->json()->remove($key);
        }

        $merge = [];
        foreach ($defaults as $key => $value) {
            if (! $request->has($key)) {
                $merge[$key] = $value;
            }
        }

        // line items: no discount / tax unless stated (the columns are NOT NULL)
        if (is_array($request->input('items'))) {
            $merge['items'] = array_map(function ($line) {
                return is_array($line) ? $line + ['discount_type' => 'fixed', 'discount' => 0, 'discount_val' => 0, 'tax' => 0] : $line;
            }, $request->input('items'));
        }

        if (! $request->filled($numberKey)) {
            if ($existing) {
                $merge[$numberKey] = $existing->{$numberKey};
            } elseif ($request->filled('customer_id') && is_scalar($request->input('customer_id'))) {
                $customer = Customer::where('company_id', $this->companyId($request))->find((int) $request->input('customer_id'));

                if ($customer) {
                    try {
                        $merge[$numberKey] = (new SerialNumberFormatter())->setModel(new $modelClass)
                            ->setCompany($this->companyId($request))->setCustomer($customer->id)->getNextNumber();
                    } catch (\Throwable $e) {
                        // no number format configured for this company: the FormRequest answers "number is required" (422)
                    }
                }
            }
        }

        $request->merge($merge);
    }

    /** Business-rule failures of the accounting layer (period lock, advances ...) are a 409, not a 500. */
    protected function guarded(callable $callback)
    {
        try {
            return $callback();
        } catch (AccountingRuleException $e) {
            throw new ApiException(409, 'accounting_rule', $e->getMessage());
        }
    }

    // -- helpers ---------------------------------------------------------------------------------

    protected function resource(Request $request, ?string $name = null): array
    {
        return self::RESOURCES[$name ?: $request->route('resource')];
    }

    protected function companyId(Request $request): int
    {
        return (int) $request->attributes->get('api_company_id');
    }

    protected function find(Request $request, $id, ?string $name = null)
    {
        [$class, , $with] = $this->resource($request, $name);
        $table = (new $class)->getTable();

        $model = $class::query()->where($table.'.company_id', $this->companyId($request))->with($with)->find((int) $id);

        if (! $model) {
            throw new ApiException(404, 'not_found', 'The requested resource does not exist.');
        }

        return $model;
    }

    protected function limit(Request $request): int
    {
        $limit = $request->query('limit', 25);

        if (! ctype_digit((string) $limit) || (int) $limit < 1 || (int) $limit > 100) {
            throw new ApiException(422, 'invalid_limit', 'limit must be an integer between 1 and 100.');
        }

        return (int) $limit;
    }

    protected function encodeCursor(int $id): string
    {
        return rtrim(strtr(base64_encode(json_encode(['id' => $id])), '+/', '-_'), '=');
    }

    protected function decodeCursor(string $cursor): int
    {
        $data = json_decode((string) base64_decode(strtr($cursor, '-_', '+/')), true);

        if (! is_array($data) || ! isset($data['id']) || ! is_int($data['id']) || $data['id'] < 0) {
            throw new ApiException(422, 'invalid_cursor', 'The cursor is malformed.');
        }

        return $data['id'];
    }

    /** Runs an internal FormRequest against the public request (same validation rules, same tenant header + acting user). */
    protected function form(string $class, Request $request): FormRequest
    {
        /** @var FormRequest $form */
        $form = $class::createFrom($request);
        $form->setContainer(app())->setRedirector(app('redirect'));
        $form->setUserResolver($request->getUserResolver());
        $form->headers->set('company', (string) $this->companyId($request)); // initialize() rebuilds headers from server vars
        $form->attributes->set('totals_source', 'public_api'); // G1: DocumentTotalsRecomputer log label (the same recompute runs for public API writes)
        $form->validateResolved();

        return $form;
    }
}
