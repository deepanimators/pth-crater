<?php

namespace Modules\PublicApi\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class WebhookEndpoint extends Model
{
    protected $table = 'public_api_webhook_endpoints';

    protected $guarded = [];

    protected $hidden = ['secret_encrypted'];

    /** @return array{0:string,1:string} [plaintext secret, encrypted] */
    public static function newSecret(): array
    {
        $secret = 'whsec_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        return [$secret, Crypt::encryptString($secret)];
    }

    public function secret(): string
    {
        return Crypt::decryptString($this->secret_encrypted);
    }

    public function eventList(): array
    {
        $list = json_decode((string) $this->events, true);

        return is_array($list) ? $list : [];
    }

    public function subscribesTo(string $type): bool
    {
        $events = $this->eventList();

        return in_array('*', $events, true) || in_array($type, $events, true);
    }

    public function toManagementArray(): array
    {
        return [
            'id' => (int) $this->id,
            'url' => $this->url,
            'description' => $this->description,
            'events' => $this->eventList(),
            'status' => $this->status,
            'consecutive_failures' => (int) $this->consecutive_failures,
            'disabled_reason' => $this->disabled_reason,
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
