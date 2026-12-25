<?php

namespace Modules\GstCompliance\Http\Controllers;

use Illuminate\Http\Request;
use Modules\GstCompliance\Export\GstrJsonExporter;

/** GSTR-1 / GSTR-3B offline JSON with a validation list. Same one-month-per-call bound as the free report endpoint (4.5 MB response limit). */
class ExportController extends BaseController
{
    public function show(Request $request, string $report, GstrJsonExporter $exporter)
    {
        $this->guard();
        $data = $request->validate([
            'from_date' => 'required|date_format:Y-m-d', 'to_date' => 'required|date_format:Y-m-d|after_or_equal:from_date',
            'gstin' => 'nullable|string|size:15', 'download' => 'nullable|boolean', 'itc_from_2b' => 'nullable|boolean',
        ]);
        if (strtotime($data['to_date']) - strtotime($data['from_date']) > 95 * 86400) {
            return $this->fail('Use one month or one quarter per request.');
        }
        $gstin = ! empty($data['gstin']) ? $this->ownGstin($data['gstin']) : null;

        $out = $report === 'gstr1'
            ? $exporter->gstr1($this->companyId(), $data['from_date'], $data['to_date'], $gstin)
            : $exporter->gstr3b($this->companyId(), $data['from_date'], $data['to_date'], $gstin, ! empty($data['itc_from_2b']));

        if (! empty($data['download'])) {
            return response()->streamDownload(function () use ($out) {
                echo json_encode($out['json'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            }, $out['filename'], ['Content-Type' => 'application/json']);
        }

        return response()->json(['data' => $out]);
    }
}
