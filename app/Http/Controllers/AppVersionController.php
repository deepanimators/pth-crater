<?php

namespace Crater\Http\Controllers;

use Crater\Support\Updates\AppVersion;
use Crater\Support\Updates\UpdatesGuard;
use Illuminate\Http\Request;

class AppVersionController extends Controller
{
    /**
     * Handle the incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function __invoke(Request $request)
    {
        return response()->json([
            'version' => AppVersion::current(),
            'product' => AppVersion::PRODUCT,
            'platform' => AppVersion::platform(),
            'marketplace_url' => (string) config('marketplace.url'),
            'in_place_updates' => UpdatesGuard::inPlaceAllowed(),
        ]);
    }
}
