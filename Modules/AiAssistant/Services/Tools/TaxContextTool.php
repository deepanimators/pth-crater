<?php

namespace Modules\AiAssistant\Services\Tools;

use Crater\Models\CompanySetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * GST / TDS Q&A support: returns THIS company's tax context (its GST registrations and the TDS sections configured in
 * its own books) so the model answers from company data, not memory. No tax rates are hard-coded here on purpose:
 * rates and due dates change by notification; the system prompt makes the model say so.
 */
class TaxContextTool extends Tool
{
    public function name(): string
    {
        return 'get_tax_context';
    }

    public function description(): string
    {
        return 'Get this company\'s tax setup to answer GST or TDS questions: its GST registrations / state and, for TDS, the active TDS sections with rates (basis points, 100 = 1%) and thresholds (minor units) configured in its books.';
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'properties' => [
            'topic' => ['type' => 'string', 'enum' => ['gst', 'tds']],
            'section' => ['type' => 'string', 'description' => 'Optional TDS section code such as 194C'],
        ], 'required' => ['topic'], 'additionalProperties' => false];
    }

    public function rules(): array
    {
        return ['topic' => 'required|in:gst,tds', 'section' => 'nullable|string|max:30'];
    }

    public function run(ToolContext $ctx, array $args): array
    {
        $out = ['topic' => $args['topic'], 'currency' => 'INR', 'note' => 'Company data only. Rates and due dates change by notification; verify with a chartered accountant.'];

        if ($args['topic'] === 'gst') {
            $numbers = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) CompanySetting::getSetting('gst_numbers', $ctx->companyId)))));
            $out['gst_registrations'] = array_slice($numbers, 0, 20);
            $company = DB::table('companies')->where('id', $ctx->companyId)->first();
            $out['company_gstin'] = $company && property_exists($company, 'gstin') ? $company->gstin : null;
            $out['company_state_code'] = $company && property_exists($company, 'state_code') ? $company->state_code : null;

            return $out;
        }

        if (! Schema::hasTable('tds_sections')) {
            return $out + ['sections' => []];
        }

        $sections = DB::table('tds_sections')->where('company_id', $ctx->companyId)->where('is_active', true)
            ->when($args['section'] ?? null, function ($q, $code) {
                $q->where('code', $code);
            })
            ->orderBy('code')->limit(40)->get();

        $out['sections'] = $sections->map(function ($s) {
            return [
                'code' => $s->code, 'description' => $s->description,
                'rate_individual_bp' => (int) $s->rate_individual_bp, 'rate_other_bp' => (int) $s->rate_other_bp, 'rate_no_pan_bp' => (int) $s->rate_no_pan_bp,
                'threshold_single' => (int) $s->threshold_single, 'threshold_annual' => (int) $s->threshold_annual,
                'effective_from' => (string) $s->effective_from, 'effective_to' => $s->effective_to ? (string) $s->effective_to : null,
            ];
        })->all();

        return $out;
    }
}
