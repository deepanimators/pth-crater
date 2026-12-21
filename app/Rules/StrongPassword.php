<?php

namespace Crater\Rules;

use Illuminate\Contracts\Validation\Rule;
use Illuminate\Support\Facades\Http;

/**
 * Password policy: min 12 chars, not a trivially common password, optional HIBP k-anonymity check
 * (SECURITY_PASSWORD_CHECK_COMPROMISED) that fails OPEN when offline.
 */
class StrongPassword implements Rule
{
    private string $reason = 'min';

    private const COMMON = ['password', 'passw0rd', '123456789012', 'qwertyuiop12', 'administrator', 'welcome12345',
        'iloveyou1234', 'changeme1234', 'letmein12345', 'password1234', 'password12345', 'tucbook12345'];

    public function passes($attribute, $value)
    {
        $value = (string) $value;
        if (mb_strlen($value) < (int) config('security.password.min_length', 12)) {
            $this->reason = 'min';

            return false;
        }
        if (in_array(strtolower($value), self::COMMON, true) || preg_match('/^(.)\1+$/', $value)) {
            $this->reason = 'common';

            return false;
        }
        if (config('security.password.check_compromised') && $this->compromised($value)) {
            $this->reason = 'pwned';

            return false;
        }

        return true;
    }

    private function compromised(string $password): bool
    {
        try {
            $sha = strtoupper(sha1($password));
            $res = Http::timeout(2)->withHeaders(['Add-Padding' => 'true'])
                ->get('https://api.pwnedpasswords.com/range/'.substr($sha, 0, 5));
            if (! $res->ok()) {
                return false; // fail open
            }
            foreach (explode("\n", $res->body()) as $line) {
                [$suffix, $count] = array_pad(explode(':', trim($line)), 2, 0);
                if (hash_equals(substr($sha, 5), strtoupper($suffix)) && (int) $count > 0) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            return false; // offline safe
        }

        return false;
    }

    public function message()
    {
        return [
            'min' => 'The :attribute must be at least '.config('security.password.min_length', 12).' characters.',
            'common' => 'The :attribute is too common. Choose a less guessable password.',
            'pwned' => 'The :attribute appears in a known data breach. Choose a different password.',
        ][$this->reason];
    }
}
