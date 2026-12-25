<?php

namespace Modules\GstCompliance\Gsp;

/** Per-company GSP credentials. Secrets never leave the backend: serialisation and var_dump are masked. */
class GspCredentials implements \JsonSerializable
{
    public $companyId;
    public $gstin;
    public $provider;
    public $sandbox;
    /** @var array<string,string> username, password, client_id, client_secret, ... (vendor specific) */
    private $secrets;

    public function __construct(int $companyId, string $gstin, string $provider, bool $sandbox, array $secrets)
    {
        $this->companyId = $companyId;
        $this->gstin = $gstin;
        $this->provider = $provider;
        $this->sandbox = $sandbox;
        $this->secrets = $secrets;
    }

    public function secret(string $key): ?string
    {
        return isset($this->secrets[$key]) ? (string) $this->secrets[$key] : null;
    }

    public function secrets(): array
    {
        return $this->secrets;
    }

    public function jsonSerialize(): array
    {
        return $this->masked();
    }

    public function __debugInfo()
    {
        return $this->masked();
    }

    public function masked(): array
    {
        $m = [];
        foreach ($this->secrets as $k => $v) {
            $v = (string) $v;
            $m[$k] = $v === '' ? '' : '********';
        }

        return ['company_id' => $this->companyId, 'gstin' => $this->gstin, 'provider' => $this->provider, 'sandbox' => $this->sandbox, 'credentials' => $m];
    }
}
