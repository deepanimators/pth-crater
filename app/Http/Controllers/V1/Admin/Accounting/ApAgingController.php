<?php

namespace Crater\Http\Controllers\V1\Admin\Accounting;

use Crater\Services\Accounting\ApAgingService;
use Illuminate\Http\Request;

class ApAgingController extends AccountingController
{
    public function __invoke(Request $request, ApAgingService $service)
    {
        $this->guard();

        $request->validate(['as_of' => ['nullable', 'date'], 'format' => ['nullable', 'in:json,csv']]);

        $report = $service->report($this->companyId(), $request->get('as_of'));

        if ($request->get('format') === 'csv') {
            $columns = ['Vendor', 'Current', '1-30', '31-60', '61-90', '90+', 'Total'];

            return response()->streamDownload(function () use ($report, $columns) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, $columns);
                foreach ($report['vendors'] as $v) {
                    fputcsv($out, [$v['vendor_name'], $v['current'] / 100, $v['d1_30'] / 100, $v['d31_60'] / 100, $v['d61_90'] / 100, $v['d90_plus'] / 100, $v['total'] / 100]);
                }
                $t = $report['totals'];
                fputcsv($out, ['Total', $t['current'] / 100, $t['d1_30'] / 100, $t['d31_60'] / 100, $t['d61_90'] / 100, $t['d90_plus'] / 100, $t['total'] / 100]);
                fclose($out);
            }, 'ap-aging-'.$report['as_of'].'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return response()->json(['data' => $report]);
    }
}
