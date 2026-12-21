<?php

namespace Crater\Http\Controllers\V1\Admin\Gst;

use Crater\Http\Controllers\Controller;
use Crater\Models\Company;
use Crater\Services\Tally\TallyExporter;
use Illuminate\Http\Request;

/**
 * GET /tally/export?type=masters|vouchers&from_date&to_date[&after_id][&tally_company]
 * Import order in Tally: masters first, then vouchers. When a voucher export is cut at the 4.5 MB response limit the
 * `X-Tally-Next-After-Id` header carries the cursor for the next call (`after_id`).
 */
class TallyExportController extends Controller
{
    public function __invoke(Request $request)
    {
        $company = Company::findOrFail((int) $request->header('company'));
        $this->authorize('view report', $company);

        $d = $request->validate([
            'type' => 'required|in:masters,vouchers',
            'from_date' => 'required|date_format:Y-m-d',
            'to_date' => 'required|date_format:Y-m-d|after_or_equal:from_date',
            'after_id' => 'nullable|integer|min:0',
            'tally_company' => 'nullable|string|max:120',
        ]);

        $exporter = new TallyExporter($company->id);
        $tallyCompany = $d['tally_company'] ?? $company->name;
        $headers = ['Content-Type' => 'application/xml; charset=UTF-8'];

        if ($d['type'] === 'masters') {
            $xml = $exporter->masters($tallyCompany, $d['from_date'], $d['to_date']);
            $name = 'tally-masters-'.$d['to_date'].'.xml';
        } else {
            $r = $exporter->vouchers($tallyCompany, $d['from_date'], $d['to_date'], (int) ($d['after_id'] ?? 0));
            $xml = $r['xml'];
            $name = 'tally-vouchers-'.$d['from_date'].'-'.$d['to_date'].'.xml';
            $headers['X-Tally-Voucher-Count'] = (string) $r['count'];
            if ($r['truncated']) {
                $headers['X-Tally-Next-After-Id'] = (string) $r['next_after_id'];
            }
        }

        return response($xml, 200, $headers + ['Content-Disposition' => 'attachment; filename="'.$name.'"']);
    }
}
