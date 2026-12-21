<?php

namespace Crater\Models;

use Crater\Support\Security\Totp;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

class UserMfa extends Model
{
    protected $table = 'user_mfa';

    protected $guarded = ['id'];

    protected $hidden = ['secret', 'recovery_codes'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public static function confirmedFor($user): ?self
    {
        if (! $user || ! \Illuminate\Support\Facades\Schema::hasTable('user_mfa')) {
            return null;
        }

        return static::where('user_id', $user->id)->whereNotNull('confirmed_at')->first();
    }

    public function plainSecret(): string
    {
        return Crypt::decryptString($this->secret);
    }

    /** Verify a TOTP code (replay-safe) or a single-use recovery code. */
    public function check(string $input): bool
    {
        $input = trim($input);
        $step = Totp::verify($this->plainSecret(), $input);
        if ($step !== null && (int) $step > (int) $this->last_used_step) {
            $this->forceFill(['last_used_step' => $step])->save();

            return true;
        }

        return $this->consumeRecoveryCode($input);
    }

    public static function hashCode(string $code): string
    {
        return hash_hmac('sha256', strtolower(str_replace([' ', '-'], '', $code)), config('app.key'));
    }

    /** @return string[] plain codes (shown once) */
    public function regenerateRecoveryCodes(int $count = 10): array
    {
        $plain = [];
        for ($i = 0; $i < $count; $i++) {
            $plain[] = strtolower(Str::random(5).'-'.Str::random(5));
        }
        $this->forceFill(['recovery_codes' => json_encode(array_map([self::class, 'hashCode'], $plain))])->save();

        return $plain;
    }

    private function consumeRecoveryCode(string $input): bool
    {
        if (strlen($input) < 8) {
            return false;
        }
        $hashes = json_decode($this->recovery_codes ?: '[]', true) ?: [];
        $candidate = self::hashCode($input);
        foreach ($hashes as $i => $h) {
            if (hash_equals($h, $candidate)) {
                unset($hashes[$i]);
                $this->forceFill(['recovery_codes' => json_encode(array_values($hashes))])->save();

                return true;
            }
        }

        return false;
    }

    public function recoveryCodesLeft(): int
    {
        return count(json_decode($this->recovery_codes ?: '[]', true) ?: []);
    }
}
