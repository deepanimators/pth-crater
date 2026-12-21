<?php

namespace Crater\Http\Controllers\V1\Admin\Settings;

use Crater\Http\Controllers\Controller;
use Crater\Http\Requests\SettingRequest;
use Crater\Models\Setting;
use Crater\Support\Modules\MarketplaceSettings;
use Illuminate\Http\Request;

class UpdateSettingsController extends Controller
{
    /**
     * Handle the incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function __invoke(SettingRequest $request)
    {
        $this->authorize('manage settings');

        // Marketplace/licence state is managed only through the modules API (token is stored encrypted).
        $settings = array_filter((array) $request->settings, function ($key) {
            return ! MarketplaceSettings::isReserved((string) $key);
        }, ARRAY_FILTER_USE_KEY);

        Setting::setSettings($settings);

        return response()->json([
            'success' => true,
            $request->settings
        ]);
    }
}
