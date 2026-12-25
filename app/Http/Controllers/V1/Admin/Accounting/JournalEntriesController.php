<?php

namespace Crater\Http\Controllers\V1\Admin\Accounting;

use Crater\Http\Requests\JournalEntryRequest;
use Crater\Http\Resources\JournalEntryResource;
use Crater\Models\JournalEntry;
use Crater\Services\Accounting\LedgerException;
use Crater\Services\Accounting\LedgerService;
use Illuminate\Http\Request;

class JournalEntriesController extends AccountingController
{
    /** Entries created by a source document are managed by that document, not edited here. */
    protected const MANUAL_SOURCES = [null, 'manual', 'opening_balance', 'bank_transaction'];

    public function index(Request $request)
    {
        $this->guard();

        $limit = $request->has('limit') ? $request->limit : 10;

        $entries = JournalEntry::with('lines.account:id,code,name,type')
            ->whereCompany()
            ->applyFilters($request->all())
            ->paginateData($limit);

        return JournalEntryResource::collection($entries);
    }

    public function show($id)
    {
        $this->guard();

        $entry = JournalEntry::with('lines.account:id,code,name,type')->whereCompany()->findOrFail($id);

        return new JournalEntryResource($entry);
    }

    public function store(JournalEntryRequest $request, LedgerService $ledger)
    {
        $this->guard();

        $data = [
            'date' => $request->entry_date,
            'memo' => $request->memo,
            'source_type' => 'manual',
            'creator_id' => $request->user()->id,
            'lines' => $request->lines,
        ];

        try {
            // Approvals module: a matching rule parks the entry until it is approved (then posted)
            $held = \Modules\Approvals\Services\ApprovalGate::holdJournal($this->companyId(), (int) $request->user()->id, $data);
            if ($held !== null) {
                return response()->json(['pending_approval' => true, 'approval_request_id' => $held, 'message' => 'This journal entry needs approval before it is posted.'], 202);
            }

            $entry = $ledger->post($this->companyId(), $data);
        } catch (LedgerException $e) {
            return $this->fail($e->getMessage(), 'unbalanced_or_invalid');
        }

        return new JournalEntryResource($entry);
    }

    public function void($id, LedgerService $ledger)
    {
        $this->guard();

        $entry = JournalEntry::whereCompany()->findOrFail($id);

        if (! in_array($entry->source_type, self::MANUAL_SOURCES, true)) {
            return $this->fail('This entry is created by a '.$entry->source_type.' and is managed from that document.', 'managed_by_source');
        }

        try {
            $entry = $ledger->void($entry);
        } catch (LedgerException $e) {
            return $this->fail($e->getMessage());
        }

        return new JournalEntryResource($entry);
    }

    public function reverse($id, Request $request, LedgerService $ledger)
    {
        $this->guard();

        $request->validate(['date' => ['nullable', 'date']]);

        $entry = JournalEntry::whereCompany()->findOrFail($id);

        if (! in_array($entry->source_type, self::MANUAL_SOURCES, true)) {
            return $this->fail('This entry is created by a '.$entry->source_type.' and is managed from that document.', 'managed_by_source');
        }

        try {
            $reversal = $ledger->reverse($entry, $request->date, $request->user()->id);
        } catch (LedgerException $e) {
            return $this->fail($e->getMessage());
        }

        return new JournalEntryResource($reversal);
    }
}
