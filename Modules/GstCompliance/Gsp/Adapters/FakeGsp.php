<?php

namespace Modules\GstCompliance\Gsp\Adapters;

use Modules\GstCompliance\Gsp\GspClient;
use Modules\GstCompliance\Gsp\GspCredentials;
use Modules\GstCompliance\Gsp\GspException;
use Modules\GstCompliance\Gsp\GspSession;
use Modules\GstCompliance\Gsp\GspToken;
use Modules\GstCompliance\Support\Jwt;

/**
 * In-memory GSP for tests and local development. NEVER performs I/O. It mimics the behaviours the module depends on:
 *  - idempotency: the same idempotency key returns the same IRN / EWB; a different key for the same document answers `duplicate`
 *  - IRN = SHA-256(supplier GSTIN . financial year . document type . document number) like the IRP (UNVERIFIED detail)
 *  - signed invoice / signed QR are JWTs (RS256 when a private key is given, otherwise an unsigned marker signature)
 *  - scripted failures:  $fake->script('generateIrn', new GspException('transient', 'IRP down'))  (FIFO per method)
 *  - time control:       $fake->clock = function () { return 1766620800; }
 */
class FakeGsp implements GspClient
{
    /** @var callable|null */
    public $clock;
    /** @var string|null PEM private key used to sign the QR/invoice JWTs */
    public $signingKey;
    public $tokenTtl = 21600;

    /** @var array<int,array{0:string,1:array}> every call: [method, summary] (never contains secrets) */
    public $calls = [];
    public $authCount = 0;

    private $script = [];
    private $byKey = [];
    private $byDoc = [];
    private $irns = [];
    private $ewbs = [];
    private $ewbByKey = [];
    private $gstr2b = [];
    private $ims = [];

    public function script(string $method, GspException ...$errors): self
    {
        foreach ($errors as $e) {
            $this->script[$method][] = $e;
        }

        return $this;
    }

    public function setGstr2b(string $period, array $doc): self
    {
        $this->gstr2b[$period] = $doc;

        return $this;
    }

    public function callsTo(string $method): int
    {
        return count(array_filter($this->calls, function ($c) use ($method) {
            return $c[0] === $method;
        }));
    }

    public function imsReceived(): array
    {
        return $this->ims;
    }

    private function now(): int
    {
        return $this->clock ? (int) call_user_func($this->clock) : time();
    }

    private function stamp(?int $t = null): string
    {
        return date('Y-m-d H:i:s', $t ?? $this->now());
    }

    private function enter(string $method, array $summary = []): void
    {
        $this->calls[] = [$method, $summary];
        if (! empty($this->script[$method])) {
            throw array_shift($this->script[$method]);
        }
    }

    private function requireToken(GspSession $s): void
    {
        if ($s->token->token === 'expired' || ! $s->token->validFor(0, $this->now())) {
            throw new GspException(GspException::AUTH, 'Invalid token', '1005');
        }
    }

    public function authenticate(GspCredentials $credentials): GspToken
    {
        $this->enter('authenticate', ['gstin' => $credentials->gstin]);
        $this->authCount++;

        return new GspToken('fake-token-'.$this->authCount, $this->now() + $this->tokenTtl);
    }

