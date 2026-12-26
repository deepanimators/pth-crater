<?php

namespace Crater\Services\Documents;

use Crater\Models\CompanySetting;
use Crater\Services\Purchases\BillCalculator;
use Crater\Support\BillOfSupply;

/**
 * Server-side recompute of invoice / estimate totals (G1 of docs/enterprise-platform/22-gst-vs-tally-verification.md).
 *
 * Single source of truth: the arithmetic is the verified BillCalculator (integer minor units, line = round(qty*price) - discount,
 * document discount apportioned to the lines by value with the last line taking the remainder, every tax ledger rounded on its
 * own, per-item or document-level tax, compound taxes on base + simple taxes). The web helper gst-math.js and the mobile
 * final-amount-calculation.js implement the same rules; tests/Unit/Gst/RandomDocsConsistencyTest.php pins the three together.
 * Tax-inclusive entry is OFF (no client sends it). A Bill of Supply customer never carries tax.
 *
 * Mode (company setting `totals_recompute`, else env TOTALS_RECOMPUTE, else `warn`):
 *   off     - nothing happens
 *   warn    - the client figures are saved as sent; a mismatch is logged (structured line via error_log), never blocks
 *   enforce - sub_total / discount_val / tax / total / due_amount, item totals and every tax amount are overwritten
 *             with the server values (document numbers are never touched)
 * The recompute itself can never fail a save: any exception is logged and the client figures are kept.
 */
class DocumentTotalsRecomputer
{
    public const OFF = 'off';
    public const WARN = 'warn';
    public const ENFORCE = 'enforce';

    /** @var callable|null receives the log line; default error_log (tests replace it) */
    public static $logger;

    public static function mode(int $companyId): string
    {
        $mode = null;
        try {
            $mode = CompanySetting::getSetting('totals_recompute', $companyId);
        } catch (\Throwable $e) {
            // settings unavailable: fall through to env
        }
        $valid = [self::OFF, self::WARN, self::ENFORCE];
        $mode = strtolower(trim((string) $mode));
        if (! in_array($mode, $valid, true)) {
            $mode = strtolower(trim((string) config('gst.totals_recompute', self::WARN)));
        }

        return in_array($mode, $valid, true) ? $mode : self::WARN;
    }

    /**
     * Pure arithmetic over a document payload (no writes). Used by apply() and by the consistency tests.
     *
     * @param  array  $doc  discount_type, discount (percent, or MAJOR units for a fixed amount, as the forms send it)
     * @return array{sub_total:int,discount_val:int,tax:int,total:int,items:array,taxes:array,tax_per_item:string}
     */
    public static function compute(int $companyId, array $doc, array $items, array $taxes, bool $noTax = false): array
    {
        $rowsIn = [];
        foreach (array_values($items) as $item) {
            $fixed = ($item['discount_type'] ?? null) !== 'percentage';
            $rowsIn[] = [
                'quantity' => $item['quantity'] ?? 1,
                'price' => $item['price'] ?? 0,
                'name' => $item['name'] ?? '',
                'discount_type' => $fixed ? 'fixed' : 'percentage',
                'discount' => $fixed ? (float) round(((float) ($item['discount'] ?? 0)) * 100) : (float) ($item['discount'] ?? 0),
                'taxes' => $noTax ? [] : self::requestedTaxes($item['taxes'] ?? []),
            ];
        }

        $itemsHaveTaxes = (bool) array_filter($rowsIn, function ($r) {
            return ! empty($r['taxes']);
        });
        $fixed = ($doc['discount_type'] ?? null) !== 'percentage';

        return BillCalculator::calculate($companyId, [
            'items' => $rowsIn,
            'taxes' => $noTax ? [] : self::requestedTaxes($taxes),
            'tax_per_item' => $itemsHaveTaxes ? 'YES' : 'NO',
            'discount_type' => $fixed ? 'fixed' : 'percentage',
            'discount' => $fixed ? (float) round(((float) ($doc['discount'] ?? 0)) * 100) : (float) ($doc['discount'] ?? 0),
        ]);
    }

