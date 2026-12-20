<?php

namespace Crater\Services\Audit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Collects the changes of an invoice/estimate AND its line items, document-level taxes and custom
 * field values during one request, then writes a single audit row per document (flush()).
 * Crater rewrites items/taxes on every save, so per-row auditing would be mostly noise.
 */
class AuditFolder
{
    protected const PARENTS = [
        'Invoice' => ['table' => 'invoices', 'number' => 'invoice_number', 'fk' => 'invoice_id'],
        'Estimate' => ['table' => 'estimates', 'number' => 'estimate_number', 'fk' => 'estimate_id'],
    ];

    protected const STATUS_KEYS = ['status', 'paid_status', 'due_amount', 'base_due_amount', 'overdue', 'sent', 'viewed'];

    /** @var array<string,array> */
    protected static array $buffer = [];

    public static function handles(Model $model): bool
    {
        return isset(self::PARENTS[class_basename($model)]);
    }

    public static function parentChange(Model $model, string $event, ?array $old, ?array $new, array $changed): void
    {
        $entry = &self::entry(class_basename($model), $model->getKey(), AuditObserver::companyId($model), AuditObserver::label($model));

        if ($event === 'created' || $event === 'reverse') {
            $entry['created'] = true;
        } elseif ($entry['snap'] === null) {
            // The parent `updated` event fires BEFORE Crater rewrites items/taxes with query-builder deletes
            // (which raise no model events), so this is the last moment the old child rows exist.
            $entry['snap'] = self::queryState(class_basename($model), $model->getKey());
        }

        if ($event === 'deleted') {
            $entry['deleted'] = true;
        }

        foreach ($old ?? [] as $k => $v) {
            if (! array_key_exists($k, $entry['old'])) {
                $entry['old'][$k] = $v;
            }
        }

        foreach ($new ?? [] as $k => $v) {
            $entry['new'][$k] = $v;
        }

        $entry['changed'] = array_values(array_unique(array_merge($entry['changed'], $changed)));
    }

    /** Before a parent is deleted its children still exist (FK cascade removes them afterwards): capture them. */
    public static function snapshotBeforeDelete(Model $model): void
    {
        $entry = &self::entry(class_basename($model), $model->getKey(), AuditObserver::companyId($model), AuditObserver::label($model));

        if ($entry['snap'] === null) {
            $entry['snap'] = self::queryState(class_basename($model), $model->getKey());
        }
    }

    /** InvoiceItem / EstimateItem / Tax / CustomFieldValue changes. $action: created|updated|deleted */
    public static function childChange(Model $child, string $action): void
    {
        $resolved = self::resolveParent($child);

        if (! $resolved) {
            return;
        }

        [$type, $id, $company] = $resolved;
        $entry = &self::entry($type, $id, $company, null);
        $entry['touched'] = true;
        $bucket = self::bucketFor($child);

        if ($action === 'updated') {
            $changes = array_diff_key($child->getChanges(), array_flip(['updated_at']));
            if ($changes === []) {
                return;
            }
            $before = self::summarise($child, true);
            $after = self::summarise($child, false);
            if ($before !== $after) {
                $entry[$bucket]['old'][] = $before;
                $entry[$bucket]['new'][] = $after;
            }

            return;
        }

        $entry[$bucket][$action === 'deleted' ? 'old' : 'new'][] = self::summarise($child, $action === 'deleted');
    }

    /** Write one row per touched document, then clear the buffer. */
    public static function flush(): void
    {
        if (self::$buffer === []) {
            return;
        }

        $buffer = self::$buffer;
        self::$buffer = [];

        foreach ($buffer as $entry) {
            try {
                self::emit($entry);
            } catch (\Throwable $e) {
                // AuditService already logs write failures; never break the request
            }
        }
    }

