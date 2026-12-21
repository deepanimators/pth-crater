<?php

namespace Crater\Support\Modules;

/**
 * Verifies marketplace licence tokens (compact JWS, RS256) with the public keys shipped in
 * config/marketplace.php. Pure PHP + ext-openssl (ext-sodium is not available on vercel-php).
 *
 * The verifier pins the algorithm per `kid` and rejects `none`/HS256/alg switching, then checks
 * iss, aud, sub (= installation id), nbf/iat with clock skew and that `ent` is a list. Expiry is NOT
 * enforced here: an expired token is still *authentic*, and the entitlement layer turns
 * "past exp" into grace → read-only. Use {@see phase()} for that.
 */
class LicenseVerifier
{
    /** @var array<string,array{alg:string,pem:string}> */
    protected $keys;

    protected $issuer;

    protected $audience;

    protected $skew;

    /** @var JwksKeyProvider|null optional JWKS key source (adds kids, never overrides static ones) */
    protected $jwks;

    public function __construct(?array $keys = null, ?string $issuer = null, ?string $audience = null, ?int $skew = null, ?JwksKeyProvider $jwks = null)
    {
        $this->jwks = $jwks ?? ($keys === null ? new JwksKeyProvider() : null); // explicit key sets (tests/tools) stay static
        $this->keys = $keys ?? (array) config('marketplace.keys', []);
        $this->issuer = $issuer ?? config('marketplace.issuer');
        $this->audience = $audience ?? config('marketplace.audience');
        $this->skew = $skew ?? (int) config('marketplace.clock_skew', 300);
    }

    /**
     * @param  string       $jwt
     * @param  string|null  $installationId  null skips the `sub` check (first connect / diagnostics)
     * @param  int|null     $now             override clock (tests)
     * @return array claims
     *
     * @throws LicenceException
     */
    public function verify(string $jwt, ?string $installationId = null, ?int $now = null): array
    {
        $now = $now ?? time();
        $parts = explode('.', trim($jwt));

        if (count($parts) !== 3 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            throw new LicenceException('malformed');
        }

        [$h, $p, $s] = $parts;

        $header = json_decode(self::b64uDecode($h) ?? '', true);
        $claims = json_decode(self::b64uDecode($p) ?? '', true);
        $sig = self::b64uDecode($s);

        if (! is_array($header) || ! is_array($claims) || $sig === null || $sig === '') {
            throw new LicenceException('malformed');
        }

        $kid = $header['kid'] ?? null;

        // Defense in depth: throwaway test keys are never honoured unless test mode allows them.
        if (TestKeys::isTestKid($kid) && ! config('marketplace.test_keys_enabled', false)) {
            throw new LicenceException('test_key_disabled');
        }

        $key = is_string($kid) ? ($this->keys[$kid] ?? null) : null;

        if (! $key && is_string($kid) && $this->jwks && $this->jwks->enabled()) {
            $key = $this->jwks->find($kid);
        }

        if (! $key || empty($key['pem'])) {
            throw new LicenceException('unknown_kid');
        }

        // alg pinning: the header can never choose the algorithm.
        $alg = $key['alg'] ?? 'RS256';
        if (($header['alg'] ?? null) !== $alg || $alg !== 'RS256') {
            throw new LicenceException('alg_mismatch');
        }

        $pub = @openssl_pkey_get_public($key['pem']);
        if (! $pub) {
            throw new LicenceException('bad_key');
        }

        if (openssl_verify($h.'.'.$p, $sig, $pub, OPENSSL_ALGO_SHA256) !== 1) {
            throw new LicenceException('bad_signature');
        }

        if (($claims['iss'] ?? null) !== $this->issuer) {
            throw new LicenceException('bad_issuer');
        }

        if (! $this->audienceMatches($claims['aud'] ?? null)) {
            throw new LicenceException('bad_audience');
        }

        if ($installationId !== null && ! hash_equals((string) ($claims['sub'] ?? ''), $installationId)) {
            throw new LicenceException('bad_subject');
        }

        foreach (['nbf', 'iat'] as $claim) {
            if (isset($claims[$claim]) && (int) $claims[$claim] > $now + $this->skew) {
                throw new LicenceException('not_yet_valid');
            }
        }

        if (! isset($claims['exp']) || ! is_numeric($claims['exp'])) {
            throw new LicenceException('missing_exp');
        }

        if (! isset($claims['ent']) || ! is_array($claims['ent'])) {
            throw new LicenceException('missing_ent');
        }

        $claims['_kid'] = $kid;

        return self::normalize($claims);
    }

    /**
     * Claims v2 (docs/marketplace contract 3.2) -> the shape the rest of the platform reads. Backwards
     * compatible: v1 tokens (short keys m/st/plan/src/exp/cmp/lim) pass through unchanged; v2 long names
     * (module/status/limits/source/companies) are mapped onto them without overriding short keys.
     *
     *  - per-entitlement `exp` (already honoured by EntitlementService)
     *  - `acct`  -> `_acct` (organisation id), `seats.purchased` -> `_seats` (int|null)
     *  - unknown claims are ignored (contract 9)
     */
    public static function normalize(array $claims): array
    {
        $map = ['module' => 'm', 'status' => 'st', 'limits' => 'lim', 'source' => 'src', 'companies' => 'cmp'];
        $ent = [];

        foreach ($claims['ent'] as $e) {
            if (! is_array($e)) {
                continue;
            }
            foreach ($map as $long => $short) {
                if (! array_key_exists($short, $e) && array_key_exists($long, $e)) {
                    $e[$short] = $e[$long];
                }
            }
            $ent[] = $e;
        }

        $claims['ent'] = $ent;
        $claims['_acct'] = isset($claims['acct']) && is_string($claims['acct']) ? $claims['acct'] : null;

        $seats = $claims['seats']['purchased'] ?? ($claims['seats'] ?? null);
        $claims['_seats'] = is_numeric($seats) && (int) $seats >= 0 ? (int) $seats : null;

        return $claims;
    }

    /**
     * Where a (verified) token is in its life: 'active' until exp (+skew), 'grace' for grace_days after
     * (full function, banner), then 'expired' (read-only).
     */
    public function phase(array $claims, ?int $now = null): string
    {
        $now = $now ?? time();
        $exp = (int) ($claims['exp'] ?? 0);

        if ($now <= $exp + $this->skew) {
            return 'active';
        }

        $graceDays = (int) ($claims['grace_days'] ?? config('marketplace.default_grace_days', 14));

        return $now <= $exp + $graceDays * 86400 ? 'grace' : 'expired';
    }

    public function graceUntil(array $claims): int
    {
        $graceDays = (int) ($claims['grace_days'] ?? config('marketplace.default_grace_days', 14));

        return (int) ($claims['exp'] ?? 0) + $graceDays * 86400;
    }

    protected function audienceMatches($aud): bool
    {
        if (is_array($aud)) {
            return in_array($this->audience, $aud, true);
        }

        return $aud === $this->audience;
    }

    public static function b64uDecode(string $data): ?string
    {
        $data = strtr($data, '-_', '+/');
        $pad = strlen($data) % 4;
        if ($pad) {
            $data .= str_repeat('=', 4 - $pad);
        }

        $out = base64_decode($data, true);

        return $out === false ? null : $out;
    }

    public static function b64uEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
