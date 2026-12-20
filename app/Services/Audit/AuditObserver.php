<?php

namespace Crater\Services\Audit;

use Illuminate\Database\Eloquent\Model;

/**
 * Generic Eloquent observer: turns created/updated/deleted/restored into audit rows.
 * Documents with children (invoices, estimates) are folded by AuditFolder so one request
 * produces one row that includes item / tax / custom-field changes.
 */
class AuditObserver
{
    /** Never part of a diff. */
    protected const IGNORED = ['updated_at', 'created_at', 'deleted_at', 'unique_hash', 'remember_token'];

    /** Changes to only these keys count as a status change, not a content edit. */
    protected const STATUS_KEYS = ['status', 'paid_status', 'due_amount', 'base_due_amount', 'overdue', 'sent', 'viewed'];

    public function created(Model $model)
    {
        if (! self::shouldAudit($model, 'created')) {
            return;
        }

        $event = self::eventForCreate($model);
        $new = self::attributes($model);

        if (AuditFolder::handles($model)) {
            AuditFolder::parentChange($model, $event, null, $new, array_keys($new));

            return;
        }

        AuditService::record([
            'event' => $event,
            'company_id' => self::companyId($model),
            'auditable_type' => class_basename($model),
            'auditable_id' => $model->getKey(),
            'auditable_label' => self::label($model),
            'new_values' => $new,
            'changed_fields' => array_keys($new),
        ]);
    }

    public function updated(Model $model)
    {
        if (! self::shouldAudit($model, 'updated')) {
            return;
        }

        $changes = array_diff_key($model->getChanges(), array_flip(self::IGNORED));

        if ($changes === []) {
            return;
        }

        $old = [];
        $new = [];
        foreach ($changes as $key => $value) {
            $old[$key] = $model->getOriginal($key);
            $new[$key] = $value;
        }

        [$old, $new] = self::redactSettings($model, $old, $new);
        $event = self::eventForUpdate($model, $changes);

        if (AuditFolder::handles($model)) {
            AuditFolder::parentChange($model, $event, $old, $new, array_keys($changes));

            return;
        }

        AuditService::record([
            'event' => $event,
            'company_id' => self::companyId($model),
            'auditable_type' => class_basename($model),
            'auditable_id' => $model->getKey(),
            'auditable_label' => self::label($model),
            'old_values' => $old,
            'new_values' => $new,
            'changed_fields' => array_keys($changes),
        ]);
    }

    public function deleting(Model $model)
    {
        if (AuditService::enabled() && AuditFolder::handles($model)) {
            try {
                AuditFolder::snapshotBeforeDelete($model);
            } catch (\Throwable $e) {
                // never block a delete because of auditing
            }
        }
    }

    public function deleted(Model $model)
    {
        if (! self::shouldAudit($model, 'deleted')) {
            return;
        }

        $old = self::attributes($model, true);

        if (AuditFolder::handles($model)) {
            AuditFolder::parentChange($model, 'deleted', $old, null, array_keys($old));

            return;
        }

        AuditService::record([
            'event' => 'deleted',
            'company_id' => self::companyId($model),
            'auditable_type' => class_basename($model),
            'auditable_id' => $model->getKey(),
            'auditable_label' => self::label($model),
            'old_values' => $old,
            'changed_fields' => array_keys($old),
        ]);
    }

    public function restored(Model $model)
    {
        if (! self::shouldAudit($model, 'restored')) {
            return;
        }

        AuditService::record([
            'event' => 'restored',
            'company_id' => self::companyId($model),
            'auditable_type' => class_basename($model),
            'auditable_id' => $model->getKey(),
            'auditable_label' => self::label($model),
            'new_values' => self::attributes($model),
        ]);
    }

    // ------------------------------------------------------------------ rules

    public static function shouldAudit(Model $model, string $event): bool
    {
        if (! AuditService::enabled()) {
            return false;
        }

        $class = class_basename($model);

        // Journals posted automatically from documents are derived data: the document itself is audited.
        if ($class === 'JournalEntry' && $event === 'created') {
            $source = $model->source_type;

            return in_array($source, [null, '', 'manual', 'opening_balance', 'bank_transaction'], true) || ! empty($model->reverses_entry_id);
        }

        if ($class === 'JournalEntry' && $event === 'deleted') {
            return in_array($model->source_type, [null, '', 'manual', 'opening_balance', 'bank_transaction'], true);
        }

        return true;
    }

