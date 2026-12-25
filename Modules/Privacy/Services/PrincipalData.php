<?php

namespace Modules\Privacy\Services;

use Crater\Services\Privacy\CustomerEraser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Everything the module does to one data principal's rows: existence check, export, correction, erasure.
 * ALWAYS tenant-scoped: the subject must belong to $companyId (a foreign id answers "not found"), and every related query repeats
 * the company filter. Secrets (password hashes, tokens, social ids) are never exported.
 *
 * Erasure = anonymisation. Invoices, payments, ledger lines and the append-only audit trail stay (statutory retention, immutability);
 * only the personal identifiers are removed or replaced. GSTIN/PAN stay unless the caller drops the GSTIN (customers).
 */
class PrincipalData
{
    public const TYPES = ['customer', 'vendor', 'user'];

    /** correctable columns per subject type (identity and contact details only, never money or tax fields) */
    private const CORRECTABLE = [
        'customer' => ['name', 'email', 'phone', 'contact_name', 'company_name', 'website'],
        'vendor' => ['name', 'email', 'phone', 'contact_name', 'company_name', 'website'],
    ];

    private const TABLES = ['customer' => 'customers', 'vendor' => 'vendors', 'user' => 'users'];

    public static function assertExists(int $companyId, string $type, int $id): object
    {
        if (! isset(self::TABLES[$type])) {
            throw new PrivacyException('subject_type must be one of '.implode(', ', self::TYPES));
        }

        $row = $type === 'user'
            ? DB::table('users')->join('user_company', 'user_company.user_id', '=', 'users.id')
                ->where('user_company.company_id', $companyId)->where('users.id', $id)->select('users.*')->first()
            : DB::table(self::TABLES[$type])->where('company_id', $companyId)->where('id', $id)->first();

        if (! $row) {
            throw new PrivacyException('The data principal was not found in this company.', 404);
        }

        return $row;
    }

    /** @return array{subject:array,generated_at:string,sections:array,row_counts:array,truncated:array} */
    public function export(int $companyId, string $type, int $id): array
    {
        $subject = self::assertExists($companyId, $type, $id);
        $sections = [];
        $truncated = [];
        $max = max(1, (int) config('privacy.export_max_rows', 1000));

        $add = function (string $name, $query, array $columns) use (&$sections, &$truncated, $max) {
            $cols = $this->existing($query->from, $columns);
            $total = (clone $query)->count();
            $sections[$name] = $cols === [] ? [] : $query->select($cols)->orderBy($cols[0])->limit($max)->get()->map(function ($r) {
                return (array) $r;
            })->all();
            if ($total > $max) {
                $truncated[$name] = $total;
            }
        };

        if ($type === 'customer') {
            $add('customer', DB::table('customers')->where('company_id', $companyId)->where('id', $id),
                ['id', 'name', 'email', 'phone', 'contact_name', 'company_name', 'website', 'gstin', 'state_code', 'gst_treatment', 'document_type', 'currency_id', 'enable_portal', 'anonymised_at', 'created_at', 'updated_at']);
            $add('addresses', DB::table('addresses')->where('company_id', $companyId)->where('customer_id', $id),
                ['id', 'type', 'name', 'address_street_1', 'address_street_2', 'city', 'state', 'zip', 'phone', 'country_id']);
            $add('contacts', DB::table('customer_contacts')->where('customer_id', $id),
                ['id', 'name', 'email', 'phone', 'position', 'is_primary', 'receive_emails']);
            $add('invoices', DB::table('invoices')->where('company_id', $companyId)->where('customer_id', $id),
                ['id', 'invoice_number', 'invoice_date', 'due_date', 'status', 'paid_status', 'sub_total', 'tax', 'total', 'due_amount', 'created_at']);
            $add('estimates', DB::table('estimates')->where('company_id', $companyId)->where('customer_id', $id),
                ['id', 'estimate_number', 'estimate_date', 'expiry_date', 'status', 'total', 'created_at']);
            $add('payments', DB::table('payments')->where('company_id', $companyId)->where('customer_id', $id),
                ['id', 'payment_number', 'payment_date', 'amount', 'created_at']);
            $add('expenses', DB::table('expenses')->where('company_id', $companyId)->where('customer_id', $id),
                ['id', 'expense_date', 'amount', 'notes', 'created_at']);
        } elseif ($type === 'vendor') {
            $add('vendor', DB::table('vendors')->where('company_id', $companyId)->where('id', $id),
                ['id', 'name', 'email', 'phone', 'contact_name', 'company_name', 'website', 'gstin', 'pan', 'notes', 'created_at', 'updated_at']);
            $add('addresses', DB::table('vendor_addresses')->where('company_id', $companyId)->where('vendor_id', $id),
                ['id', 'type', 'name', 'address_street_1', 'address_street_2', 'city', 'state', 'zip', 'phone', 'country_id']);
            $add('bills', DB::table('bills')->where('company_id', $companyId)->where('vendor_id', $id),
                ['id', 'bill_number', 'bill_date', 'due_date', 'status', 'total', 'created_at']);
        } else {
            $add('user', DB::table('users')->where('id', $id), ['id', 'name', 'email', 'phone', 'role', 'created_at']);
            $add('membership', DB::table('user_company')->where('company_id', $companyId)->where('user_id', $id), ['user_id', 'company_id']);
        }

        $add('consents', DB::table('privacy_consents')->where('company_id', $companyId)->where('subject_type', $type)->where('subject_id', $id),
            ['id', 'purpose', 'action', 'notice_version', 'source', 'recorded_at']);
        $add('privacy_requests', DB::table('privacy_requests')->where('company_id', $companyId)->where('subject_type', $type)->where('subject_id', $id),
            ['id', 'reference', 'type', 'status', 'requested_at', 'completed_at']);

        return [
            'subject' => ['type' => $type, 'id' => $id, 'company_id' => $companyId],
            'generated_at' => now()->toIso8601String(),
            'sections' => $sections,
            'row_counts' => array_map('count', $sections),
            'truncated' => $truncated,
        ];
    }