    /**
     * @param  string  $kind  invoice | estimate
     * @param  array   $data  the document payload (sub_total, total, tax, discount_val, discount, discount_type, customer_id, exchange_rate, base_*)
     * @param  array   $opts  create (bool: due_amount follows total), source (label for the log), never_enforce (service API contract)
     * @return array{data:array,items:array,taxes:array,mode:string,mismatch:?array,kind:string,source:string}
     */
    public static function apply(string $kind, int $companyId, array $data, array $items, array $taxes, array $opts = []): array
    {
        $out = ['data' => $data, 'items' => $items, 'taxes' => $taxes, 'mode' => self::OFF, 'mismatch' => null, 'kind' => $kind, 'source' => $opts['source'] ?? 'web'];

        try {
            $mode = self::mode($companyId);
            if (! empty($opts['never_enforce']) && $mode === self::ENFORCE) {
                $mode = self::WARN;
            }
            $out['mode'] = $mode;
            if ($mode === self::OFF || ! $items) {
                return $out;
            }

            $itemsHaveTaxes = (bool) array_filter($items, function ($i) {
                return ! empty($i['taxes']);
            });
            $noTax = BillOfSupply::isBillOfSupplyCustomer($data['customer_id'] ?? null);

            if (! $noTax && $itemsHaveTaxes && ! empty($taxes)) {
                // a shape no client produces (item taxes and document taxes together): report, never rewrite
                $out['mismatch'] = ['reason' => 'mixed_item_and_document_taxes'];

                return $out;
            }

            $calc = self::compute($companyId, $data, $items, $taxes, $noTax);

            $client = [
                'sub_total' => (int) round((float) ($data['sub_total'] ?? 0)),
                'discount_val' => (int) round((float) ($data['discount_val'] ?? 0)),
                'tax' => (int) round((float) ($data['tax'] ?? 0)),
                'total' => (int) round((float) ($data['total'] ?? 0)),
            ];
            $server = array_intersect_key($calc, $client);

            $rowDiffs = [];
            foreach (array_values($items) as $i => $item) {
                $r = $calc['items'][$i];
                $cItem = ['total' => (int) round((float) ($item['total'] ?? 0)), 'tax' => (int) round((float) ($item['tax'] ?? 0))];
                $sItem = ['total' => $r['total'], 'tax' => $r['tax']];
                if ($cItem !== $sItem) {
                    $rowDiffs[$i] = ['client' => $cItem, 'server' => $sItem];
                }
            }
            $taxDiffs = self::taxDiffs($items, $taxes, $calc, $noTax);

            if ($client !== $server || $rowDiffs || $taxDiffs) {
                $delta = [];
                foreach ($client as $k => $v) {
                    $delta[$k] = $server[$k] - $v;
                }
                $out['mismatch'] = [
                    'reason' => 'totals_differ',
                    'client' => $client,
                    'server' => $server,
                    'delta' => $delta,
                    'rows' => $rowDiffs,
                    'taxes' => $taxDiffs,
                ];
            }

            if ($mode === self::ENFORCE) {
                $out = self::overwrite($out, $calc, $opts, $noTax);
            }
        } catch (\Throwable $e) {
            $out = ['data' => $data, 'items' => $items, 'taxes' => $taxes, 'mismatch' => ['reason' => 'recompute_failed', 'error' => get_class($e).': '.$e->getMessage()]] + $out;
        }

        return $out;
    }

    /** log a mismatch found by apply() once the document exists (id / number known). Never throws. */
    public static function report(array $result, $doc, int $companyId): void
    {
        if (empty($result['mismatch'])) {
            return;
        }

        try {
            $line = 'TOTALS_RECOMPUTE '.json_encode([
                'event' => 'totals_mismatch',
                'mode' => $result['mode'],
                'applied' => $result['mode'] === self::ENFORCE && ($result['mismatch']['reason'] ?? '') === 'totals_differ',
                'kind' => $result['kind'],
                'source' => $result['source'],
                'company_id' => $companyId,
                'document_id' => $doc->id ?? null,
                'document_number' => $doc->invoice_number ?? $doc->estimate_number ?? null,
            ] + $result['mismatch'], JSON_UNESCAPED_SLASHES);

            if (is_callable(self::$logger)) {
                (self::$logger)($line);
            } else {
                error_log($line);
            }
        } catch (\Throwable $e) {
            // logging must never break a save
        }
    }

    // ------------------------------------------------------------------ internals