    protected static function eventForCreate(Model $model): string
    {
        if (class_basename($model) === 'JournalEntry' && ! empty($model->reverses_entry_id)) {
            return 'reverse';
        }

        return 'created';
    }

    protected static function eventForUpdate(Model $model, array $changes): string
    {
        if (class_basename($model) === 'JournalEntry' && ($changes['status'] ?? null) === 'void') {
            return 'void';
        }

        $keys = array_keys($changes);

        if (array_intersect($keys, ['status', 'paid_status']) && ! array_diff($keys, self::STATUS_KEYS)) {
            return 'status_changed';
        }

        return 'updated';
    }

    // ------------------------------------------------------------------ helpers

    public static function attributes(Model $model, bool $original = false): array
    {
        $attributes = $original ? $model->getOriginal() : $model->getAttributes();
        $attributes = array_diff_key($attributes, array_flip(['updated_at', 'deleted_at']));

        if ($model instanceof \Crater\Models\CompanySetting || $model instanceof \Crater\Models\Setting) {
            [$attributes] = self::redactSettings($model, $attributes, []);
        }

        return $attributes;
    }

    /** Settings are key/value rows: hide the value when the option name looks sensitive. */
    protected static function redactSettings(Model $model, array $old, array $new): array
    {
        if (! ($model instanceof \Crater\Models\CompanySetting || $model instanceof \Crater\Models\Setting)) {
            return [$old, $new];
        }

        if (AuditService::isSensitiveName($model->option)) {
            foreach (['value'] as $field) {
                if (array_key_exists($field, $old)) {
                    $old[$field] = '[REDACTED]';
                }
                if (array_key_exists($field, $new)) {
                    $new[$field] = '[REDACTED]';
                }
            }
        }

        return [$old, $new];
    }

    public static function companyId(Model $model)
    {
        if (array_key_exists('company_id', $model->getAttributes()) && $model->company_id) {
            return (int) $model->company_id;
        }

        $header = app()->runningInConsole() ? null : request()->header('company');

        return $header ? (int) $header : null;
    }

    /** Human readable label for lists and the history panel. */
    public static function label(Model $model): string
    {
        $class = class_basename($model);
        $a = $model->getAttributes();

        $pick = function (array $keys) use ($a) {
            foreach ($keys as $key) {
                if (! empty($a[$key])) {
                    return (string) $a[$key];
                }
            }

            return null;
        };

        switch ($class) {
            case 'Invoice':
                $v = $pick(['invoice_number']);
                break;
            case 'Estimate':
                $v = $pick(['estimate_number']);
                break;
            case 'Payment':
                $v = $pick(['payment_number']);
                break;
            case 'JournalEntry':
                $v = $pick(['number']);
                break;
            case 'Account':
                $v = trim(($a['code'] ?? '').' '.($a['name'] ?? ''));
                break;
            case 'CustomerContact':
                $v = trim(($a['name'] ?? '').(! empty($a['email']) ? ' <'.$a['email'].'>' : ''));
                break;
            case 'TaxType':
                $v = ($a['name'] ?? '').(isset($a['percent']) ? ' ('.rtrim(rtrim((string) $a['percent'], '0'), '.').'%)' : '');
                break;
            case 'CompanySetting':
            case 'Setting':
                $v = $pick(['option']);
                break;
            case 'BankTransaction':
                $v = $pick(['description']);
                break;
            case 'Expense':
                $v = '#'.$model->getKey().(! empty($a['notes']) ? ' '.strip_tags((string) $a['notes']) : '');
                break;
            default:
                $v = $pick(['name', 'title', 'number', 'email', 'option']);
        }

        $v = trim((string) $v);
        $v = $v === '' ? '#'.$model->getKey() : $v;

        return mb_substr($class.' '.$v, 0, 255);
    }
}
