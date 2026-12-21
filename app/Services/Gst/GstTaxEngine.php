<?php

namespace Crater\Services\Gst;

use Crater\Support\Gst\PlaceOfSupply;
use Illuminate\Support\Facades\DB;

/**
 * Suggests which of the company's EXISTING tax types to apply (CGST+SGST vs IGST) for a customer and rate. It never
 * edits a document: manual tax types keep working and the existing rule "taxes shown in the row equal the taxes in the
 * total" stays with the invoice calculator. The UI (or API client) applies the suggestion explicitly.
 */
class GstTaxEngine
{
    /** @return array{place:array,components:array,tax_types:array,missing:array,gstin:?string,supplier_state:?string} */
    public function suggest(int $companyId, ?int $customerId, float $rate, ?string $explicitPos = null, ?string $supplierGstin = null): array
    {
        $ctx = GstContext::for($companyId, $supplierGstin);

        $recipient = [];
        if ($customerId) {
            $c = DB::table('customers')->where('company_id', $companyId)->where('id', $customerId)->first();
            if ($c) {
                $recipient = [
                    'gstin' => $c->gstin ?? null,
                    'state_code' => $c->state_code ?? null,
                    'gst_treatment' => $c->gst_treatment ?? null,
                    'state_name' => DB::table('addresses')->where('customer_id', $c->id)->where('type', 'billing')->value('state'),
                ];
            }
        }

        $place = PlaceOfSupply::resolve($ctx->stateCode, $recipient, $explicitPos);
        $components = PlaceOfSupply::components($place['supply'], $rate);

        $found = [];
        $missing = [];
        foreach ($components as $name => $percent) {
            $type = DB::table('tax_types')
                ->where('company_id', $companyId)
                ->whereRaw('UPPER(name) LIKE ?', ['%'.$name.'%'])
                ->whereRaw('ABS(percent - ?) < 0.005', [$percent])
                ->orderBy('id')
                ->first(['id', 'name', 'percent']);

            if ($type) {
                $found[] = ['component' => $name, 'tax_type_id' => (int) $type->id, 'name' => $type->name, 'percent' => (float) $type->percent];
            } else {
                $missing[] = ['component' => $name, 'percent' => $percent, 'suggested_name' => $name.' '.rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.').'%'];
            }
        }

        return [
            'place' => $place,
            'components' => $components,
            'tax_types' => $found,
            'missing' => $missing,
            'gstin' => $ctx->gstin,
            'supplier_state' => $ctx->stateCode,
        ];
    }

    /** Create the missing CGST/SGST/IGST tax types of a suggestion (explicit call only). */
    public function createMissing(int $companyId, array $missing): array
    {
        $created = [];
        foreach ($missing as $m) {
            $id = DB::table('tax_types')->insertGetId([
                'name' => $m['suggested_name'],
                'percent' => $m['percent'],
                'compound_tax' => 0,
                'collective_tax' => 0,
                'description' => 'GST component created by the place-of-supply engine',
                'company_id' => $companyId,
                'type' => 'GENERAL',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $created[] = ['component' => $m['component'], 'tax_type_id' => $id, 'name' => $m['suggested_name'], 'percent' => $m['percent']];
        }

        return $created;
    }

    /** Place of supply to store on a new invoice when the client did not send one (null when it cannot be derived). */
    public static function defaultPlaceOfSupply(int $companyId, $customerId): ?string
    {
        if (! $customerId) {
            return null;
        }

        $e = (new self())->suggest($companyId, (int) $customerId, 0.0);

        return $e['place']['supply'] === PlaceOfSupply::UNDETERMINED ? null : $e['place']['pos'];
    }
}