    public function generateIrn(GspSession $session, array $payload, string $idempotencyKey): array
    {
        $this->enter('generateIrn', ['doc' => $payload['DocDtls']['No'] ?? null, 'key' => $idempotencyKey]);
        $this->requireToken($session);

        $no = $payload['DocDtls']['No'] ?? null;
        $gstin = $payload['SellerDtls']['Gstin'] ?? null;
        $typ = $payload['DocDtls']['Typ'] ?? 'INV';
        if (! $no || ! $gstin || ! isset($payload['DocDtls']['Dt']) || empty($payload['ItemList'])) {
            throw new GspException(GspException::VALIDATION, 'Mandatory fields missing in e-invoice payload', '2284');
        }
        if ($gstin !== $session->gstin()) {
            throw new GspException(GspException::VALIDATION, 'Supplier GSTIN does not match the authenticated GSTIN', '2283');
        }

        if (isset($this->byKey[$idempotencyKey])) {
            return $this->irns[$this->byKey[$idempotencyKey]];
        }

        $irn = hash('sha256', $gstin.$this->financialYear($payload['DocDtls']['Dt']).$typ.$no);
        if (isset($this->irns[$irn])) {
            throw new GspException(GspException::DUPLICATE, 'Duplicate IRN', '2150', null, $this->irns[$irn]);
        }

        $ackDate = $this->stamp();
        $qr = [
            'SellerGstin' => $gstin, 'BuyerGstin' => $payload['BuyerDtls']['Gstin'] ?? null, 'DocNo' => $no, 'DocTyp' => $typ,
            'DocDt' => $payload['DocDtls']['Dt'], 'TotInvVal' => $payload['ValDtls']['TotInvVal'] ?? 0,
            'ItemCnt' => count($payload['ItemList']), 'MainHsnCode' => $payload['ItemList'][0]['HsnCd'] ?? '', 'Irn' => $irn, 'IrnDt' => $ackDate,
        ];
        $ackNo = (string) (112000000000 + count($this->irns) + 1);
        $result = [
            'irn' => $irn, 'ack_no' => $ackNo, 'ack_date' => $ackDate,
            'signed_invoice' => Jwt::sign(['data' => json_encode($payload + ['Irn' => $irn]), 'iss' => 'NIC'], $this->signingKey),
            'signed_qr' => Jwt::sign(['data' => json_encode($qr), 'iss' => 'NIC'], $this->signingKey),
            'status' => 'ACT',
        ];
        $this->irns[$irn] = $result;
        $this->byKey[$idempotencyKey] = $irn;

        return $result;
    }

    public function getIrn(GspSession $session, string $irn): array
    {
        $this->enter('getIrn', ['irn' => $irn]);
        $this->requireToken($session);

        if (! isset($this->irns[$irn])) {
            throw new GspException(GspException::NOT_FOUND, 'IRN not found', '2148');
        }

        return $this->irns[$irn];
    }

    public function cancelIrn(GspSession $session, string $irn, string $reasonCode, string $remark): array
    {
        $this->enter('cancelIrn', ['irn' => $irn, 'reason' => $reasonCode]);
        $this->requireToken($session);

        if (! isset($this->irns[$irn])) {
            throw new GspException(GspException::NOT_FOUND, 'IRN not found', '2148');
        }
        if (! in_array($reasonCode, ['1', '2', '3', '4'], true)) {
            throw new GspException(GspException::VALIDATION, 'Invalid cancel reason', '2285');
        }
        if ($this->irns[$irn]['status'] === 'CNL') {
            return ['irn' => $irn, 'cancel_date' => $this->irns[$irn]['cancel_date']];
        }
        if ($this->now() - strtotime($this->irns[$irn]['ack_date']) > 24 * 3600) {
            throw new GspException(GspException::VALIDATION, 'IRN cannot be cancelled after the allowed window', '2142');
        }
        $this->irns[$irn]['status'] = 'CNL';
        $this->irns[$irn]['cancel_date'] = $this->stamp();

        return ['irn' => $irn, 'cancel_date' => $this->irns[$irn]['cancel_date']];
    }

    public function generateEwb(GspSession $session, array $payload, string $idempotencyKey): array
    {
        $this->enter('generateEwb', ['doc' => $payload['docNo'] ?? null, 'key' => $idempotencyKey]);
        $this->requireToken($session);

        if (isset($this->ewbByKey[$idempotencyKey])) {
            return $this->ewbs[$this->ewbByKey[$idempotencyKey]];
        }
        if (empty($payload['docNo']) || empty($payload['fromGstin']) || empty($payload['itemList'])) {
            throw new GspException(GspException::VALIDATION, 'Mandatory fields missing in e-way bill payload', '312');
        }

        $no = (string) (331000000000 + count($this->ewbs) + 1);
        $days = max(1, (int) ceil(((int) ($payload['transDistance'] ?? 0)) / 100));
        $now = $this->now();
        $this->ewbs[$no] = [
            'ewb_no' => $no, 'ewb_date' => $this->stamp($now), 'valid_upto' => $this->stamp(strtotime(date('Y-m-d 23:59:59', $now + ($days - 1) * 86400))),
            'status' => 'ACT', 'vehicle_no' => $payload['vehicleNo'] ?? null,
        ];
        $this->ewbByKey[$idempotencyKey] = $no;

        return $this->ewbs[$no];
    }