    protected static function emit(array $entry): void
    {
        $old = $entry['old'];
        $new = $entry['new'];
        $changed = $entry['changed'];

        // Old state = snapshot taken before the rewrite; new state = rows as they are now. Falls back to the
        // events seen when no snapshot exists (children touched without a parent update).
        $newState = (! $entry['deleted'] && ($entry['created'] || $entry['snap'] !== null || $entry['touched']))
            ? self::queryState($entry['type'], $entry['id'])
            : null;

        $childChanged = [];
        foreach (['items' => 'items', 'taxes' => 'taxes', 'fields' => 'custom_fields'] as $bucket => $name) {
            if ($entry['created']) {
                $o = [];
                $n = $newState[$bucket] ?? $entry[$bucket]['new'];
            } elseif ($entry['deleted']) {
                $o = $entry['snap'][$bucket] ?? $entry[$bucket]['old'];
                $n = [];
            } elseif ($entry['snap'] !== null && $newState !== null) {
                $o = $entry['snap'][$bucket];
                $n = $newState[$bucket];
            } else {
                $o = $entry[$bucket]['old'];
                $n = $entry[$bucket]['new'];
            }

            if (self::canonicalList($o) === self::canonicalList($n)) {
                if ($entry['created'] && $n !== []) {
                    $new[$name] = $n;
                }
                continue;
            }

            if ($o !== []) {
                $old[$name] = $o;
            }
            if ($n !== []) {
                $new[$name] = $n;
            }
            if (! $entry['created'] && ! $entry['deleted']) {
                $childChanged[] = $name;
            }
        }

        $changed = array_values(array_unique(array_merge($changed, $childChanged)));

        if ($entry['created'] && $entry['deleted']) {
            return; // created and removed within the same request: nothing durable happened
        }

        if ($entry['deleted']) {
            $event = 'deleted';
            $new = null;
        } elseif ($entry['created']) {
            $event = 'created';
            $old = null;
        } else {
            if ($changed === []) {
                return;
            }
            $statusOnly = ! $childChanged
                && array_intersect($changed, ['status', 'paid_status'])
                && ! array_diff($changed, self::STATUS_KEYS);
            $event = $statusOnly ? 'status_changed' : 'updated';
        }

        $label = $entry['label'] ?: self::lookupLabel($entry['type'], $entry['id']);

        AuditService::record([
            'event' => $event,
            'company_id' => $entry['company'],
            'auditable_type' => $entry['type'],
            'auditable_id' => $entry['id'],
            'auditable_label' => $label,
            'old_values' => $old ?: null,
            'new_values' => $new ?: null,
            'changed_fields' => $changed,
        ]);
    }

    // ---------------------------------------------------------------- internals

    protected static function &entry(string $type, $id, $company, ?string $label): array
    {
        $key = $type.':'.$id;

        if (! isset(self::$buffer[$key])) {
            self::$buffer[$key] = [
                'type' => $type,
                'id' => $id,
                'company' => $company,
                'label' => $label,
                'created' => false,
                'deleted' => false,
                'snap' => null,
                'touched' => false,
                'old' => [],
                'new' => [],
                'changed' => [],
                'items' => ['old' => [], 'new' => []],
                'taxes' => ['old' => [], 'new' => []],
                'fields' => ['old' => [], 'new' => []],
            ];
        }

        if ($label && ! self::$buffer[$key]['label']) {
            self::$buffer[$key]['label'] = $label;
        }

        if ($company && ! self::$buffer[$key]['company']) {
            self::$buffer[$key]['company'] = $company;
        }

        return self::$buffer[$key];
    }

    /** Current items / document taxes / custom-field values of one invoice or estimate, summarised. */
    protected static function queryState(string $type, $id): array
    {
        $meta = self::PARENTS[$type];
        $fk = $meta['fk'];
        $itemTable = $type === 'Invoice' ? 'invoice_items' : 'estimate_items';

        $items = DB::table($itemTable)->where($fk, $id)->orderBy('id')->get()->map(function ($r) {
            return self::summariseArray('item', (array) $r);
        })->all();

        $taxes = DB::table('taxes')->where($fk, $id)->orderBy('id')->get()->map(function ($r) {
            return self::summariseArray('tax', (array) $r);
        })->all();

        $fields = DB::table('custom_field_values')
            ->where('custom_field_valuable_type', 'Crater\\Models\\'.$type)
            ->where('custom_field_valuable_id', $id)
            ->orderBy('id')->get()->map(function ($r) {
                return self::summariseArray('field', (array) $r);
            })->all();

        return ['items' => $items, 'taxes' => $taxes, 'fields' => $fields];
    }

