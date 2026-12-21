<?php

namespace Crater\Http\Controllers\V1\Admin\Tax;

use Crater\Http\Controllers\Controller;
use Crater\Services\Tax\TaxDeductionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Owner-only TDS/TCS masters: list, seed from config, edit rates, calculate. */
class DeductionSectionsController extends Controller
{
    private function table(string $kind): string
    {
        abort_unless(isset(TaxDeductionService::TABLES[$kind]), 404);

        return TaxDeductionService::TABLES[$kind];
    }

    public function index(Request $request, string $kind)
    {
        $this->authorize('manage accounting');

        return response()->json(['data' => DB::table($this->table($kind))
            ->where('company_id', (int) $request->header('company'))->orderBy('code')->orderByDesc('effective_from')->get()]);
    }

    public function seed(Request $request, TaxDeductionService $service)
    {
        $this->authorize('manage accounting');

        return response()->json(['inserted' => $service->seedCompany((int) $request->header('company'))]);
    }

    public function update(Request $request, string $kind, int $id)
    {
        $this->authorize('manage accounting');
        $table = $this->table($kind);

        $data = $request->validate([
            'rate_individual_bp' => 'sometimes|integer|min:0|max:10000',
            'rate_other_bp' => 'sometimes|integer|min:0|max:10000',
            'rate_no_pan_bp' => 'sometimes|integer|min:0|max:10000',
            'threshold_single' => 'sometimes|integer|min:0',
            'threshold_annual' => 'sometimes|integer|min:0',
            'is_active' => 'sometimes|boolean',
            'effective_to' => 'sometimes|nullable|date',
            'notes' => 'sometimes|nullable|string|max:1000',
        ]);

        $n = DB::table($table)->where('company_id', (int) $request->header('company'))->where('id', $id)
            ->update($data + ['source' => 'custom', 'updated_at' => now()]);
        abort_unless($n, 404);

        return response()->json(['success' => true]);
    }

    public function calculate(Request $request, TaxDeductionService $service, string $kind)
    {
        $this->authorize('manage accounting');
        $this->table($kind);

        $d = $request->validate([
            'code' => 'required|string',
            'amount' => 'required|integer|min:0',
            'ytd_amount' => 'nullable|integer|min:0',
            'individual' => 'nullable|boolean',
            'has_pan' => 'nullable|boolean',
            'date' => 'nullable|date_format:Y-m-d',
        ]);

        return response()->json($service->compute($kind, (int) $request->header('company'), $d['code'], (int) $d['amount'],
            (bool) ($d['individual'] ?? false), (bool) ($d['has_pan'] ?? true), $d['date'] ?? date('Y-m-d'), (int) ($d['ytd_amount'] ?? 0)));
    }
}
