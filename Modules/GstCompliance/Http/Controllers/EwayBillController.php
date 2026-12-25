<?php

namespace Modules\GstCompliance\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\GstCompliance\Ewb\EwayBillService;

class EwayBillController extends BaseController
{
    public function index()
    {
        $this->guard();
        $svc = app(EwayBillService::class);
        $rows = DB::table('gst_ewaybills')->where('company_id', $this->companyId())->orderByDesc('id')->limit(100)->get()->map(function ($r) use ($svc) {
            return $this->present($r, $svc);
        });

        return response()->json(['data' => $rows]);
    }

    public function show(int $id, EwayBillService $svc)
    {
        $this->guard();
        $row = $svc->find($this->companyId(), $id);
        abort_if(! $row, 404);

        return response()->json(['data' => $this->present($row, $svc)]);
    }

    public function store(Request $request, EwayBillService $svc)
    {
        $this->guard();
        $data = $request->validate([
            'invoice_id' => 'required|integer', 'trans_mode' => 'nullable|in:1,2,3,4', 'distance_km' => 'required|integer|min:0|max:4000',
            'vehicle_no' => 'nullable|string|max:20', 'vehicle_type' => 'nullable|in:R,O', 'transporter_id' => 'nullable|string|max:15',
            'transporter_name' => 'nullable|string|max:100', 'trans_doc_no' => 'nullable|string|max:15', 'trans_doc_date' => 'nullable|date',
        ]);

        return $this->attempt(function () use ($data, $svc) {
            return response()->json(['success' => true, 'data' => $this->present($svc->request($this->companyId(), (int) $data['invoice_id'], $data), $svc)], 202);
        });
    }

    public function vehicle(Request $request, int $id, EwayBillService $svc)
    {
        $this->guard();
        $data = $request->validate(['vehicle_no' => 'required|string|max:20', 'reason' => 'required|in:1,2,3,4', 'remark' => 'nullable|string|max:100']);

        return $this->attempt(function () use ($data, $id, $svc) {
            return response()->json(['success' => true, 'data' => $this->present($svc->updateVehicle($this->companyId(), $id, $data['vehicle_no'], $data['reason'], $data['remark'] ?? null), $svc)], 202);
        });
    }

    public function extend(Request $request, int $id, EwayBillService $svc)
    {
        $this->guard();
        $data = $request->validate(['remaining_distance' => 'required|integer|min:1|max:4000', 'reason' => 'required|string|max:2', 'remark' => 'nullable|string|max:100']);

        return $this->attempt(function () use ($data, $id, $svc) {
            return response()->json(['success' => true, 'data' => $this->present($svc->extend($this->companyId(), $id, (int) $data['remaining_distance'], $data['reason'], $data['remark'] ?? null), $svc)], 202);
        });
    }

    public function cancel(Request $request, int $id, EwayBillService $svc)
    {
        $this->guard();
        $data = $request->validate(['reason' => 'required|in:1,2,3,4', 'remark' => 'required|string|max:100']);

        return $this->attempt(function () use ($data, $id, $svc) {
            return response()->json(['success' => true, 'data' => $this->present($svc->cancel($this->companyId(), $id, $data['reason'], $data['remark']), $svc)], 202);
        });
    }

    private function present(object $r, EwayBillService $svc): array
    {
        return ['id' => (int) $r->id, 'invoice_id' => $r->invoice_id ? (int) $r->invoice_id : null, 'status' => $r->status, 'ewb_no' => $r->ewb_no, 'ewb_date' => $r->ewb_date,
            'valid_upto' => $r->valid_upto, 'validity' => $svc->validity($r), 'vehicle_no' => $r->vehicle_no, 'distance_km' => (int) $r->distance_km,
            'vehicle_history' => json_decode($r->vehicle_history ?: '[]', true), 'last_error' => $r->last_error];
    }
}
