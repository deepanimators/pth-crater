<?php

namespace Modules\GstCompliance\Http\Controllers;

use Illuminate\Support\Facades\DB;
use Modules\GstCompliance\Outbox\OutboxService;

class OutboxController extends BaseController
{
    public function index()
    {
        $this->guard();
        $rows = DB::table('gst_outbox')->where('company_id', $this->companyId())->orderByDesc('id')->limit(100)
            ->get(['id', 'type', 'subject_type', 'subject_id', 'status', 'attempts', 'max_attempts', 'next_attempt_at', 'last_error', 'last_error_kind', 'updated_at']);

        return response()->json(['data' => $rows]);
    }

    /** "Run now": drains this company's due jobs (the scheduler does the same for all companies). */
    public function run(OutboxService $outbox)
    {
        $this->guard();

        return response()->json(['success' => true, 'data' => $outbox->process(25.0, $this->companyId())]);
    }

    public function retry(int $id, OutboxService $outbox)
    {
        $this->guard();

        return response()->json(['success' => $outbox->retry($this->companyId(), $id)]);
    }
}
