<?php

namespace Crater\Http\Controllers\V1\Admin\General;

use Crater\Http\Controllers\Controller;
use Crater\Http\Resources\CompanyResource;
use Crater\Http\Resources\CompanySummaryResource;
use Crater\Http\Resources\UserResource;
use Crater\Models\Company;
use Crater\Models\CompanySetting;
use Crater\Models\Currency;
use Crater\Models\Module;
use Crater\Models\Setting;
use Crater\Support\Modules\EntitlementService;
use Crater\Support\Modules\MarketplaceSettings;
use Crater\Traits\GeneratesMenuTrait;
use Illuminate\Http\Request;
use Silber\Bouncer\BouncerFacade;

class BootstrapController extends Controller
{
    use GeneratesMenuTrait;

    /**
     * Handle the incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function __invoke(Request $request)
    {
        $current_user = $request->user();
        $current_user_settings = $current_user->getAllSettings();

        $main_menu = $this->generateMenu('main_menu', $current_user);

        $setting_menu = $this->generateMenu('setting_menu', $current_user);

        $companies = $current_user->companies;

        $current_company = Company::find($request->header('company'));

        if ((! $current_company) || ($current_company && ! $current_user->hasCompany($current_company->id))) {
            $current_company = $current_user->companies()->first();
        }

        $current_company_settings = CompanySetting::getAllSettings($current_company->id);

        $current_company_currency = $current_company_settings->has('currency')
            ? Currency::find($current_company_settings->get('currency'))
            : Currency::first();

        BouncerFacade::refreshFor($current_user);

        $global_settings = Setting::getSettings([
            'api_token',
            'admin_portal_theme',
            'admin_portal_logo',
            'login_page_logo',
            'login_page_heading',
            'login_page_description',
            'admin_page_title',
            'copyright_text'
        ]);

        // The marketplace token never leaves the server: the legacy UI only checks that api_token is set.
        if (isset($global_settings['api_token'])) {
            $global_settings['api_token'] = null;
        }
        $module_states = $this->moduleStates($current_company->id, $global_settings);

        $payload = [
            'current_user' => new UserResource($current_user),
            'current_user_settings' => $current_user_settings,
            'current_user_abilities' => $current_user->getAbilities(),
            'companies' => CompanySummaryResource::collection($companies),
            'current_company' => $request->boolean('slim') ? new CompanySummaryResource($current_company) : new CompanyResource($current_company),
            'current_company_settings' => $current_company_settings,
            'current_company_currency' => $current_company_currency,
            'config' => config('crater'),
            'global_settings' => $global_settings,
            'main_menu' => $main_menu,
            'setting_menu' => $setting_menu,
            'modules' => Module::where('enabled', true)->pluck('name'),
            'module_states' => $module_states,
        ];

        // Mobile: ?slim=1 drops what the native app never renders (web menus, the public crater config, branding/global settings,
        // the legacy module-name list that module_states supersedes) and the company's role/ability tree (current_user_abilities
        // already holds the effective abilities; roles come from GET /roles). Same endpoint, same auth, same company scoping.
        if ($request->boolean('slim')) {
            unset($payload['main_menu'], $payload['setting_menu'], $payload['config'], $payload['global_settings'], $payload['modules']);
        }

        return response()->json($payload);
    }

    /** Licence/enablement status of every bundled module for the current company (never throws). */
    protected function moduleStates(int $companyId, &$global_settings): array
    {
        try {
            $service = app(EntitlementService::class);

            if (app(MarketplaceSettings::class)->connected()) {
                $global_settings['api_token'] = 'connected';
            }

            app()->terminating(function () use ($service) {
                $service->refreshIfStale();
            });

            return array_values(array_map(function ($s) {
                return array_intersect_key($s, array_flip([
                    'slug', 'name', 'version', 'installed', 'entitled', 'enabled', 'status', 'reason', 'allowed',
                    'writable', 'read_only', 'source', 'plan', 'limits', 'expires_at', 'grace_until', 'depends_on', 'buy_url',
                ]));
            }, $service->states($companyId)));
        } catch (\Throwable $e) {
            return [];
        }
    }
}
