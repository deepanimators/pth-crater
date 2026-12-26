<?php

namespace Modules\GstCompliance\Gsp;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Per company + GSTIN GSP credentials in `gst_gsp_credentials`. The secret payload and the cached token are encrypted with the
 * application key (Crypt) and are never returned by an API: `describe()` is the only thing the frontend ever sees.
 * (09-architecture-options-and-decisions names envelope encryption with a per-tenant key as the target; this is the interim.)
 */
class CredentialStore
{
    public function save(int $companyId, string $gstin, string $provider, array $secrets, bool $sandbox = true, ?bool $einvoice = null, ?bool $ewb = null): void
    {
        $now = now();
        $row = DB::table('gst_gsp_credentials')->where('company_id', $companyId)->where('gstin', $gstin)->first();
        $data = [
            'provider' => $provider,
            'sandbox' => $sandbox,
            'payload' => Crypt::encryptString(json_encode($secrets)),
            'token' => null,
            'token_expires_at' => null,
            'updated_at' => $now,
        ];
        if ($einvoice !== null) {
            $data['einvoice_enabled'] = $einvoice;
        }
        if ($ewb !== null) {
            $data['ewb_enabled'] = $ewb;
        }

        if ($row) {
            DB::table('gst_gsp_credentials')->where('id', $row->id)->update($data);
        } else {
            DB::table('gst_gsp_credentials')->insert($data + ['company_id' => $companyId, 'gstin' => $gstin, 'created_at' => $now]);
        }
    }

    public function credentials(int $companyId, string $gstin): ?GspCredentials
    {
        $row = DB::table('gst_gsp_credentials')->where('company_id', $companyId)->where('gstin', $gstin)->first();
        if (! $row) {
            return null;
        }

        return new GspCredentials($companyId, $gstin, $row->provider, (bool) $row->sandbox, json_decode(Crypt::decryptString($row->payload), true) ?: []);
    }

    /** Safe view for the UI: no secret, only which keys are set. */
    public function describe(int $companyId): array
    {
        // 'managed_by_tuc_now': a hub service token is available for this company (status only, no secret).
        $managed = app(\Crater\Support\Modules\HubCredentialClient::class)->available('e-invoicing', $companyId, ['irn', 'eway']);

        return DB::table('gst_gsp_credentials')->where('company_id', $companyId)->orderBy('id')->get()->map(function ($r) use ($managed) {
            $keys = array_keys(json_decode(Crypt::decryptString($r->payload), true) ?: []);

            return ['gstin' => $r->gstin, 'provider' => $r->provider, 'sandbox' => (bool) $r->sandbox,
                'einvoice_enabled' => (bool) $r->einvoice_enabled, 'ewb_enabled' => (bool) $r->ewb_enabled,
                'configured_keys' => $keys, 'managed_by_tuc_now' => $managed, 'token_expires_at' => $r->token_expires_at];
        })->all();
    }

    public function flags(int $companyId, string $gstin): array
    {
        $r = DB::table('gst_gsp_credentials')->where('company_id', $companyId)->where('gstin', $gstin)->first();

        return ['einvoice' => $r ? (bool) $r->einvoice_enabled : false, 'ewb' => $r ? (bool) $r->ewb_enabled : false];
    }

    public function token(int $companyId, string $gstin): ?GspToken
    {
        $r = DB::table('gst_gsp_credentials')->where('company_id', $companyId)->where('gstin', $gstin)->first();
        if (! $r || ! $r->token) {
            return null;
        }
        $t = json_decode(Crypt::decryptString($r->token), true);

        return $t ? new GspToken($t['token'], (int) $t['expires_at']) : null;
    }

    public function saveToken(int $companyId, string $gstin, GspToken $token): void
    {
        DB::table('gst_gsp_credentials')->where('company_id', $companyId)->where('gstin', $gstin)->update([
            'token' => Crypt::encryptString(json_encode(['token' => $token->token, 'expires_at' => $token->expiresAt])),
            'token_expires_at' => date('Y-m-d H:i:s', $token->expiresAt),
        ]);
    }

    public function clearToken(int $companyId, string $gstin): void
    {
        DB::table('gst_gsp_credentials')->where('company_id', $companyId)->where('gstin', $gstin)->update(['token' => null, 'token_expires_at' => null]);
    }
}
