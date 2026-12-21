<?php

namespace Crater\Http\Controllers\V1\Admin\Gst;

use Crater\Http\Controllers\Controller;
use Crater\Models\TaxType;
use Crater\Services\Gst\GstTaxEngine;
use Crater\Support\Gst\Gstin;
use Illuminate\Http\Request;

/**
 * B2 helpers for the invoice screens: reference data, GSTIN check, place-of-supply + tax-type suggestion.
 * Nothing here edits a document; the client applies a suggestion explicitly.
 */
class GstController extends Controller
{
    public function states()
    {
        $this->authorize('viewAny', TaxType::class);

        return response()->json([
            'states' => collect(config('gst.states'))->map(function ($name, $code) {
                return ['code' => (string) $code, 'name' => $name];
            })->values(),
            'treatments' => config('gst.treatments'),
            'rate_slabs' => config('gst.rate_slabs'),
        ]);
    }

    public function validateGstin(Request $request)
    {
        $this->authorize('viewAny', TaxType::class);

        $gstin = Gstin::normalize($request->get('gstin'));

        return response()->json([
            'gstin' => $gstin,
            'valid' => Gstin::isValid($gstin),
            'format_ok' => (bool) ($gstin && preg_match(Gstin::PATTERN, $gstin)),
            'state_code' => Gstin::stateCode($gstin),
            'state_name' => config('gst.states.'.Gstin::stateCode($gstin)),
            'pan' => Gstin::pan($gstin),
        ]);
    }

    /**
     * POST /gst/tax-suggestion {customer_id?, rate, place_of_supply?, gstin?, create_missing?}
     */
    public function suggest(Request $request)
    {
        $this->authorize('viewAny', TaxType::class);

        $data = $request->validate([
            'customer_id' => 'nullable|integer',
            'rate' => 'required|numeric|min:0|max:100',
            'place_of_supply' => 'nullable|string|size:2',
            'gstin' => 'nullable|string|max:15',
            'create_missing' => 'nullable|boolean',
        ]);

        $companyId = (int) $request->header('company');
        $engine = new GstTaxEngine();
        $result = $engine->suggest($companyId, $data['customer_id'] ?? null, (float) $data['rate'], $data['place_of_supply'] ?? null, $data['gstin'] ?? null);

        if (! empty($data['create_missing']) && $result['missing']) {
            $this->authorize('create', TaxType::class);
            $result['created'] = $engine->createMissing($companyId, $result['missing']);
            $result = array_merge($result, $engine->suggest($companyId, $data['customer_id'] ?? null, (float) $data['rate'], $data['place_of_supply'] ?? null, $data['gstin'] ?? null), ['created' => $result['created']]);
        }

        return response()->json($result);
    }
}
