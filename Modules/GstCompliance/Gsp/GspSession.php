<?php

namespace Modules\GstCompliance\Gsp;

/** Credentials + a live token: what every GspClient call receives. */
class GspSession
{
    public $credentials;
    public $token;

    public function __construct(GspCredentials $credentials, GspToken $token)
    {
        $this->credentials = $credentials;
        $this->token = $token;
    }

    public function gstin(): string
    {
        return $this->credentials->gstin;
    }
}
