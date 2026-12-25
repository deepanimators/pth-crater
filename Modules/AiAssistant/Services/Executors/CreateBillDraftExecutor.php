<?php

namespace Modules\AiAssistant\Services\Executors;

use Crater\Services\Purchases\BillService;
use Illuminate\Support\Facades\DB;

/**
 * Creates a DRAFT bill through the normal BillService (same validation, numbering and company scoping as the UI).
 * It never receives the bill and never posts to the ledger: a human reviews and receives the draft later. The origin and
 * the confirming user are written into the bill notes (ADR-001: AI-created objects carry origin and reviewer).
 */
class CreateBillDraftExecutor implements ProposalExecutor
{
    public function execute(int $companyId, int $userId, array $payload, object $proposal): array
    {
        $items = [];
        foreach ((array) ($payload['items'] ?? []) as $line) {
            $itemId = ! empty($line['item_id']) && DB::table('items')->where('company_id', $companyId)->where('id', (int) $line['item_id'])->exists() ? (int) $line['item_id'] : null;
            $items[] = [
                'item_id' => $itemId, 'name' => (string) $line['name'],
                'quantity' => (float) $line['quantity'], 'price' => (int) $line['price'],
            ];
        }

        $bill = app(BillService::class)->create($companyId, $userId, [
            'vendor_id' => (int) $payload['vendor_id'],
            'bill_date' => $payload['bill_date'] ?? now()->toDateString(),
            'vendor_bill_number' => $payload['vendor_bill_number'] ?? null,
            'notes' => trim((string) ($payload['notes'] ?? '')."\n[AI draft from proposal #{$proposal->id}, confirmed by user #{$userId}]"),
            'items' => $items,
        ]);

        return ['bill_id' => (int) $bill->id, 'bill_number' => $bill->bill_number, 'status' => $bill->status];
    }
}