    /**
     * Apply a correction to identity/contact fields. Returns the names of the changed fields (values are not audit-logged).
     *
     * @return string[]
     */
    public function correct(int $companyId, string $type, int $id, array $fields): array
    {
        $allowed = self::CORRECTABLE[$type] ?? null;
        if ($allowed === null) {
            throw new PrivacyException('Corrections to a '.$type.' record are made by the account owner in the user settings.');
        }

        $update = array_intersect_key($fields, array_flip($allowed));
        if ($update === []) {
            throw new PrivacyException('No correctable field given. Allowed: '.implode(', ', $allowed));
        }
        if (isset($update['name']) && trim((string) $update['name']) === '') {
            throw new PrivacyException('name cannot be empty');
        }

        $row = self::assertExists($companyId, $type, $id);
        if (property_exists($row, 'anonymised_at') && $row->anonymised_at) {
            throw new PrivacyException('This principal was already anonymised.');
        }

        $update['updated_at'] = now();
        DB::table(self::TABLES[$type])->where('company_id', $companyId)->where('id', $id)->update($update);

        return array_values(array_diff(array_keys($update), ['updated_at']));
    }

    /** @return array{executed:bool,actions:array} */
    public function erase(int $companyId, string $type, int $id, bool $execute, string $reason = ''): array
    {
        $subject = self::assertExists($companyId, $type, $id);

        if ($type === 'customer') {
            // record=false: the request workflow keeps its own register row
            $out = (new CustomerEraser())->run($companyId, $id, $execute, false, $reason, false);

            return ['executed' => (bool) $out['executed'], 'actions' => $out['actions']];
        }

        if ($type === 'user') {
            throw new PrivacyException('A team member account is removed by the account owner (Settings, Users); the audit trail keeps its entries by design.');
        }

        $already = ! empty($subject->anonymised_at ?? null) || strpos((string) $subject->name, 'Erased vendor #') === 0;
        $actions = [
            'vendor_row_anonymised' => $already ? 0 : 1,
            'addresses_blanked' => DB::table('vendor_addresses')->where('company_id', $companyId)->where('vendor_id', $id)->count(),
        ];

        if (! $execute || $already) {
            return ['executed' => false, 'actions' => $actions];
        }

        DB::transaction(function () use ($companyId, $id) {
            DB::table('vendors')->where('company_id', $companyId)->where('id', $id)->update([
                'name' => 'Erased vendor #'.$id, 'contact_name' => null, 'company_name' => null, 'email' => null,
                'phone' => null, 'website' => null, 'notes' => null, 'updated_at' => now(),
            ]);
            DB::table('vendor_addresses')->where('company_id', $companyId)->where('vendor_id', $id)->update([
                'name' => null, 'address_street_1' => null, 'address_street_2' => null, 'city' => null, 'zip' => null, 'phone' => null, 'updated_at' => now(),
            ]);
        });

        return ['executed' => true, 'actions' => $actions];
    }

    /** @return string[] the requested columns that exist in $table (older schemas may lack some) */
    private function existing(string $table, array $columns): array
    {
        $have = Schema::getColumnListing($table);

        return array_values(array_map(function ($c) use ($table) {
            return $table.'.'.$c;
        }, array_intersect($columns, $have)));
    }
}
