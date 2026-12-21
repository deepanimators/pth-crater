<?php

namespace Crater\Http\Controllers\V1\Admin\Gst;

use Crater\Http\Controllers\Controller;
use Crater\Models\Company;
use Crater\Services\Gst\GstContext;
use Crater\Services\Gst\Gstr1Service;
use Crater\Services\Gst\Gstr3bService;
use Illuminate\Http\Request;

/**
 * GET /gst/reports/gstr1|gstr3b?from_date&to_date[&gstin][&format=summary|json][&download=1]
 *   format=summary (default): internal structure in minor units + ledger reconciliation
 *   format=json:              GST offline-tool JSON (rupees, 2 decimals). NOT verified against the live portal.
 * Responses are bounded by the 4.5 MB hosting limit: use one month per call.
 */
class GstReportsController extends Controller
{
    public function show(Request $request, string $report)
    {
        $company = Company::findOrFail((int) $request->header('company'));
        $this->authorize('view report', $company);

        $data = $request->validate([
            'from_date' => 'required|date_format:Y-m-d',
            'to_date' => 'required|date_format:Y-m-d|after_or_equal:from_date',
            'gstin' => 'nullable|string|max:15',
            'format' => 'nullable|in:summary,json',
            'download' => 'nullable|boolean',
        ]);

        if (strtotime($data['to_date']) - strtotime($data['from_date']) > 95 * 86400) {
            return response()->json(['success' => false, 'error' => 'range_too_large', 'message' => 'Use one month or one quarter per request.'], 422);
        }

        $ctx = GstContext::for($company->id, $data['gstin'] ?? null);
        $service = $report === 'gstr1' ? new Gstr1Service($ctx) : new Gstr3bService($ctx);
        $built = $service->build($data['from_date'], $data['to_date']);

        if (($data['format'] ?? 'summary') === 'json') {
            $json = $service->toPortalJson($built);

            if (! empty($data['download'])) {
                $name = strtoupper($report).'_'.($ctx->gstin ?: 'NOGSTIN').'_'.date('mY', strtotime($data['from_date'])).'.json';

                return response()->streamDownload(function () use ($json) {
                    echo json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                }, $name, ['Content-Type' => 'application/json']);
            }

            return response()->json($json);
        }

        $out = ['data' => $built];
        if ($report === 'gstr3b') {
            $out['reconciliation'] = $service->reconcile($data['from_date'], $data['to_date']);
        } else {
            $out['reconciliation'] = (new Gstr3bService($ctx))->reconcile($data['from_date'], $data['to_date']);
        }

        if (! $ctx->gstin) {
            $out['warnings'][] = 'company_gstin_not_set';
        }

        return response()->json($out);
    }
}
