<?php

namespace Crater\Http\Controllers\V1\Admin\Modules;

use Crater\Http\Controllers\Controller;
use Crater\Support\Modules\EntitlementService;
use Crater\Support\Modules\MarketplaceClient;
use Crater\Support\Modules\ModuleGate;
use Illuminate\Http\Request;

/** POST /api/v1/modules/{module}/checkout {plan?, interval?, currency?, bundle?} → marketplace checkout URL. */
class CheckoutModuleController extends Controller
{
    public function __invoke(Request $request, string $module, EntitlementService $entitlements, MarketplaceClient $client)
    {
        $this->authorize('manage modules');

        $slug = strtolower($module);

        if (! $entitlements->registry()->has($slug)) {
            return response()->json(['success' => false, 'error' => 'module_not_found'], 404);
        }

        if (! $entitlements->connected()) {
            return response()->json([
                'success' => false,
                'error' => 'not_connected',
                'message' => 'Connect this installation to the TUC Now marketplace first.',
            ], 409);
        }

        $data = $request->validate([
            'plan' => ['nullable', 'string', 'max:40'],
            'interval' => ['nullable', 'in:month,year,once'],
            'currency' => ['nullable', 'in:INR,USD'],
            'bundle' => ['nullable', 'string', 'max:64'],
        ]);

        $companyId = ModuleGate::currentCompanyId();
        $installationId = $entitlements->settings()->ensureInstallationId();

        $response = $client->checkout([
            'installation_id' => $installationId,
            'items' => [array_filter(['module' => $slug, 'plan' => $data['plan'] ?? null, 'interval' => $data['interval'] ?? null])],
            'bundle' => $data['bundle'] ?? null,
            'companies' => $companyId ? [$entitlements->companyHandle($companyId)] : [],
            'currency' => $data['currency'] ?? 'INR',
            'return_url' => url('/admin/modules/'.$slug.'?checkout=success'),
            'cancel_url' => url('/admin/modules/'.$slug.'?checkout=cancel'),
        ]);

        if (! $response['ok']) {
            return response()->json([
                'success' => false,
                'error' => $response['error'],
                'message' => $response['message'] ?? 'The marketplace could not start the checkout.',
            ], $response['status'] >= 400 && $response['status'] < 500 ? $response['status'] : 502);
        }

        return response()->json([
            'success' => true,
            'url' => $response['data']['url'] ?? null,
            'checkout_id' => $response['data']['checkout_id'] ?? null,
            'provider' => $response['data']['provider'] ?? null,
        ]);
    }
}
