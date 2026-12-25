<?php

namespace Modules\GstCompliance\Gsp;

class GspToken
{
    public $token;
    /** @var int unix time the token stops being valid */
    public $expiresAt;

    public function __construct(string $token, int $expiresAt)
    {
        $this->token = $token;
        $this->expiresAt = $expiresAt;
    }

    public function validFor(int $seconds, ?int $now = null): bool
    {
        return $this->token !== '' && $this->expiresAt - ($now ?? time()) > $seconds;
    }

    public function __debugInfo()
    {
        return ['token' => '********', 'expiresAt' => $this->expiresAt];
    }
}
