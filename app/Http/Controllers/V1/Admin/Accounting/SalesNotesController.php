<?php

namespace Crater\Http\Controllers\V1\Admin\Accounting;

use Barryvdh\DomPDF\Facade as PDF;
use Crater\Models\Company;
use Crater\Models\CompanySetting;
use Crater\Models\SalesNote;
use Crater\Services\Accounting\AccountingRuleException;
use Crater\Services\Accounting\SalesNoteService;
use Crater\Services\Purchases\PurchaseNumbers;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\App;
use Illuminate\Validation\Rule;

/**
 * Sales credit notes and debit notes (module accounting). Owner only.
 */
class SalesNotesController extends AccountingController
{
    public function index(Request $request)
    {
        $this->guard();

        $limit = $request->has('limit') ? $request->limit : 10;

        $notes = SalesNote::with('customer:id,name,currency_id', 'invoice:id,invoice_number', 'currency')
            ->whereCompany()
            ->applyFilters($request->all())
            ->paginateData($limit);

        return JsonResource::collection($notes)->additional(['meta' => [
            'credit_note_count' => SalesNote::whereCompany()->where('note_type', 'CREDIT')->count(),
            'debit_note_count' => SalesNote::whereCompany()->where('note_type', 'DEBIT')->count(),
        ]]);
    }

    public function show($id, SalesNoteService $service)
    {
        $this->guard();

        $note = SalesNote::whereCompany()->findOrFail($id);
        $note = $service->fresh($note);
        $note->load(['settlements' => function ($q) {
            $q->orderBy('id');
        }, 'settlements.invoice:id,invoice_number']);

        return new JsonResource($note);
    }

    public function store(Request $request, SalesNoteService $service)
    {
        $this->guard();

        $data = $this->validated($request);

        return $this->attempt(function () use ($request, $service, $data) {
            return new JsonResource($service->create($this->companyId(), $request->user()->id, $request->input('note_type'), $data));
        });
    }

    public function update(Request $request, $id, SalesNoteService $service)
    {
        $this->guard();

        $note = SalesNote::whereCompany()->findOrFail($id);
        $data = $this->validated($request, $note);

        return $this->attempt(function () use ($request, $service, $note, $data) {
            return new JsonResource($service->update($note, $request->user()->id, $data));
        });
    }

    public function destroy($id, SalesNoteService $service)
    {
        $this->guard();

        $note = SalesNote::whereCompany()->findOrFail($id);

        return $this->attempt(function () use ($service, $note) {
            $service->delete($note);

            return response()->json(['success' => true]);
        });
    }

    public function nextNumber(Request $request)
    {
        $this->guard();

        [$number] = PurchaseNumbers::next($request->get('note_type') === 'DEBIT' ? 'debit_note' : 'credit_note', $this->companyId());

        return response()->json(['nextNumber' => $number]);
    }

    /** PDF of a note; the logo is always the company's own (JPEG only, see Company::getPdfLogo) */
    public function pdf(Request $request, $id)
    {
        $this->guard();

        $note = SalesNote::with('customer.billingAddress', 'items.taxes', 'taxes', 'currency', 'invoice:id,invoice_number,invoice_date')->whereCompany()->findOrFail($id);
        $company = Company::with('address')->findOrFail($this->companyId());

        App::setLocale(CompanySetting::getSetting('language', $this->companyId()) ?: 'en');

        $pdf = PDF::loadView('app.pdf.accounting.sales-note', [
            'note' => $note,
            'company' => $company,
            'currency' => optional($note->currency)->code ?: optional($note->currency)->symbol,
            'noteTaxes' => $note->taxes->groupBy(function ($t) {
                return $t->name.'|'.$t->percent;
            }),
            'dateFormat' => CompanySetting::getSetting('carbon_date_format', $this->companyId()) ?: 'd M Y',
        ]);

        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $note->note_number);

