<?php

namespace Modules\AiAssistant\Services\Tools;

use Illuminate\Support\Facades\DB;
use Modules\AiAssistant\Services\ProposalService;

/** WRITE tool, proposal only: nothing is created until a human confirms the proposal in the UI/API. */
class ProposeBillDraftTool extends Tool
{
    public function name(): string
    {
        return 'propose_bill_draft';
    }

    public function description(): string
    {
        return 'Propose a DRAFT purchase bill for a vendor. This only creates a proposal that a person must confirm; nothing is saved or posted until then. Prices are minor units (100 = one rupee).';
    }

    public function isWrite(): bool
    {
        return true;
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'properties' => [
            'vendor_id' => ['type' => 'integer'],
            'bill_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
            'vendor_bill_number' => ['type' => 'string'],
            'notes' => ['type' => 'string'],
            'items' => ['type' => 'array', 'maxItems' => 30, 'items' => ['type' => 'object', 'properties' => [
                'name' => ['type' => 'string'], 'quantity' => ['type' => 'number'], 'price' => ['type' => 'integer'], 'item_id' => ['type' => 'integer'],
            ], 'required' => ['name', 'quantity', 'price']]],
        ], 'required' => ['vendor_id', 'items'], 'additionalProperties' => false];
    }

    public function rules(): array
    {
        return [
            'vendor_id' => 'required|integer|min:1', 'bill_date' => 'nullable|date', 'vendor_bill_number' => 'nullable|string|max:60', 'notes' => 'nullable|string|max:500',
            'items' => 'required|array|min:1|max:30', 'items.*.name' => 'required|string|max:150', 'items.*.quantity' => 'required|numeric|gt:0|max:1000000',
            'items.*.price' => 'required|integer|min:0|max:100000000000', 'items.*.item_id' => 'nullable|integer|min:1',
        ];
    }

    public function run(ToolContext $ctx, array $args): array
    {
        $vendor = DB::table('vendors')->where('company_id', $ctx->companyId)->where('id', $args['vendor_id'])->first();
        if (! $vendor) {
            return ['error' => 'vendor_not_found', 'message' => 'No vendor with that id in this company.'];
        }

        $total = 0;
        foreach ($args['items'] as $line) {
            $total += (int) round($line['quantity'] * $line['price']);
        }

        $payload = array_intersect_key($args, array_flip(['vendor_id', 'bill_date', 'vendor_bill_number', 'notes', 'items']));
        $id = app(ProposalService::class)->create(
            $ctx->companyId, $ctx->userId, 'create_bill_draft', $payload,
            'Draft bill for '.$vendor->name.': '.count($args['items']).' line(s), total '.$this->money($total)
        );

        return [
            'proposal_id' => $id, 'status' => 'pending_confirmation', 'total' => $total, 'total_formatted' => $this->money($total),
            'message' => 'Proposal created. It is waiting for a person to confirm it; nothing has been saved yet.',
        ];
    }
}
