<?php

namespace Modules\GstCompliance\Http\Controllers;

use Illuminate\Http\Request;
use Modules\GstCompliance\Tds\Form26Q;
use Modules\GstCompliance\Tds\TdsService;

class TdsController extends BaseController
{
    public function deduction(Request $request, TdsService $svc)
    {
        $this->guard();
        $data = $request->validate([
            'section_code' => 'required|string|max:30', 'amount_paid' => 'required|integer|min:1', 'payment_date' => 'required|date_format:Y-m-d',
            'deduction_date' => 'nullable|date_format:Y-m-d', 'vendor_id' => 'nullable|integer', 'bill_id' => 'nullable|integer',
            'deductee_name' => 'nullable|string|max:150', 'deductee_pan' => 'nullable|string|max:10', 'deductee_individual' => 'nullable|boolean',
            'deductee_company' => 'nullable|boolean', 'tds_amount' => 'nullable|integer|min:0',
        ]);

        return $this->attempt(function () use ($data, $svc) {
            return response()->json(['success' => true, 'data' => $svc->recordDeduction($this->companyId(), $data)], 201);
        });
    }

    public function challan(Request $request, TdsService $svc)
    {
        $this->guard();
        $data = $request->validate([
            'section_code' => 'required|string|max:30', 'deposit_date' => 'required|date_format:Y-m-d', 'tds_amount' => 'required|integer|min:0',
            'surcharge' => 'nullable|integer|min:0', 'cess' => 'nullable|integer|min:0', 'interest' => 'nullable|integer|min:0', 'fee' => 'nullable|integer|min:0',
            'bsr_code' => 'nullable|string|max:7', 'challan_serial' => 'nullable|string|max:5',
        ]);

        return $this->attempt(function () use ($data, $svc) {
            return response()->json(['success' => true, 'data' => $svc->createChallan($this->companyId(), $data)], 201);
        });
    }

    public function allocate(Request $request, int $challan, TdsService $svc)
    {
        $this->guard();
        $data = $request->validate(['deduction_ids' => 'required|array|min:1|max:500', 'deduction_ids.*' => 'integer']);

        return $this->attempt(function () use ($data, $challan, $svc) {
            return response()->json(['success' => true, 'data' => $svc->allocate($this->companyId(), $challan, $data['deduction_ids'])]);
        });
    }

    public function verify(int $challan, TdsService $svc)
    {
        $this->guard();

        return response()->json(['success' => $svc->markVerified($this->companyId(), $challan)]);
    }

    public function outstanding(Request $request, TdsService $svc)
    {
        $this->guard();
        $data = $request->validate(['fy' => 'required|regex:/^20[0-9]{2}-[0-9]{2}$/', 'quarter' => 'nullable|integer|between:1,4']);

        return response()->json(['data' => $svc->outstanding($this->companyId(), $data['fy'], $data['quarter'] ?? null)]);
    }

    public function form26q(Request $request, Form26Q $f)
    {
        $this->guard();
        $data = $request->validate(['fy' => 'required|regex:/^20[0-9]{2}-[0-9]{2}$/', 'quarter' => 'required|integer|between:1,4']);

        return response()->json(['data' => $f->export($this->companyId(), $data['fy'], (int) $data['quarter'])]);
    }

    public function form16a(Request $request, Form26Q $f)
    {
        $this->guard();
        $data = $request->validate(['fy' => 'required|regex:/^20[0-9]{2}-[0-9]{2}$/', 'quarter' => 'nullable|integer|between:1,4', 'deductee' => 'required|string|max:150']);

        return response()->json(['data' => $f->form16a($this->companyId(), $data['fy'], $data['quarter'] ?? null, $data['deductee'])]);
    }
}