        return $request->has('download') ? $pdf->download($name.'.pdf') : $pdf->stream($name.'.pdf');
    }

    /** GSTR-1 CDNR/CDNUR style rows of the credit/debit notes issued in a period */
    public function cdnr(Request $request, SalesNoteService $service)
    {
        $this->guard();

        $request->validate(['from_date' => ['required', 'date'], 'to_date' => ['required', 'date', 'after_or_equal:from_date'], 'format' => ['nullable', 'in:json,csv']]);

        $rows = $service->cdnrRows($this->companyId(), $request->from_date, $request->to_date);

        if ($request->get('format') === 'csv') {
            $columns = ['GSTIN/UIN of Recipient', 'Receiver Name', 'Note Number', 'Note Date', 'Note Type', 'Place Of Supply', 'Reverse Charge', 'Note Supply Type', 'Note Value',
                'Applicable % of Tax Rate', 'Rate', 'Taxable Value', 'Cess Amount', 'Original Invoice Number', 'Original Invoice Date', 'Reason', 'Pre GST', 'Document Type', 'Registered'];

            return response()->streamDownload(function () use ($rows, $columns) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, $columns);
                foreach ($rows as $r) {
                    fputcsv($out, [$r['recipient_gstin'], $r['receiver_name'], $r['note_number'], $r['note_date'], $r['note_type'], $r['place_of_supply'], 'N', 'Regular',
                        $r['note_value'] / 100, '', $r['rate'], $r['taxable_value'] / 100, $r['cess_amount'] / 100, $r['original_invoice_number'], $r['original_invoice_date'],
                        $r['reason'], $r['pre_gst'] ? 'Y' : 'N', $r['document_type'], $r['registered'] ? 'CDNR' : 'CDNUR']);
                }
                fclose($out);
            }, 'gstr1-cdnr-'.$request->from_date.'-'.$request->to_date.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return response()->json(['data' => $rows]);
    }

    // ------------------------------------------------------------------ helpers

    protected function validated(Request $request, ?SalesNote $existing = null): array
    {
        $company = $this->companyId();

        return $request->validate([
            'note_type' => [$existing ? 'nullable' : 'required', Rule::in(['CREDIT', 'DEBIT'])],
            'customer_id' => [$existing ? 'nullable' : 'required', Rule::exists('customers', 'id')->where('company_id', $company)],
            'invoice_id' => ['nullable', Rule::exists('invoices', 'id')->where('company_id', $company)],
            'note_number' => ['nullable', 'string', 'max:100'],
            'note_date' => ['nullable', 'date'],
            'reason_code' => ['nullable', Rule::in(SalesNote::REASONS)],
            'reason' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string'],
            'place_of_supply' => ['nullable', 'regex:/^[0-9]{1,2}$/'],
            'supplier_gstin' => ['nullable', 'regex:/^[0-9]{2}[A-Za-z]{5}[0-9]{4}[A-Za-z][1-9A-Za-z][Zz][0-9A-Za-z]$/'],
            'recipient_gstin' => ['nullable', 'regex:/^[0-9]{2}[A-Za-z]{5}[0-9]{4}[A-Za-z][1-9A-Za-z][Zz][0-9A-Za-z]$/'],
            'original_invoice_number' => ['nullable', 'string', 'max:100'],
            'original_invoice_date' => ['nullable', 'date'],
            'pre_gst' => ['nullable', 'boolean'],
            'apply_to_invoice' => ['nullable', 'boolean'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0'],
            'tax_per_item' => ['nullable', Rule::in(['YES', 'NO'])],
            'discount_type' => ['nullable', Rule::in(['fixed', 'percentage'])],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.name' => ['required', 'string', 'max:255'],
            'items.*.description' => ['nullable', 'string'],
            'items.*.hsn_sac' => ['nullable', 'string', 'max:20'],
            'items.*.item_id' => ['nullable', 'integer'],
            'items.*.unit_name' => ['nullable', 'string', 'max:100'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.price' => ['required', 'integer', 'min:0'],
            'items.*.discount_type' => ['nullable', Rule::in(['fixed', 'percentage'])],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.taxes' => ['nullable', 'array'],
            'items.*.taxes.*.tax_type_id' => ['required', 'integer'],
            'taxes' => ['nullable', 'array'],
            'taxes.*.tax_type_id' => ['required', 'integer'],
        ]);
    }

    protected function attempt(callable $callback)
    {
        try {
            return $callback();
        } catch (AccountingRuleException $e) {
            return $this->fail($e->getMessage(), 'accounting_rule');
        }
    }
}
