<?php

namespace Crater\Http\Controllers\V1\Admin\Dashboard;

use Carbon\Carbon;
use Crater\Http\Controllers\Controller;
use Crater\Models\Company;
use Crater\Models\CompanySetting;
use Crater\Models\Customer;
use Crater\Models\Estimate;
use Crater\Models\Expense;
use Crater\Models\Invoice;
use Crater\Models\Payment;
use Illuminate\Http\Request;
use Silber\Bouncer\BouncerFacade;

class DashboardController extends Controller
{
    /**
     * Handle the incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function __invoke(Request $request)
    {
        $company = Company::find($request->header('company'));

        $this->authorize('view dashboard', $company);

        $invoice_totals = [];
        $expense_totals = [];
        $receipt_totals = [];
        $net_income_totals = [];

        $i = 0;
        $months = [];
        $monthCounter = 0;
        $fiscalYear = CompanySetting::getSetting('fiscal_year', $request->header('company'));
        $startDate = Carbon::now();
        $start = Carbon::now();
        $end = Carbon::now();
        $terms = explode('-', $fiscalYear);

        if ($terms[0] <= $start->month) {
            $startDate->month($terms[0])->startOfMonth();
            $start->month($terms[0])->startOfMonth();
            $end->month($terms[0])->endOfMonth();
        } else {
            $startDate->subYear()->month($terms[0])->startOfMonth();
            $start->subYear()->month($terms[0])->startOfMonth();
            $end->subYear()->month($terms[0])->endOfMonth();
        }

        if ($request->has('previous_year')) {
            $startDate->subYear()->startOfMonth();
            $start->subYear()->startOfMonth();
            $end->subYear()->endOfMonth();
        }

        // One query per model for the whole fiscal window, bucketed by month here,
        // instead of three aggregate queries for each of the 12 months.
        $monthKeys = [];
        $cursor = $start->copy();

        while ($monthCounter < 12) {
            $monthKeys[] = $cursor->format('Y-m');
            array_push($months, $cursor->format('M'));
            $cursor->addMonth()->startOfMonth();
            $monthCounter++;
        }

        $windowStart = $monthKeys[0].'-01';
        $windowEnd = Carbon::createFromFormat('Y-m-d', $monthKeys[11].'-01')->endOfMonth()->format('Y-m-d');

        $bucket = function ($query, $dateColumn, $amountColumn) use ($monthKeys, $windowStart, $windowEnd) {
            $totals = array_fill_keys($monthKeys, 0);

            $query->whereBetween($dateColumn, [$windowStart, $windowEnd])
                ->whereCompany()
                ->get([$dateColumn, $amountColumn])
                ->each(function ($row) use (&$totals, $dateColumn, $amountColumn) {
                    $key = Carbon::parse($row->{$dateColumn})->format('Y-m');

                    if (array_key_exists($key, $totals)) {
                        $totals[$key] += (int) $row->{$amountColumn};
                    }
                });

            return array_values($totals);
        };

        $invoice_totals = $bucket(Invoice::query(), 'invoice_date', 'base_total');
        $expense_totals = $bucket(Expense::query(), 'expense_date', 'base_amount');
        $receipt_totals = $bucket(Payment::query(), 'payment_date', 'base_amount');

        foreach ($receipt_totals as $index => $receipt) {
            $net_income_totals[] = $receipt - $expense_totals[$index];
        }

        $total_sales = array_sum($invoice_totals);
        $total_receipts = array_sum($receipt_totals);
        $total_expenses = array_sum($expense_totals);

        $total_net_income = (int)$total_receipts - (int)$total_expenses;

        $chart_data = [
            'months' => $months,
            'invoice_totals' => $invoice_totals,
            'expense_totals' => $expense_totals,
            'receipt_totals' => $receipt_totals,
            'net_income_totals' => $net_income_totals,
        ];

        $total_customer_count = Customer::whereCompany()->count();
        $total_invoice_count = Invoice::whereCompany()
            ->count();
        $total_estimate_count = Estimate::whereCompany()->count();
        $total_amount_due = Invoice::whereCompany()
            ->sum('base_due_amount');

        $recent_due_invoices = Invoice::with('customer')
            ->whereCompany()
            ->where('base_due_amount', '>', 0)
            ->take(5)
            ->latest()
            ->get();
        $recent_estimates = Estimate::with('customer')->whereCompany()->take(5)->latest()->get();

        return response()->json([
            'total_amount_due' => $total_amount_due,
            'total_customer_count' => $total_customer_count,
            'total_invoice_count' => $total_invoice_count,
            'total_estimate_count' => $total_estimate_count,

            'recent_due_invoices' => BouncerFacade::can('view-invoice', Invoice::class) ? $recent_due_invoices : [],
            'recent_estimates' => BouncerFacade::can('view-estimate', Estimate::class) ? $recent_estimates : [],

            'chart_data' => $chart_data,

            'total_sales' => $total_sales,
            'total_receipts' => $total_receipts,
            'total_expenses' => $total_expenses,
            'total_net_income' => $total_net_income,
        ]);
    }
}
