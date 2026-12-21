<?php

use Crater\Rules\StrongPassword;
use Illuminate\Support\Facades\Validator;

test('password policy enforces 12 characters and rejects common values', function () {
    config(['security.password.check_compromised' => false]);
    $v = fn ($p) => Validator::make(['p' => $p], ['p' => [new StrongPassword()]])->passes();

    expect($v('short1!'))->toBeFalse();
    expect($v('elevenchars'))->toBeFalse();
    expect($v('password1234'))->toBeFalse();
    expect($v('aaaaaaaaaaaaaa'))->toBeFalse();
    expect($v('correct horse battery'))->toBeTrue();
});

test('compromised check fails open when offline', function () {
    config(['security.password.check_compromised' => true]);
    \Illuminate\Support\Facades\Http::fake(function () {
        throw new \Exception('offline');
    });
    expect(Validator::make(['p' => 'a-long-enough-passphrase'], ['p' => [new StrongPassword()]])->passes())->toBeTrue();
});
