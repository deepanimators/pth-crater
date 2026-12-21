<?php

namespace Crater\Http\Controllers\V1\Admin\Modules;

use Crater\Http\Controllers\Controller;
use Crater\Support\Modules\ModuleCatalogue;
use Crater\Support\Modules\ModuleGate;
use Illuminate\Http\Request;

/**
 * GET /api/v1/modules — bundled modules merged with the marketplace catalogue and this company's
 * licence state. Never 500s: without a marketplace token (or when it is unreachable) the local modules
 * are listed with `meta.connected=false` / `meta.error`.
 */
class ModulesController extends Controller
{
    public function __invoke(Request $request, ModuleCatalogue $catalogue)
    {
        $this->authorize('manage modules');

        try {
            return response()->json($catalogue->list(ModuleGate::currentCompanyId()));
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'data' => [],
                'meta' => ['connected' => false, 'error' => 'catalogue_unavailable'],
            ]);
        }
    }
}
