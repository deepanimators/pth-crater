<?php

namespace Modules\Privacy\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Privacy\Models\PrivacyConsent;
use Modules\Privacy\Services\ConsentService;
use Modules\Privacy\Services\PrincipalData;

class ConsentsController extends PrivacyController
{
    public function index(Request $request)
    {
        $this->guard('view');

        $query = PrivacyConsent::where('company_id', $this->companyId())->orderByDesc('id');
        foreach (['subject_type', 'subject_id', 'purpose', 'action'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->input($filter));
            }
        }

        return response()->json($this->paginated($query));
    }

    /** What one principal currently consents to (latest line per purpose). */
    public function current(Request $request, ConsentService $consents)
    {
        $this->guard('view');
        $request->validate(['subject_type' => 'required|in:'.implode(',', PrincipalData::TYPES).',other', 'subject_id' => 'nullable|integer', 'subject_ref' => 'nullable|string|max:190']);

        return response()->json(['data' => $consents->current($this->companyId(), $request->subject_type, $request->subject_id !== null ? (int) $request->subject_id : null, $request->subject_ref)]);
    }

    public function store(Request $request, ConsentService $consents)
    {
        $this->guard('create');
        $data = $request->validate([
            'subject_type' => 'required|in:'.implode(',', PrincipalData::TYPES).',other',
            'subject_id' => 'nullable|integer',
            'subject_ref' => 'nullable|string|max:190',
            'purpose' => 'required|string|max:120',
            'action' => 'required|in:granted,withdrawn',
            'notice_version' => 'nullable|string|max:40',
            'source' => 'nullable|in:api,portal,import,paper',
        ]);

        return $this->attempt(function () use ($consents, $data) {
            $consent = $consents->record($this->companyId(), $data['subject_type'], isset($data['subject_id']) ? (int) $data['subject_id'] : null, $data['subject_ref'] ?? null, $data['purpose'], $data['action'], $data['notice_version'] ?? null, $data['source'] ?? 'api', $this->userId());

            return response()->json(['data' => $consent], 201);
        });
    }
}
