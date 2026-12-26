<?php

namespace Modules\PaymentLinks\Http;

use Crater\Http\Controllers\V1\Admin\Accounting\AccountingController;
use Illuminate\Http\Request;
use Modules\PaymentLinks\Services\CredentialStore;
use Modules\PaymentLinks\Services\PaymentLinkException;
use Modules\PaymentLinks\Services\PaymentLinkService;

/** /api/v1/payment-links/* (module:payment-links, owner only, company bound). Secrets are write-only. */
class PaymentLinksController extends AccountingController
{
    protected $links;
    protected $credentials;

    public function __construct(PaymentLinkService $links, CredentialStore $credentials)
    {
        $this->links = $links;
        $this->credentials = $credentials;
    }

    /** RBAC module (config/rbac.php): view/create/edit-payment-links; the owner always passes. */
    protected function module(): string
    {
        return 'payment-links';
    }

    public function settings()
    {
        $this->guard();

        return response()->json($this->credentials->describe($this->companyId()));
    }

    public function saveSettings(Request $request)
    {
        $this->guard();
        $request->validate(['key_id' => 'nullable|string|max:100', 'key_secret' => 'nullable|string|max:200', 'webhook_secret' => 'nullable|string|max:200', 'enabled' => 'nullable|boolean']);

        $this->credentials->save($this->companyId(), $request->only(['key_id', 'key_secret', 'webhook_secret', 'enabled']));

        return response()->json($this->credentials->describe($this->companyId()));
    }

    public function index(Request $request)
    {
        $this->guard();

        return response()->json(['data' => $this->links->listForCompany($this->companyId(), $request->query('invoice_id') ? (int) $request->query('invoice_id') : null)]);
    }

    public function store(Request $request, $invoice)
    {
        $this->guard();
        $request->validate(['amount' => 'nullable|integer|min:100', 'expires_in_days' => 'nullable|integer|min:1|max:180', 'accept_partial' => 'nullable|boolean']);

        return $this->respond(function () use ($request, $invoice) {
            return response()->json($this->links->createForInvoice(
                $this->companyId(), (int) $invoice, $request->user()->id,
                $request->filled('amount') ? (int) $request->input('amount') : null,
                (int) $request->input('expires_in_days', 30), (bool) $request->input('accept_partial', true)
            ), 201);
        });
    }

    public function show($link)
    {
        $this->guard();

        return $this->respond(function () use ($link) {
            return response()->json($this->links->present((array) $this->links->find($this->companyId(), (int) $link)));
        });
    }

    public function cancel($link)
    {
        $this->guard();

        return $this->respond(function () use ($link) {
            return response()->json($this->links->cancel($this->companyId(), (int) $link));
        });
    }

    protected function respond(callable $fn)
    {
        try {
            return $fn();
        } catch (PaymentLinkException $e) {
            return $this->fail($e->getMessage(), 'payment_link_failed', in_array($e->getCode(), [404, 422, 502], true) ? $e->getCode() : 422);
        }
    }
}