    public function updateEwbVehicle(GspSession $session, string $ewbNo, array $partB): array
    {
        $this->enter('updateEwbVehicle', ['ewb' => $ewbNo]);
        $this->requireToken($session);
        $e = $this->ewb($ewbNo);
        if (empty($partB['vehicleNo']) || empty($partB['reasonCode'])) {
            throw new GspException(GspException::VALIDATION, 'Vehicle number and reason are mandatory', '338');
        }
        $this->ewbs[$ewbNo]['vehicle_no'] = $partB['vehicleNo'];

        return ['ewb_no' => $ewbNo, 'valid_upto' => $e['valid_upto'], 'updated_at' => $this->stamp()];
    }

    public function extendEwb(GspSession $session, string $ewbNo, array $extension): array
    {
        $this->enter('extendEwb', ['ewb' => $ewbNo]);
        $this->requireToken($session);
        $this->ewb($ewbNo);
        $days = max(1, (int) ceil(((int) ($extension['remainingDistance'] ?? 0)) / 100));
        $this->ewbs[$ewbNo]['valid_upto'] = $this->stamp(strtotime($this->ewbs[$ewbNo]['valid_upto']) + $days * 86400);

        return ['ewb_no' => $ewbNo, 'valid_upto' => $this->ewbs[$ewbNo]['valid_upto'], 'updated_at' => $this->stamp()];
    }

    public function cancelEwb(GspSession $session, string $ewbNo, string $reasonCode, string $remark): array
    {
        $this->enter('cancelEwb', ['ewb' => $ewbNo]);
        $this->requireToken($session);
        $this->ewb($ewbNo);
        $this->ewbs[$ewbNo]['status'] = 'CNL';

        return ['ewb_no' => $ewbNo, 'cancel_date' => $this->stamp()];
    }

    public function getEwb(GspSession $session, string $ewbNo): array
    {
        $this->enter('getEwb', ['ewb' => $ewbNo]);
        $this->requireToken($session);

        return $this->ewb($ewbNo);
    }

    public function getGstr2b(GspSession $session, string $period): array
    {
        $this->enter('getGstr2b', ['period' => $period]);
        $this->requireToken($session);

        if (! isset($this->gstr2b[$period])) {
            throw new GspException(GspException::NOT_FOUND, 'GSTR-2B not generated for the period', 'RET2B1016');
        }

        return $this->gstr2b[$period];
    }

    public function setImsActions(GspSession $session, array $actions): array
    {
        $this->enter('setImsActions', ['count' => count($actions)]);
        $this->requireToken($session);
        $out = ['accepted' => 0, 'rejected' => 0, 'pending' => 0];
        foreach ($actions as $a) {
            $this->ims[] = $a;
            $key = ['accepted' => 'accepted', 'rejected' => 'rejected', 'pending' => 'pending'][$a['action']] ?? null;
            if ($key) {
                $out[$key]++;
            }
        }

        return $out;
    }

    private function ewb(string $no): array
    {
        if (! isset($this->ewbs[$no])) {
            throw new GspException(GspException::NOT_FOUND, 'E-way bill not found', '325');
        }

        return $this->ewbs[$no];
    }

    private function financialYear(string $ddmmyyyy): string
    {
        [$d, $m, $y] = array_map('intval', explode('/', $ddmmyyyy));
        $start = $m >= 4 ? $y : $y - 1;

        return $start.'-'.substr((string) ($start + 1), 2);
    }
}
