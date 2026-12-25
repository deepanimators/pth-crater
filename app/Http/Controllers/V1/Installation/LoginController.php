<?php

namespace Crater\Http\Controllers\V1\Installation;

use Auth;
use Crater\Http\Controllers\Controller;
use Crater\Models\Company;
use Crater\Models\User;
use Illuminate\Http\Request;

class LoginController extends Controller
{
    /**
     * Handle the incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function __invoke(Request $request)
    {
        // The wizard logs in the account it has just created. That is only legitimate on a pristine install
        // (exactly one user and one company). Anything else means the system is in use: never authenticate
        // without credentials (RedirectIfInstalled alone fails open when profile_complete is not 'COMPLETED').
        $user = User::where('role', 'super admin')->first();

        if (! $user || User::count() !== 1 || Company::count() !== 1) {
            return response()->json(['success' => false, 'error' => 'installation_closed'], 403);
        }

        Auth::login($user);

        return response()->json([
            'success' => true,
            'user' => $user,
            'company' => $user->companies()->first()
        ]);
    }
}
