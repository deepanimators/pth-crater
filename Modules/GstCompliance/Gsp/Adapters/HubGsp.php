<?php

namespace Modules\GstCompliance\Gsp\Adapters;

use Crater\Support\Modules\HubCredentialClient;
use Illuminate\Support\Facades\Http;
use Modules\GstCompliance\Gsp\GspClient;
use Modules\GstCompliance\Gsp\GspCredentials;
use Modules\GstCompliance\Gsp\GspException;
use Modules\GstCompliance\Gsp\GspSession;
use Modules\GstCompliance\Gsp\GspToken;

/**
 * GSP calls relayed through the TUC Now hub, which holds the vendor secrets. The session token is the hub service token
 * (never a vendor credential). The wire contract (POST {proxy}/{operation}, normalised results as in GspClient) is what the hub
 * still has to build; see docs/enterprise-platform/20-hub-credentials.md.
 */
class HubGsp implements GspClient
{
    public function authenticate(GspCredentials $credentials): GspToken
    {
        return new GspToken((string) $credentials->secret('service_token'), time() + 120);
    }

    public function generateIrn(GspSession $session, array $payload, string $idempotencyKey): array
    {
        return $this->call($session, 'generate-irn', ['payload' => $payload], $idempotencyKey);
    }

    public function getIrn(GspSession $session, string $irn): array
    {
        return $this->call($session, 'get-irn', ['irn' => $irn]);
    }

    public function cancelIrn(GspSession $session, string $irn, string $reasonCode, string $remark): array
    {
        return $this->call($session, 'cancel-irn', ['irn' => $irn, 'reason_code' => $reasonCode, 'remark' => $remark]);
    }

    public function generateEwb(GspSession $session, array $payload, string $idempotencyKey): array
    {
        return $this->call($session, 'generate-ewb', ['payload' => $payload], $idempotencyKey);
    }

    public function updateEwbVehicle(GspSession $session, string $ewbNo, array $partB): array
    {
        return $this->call($session, 'update-ewb-vehicle', ['ewb_no' => $ewbNo, 'part_b' => $partB]);
    }

    public function extendEwb(GspSession $session, string $ewbNo, array $extension): array
    {
        return $this->call($session, 'extend-ewb', ['ewb_no' => $ewbNo, 'extension' => $extension]);
    }

    public function cancelEwb(GspSession $session, string $ewbNo, string $reasonCode, string $remark): array
    {
        return $this->call($session, 'cancel-ewb', ['ewb_no' => $ewbNo, 'reason_code' => $reasonCode, 'remark' => $remark]);
    }

    public function getEwb(GspSession $session, string $ewbNo): array
    {
        return $this->call($session, 'get-ewb', ['ewb_no' => $ewbNo]);
    }

    public function getGstr2b(GspSession $session, string $period): array
    {
        return $this->call($session, 'gstr2b', ['period' => $period]);
    }

    public function setImsActions(GspSession $session, array $actions): array
    {
        return $this->call($session, 'ims-actions', ['actions' => $actions]);
    }

    protected function call(GspSession $session, string $operation, array $body, ?string $idempotencyKey = null): array
    {
        $url = app(HubCredentialClient::class)->proxyUrl('gsp');
        if (! $url) {
            throw new GspException(GspException::PERMANENT, 'The TUC Now GSP relay is not configured.', 'hub_not_configured');
        }

        $req = Http::withToken($session->token->token)->acceptJson()->asJson()->timeout(30)->withoutRedirecting();
        if ($idempotencyKey) {
            $req = $req->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }
        $res = $req->post($url.'/'.$operation, $body + ['gstin' => $session->gstin()]);

        if ($res->successful()) {
            return (array) $res->json();
        }

        $s = $res->status();
        $msg = (string) ($res->json('error.message') ?: 'The TUC Now GSP relay answered HTTP '.$s.'.');
        $code = $res->json('error.code');
        $kind = $s === 401 ? GspException::AUTH : ($s === 429 ? GspException::RATE_LIMIT : ($s === 409 ? GspException::DUPLICATE
            : ($s === 404 ? GspException::NOT_FOUND : ($s === 422 ? GspException::VALIDATION : ($s >= 500 ? GspException::TRANSIENT : GspException::PERMANENT)))));

        throw new GspException($kind, $msg, $code ? (string) $code : null, (int) $res->header('Retry-After') ?: null, (array) $res->json('error.data', []));
    }
}
