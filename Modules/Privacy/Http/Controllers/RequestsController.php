<?php

namespace Modules\Privacy\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Privacy\Models\PrivacyRequest;
use Modules\Privacy\Services\Clock;
use Modules\Privacy\Services\PrincipalData;
use Modules\Privacy\Services\PrivacyAudit;
use Modules\Privacy\Services\RequestService;

class RequestsController extends PrivacyController
{
    private function find($id): PrivacyRequest
    {
        return PrivacyRequest::where('company_id', $this->companyId())->whereNotNull('reference')->findOrFail($id);
    }

    private function present(PrivacyRequest $r): array
    {
        return $r->toArray() + ['sla' => Clock::requestState($r)];
    }

    public function index(Request $request)
    {
        $this->guard('view');

        $query = PrivacyRequest::where('company_id', $this->companyId())->whereNotNull('reference')->orderByDesc('id');
        foreach (['type', 'status', 'subject_type', 'subject_id'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->input($filter));
            }
        }
        if ($request->boolean('overdue')) {
            $query->whereIn('status', PrivacyRequest::OPEN)->whereRaw('COALESCE(extended_until, due_at) < ?', [now()->toDateTimeString()]);
        }

        $page = $this->paginated($query);
        $page->getCollection()->transform(function ($r) {
            return $this->present($r);
        });

        return response()->json($page);
    }

    public function show($id)
    {
        $this->guard('view');

        return response()->json(['data' => $this->present($this->find($id))]);
    }

    public function store(Request $request, RequestService $service)
    {
        $this->guard('create');
        $data = $request->validate([
            'type' => 'required|string|in:'.implode(',', PrivacyRequest::TYPES).','.strtolower(implode(',', PrivacyRequest::TYPES)),
            'subject_type' => 'nullable|in:'.implode(',', PrincipalData::TYPES).',other',
            'subject_id' => 'nullable|integer',
            'requester_name' => 'nullable|string|max:190',
            'requester_email' => 'nullable|email|max:190',
            'nominee_name' => 'nullable|string|max:190',
            'nominee_relation' => 'nullable|string|max:80',
            'details' => 'nullable|string|max:5000',
            'received_at' => 'nullable|date',
        ]);

        return $this->attempt(function () use ($service, $data) {
            return response()->json(['data' => $this->present($service->open($this->companyId(), $data, $this->userId()))], 201);
        });
    }

    public function start($id, RequestService $service)
    {
        $this->guard('edit');

        return $this->attempt(function () use ($id, $service) {
            return response()->json(['data' => $this->present($service->start($this->find($id), $this->userId()))]);
        });
    }

    public function extend(Request $request, $id, RequestService $service)
    {
        $this->guard('approve');
        $data = $request->validate(['days' => 'required|integer|min:1', 'reason' => 'required|string|max:500']);

        return $this->attempt(function () use ($id, $service, $data) {
            return response()->json(['data' => $this->present($service->extend($this->find($id), (int) $data['days'], $data['reason']))]);
        });
    }

    public function reject(Request $request, $id, RequestService $service)
    {
        $this->guard('approve');
        $data = $request->validate(['reason' => 'required|string|max:2000']);

        return $this->attempt(function () use ($id, $service, $data) {
            return response()->json(['data' => $this->present($service->reject($this->find($id), $data['reason'], $this->userId()))]);
        });
    }

    public function complete(Request $request, $id, RequestService $service)
    {
        $this->guard('approve');
        $data = $request->validate([
            'confirm' => 'nullable|boolean',
            'reason' => 'nullable|string|max:500',
            'resolution' => 'nullable|string|max:5000',
            'corrections' => 'nullable|array',
        ]);

        return $this->attempt(function () use ($id, $service, $data) {
            $out = $service->complete($this->find($id), $data, $this->userId());
            $out['request'] = $this->present($out['request']);

            return response()->json($out);
        });
    }

    /** Access request: the principal's data as JSON (tenant-scoped, no secrets). The export is itself audit-logged. */
    public function export($id, \Modules\Privacy\Services\PrincipalData $data)
    {
        $this->guard('export');
        $request = $this->find($id);

        return $this->attempt(function () use ($request, $data) {
            $export = $data->export($this->companyId(), $request->subject_type, (int) $request->subject_id);
            PrivacyAudit::log('privacy.export', $this->companyId(), 'PrivacyRequest', $request->id, $request->reference.' data exported', ['row_counts' => $export['row_counts']]);

            return response()->json($export)->header('Content-Disposition', 'attachment; filename="'.$request->reference.'-export.json"');
        });
    }
}
