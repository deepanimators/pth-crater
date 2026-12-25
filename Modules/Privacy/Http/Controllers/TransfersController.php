<?php

namespace Modules\Privacy\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Privacy\Models\PrivacyTransfer;
use Modules\Privacy\Services\PrivacyAudit;

/** Cross-border transfer register. Entries are ended, never deleted, so the history of who held the data stays. */
class TransfersController extends PrivacyController
{
    private function find($id): PrivacyTransfer
    {
        return PrivacyTransfer::where('company_id', $this->companyId())->findOrFail($id);
    }

    public function index()
    {
        $this->guard('view');

        return response()->json($this->paginated(PrivacyTransfer::where('company_id', $this->companyId())->orderBy('country')->orderBy('recipient')));
    }

    public function store(Request $request)
    {
        $this->guard('create');
        $transfer = PrivacyTransfer::create($this->payload($request, true) + ['company_id' => $this->companyId()]);
        PrivacyAudit::log('privacy.transfer.add', $this->companyId(), 'PrivacyTransfer', $transfer->id, 'Transfer to '.$transfer->recipient.' ('.$transfer->country.')', ['recipient' => $transfer->recipient, 'country' => $transfer->country]);

        return response()->json(['data' => $transfer], 201);
    }

    public function update(Request $request, $id)
    {
        $this->guard('edit');
        $transfer = $this->find($id);
        $payload = $this->payload($request, false);
        $transfer->update($payload);
        PrivacyAudit::log('privacy.transfer.edit', $this->companyId(), 'PrivacyTransfer', $transfer->id, 'Transfer to '.$transfer->recipient.' updated', [], array_keys($payload));

        return response()->json(['data' => $transfer]);
    }

    public function end(Request $request, $id)
    {
        $this->guard('edit');
        $transfer = $this->find($id);
        if ($transfer->ended_on) {
            return $this->fail('The transfer is already ended.');
        }
        $transfer->update(['ended_on' => $request->input('ended_on', now()->toDateString())]);
        PrivacyAudit::log('privacy.transfer.end', $this->companyId(), 'PrivacyTransfer', $transfer->id, 'Transfer to '.$transfer->recipient.' ended');

        return response()->json(['data' => $transfer]);
    }

    private function payload(Request $request, bool $create): array
    {
        $req = $create ? 'required' : 'sometimes';

        return $request->validate([
            'recipient' => $req.'|string|max:190',
            'country' => $req.'|string|max:80',
            'purpose' => $req.'|string|max:255',
            'data_categories' => 'nullable|string|max:2000',
            'safeguard' => 'nullable|string|max:255',
            'legal_basis' => 'nullable|string|max:255',
            'started_on' => 'nullable|date',
            'notes' => 'nullable|string|max:5000',
        ]);
    }
}
