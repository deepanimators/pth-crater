<?php

namespace Crater\Http\Controllers\V1\Service;

use Crater\Models\Company;
use Crater\Models\Invoice;
use Crater\Models\SalesNote;
use Crater\Services\Gst\GstContext;
use Crater\Services\ServiceApi\PdfLinks;
use Crater\Services\ServiceApi\ServiceApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DocumentsController extends ServiceController
{
    /** GET /ping — the Hub's startup / health self-check */
    public function ping(Request $request)
    {
        $key = $request->attributes->get('service_key');
        $company = Company::find($key->company_id);

        return response()->json([
            'company_id' => (int) $key->company_id,
            'company_name' => $company ? $company->name : null,
            'gstin' => GstContext::for((int) $key->company_id)->gstin,
            'scopes' => array_values((array) $key->scopes),
            'key_expires_at' => $key->expires_at ? $key->expires_at->toIso8601String() : null,
            'now' => now()->toIso8601String(),
        ]);
    }

    /**
     * GET /documents?external_ref_prefix=hub:&since=<ISO>&cursor=&limit=  (reconciliation: finds orphans)
     * Invoices and credit notes carrying an external_ref, oldest first, keyset-paginated (max 200 per page).
     */
    public function index(Request $request)
    {
        $d = $this->validated($request->query(), [
            'external_ref_prefix' => ['nullable', 'string', 'max:120'],
            'since' => ['nullable', 'date'],
            'cursor' => ['nullable', 'string', 'max:200'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);
        $limit = (int) ($d['limit'] ?? 200);
        $company = $this->companyId($request);
        $prefix = $d['external_ref_prefix'] ?? '';
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix).'%';
        $since = ! empty($d['since']) ? \Carbon\Carbon::parse($d['since'])->utc()->format('Y-m-d H:i:s') : null;

        $part = function (string $table, string $kind, string $number, string $status) use ($company, $like, $since) {
            return DB::table($table)->where('company_id', $company)->whereNotNull('external_ref')->where('external_ref', 'like', $like)
                ->when($since, function ($q) use ($since) {
                    $q->where('created_at', '>=', $since);
                })
                ->selectRaw("id, ? as kind, external_ref, {$number} as number, total, {$status} as status, created_at", [$kind]);
        };
        $union = $part('invoices', 'invoice', 'invoice_number', 'status')->unionAll($part('sales_notes', 'credit_note', 'note_number', 'status'));

        $q = DB::query()->fromSub($union, 'd')->orderBy('created_at')->orderBy('kind')->orderBy('id');

        if (! empty($d['cursor'])) {
            $c = json_decode((string) base64_decode(strtr($d['cursor'], '-_', '+/'), true), true);
            if (! is_array($c) || count($c) !== 3) {
                throw new ServiceApiException(422, 'validation_failed', 'Invalid cursor.', ['errors' => ['cursor' => ['Invalid cursor.']]]);
            }
            $q->whereRaw('(created_at, kind, id) > (?, ?, ?)', [$c[0], (string) $c[1], (int) $c[2]]);
        }

        $rows = $q->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $last = $rows->last();

        return response()->json([
            'data' => $rows->map(function ($r) {
                return [
                    'kind' => $r->kind, 'id' => (int) $r->id, 'external_ref' => $r->external_ref, 'number' => $r->number,
                    'total' => (int) $r->total, 'status' => $r->status, 'created_at' => \Carbon\Carbon::parse($r->created_at)->utc()->toIso8601String(),
                ];
            })->values()->all(),
            'next_cursor' => $more && $last ? rtrim(strtr(base64_encode(json_encode([(string) $last->created_at, $last->kind, (int) $last->id])), '+/', '-_'), '=') : null,
        ]);
    }

    /** GET /documents/{external_ref} */
    public function show(Request $request, string $external_ref)
    {
        [$kind, $doc] = $this->find($this->companyId($request), $external_ref);

        if ($kind === 'invoice') {
            return response()->json($this->invoiceDocument($doc, $this->companyId($request)));
        }

        $invoice = $doc->invoice_id ? Invoice::find($doc->invoice_id) : null;

        return response()->json($this->noteJson($doc, false) + [
            'kind' => 'credit_note',
            'note_date' => (string) $doc->note_date,
            'tax_total' => (int) $doc->tax,
            'invoice_external_ref' => $invoice ? $invoice->external_ref : null,
            'refunds' => DB::table('credit_settlements')->where('company_id', $doc->company_id)->where('source_type', 'credit_note')->where('source_id', $doc->id)
                ->where('kind', 'REFUND')->orderBy('id')->get(['amount', 'reference', 'settle_date'])
                ->map(function ($r) {
                    return ['amount' => (int) $r->amount, 'gateway_refund_id' => $r->reference, 'date' => (string) $r->settle_date];
                })->all(),
            'pdf_url' => PdfLinks::issue('credit-note', (int) $doc->id, (int) $doc->company_id, (int) config('service_api.pdf_link.default_ttl'))['url'],
        ]);
    }

    /** GET /documents/{external_ref}/pdf-link?ttl=900 */
    public function pdfLink(Request $request, string $external_ref)
    {
        $ttl = $request->query('ttl', config('service_api.pdf_link.default_ttl'));
        if (! ctype_digit((string) $ttl) || (int) $ttl < 1 || (int) $ttl > (int) config('service_api.pdf_link.max_ttl')) {
            throw new ServiceApiException(422, 'validation_failed', 'ttl must be 1-'.config('service_api.pdf_link.max_ttl').' seconds.', ['errors' => ['ttl' => ['Out of range.']]]);
        }

        [$kind, $doc] = $this->find($this->companyId($request), $external_ref);

        return response()->json(PdfLinks::issue($kind === 'invoice' ? 'invoice' : 'credit-note', (int) $doc->id, (int) $doc->company_id, (int) $ttl));
    }

    /** GET /pdf/{kind}/{id}?expires=&sig= — public (no session, no key): the HMAC is the credential */
    public function pdf(Request $request, string $kind, int $id)
    {
        $table = $kind === 'invoice' ? 'invoices' : ($kind === 'credit-note' ? 'sales_notes' : null);
        $companyId = $table ? DB::table($table)->where('id', $id)->value('company_id') : null;

        // unknown document and bad signature are indistinguishable
        $status = $companyId ? PdfLinks::verify($kind, $id, (int) $companyId, $request->query('expires'), $request->query('sig')) : 'invalid';

        if ($status === 'expired') {
            return response()->json(['error' => 'link_expired', 'message' => 'This link has expired.'], 410);
        }
        if ($status !== 'ok') {
            return response()->json(['error' => 'invalid_signature', 'message' => 'This link is not valid.'], 403);
        }

        [$pdf, $name] = PdfLinks::render($kind, $id);

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    /** @return array{0:string,1:Invoice|SalesNote} */
    protected function find(int $companyId, string $ref): array
    {
        $invoice = Invoice::where('company_id', $companyId)->where('external_ref', $ref)->first();
        if ($invoice) {
            return ['invoice', $invoice];
        }

        $note = SalesNote::where('company_id', $companyId)->where('external_ref', $ref)->first();
        if ($note) {
            return ['credit_note', $note];
        }

        throw new ServiceApiException(404, 'document_not_found', 'No document with this external_ref.', ['external_ref' => $ref]);
    }

    protected function invoiceDocument(Invoice $invoice, int $companyId): array
    {
        return $this->invoiceJson($invoice, false) + [
            'kind' => 'invoice',
            'invoice_date' => (string) $invoice->invoice_date,
            'place_of_supply' => $invoice->place_of_supply ?? null,
            'payments' => DB::table('payments')->where('company_id', $companyId)->where('invoice_id', $invoice->id)->orderBy('id')
                ->get(['id', 'payment_number', 'amount', 'payment_date', 'external_ref'])->map(function ($p) {
                    return ['id' => (int) $p->id, 'number' => $p->payment_number, 'amount' => (int) $p->amount, 'paid_at' => (string) $p->payment_date, 'external_ref' => $p->external_ref];
                })->all(),
            'credit_notes' => DB::table('sales_notes')->where('company_id', $companyId)->where('invoice_id', $invoice->id)->where('note_type', 'CREDIT')->orderBy('id')
                ->get(['id', 'note_number', 'total', 'note_date', 'external_ref'])->map(function ($n) {
                    return ['id' => (int) $n->id, 'number' => $n->note_number, 'total' => (int) $n->total, 'date' => (string) $n->note_date, 'external_ref' => $n->external_ref];
                })->all(),
            'pdf_url' => PdfLinks::issue('invoice', (int) $invoice->id, $companyId, (int) config('service_api.pdf_link.default_ttl'))['url'],
        ];
    }
}
