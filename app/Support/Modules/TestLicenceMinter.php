<?php

namespace Crater\Support\Modules;

/**
 * Mints licence JWTs (RS256) in exactly the format {@see LicenseVerifier} expects — signed with a THROWAWAY key.
 * Pure (no framework state) so it can run inside the dummy marketplace's PHP built-in server too.
 */
class TestLicenceMinter
{
    public const STATUSES = ['active', 'trial', 'grace', 'expired', 'suspended'];

    /**
     * @param  array  $o  installation_id, modules[], companies[] (handles or ['*']), status, days, plan, grace_days,
     *                    ver, issuer, audience, kid, key (OpenSSL key), limits[], now
     * @return array{0:string,1:array} [jwt, claims]
     */
    public static function mint(array $o): array
    {
        $now = (int) ($o['now'] ?? time());
        $status = $o['status'] ?? 'active';
        $days = max(1, (int) ($o['days'] ?? 30));
        $graceDays = (int) ($o['grace_days'] ?? 14);
        $plan = (string) ($o['plan'] ?? 'pro');
        $cmp = ! empty($o['companies']) ? array_values($o['companies']) : ['*'];

        if (! in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException('status must be one of '.implode('|', self::STATUSES));
        }

        switch ($status) {
            case 'grace':      // just expired, inside the grace window: full function + banner
                $exp = $now - 2 * 86400;
                $st = 'active';
                break;
            case 'expired':    // beyond the grace window: read-only
                $exp = $now - ($graceDays + 2) * 86400;
                $st = 'active';
                break;
            case 'trial':
                $exp = $now + min($days, 14) * 86400;
                $st = 'trial';
                break;
            case 'suspended':
                $exp = $now + $days * 86400;
                $st = 'suspended';
                break;
            default:
                $exp = $now + $days * 86400;
                $st = 'active';
        }

        $ent = [];
        foreach ((array) $o['modules'] as $slug) {
            $ent[] = [
                'm' => $slug,
                'st' => $st,
                'plan' => $plan,
                'src' => 'marketplace',
                'exp' => $exp,
                'cmp' => $cmp,
                'lim' => $o['limits'] ?? ['companies' => 10, 'users' => 50],
            ];
        }

        $claims = [
            'iss' => $o['issuer'],
            'aud' => $o['audience'],
            'sub' => $o['installation_id'],
            'jti' => 'lic_test_'.bin2hex(random_bytes(6)),
            'iat' => $now - 60,
            'nbf' => $now - 60,
            'exp' => $exp,
            'refresh_after' => $now + 21600,
            'grace_days' => $graceDays,
            'ver' => (int) ($o['ver'] ?? $now),
            'acct' => 'acct_test',
            'dom' => 'test.local',
            'tier' => $plan,
            'ent' => $ent,
            'rev' => [],
        ];

        $header = ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $o['kid'] ?? TestKeys::KID];
        $h = LicenseVerifier::b64uEncode(json_encode($header));
        $p = LicenseVerifier::b64uEncode(json_encode($claims, JSON_UNESCAPED_SLASHES));

        if (! openssl_sign("$h.$p", $sig, $o['key'], OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Could not sign the test licence (is the private test key valid?).');
        }

        return ["$h.$p.".LicenseVerifier::b64uEncode($sig), $claims];
    }
}
