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

    /** InvoiceItem / EstimateItem / Tax / CustomFieldValue changes. $action: created|updated|deleted */
    public static function childChange(Model $child, string $action): void
    {
        $resolved = self::resolveParent($child);

        if (! $resolved) {
            return;
        }

        [$type, $id, $company] = $resolved;
        $entry = &self::entry($type, $id, $company, null);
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

        $childChanged = [];
        foreach (['items' => 'items', 'taxes' => 'taxes', 'fields' => 'custom_fields'] as $bucket => $name) {
            [$o, $n] = [$entry[$bucket]['old'], $entry[$bucket]['new']];

            if (self::canonicalList($o) === self::canonicalList($n)) {
                continue;
            }

            if ($o !== [] && ! $entry['created']) {
                $old[$name] = $o;
            }
            if ($n !== [] && ! $entry['deleted']) {
                $new[$name] = $n;
            }
            $childChanged[] = $name;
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
        $get = function ($key) use ($child, $original) {
            return $original ? $child->getOriginal($key) : $child->getAttribute($key);
        };

        switch (class_basename($child)) {
            case 'Tax':
                return self::scalars([
                    'name' => $get('name'),
                    'percent' => $get('percent'),
                    'amount' => $get('amount'),
                    'scope' => ($get('invoice_item_id') || $get('estimate_item_id')) ? 'item' : 'document',
                ]);
            case 'CustomFieldValue':
                $answer = null;
                foreach (['string_answer', 'number_answer', 'boolean_answer', 'date_answer', 'time_answer', 'date_time_answer'] as $col) {
                    if ($get($col) !== null) {
                        $answer = $get($col);
                        break;
                    }
                }

                return self::scalars(['custom_field_id' => $get('custom_field_id'), 'value' => $answer]);
            default:
                $out = [];
                foreach (['name', 'description', 'quantity', 'price', 'discount_type', 'discount', 'discount_val', 'tax', 'total', 'unit_name'] as $k) {
                    $v = $get($k);
                    if ($v !== null) {
                        $out[$k] = $k === 'description' ? mb_substr((string) $v, 0, 200) : $v;
                    }
                }

                return self::scalars($out);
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
