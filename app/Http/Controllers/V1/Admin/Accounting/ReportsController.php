<?php

namespace Crater\Http\Controllers\V1\Admin\Accounting;

use Carbon\Carbon;
use Crater\Models\CompanySetting;
use Crater\Services\Accounting\ReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use PDF;

/**
 * GET /api/v1/accounting/reports/{report}?from_date&to_date&as_of&account_id&customer_id&format=json|pdf|csv
 */
class ReportsController extends AccountingController
{
    public function show(Request $request, string $report)
    {
        $this->guard();

        if (! in_array($report, ReportService::REPORTS, true)) {
            return $this->fail('Unknown report.', 'unknown_report', 404);
        }

        $format = strtolower((string) $request->get('format', 'json'));
        if (! in_array($format, ['json', 'pdf', 'csv'], true)) {
            return $this->fail('format must be json, pdf or csv.');
        }

        $service = new ReportService($this->companyId());

        try {
            $data = $this->build($service, $report, $request);
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        if ($format === 'json') {
            return response()->json(['data' => $service->withFormatted($data)]);
        }

        $filename = $report.'-'.now()->format('Ymd-His');

        if ($format === 'csv') {
            $rows = $service->csvRows($data);

            return response()->streamDownload(function () use ($rows) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                foreach ($rows as $row) {
                    fputcsv($out, $row);
                }
                fclose($out);
            }, $filename.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        App::setLocale(CompanySetting::getSetting('language', $this->companyId()) ?: 'en');

        $dateFormat = $service->dateFormat();
        $fmtDate = function ($d) use ($dateFormat) {
            return $d ? Carbon::parse($d)->format($dateFormat) : '';
        };

        view()->share([
            'company' => $service->company(),
            'data' => $data,
            'm' => function ($minor) use ($service) {
                return $service->money($minor);
            },
            'd' => $fmtDate,
        ]);

        $pdf = PDF::loadView('app.pdf.accounting.'.$report);
        if ($request->has('preview')) {
            return view('app.pdf.accounting.'.$report);
        }

        return $request->has('download') ? $pdf->download($filename.'.pdf') : $pdf->stream($filename.'.pdf');
    }

    private function date(Request $request, string $key, Carbon $default): Carbon
    {
        $value = $request->get($key);
        if (! $value) {
            return $default->copy()->startOfDay();
        }

        $d = Carbon::createFromFormat('Y-m-d', (string) $value);
        if (! $d || $d->format('Y-m-d') !== (string) $value) {
            throw new \InvalidArgumentException($key.' must be a valid date in YYYY-MM-DD format.');
        }

        return $d->startOfDay();
    }

    private function build(ReportService $service, string $report, Request $request): array
    {
        [$fyFrom, $fyTo] = $service->defaultRange();
        $today = Carbon::today();

        $from = $this->date($request, 'from_date', $fyFrom);
        $to = $this->date($request, 'to_date', $fyTo->gt($today) ? $fyTo : $fyTo);
        $asOf = $this->date($request, 'as_of', $request->has('to_date') ? $to : $today);

        if (in_array($report, ['income-statement', 'cash-flow', 'general-ledger'], true) && $from->gt($to)) {
            throw new \InvalidArgumentException('from_date must be on or before to_date.');
        }

        switch ($report) {
            case 'trial-balance':
                return $service->trialBalance(
                    $asOf,
                    filter_var($request->get('tree'), FILTER_VALIDATE_BOOLEAN),
                    filter_var($request->get('include_zero'), FILTER_VALIDATE_BOOLEAN)
                );

            case 'balance-sheet':
                $compare = $request->get('compare_as_of')
                    ? $this->date($request, 'compare_as_of', $today)
                    : null;

                return $service->balanceSheet($asOf, $compare);

            case 'income-statement':
                $range = null;
                if ($request->get('compare_from_date') && $request->get('compare_to_date')) {
                    $range = [$this->date($request, 'compare_from_date', $from), $this->date($request, 'compare_to_date', $to)];
                } elseif (filter_var($request->get('compare'), FILTER_VALIDATE_BOOLEAN)) {
                    $days = $from->diffInDays($to) + 1;
                    $range = [$from->copy()->subDays($days), $from->copy()->subDay()];
                }

                return $service->incomeStatement($from, $to, $range);

            case 'cash-flow':
                return $service->cashFlow($from, $to);

            case 'general-ledger':
                return $service->generalLedger(
                    $from,
                    $to,
                    $request->get('account_id') ? (int) $request->get('account_id') : null,
                    $request->get('customer_id') ? (int) $request->get('customer_id') : null,
                    (int) $request->get('page', 1),
                    (int) $request->get('limit', 500)
                );

            case 'ar-aging':
                return $service->arAging(
                    $asOf,
                    filter_var($request->get('detail'), FILTER_VALIDATE_BOOLEAN) || $request->get('format') === 'csv'
                );
        }

        throw new \InvalidArgumentException('Unknown report.');
    }
}
