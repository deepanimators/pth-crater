<?php

namespace Modules\GstCompliance\Http\Controllers;

use Illuminate\Http\Request;
use Modules\GstCompliance\Gstr2b\Gstr2bService;

/**
 * GSTR-2B. Hosting limit: request bodies above ~64 KB are refused at the edge, so a large 2B file is uploaded in several
 * partial documents (same gstin/rtnprd header, a subset of docdata.b2b suppliers each). Imports are upserts keyed by
 * supplier + document, so batches in any order give the same result.
 */
class Gstr2bController extends BaseController
{
    public function import(Request $request, Gstr2bService $svc)
    {
        $this->guard();
        $doc = $request->validate(['document' => 'required|array'])['document'];

        return $this->attempt(function () use ($doc, $svc) {
            return response()->json(['success' => true, 'data' => $svc->import($this->companyId(), $doc)]);
        });
    }

    public function fetch(Request $request, Gstr2bService $svc)
    {
        $this->guard();
        $data = $request->validate(['gstin' => 'required|string|size:15', 'period' => ['required', 'regex:/^(0[1-9]|1[0-2])20[0-9]{2}$/'] /* array syntax: a '|' inside a string rule splits the regex */]);

        return $this->attempt(function () use ($data, $svc) {
            return response()->json(['success' => true, 'data' => $svc->fetch($this->companyId(), $this->ownGstin($data['gstin']), $data['period'])]);
        });
    }

    public function report(Request $request, Gstr2bService $svc)
    {
        $this->guard();
        $data = $request->validate(['gstin' => 'nullable|string|size:15', 'period' => ['required', 'regex:/^(0[1-9]|1[0-2])20[0-9]{2}$/'] /* array syntax: a '|' inside a string rule splits the regex */, 'only_mismatches' => 'nullable|boolean', 'format' => 'nullable|in:json,csv']);
        $gstin = $this->ownGstin($data['gstin'] ?? null);
        $r = ! empty($data['only_mismatches']) ? $svc->mismatchReport($this->companyId(), $gstin, $data['period']) : $svc->report($this->companyId(), $gstin, $data['period']);

        if (($data['format'] ?? 'json') === 'csv') {
            return response($svc->mismatchCsv($r), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="gstr2b_'.$data['period'].'.csv"']);
        }

        return response()->json(['data' => $r]);
    }

    public function ims(Request $request, Gstr2bService $svc)
    {
        $this->guard();
        $data = $request->validate(['entry_ids' => 'required|array|min:1|max:200', 'entry_ids.*' => 'integer', 'action' => 'required|in:pending,accepted,rejected']);

        return $this->attempt(function () use ($data, $svc) {
            return response()->json(['success' => true, 'data' => $svc->setImsAction($this->companyId(), $data['entry_ids'], $data['action'])]);
        });
    }
}