    private static function requestedTaxes($taxes): array
    {
        $out = [];
        foreach ((array) $taxes as $t) {
            if (empty($t['tax_type_id']) && empty($t['name'])) {
                continue;
            }
            $out[] = [
                'tax_type_id' => $t['tax_type_id'] ?? null,
                'name' => $t['name'] ?? null,
                'percent' => $t['percent'] ?? null,
                'compound_tax' => $t['compound_tax'] ?? 0,
            ];
        }

        return $out;
    }

    /** pair each requested tax with the computed one (tax_type_id, else name; request order within equal keys) */
    private static function pair(array $requested, array $computed): array
    {
        $used = [];
        $pairs = [];
        foreach ($requested as $i => $t) {
            foreach ($computed as $j => $c) {
                if (isset($used[$j])) {
                    continue;
                }
                $same = ! empty($t['tax_type_id'])
                    ? ((int) $t['tax_type_id'] === (int) $c['tax_type_id'])
                    : ((string) ($t['name'] ?? '') === (string) $c['name']);
                if ($same) {
                    $used[$j] = true;
                    $pairs[$i] = $c;
                    break;
                }
            }
        }

        return $pairs;
    }

    private static function realTaxes($taxes): array
    {
        return array_values(array_filter((array) $taxes, function ($t) {
            return ! empty($t['tax_type_id']) || ! empty($t['name']);
        }));
    }

    private static function taxDiffs(array $items, array $taxes, array $calc, bool $noTax): array
    {
        $diffs = [];
        $scan = function (array $req, array $computed, $itemIndex) use (&$diffs, $noTax) {
            $pairs = $noTax ? [] : self::pair($req, $computed);
            foreach ($req as $k => $t) {
                $server = $noTax ? 0 : ($pairs[$k]['amount'] ?? null);
                $client = (int) round((float) ($t['amount'] ?? 0));
                if ($server !== null && $client !== $server) {
                    $diffs[] = ['item' => $itemIndex, 'name' => $t['name'] ?? null, 'client' => $client, 'server' => $server];
                }
            }
        };

        foreach (array_values($items) as $i => $item) {
            $scan(self::realTaxes($item['taxes'] ?? []), $calc['items'][$i]['taxes'], $i);
        }
        $scan(self::realTaxes($taxes), $calc['taxes'], null);

        return $diffs;
    }

    private static function overwrite(array $out, array $calc, array $opts, bool $noTax): array
    {
        $data = $out['data'];
        $rate = isset($data['exchange_rate']) && is_numeric($data['exchange_rate']) ? $data['exchange_rate'] : 1;

        foreach (['sub_total', 'discount_val', 'tax', 'total'] as $k) {
            $data[$k] = $calc[$k];
            if (array_key_exists('base_'.$k, $data)) {
                $data['base_'.$k] = $calc[$k] * $rate;
            }
        }
        if (! empty($opts['create']) && array_key_exists('due_amount', $data)) {
            $data['due_amount'] = $calc['total'];
            if (array_key_exists('base_due_amount', $data)) {
                $data['base_due_amount'] = $calc['total'] * $rate;
            }
        }

        $items = array_values($out['items']);
        foreach ($items as $i => $item) {
            $r = $calc['items'][$i];
            $item['total'] = $r['total'];
            $item['discount_val'] = $r['discount_val'];
            $item['tax'] = $r['tax'];
            if (array_key_exists('taxes', $item) || $r['taxes']) {
                $item['taxes'] = self::merge((array) ($item['taxes'] ?? []), $r['taxes'], $noTax);
            }
            $items[$i] = $item;
        }

        $out['data'] = $data;
        $out['items'] = $items;
        $out['taxes'] = self::merge((array) $out['taxes'], $calc['taxes'], $noTax);

        return $out;
    }

    /** keep every field the client sent (ids, names), replace the amounts; a Bill of Supply keeps no tax rows */
    private static function merge(array $requested, array $computed, bool $noTax): array
    {
        if ($noTax) {
            return [];
        }
        $req = array_values($requested);
        $pairs = self::pair($req, $computed);
        foreach ($req as $i => $t) {
            if (isset($pairs[$i])) {
                $req[$i]['amount'] = $pairs[$i]['amount'];
                $req[$i]['percent'] = $pairs[$i]['percent'];
            }
        }

        return $req;
    }
}
