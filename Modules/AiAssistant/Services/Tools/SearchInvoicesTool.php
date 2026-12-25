<?php

namespace Modules\AiAssistant\Services\Tools;

use Illuminate\Support\Facades\DB;

class SearchInvoicesTool extends Tool
{
    public function name(): string
    {
        return 'search_invoices';
    }

    public function description(): string
    {
        return 'Search this company\'s invoices by invoice number or customer name, optionally by status or date range. Returns at most 20 rows, newest first. Amounts are minor units (100 = one rupee).';
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'properties' => [
            'query' => ['type' => 'string', 'description' => 'Part of an invoice number or customer name'],
            'status' => ['type' => 'string', 'enum' => ['DRAFT', 'SENT', 'VIEWED', 'COMPLETED']],
            'paid_status' => ['type' => 'string', 'enum' => ['UNPAID', 'PARTIALLY_PAID', 'PAID']],
            'from' => ['type' => 'string', 'description' => 'Invoice date from, YYYY-MM-DD'],
            'to' => ['type' => 'string', 'description' => 'Invoice date to, YYYY-MM-DD'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
        ], 'additionalProperties' => false];
    }

    public function rules(): array
    {
        return [
            'query' => 'nullable|string|max:100', 'status' => 'nullable|in:DRAFT,SENT,VIEWED,COMPLETED',
            'paid_status' => 'nullable|in:UNPAID,PARTIALLY_PAID,PAID', 'from' => 'nullable|date', 'to' => 'nullable|date', 'limit' => 'nullable|integer|min:1|max:20',
        ];
    }

    public function run(ToolContext $ctx, array $args): array
    {
        $rows = DB::table('invoices as i')
            ->leftJoin('customers as c', function ($j) {
                $j->on('c.id', '=', 'i.customer_id')->on('c.company_id', '=', 'i.company_id');
            })
            ->where('i.company_id', $ctx->companyId)
            ->when($args['query'] ?? null, function ($q, $term) {
                $like = $this->like($term);
                $q->where(function ($w) use ($like) {
                    $w->whereRaw('LOWER(i.invoice_number) LIKE ?', [$like])->orWhereRaw('LOWER(c.name) LIKE ?', [$like]);
                });
            })
            ->when($args['status'] ?? null, function ($q, $v) {
                $q->where('i.status', $v);
            })
            ->when($args['paid_status'] ?? null, function ($q, $v) {
                $q->where('i.paid_status', $v);
            })
            ->when($args['from'] ?? null, function ($q, $v) {
                $q->where('i.invoice_date', '>=', $v);
            })
            ->when($args['to'] ?? null, function ($q, $v) {
                $q->where('i.invoice_date', '<=', $v);
            })
            ->orderByDesc('i.invoice_date')->orderByDesc('i.id')
            ->limit(min(20, (int) ($args['limit'] ?? 10)))
            ->select('i.id', 'i.invoice_number', 'i.invoice_date', 'i.due_date', 'i.status', 'i.paid_status', 'i.total', 'i.due_amount', 'c.name as customer_name')
            ->get();

        return ['count' => $rows->count(), 'invoices' => $rows->map(function ($r) {
            return [
                'id' => (int) $r->id, 'number' => $r->invoice_number, 'date' => (string) $r->invoice_date, 'due_date' => (string) $r->due_date,
                'customer' => $r->customer_name, 'status' => $r->status, 'paid_status' => $r->paid_status,
                'total' => (int) $r->total, 'total_formatted' => $this->money((int) $r->total),
                'due_amount' => (int) $r->due_amount, 'due_amount_formatted' => $this->money((int) $r->due_amount),
            ];
        })->all()];
    }
}
