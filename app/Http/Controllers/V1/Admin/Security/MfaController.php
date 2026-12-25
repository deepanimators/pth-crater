<?php

namespace Crater\Http\Controllers\V1\Admin\Security;

use Crater\Http\Controllers\Controller;
use Crater\Http\Middleware\EnforceMfa;
use Crater\Models\UserMfa;
use Crater\Support\Security\Totp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class MfaController extends Controller
{
    public function status(Request $request)
    {
        $mfa = UserMfa::where('user_id', $request->user()->id)->first();

        return response()->json([
            'enabled' => (bool) config('security.mfa.enabled'),
            'enrolled' => (bool) ($mfa && $mfa->confirmed_at),
            'verified' => $request->hasSession() && (int) $request->session()->get(EnforceMfa::SESSION_KEY) === (int) $request->user()->id,
            'recovery_codes_left' => $mfa && $mfa->confirmed_at ? $mfa->recoveryCodesLeft() : 0,
        ]);
    }

    /** Start enrolment: new pending secret (replaces an unconfirmed one; refuses if already enrolled). */
    public function enroll(Request $request)
    {
        $user = $request->user();
        $existing = UserMfa::where('user_id', $user->id)->first();
        if ($existing && $existing->confirmed_at) {
            throw ValidationException::withMessages(['code' => ['Two-factor authentication is already enabled.']]);
        }
        $secret = Totp::generateSecret();
        UserMfa::updateOrCreate(['user_id' => $user->id], [
            'secret' => Crypt::encryptString($secret),
            'recovery_codes' => null,
            'confirmed_at' => null,
            'last_used_step' => null,
        ]);

        return response()->json([
            'secret' => $secret,
            'otpauth_uri' => Totp::uri($secret, $user->email, config('security.mfa.issuer')),
        ]);
    }

    public function confirm(Request $request)
    {
        $request->validate(['code' => 'required|string']);
        $mfa = UserMfa::where('user_id', $request->user()->id)->whereNull('confirmed_at')->first();
        if (! $mfa || Totp::verify($mfa->plainSecret(), $request->code) === null) {
            throw ValidationException::withMessages(['code' => ['Invalid verification code.']]);
        }
        $mfa->forceFill(['confirmed_at' => now(), 'last_used_step' => Totp::currentStep()])->save();
        $this->markVerified($request);

        return response()->json(['recovery_codes' => $mfa->regenerateRecoveryCodes()]);
    }

    public function challenge(Request $request)
    {
        $request->validate(['code' => 'required|string']);
        $mfa = UserMfa::confirmedFor($request->user());
        if (! $mfa || ! $mfa->check($request->code)) {
            throw ValidationException::withMessages(['code' => ['Invalid verification code.']]);
        }
        $this->markVerified($request);

        return response()->json(['verified' => true, 'recovery_codes_left' => $mfa->recoveryCodesLeft()]);
    }

    public function regenerateRecoveryCodes(Request $request)
    {
        $mfa = $this->reauthenticate($request);

        return response()->json(['recovery_codes' => $mfa->regenerateRecoveryCodes()]);
    }

    public function disable(Request $request)
    {
        $this->reauthenticate($request)->delete();
        if ($request->hasSession()) {
            $request->session()->forget(EnforceMfa::SESSION_KEY);
        }

        return response()->json(['success' => true]);
    }

    /** Password + current code required for sensitive MFA changes. */
    private function reauthenticate(Request $request): UserMfa
    {
        $request->validate(['password' => 'required|string', 'code' => 'required|string']);
        $mfa = UserMfa::confirmedFor($request->user());
        if (! $mfa || ! Hash::check($request->password, $request->user()->password) || ! $mfa->check($request->code)) {
            throw ValidationException::withMessages(['code' => ['Password or verification code is incorrect.']]);
        }

        return $mfa;
    }

    private function markVerified(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->put(EnforceMfa::SESSION_KEY, $request->user()->id);
        }
    }
}
