<?php

namespace Crater\Http\Controllers\V1\Admin\Auth;

use Crater\Http\Controllers\Controller;
use Crater\Providers\RouteServiceProvider;
use Illuminate\Foundation\Auth\AuthenticatesUsers;

class LoginController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Login Controller
    |--------------------------------------------------------------------------
    |
    | This controller handles authenticating users for the application and
    | redirecting them to your home screen. The controller uses a trait
    | to conveniently provide its functionality to your applications.
    |
    */

    use AuthenticatesUsers;

    /**
     * Where to redirect users after login.
     *
     * @var string
     */
    protected $redirectTo = RouteServiceProvider::HOME;

    /**
     * A2: if the user supplied a valid TOTP/recovery code with the credentials, mark the session verified;
     * otherwise the `mfa` middleware answers 403 mfa_required until POST /api/v1/mfa/challenge succeeds.
     */
    protected function authenticated(\Illuminate\Http\Request $request, $user)
    {
        $mfa = \Crater\Models\UserMfa::confirmedFor($user);
        if ($mfa && $request->filled('otp') && $mfa->check((string) $request->otp)) {
            $request->session()->put(\Crater\Http\Middleware\EnforceMfa::SESSION_KEY, $user->id);
        }
    }

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct()
    {
        $this->middleware('guest')->except('logout');
    }
}
