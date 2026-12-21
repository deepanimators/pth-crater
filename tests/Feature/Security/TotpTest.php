<?php

use Crater\Support\Security\Totp;

// RFC 6238 appendix B vectors (SHA-1, secret "12345678901234567890"), last 6 digits of the 8-digit values.
test('totp matches RFC 6238 vectors', function () {
    $secret = Totp::base32Encode('12345678901234567890');
    expect($secret)->toBe('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ');
    expect(Totp::code($secret, Totp::currentStep(59)))->toBe('287082');
    expect(Totp::code($secret, Totp::currentStep(1111111109)))->toBe('081804');
    expect(Totp::code($secret, Totp::currentStep(2000000000)))->toBe('279037');
});

test('totp verify tolerates one step of drift and returns the step', function () {
    $secret = Totp::generateSecret();
    $t = 1700000000;
    $code = Totp::code($secret, Totp::currentStep($t));
    expect(Totp::verify($secret, $code, $t))->toBe(Totp::currentStep($t));
    expect(Totp::verify($secret, $code, $t + 30))->toBe(Totp::currentStep($t));
    expect(Totp::verify($secret, $code, $t + 120))->toBeNull();
    expect(Totp::verify($secret, 'abcdef', $t))->toBeNull();
});

test('base32 round trips', function () {
    $raw = random_bytes(20);
    expect(Totp::base32Decode(Totp::base32Encode($raw)))->toBe($raw);
});
