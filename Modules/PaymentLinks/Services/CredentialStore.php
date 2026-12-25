<?php

namespace Modules\PaymentLinks\Services;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Per-company gateway credentials. Secrets are encrypted with the application key (Crypt) before they touch
 * the database and are never returned by any API: the UI only sees whether they are set and the last 4
 * characters of the key id.
 */
class CredentialStore
{
    public const PROVIDER = 'razorpay';

    public function save(int $companyId, array $data): void
    {
        $row = DB::table('payment_gateway_credentials')->where('company_id', $companyId)->where('provider', self::PROVIDER)->first();

        $values = ['enabled' => array_key_exists('enabled', $data) ? (bool) $data['enabled'] : ($row ? (bool) $row->enabled : true), 'updated_at' => now()];
        foreach (['key_id' => 'key_id_enc', 'key_secret' => 'key_secret_enc', 'webhook_secret' => 'webhook_secret_enc'] as $in => $col) {
            if (isset($data[$in]) && $data[$in] !== '') {
                $values[$col] = Crypt::encryptString((string) $data[$in]);
            }
        }

        if ($row) {
            DB::table('payment_gateway_credentials')->where('id', $row->id)->where('company_id', $companyId)->update($values);

            return;
        }

        DB::table('payment_gateway_credentials')->insert($values + [
            'company_id' => $companyId, 'provider' => self::PROVIDER, 'webhook_key' => Str::random(40), 'created_at' => now(),
        ]);
    }

    /** @return array{key_id:string,key_secret:string,webhook_secret:string,enabled:bool}|null decrypted, or null when not usable */
    public function get(int $companyId): ?array
    {
        return $this->decode(DB::table('payment_gateway_credentials')->where('company_id', $companyId)->where('provider', self::PROVIDER)->first());
    }

    /** Resolve the company from the unguessable webhook path segment. @return array{company_id:int,credentials:array}|null */
    public function forWebhookKey(string $key): ?array
    {
        $row = DB::table('payment_gateway_credentials')->where('webhook_key', $key)->where('provider', self::PROVIDER)->first();
        $creds = $this->decode($row);

        return $creds ? ['company_id' => (int) $row->company_id, 'credentials' => $creds] : null;
    }

    public function describe(int $companyId): array
    {
        $row = DB::table('payment_gateway_credentials')->where('company_id', $companyId)->where('provider', self::PROVIDER)->first();
        $creds = $this->decode($row);

        return [
            'configured' => (bool) $creds,
            'enabled' => $row ? (bool) $row->enabled : false,
            'key_id_hint' => $creds ? '…'.substr($creds['key_id'], -4) : null,
            'webhook_path' => $row ? '/api/v1/webhooks/payment-links/'.$row->webhook_key : null,
        ];
    }

    protected function decode($row): ?array
    {
        if (! $row || ! $row->enabled || ! $row->key_id_enc || ! $row->key_secret_enc || ! $row->webhook_secret_enc) {
            return null;
        }

        try {
            return [
                'key_id' => Crypt::decryptString($row->key_id_enc),
                'key_secret' => Crypt::decryptString($row->key_secret_enc),
                'webhook_secret' => Crypt::decryptString($row->webhook_secret_enc),
                'enabled' => true,
            ];
        } catch (DecryptException $e) {
            return null;   // app key rotated: the owner must re-enter the credentials
        }
    }
}
