<?php

namespace Modules\GstCompliance\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\GstCompliance\EInvoice\EInvoiceService;

class EInvoiceController extends BaseController
{
    public function index(Request $request)
    {
        $this->guard();
        $rows = DB::table('gst_einvoices')->where('company_id', $this->companyId())->orderByDesc('id')->limit(100)
            ->get(['id', 'invoice_id', 'gstin', 'status', 'irn', 'ack_no', 'ack_date', 'cancelled_at', 'last_error', 'updated_at']);

        return response()->json(['data' => $rows]);
    }

    public function show(int $invoice, EInvoiceService $svc)
    {
        $this->guard();
        $row = $svc->find($this->companyId(), $invoice);

        return response()->json(['data' => $row ? $this->present($row) : null]);
    }

    public function request(int $invoice, EInvoiceService $svc)
    {
        $this->guard();

        return $this->attempt(function () use ($invoice, $svc) {
            return response()->json(['success' => true, 'data' => $this->present($svc->request($this->companyId(), $invoice))], 202);
        });
    }

    public function cancel(Request $request, int $invoice, EInvoiceService $svc)
    {
        $this->guard();
        $data = $request->validate(['reason' => 'required|in:1,2,3,4', 'remark' => 'required|string|max:100']);

        return $this->attempt(function () use ($data, $invoice, $svc) {
            return response()->json(['success' => true, 'data' => $this->present($svc->cancel($this->companyId(), $invoice, $data['reason'], $data['remark']))], 202);
        });
    }

    /** Never ships the payload or the signed documents in lists; the signed QR is needed by the PDF only. */
    private function present(object $r): array
    {
        return ['id' => (int) $r->id, 'invoice_id' => (int) $r->invoice_id, 'gstin' => $r->gstin, 'status' => $r->status, 'irn' => $r->irn, 'ack_no' => $r->ack_no,
            'ack_date' => $r->ack_date, 'cancelled_at' => $r->cancelled_at, 'last_error' => $r->last_error];
    }
}
