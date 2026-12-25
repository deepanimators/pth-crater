<?php

namespace Modules\AiAssistant\Services\Tools;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SearchCustomersTool extends Tool
{
    public function name(): string
    {
        return 'search_customers';
    }

    public function description(): string
    {
        return 'Search this company\'s customers by name. Returns at most 20 customers with their outstanding (unpaid, non-draft) invoice balance in minor units.';
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'properties' => [
            'query' => ['type' => 'string', 'description' => 'Part of the customer name'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
        ], 'required' => ['query'], 'additionalProperties' => false];
    }

    public function rules(): array
    {
        return ['query' => 'required|string|min:1|max:100', 'limit' => 'nullable|integer|min:1|max:20'];
    }

    public function run(ToolContext $ctx, array $args): array
    {
        $columns = ['c.id', 'c.name'];
        if (Schema::hasColumn('customers', 'gstin')) {
            $columns[] = 'c.gstin';
        }

        $rows = DB::table('customers as c')
            ->where('c.company_id', $ctx->companyId)
            ->whereRaw('LOWER(c.name) LIKE ?', [$this->like($args['query'])])
            ->orderBy('c.name')->limit(min(20, (int) ($args['limit'] ?? 10)))
            ->select($columns)
            ->selectRaw("(SELECT COALESCE(SUM(i.due_amount), 0) FROM invoices i WHERE i.customer_id = c.id AND i.company_id = c.company_id AND i.status <> 'DRAFT') AS outstanding")
            ->get();

        return ['count' => $rows->count(), 'customers' => $rows->map(function ($r) {
            return [
                'id' => (int) $r->id, 'name' => $r->name, 'gstin' => $r->gstin ?? null,
                'outstanding' => (int) $r->outstanding, 'outstanding_formatted' => $this->money((int) $r->outstanding),
            ];
        })->all()];
    }
}