    protected static function summariseArray(string $kind, array $a): array
    {
        $get = function ($k) use ($a) {
            return $a[$k] ?? null;
        };

        if ($kind === 'tax') {
            return self::scalars([
                'name' => $get('name'),
                'percent' => $get('percent'),
                'amount' => $get('amount'),
                'scope' => ($get('invoice_item_id') || $get('estimate_item_id')) ? 'item' : 'document',
            ]);
        }

        if ($kind === 'field') {
            $answer = null;
            foreach (['string_answer', 'number_answer', 'boolean_answer', 'date_answer', 'time_answer', 'date_time_answer'] as $col) {
                if ($get($col) !== null) {
                    $answer = $get($col);
                    break;
                }
            }

            return self::scalars(['custom_field_id' => $get('custom_field_id'), 'value' => $answer]);
        }

        $out = [];
        foreach (['name', 'description', 'quantity', 'price', 'discount_type', 'discount', 'discount_val', 'tax', 'total', 'unit_name'] as $k) {
            $v = $get($k);
            if ($v !== null) {
                $out[$k] = $k === 'description' ? mb_substr((string) $v, 0, 200) : $v;
            }
        }

        return self::scalars($out);
    }

    protected static function resolveParent(Model $child): ?array
    {
        $a = $child->getAttributes();
        $class = class_basename($child);

        if ($class === 'InvoiceItem' && ! empty($a['invoice_id'])) {
            return ['Invoice', $a['invoice_id'], $a['company_id'] ?? self::headerCompany()];
        }

        if ($class === 'EstimateItem' && ! empty($a['estimate_id'])) {
            return ['Estimate', $a['estimate_id'], $a['company_id'] ?? self::headerCompany()];
        }

        if ($class === 'Tax') {
            if (! empty($a['invoice_id'])) {
                return ['Invoice', $a['invoice_id'], $a['company_id'] ?? self::headerCompany()];
            }
            if (! empty($a['estimate_id'])) {
                return ['Estimate', $a['estimate_id'], $a['company_id'] ?? self::headerCompany()];
            }

            return null;
        }

        if ($class === 'CustomFieldValue') {
            $type = class_basename((string) ($a['custom_field_valuable_type'] ?? ''));
            if (isset(self::PARENTS[$type]) && ! empty($a['custom_field_valuable_id'])) {
                return [$type, $a['custom_field_valuable_id'], $a['company_id'] ?? self::headerCompany()];
            }
        }

        return null;
    }

    protected static function bucketFor(Model $child): string
    {
        switch (class_basename($child)) {
            case 'Tax':
                return 'taxes';
            case 'CustomFieldValue':
                return 'fields';
            default:
                return 'items';
        }
    }

    protected static function summarise(Model $child, bool $original): array
    {
        $attributes = $original ? array_merge($child->getAttributes(), $child->getOriginal()) : $child->getAttributes();

        switch (class_basename($child)) {
            case 'Tax':
                return self::summariseArray('tax', $attributes);
            case 'CustomFieldValue':
                return self::summariseArray('field', $attributes);
            default:
                return self::summariseArray('item', $attributes);
        }
    }

    protected static function scalars(array $values): array
    {
        foreach ($values as $k => $v) {
            if (is_object($v) || is_array($v)) {
                $values[$k] = json_encode($v);
            } elseif (is_bool($v)) {
                $values[$k] = $v ? '1' : '0';
            } elseif (is_numeric($v)) {
                // the same number can arrive as int, float or string; compare and store it one way
                $s = is_float($v) ? number_format($v, 6, '.', '') : (string) $v;
                $values[$k] = strpos($s, '.') !== false ? rtrim(rtrim($s, '0'), '.') : $s;
            }
        }

        return $values;
    }

    /** Order-insensitive comparison of two lists of summaries. */
    protected static function canonicalList(array $list): array
    {
        $encoded = array_map(function ($row) {
            ksort($row);

            return json_encode($row);
        }, $list);
        sort($encoded);

        return $encoded;
    }

    protected static function lookupLabel(string $type, $id): ?string
    {
        $meta = self::PARENTS[$type] ?? null;

        if (! $meta) {
            return $type.' #'.$id;
        }

        $number = DB::table($meta['table'])->where('id', $id)->value($meta['number']);

        return $type.' '.($number ?: '#'.$id);
    }

    protected static function headerCompany()
    {
        $c = app()->runningInConsole() ? null : request()->header('company');

        return $c ? (int) $c : null;
    }
}
