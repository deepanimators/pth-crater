<?php

namespace Modules\GstCompliance\Gsp\Adapters;

use Modules\GstCompliance\Gsp\GspClient;
use Modules\GstCompliance\Gsp\GspCredentials;
use Modules\GstCompliance\Gsp\GspException;
use Modules\GstCompliance\Gsp\GspSession;
use Modules\GstCompliance\Gsp\GspToken;

/**
 * SKELETON for a real vendor adapter. Deliberately inert: every method refuses until
 *   1. the vendor sandbox contract exists and the provider is enabled in config (gst_compliance.providers.<name>.enabled),
 *   2. the request / response mapping below has been written against the vendor's sandbox and certified.
 * No vendor endpoint, header or field name is guessed here, so nothing in this class can reach a GSP or the IRP by accident.
 * See docs/enterprise-platform/16-gst-compliance.md ("Going live") for the checklist.
 */
abstract class AbstractHttpGspAdapter implements GspClient
{
    abstract protected function name(): string;

    /** Guard shared by every method; the only code that decides whether a call may be attempted. */
    protected function assertReady(string $method): void
    {
        $cfg = (array) config('gst_compliance.providers.'.$this->name(), []);

        if (empty($cfg['enabled'])) {
            throw new GspException(GspException::PERMANENT, 'GSP adapter "'.$this->name().'" is not enabled. Configure the sandbox and enable it first.', 'adapter_disabled');
        }

        throw new GspException(GspException::PERMANENT, 'GSP adapter "'.$this->name().'" has no implementation for '.$method.' yet (vendor mapping pending sandbox certification).', 'adapter_not_implemented');
    }

    public function authenticate(GspCredentials $credentials): GspToken
    {
        $this->assertReady(__FUNCTION__);
    }

    public function generateIrn(GspSession $session, array $payload, string $idempotencyKey): array
    {
        $this->assertReady(__FUNCTION__);
    }

    public function getIrn(GspSession $session, string $irn): array
    {
        $this->assertReady(__FUNCTION__);
    }

    public function cancelIrn(GspSession $session, string $irn, string $reasonCode, string $remark): array
    {
        $this->assertReady(__FUNCTION__);
    }

    public function generateEwb(GspSession $session, array $payload, string $idempotencyKey): array
    {
        $this->assertReady(__FUNCTION__);
    }

    public function updateEwbVehicle(GspSession $session, string $ewbNo, array $partB): array
    {
        $this->assertReady(__FUNCTION__);
    }

    public function extendEwb(GspSession $session, string $ewbNo, array $extension): array
    {
        $this->assertReady(__FUNCTION__);
    }

    public function cancelEwb(GspSession $session, string $ewbNo, string $reasonCode, string $remark): array
    {
        $this->assertReady(__FUNCTION__);
    }

    public function getEwb(GspSession $session, string $ewbNo): array
    {
        $this->assertReady(__FUNCTION__);
    }

    public function getGstr2b(GspSession $session, string $period): array
    {
        $this->assertReady(__FUNCTION__);
    }

    public function setImsActions(GspSession $session, array $actions): array
    {
        $this->assertReady(__FUNCTION__);
    }
}
