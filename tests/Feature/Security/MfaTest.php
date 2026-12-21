<?php

use Crater\Models\User;
use Crater\Models\UserMfa;
use Crater\Support\Security\Totp;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    Artisan::call('db:seed', ['--class' => 'DatabaseSeeder', '--force' => true]);
    config(['security.mfa.enabled' => true]);
    $this->user = User::find(1);
    $this->withHeaders(['company' => $this->user->companies()->first()->id]);
});

function enrol($test, $user)
{
    Sanctum::actingAs($user, ['*']);
    $secret = $test->postJson('/api/v1/mfa/enroll')->assertOk()->json('secret');
    $codes = $test->postJson('/api/v1/mfa/confirm', ['code' => Totp::code($secret, Totp::currentStep())])
        ->assertOk()->json('recovery_codes');

    return [$secret, $codes];
}

test('enrol, confirm, challenge and recovery codes', function () {
    [$secret, $codes] = enrol($this, $this->user);
    expect($codes)->toHaveCount(10);
    expect(UserMfa::where('user_id', 1)->value('secret'))->not->toBe($secret); // encrypted at rest

    $this->postJson('/api/v1/mfa/confirm', ['code' => '000000'])->assertStatus(422);

    // recovery code works exactly once
    $this->postJson('/api/v1/mfa/challenge', ['code' => $codes[0]])->assertOk();
    $this->postJson('/api/v1/mfa/challenge', ['code' => $codes[0]])->assertStatus(422);
});

test('an enrolled user is blocked until the challenge passes', function () {
    [$secret] = enrol($this, $this->user);
    // fresh session: a new test client without the verified session flag
    $this->flushSession();
    Sanctum::actingAs($this->user, ['*']); // transient token = session style auth
    $this->getJson('/api/v1/bootstrap')->assertStatus(403)->assertJson(['error' => 'mfa_required']);

    $this->postJson('/api/v1/mfa/challenge', ['code' => '123456'])->assertStatus(422);
    $step = Totp::currentStep();
    // a code that was already used at confirm time is a replay and must be refused
    $this->postJson('/api/v1/mfa/challenge', ['code' => Totp::code($secret, $step)])->assertStatus(422);
    $this->postJson('/api/v1/mfa/challenge', ['code' => Totp::code($secret, $step + 1)])->assertOk();
});

test('admins without mfa are forced to enrol once enforcement is on', function () {
    config(['security.mfa.enforce_for_admins' => true, 'security.mfa.grace_until' => null]);
    Sanctum::actingAs($this->user, ['*']);
    $this->getJson('/api/v1/bootstrap')->assertStatus(403)->assertJson(['error' => 'mfa_enrolment_required']);
    $this->getJson('/api/v1/mfa/status')->assertOk();

    config(['security.mfa.grace_until' => now()->addDays(3)->toDateString()]);
    $this->getJson('/api/v1/bootstrap')->assertOk();
});

test('mobile token login requires an otp for enrolled users', function () {
    [$secret] = enrol($this, $this->user);
    $payload = ['username' => $this->user->email, 'password' => 'crater@123', 'device_name' => 'phone'];
    $this->postJson('/api/v1/auth/login', $payload)->assertStatus(422)->assertJsonValidationErrors('otp');
    $this->postJson('/api/v1/auth/login', $payload + ['otp' => Totp::code($secret, Totp::currentStep() + 1)])
        ->assertOk()->assertJsonStructure(['token']);
});
