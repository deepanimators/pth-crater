<?php

namespace Modules\GstCompliance\Http\Controllers;

use Illuminate\Http\Request;
use Modules\GstCompliance\Gsp\CredentialStore;
use Modules\GstCompliance\Gsp\GspClient;
use Modules\GstCompliance\Gsp\GspGateway;
use Modules\GstCompliance\Gsp\GspManager;
use Modules\GstCompliance\Gsp\GspSession;
use Modules\GstCompliance\Support\Audit;

/** GSP credentials. Secrets are write-only: no endpoint ever returns them. */
class CredentialsController extends BaseController
{
    public function index(CredentialStore $store)
    {
        $this->guard();

        return response()->json(['data' => $store->describe($this->companyId()), 'providers' => ['cleartax', 'mastersindia']]);
    }

    public function store(Request $request, CredentialStore $store, GspManager $manager)
    {
        $this->guard();

        $data = $request->validate([
            'gstin' => 'required|string|size:15',
            'provider' => 'required|string|in:cleartax,mastersindia,fake',
            'sandbox' => 'boolean',
            'einvoice_enabled' => 'boolean',
            'ewb_enabled' => 'boolean',
            'credentials' => 'required|array|max:12',
            'credentials.*' => 'nullable|string|max:500',
        ]);

        return $this->attempt(function () use ($data, $store, $manager) {
            $gstin = $this->ownGstin($data['gstin']);
            $manager->client($data['provider']); // refuses `fake` outside local/testing
            $store->save($this->companyId(), $gstin, $data['provider'], $data['credentials'], (bool) ($data['sandbox'] ?? true), $data['einvoice_enabled'] ?? null, $data['ewb_enabled'] ?? null);
            Audit::log('updated', $this->companyId(), 'GstGspCredentials', null, $gstin, [], ['provider' => $data['provider'], 'sandbox' => (bool) ($data['sandbox'] ?? true)]); // never the secrets

            return response()->json(['success' => true, 'data' => $store->describe($this->companyId())]);
        });
    }

    /** Authenticates against the GSP (no document is sent). */
    public function test(Request $request, GspGateway $gateway)
    {
        $this->guard();
        $data = $request->validate(['gstin' => 'required|string|size:15']);

        return $this->attempt(function () use ($data, $gateway) {
            $gstin = $this->ownGstin($data['gstin']);
            $gateway->call($this->companyId(), $gstin, function (GspClient $c, GspSession $s) {
                return [];
            });

            return response()->json(['success' => true]);
        });
    }
}
