<?php

namespace Modules\Privacy\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Privacy\Models\PrivacyBreach;
use Modules\Privacy\Services\BreachService;
use Modules\Privacy\Services\Clock;

class BreachesController extends PrivacyController
{
    private function find($id): PrivacyBreach
    {
        return PrivacyBreach::where('company_id', $this->companyId())->findOrFail($id);
    }

    private function present(PrivacyBreach $b): array
    {
        return $b->toArray() + ['clock' => Clock::breachState($b)];
    }

    public function index(Request $request)
    {
        $this->guard('view');

        $query = PrivacyBreach::where('company_id', $this->companyId())->orderByDesc('id');
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $page = $this->paginated($query);
        $page->getCollection()->transform(function ($b) {
            return $this->present($b);
        });

        return response()->json($page);
    }

    public function show($id)
    {
        $this->guard('view');

        return response()->json(['data' => $this->present($this->find($id))]);
    }

    public function store(Request $request, BreachService $service)
    {
        $this->guard('create');
        $data = $request->validate($this->rules(true));

        return $this->attempt(function () use ($service, $data) {
            return response()->json(['data' => $this->present($service->report($this->companyId(), $data, $this->userId()))], 201);
        });
    }

    public function update(Request $request, $id, BreachService $service)
    {
        $this->guard('edit');
        $data = $request->validate($this->rules(false));

        return $this->attempt(function () use ($id, $service, $data) {
            return response()->json(['data' => $this->present($service->update($this->find($id), $data))]);
        });
    }

    public function notifyBoard(Request $request, $id, BreachService $service)
    {
        $this->guard('approve');
        $data = $request->validate(['at' => 'nullable|date']);

        return $this->attempt(function () use ($id, $service, $data) {
            return response()->json(['data' => $this->present($service->notifyBoard($this->find($id), $data['at'] ?? null))]);
        });
    }

    public function notifyPrincipals(Request $request, $id, BreachService $service)
    {
        $this->guard('approve');
        $data = $request->validate(['at' => 'nullable|date']);

        return $this->attempt(function () use ($id, $service, $data) {
            return response()->json(['data' => $this->present($service->notifyPrincipals($this->find($id), $data['at'] ?? null))]);
        });
    }

    public function close(Request $request, $id, BreachService $service)
    {
        $this->guard('approve');
        $data = $request->validate(['root_cause' => 'required|string|max:5000']);

        return $this->attempt(function () use ($id, $service, $data) {
            return response()->json(['data' => $this->present($service->close($this->find($id), $data['root_cause']))]);
        });
    }

    private function rules(bool $create): array
    {
        return [
            'title' => ($create ? 'required' : 'sometimes').'|string|max:190',
            'description' => 'nullable|string|max:5000',
            'severity' => 'nullable|string|max:12',
            'occurred_at' => 'nullable|date',
            'discovered_at' => $create ? 'nullable|date' : 'prohibited',
            'affected_principals' => 'nullable|integer|min:0',
            'data_categories' => 'nullable|string|max:2000',
            'containment' => 'nullable|string|max:5000',
            'root_cause' => 'nullable|string|max:5000',
            'status' => 'nullable|in:contained',
        ];
    }
}
