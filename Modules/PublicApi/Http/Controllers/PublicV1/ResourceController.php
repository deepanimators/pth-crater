<?php

namespace Modules\PublicApi\Http\Controllers\PublicV1;

use Crater\Http\Controllers\Controller;
use Crater\Http\Requests\CustomerRequest;
use Crater\Http\Requests\ExpenseRequest;
use Crater\Http\Requests\ItemsRequest;
use Crater\Models\Customer;
use Crater\Models\Estimate;
use Crater\Models\Expense;
use Crater\Models\Invoice;
use Crater\Models\Item;
use Crater\Models\Payment;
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
        $form->validateResolved();

        return $form;
    }
}
