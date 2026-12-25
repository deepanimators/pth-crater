<?php

namespace Crater\Services\Privacy;

use Crater\Services\Audit\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * B8 DPDP erasure for a customer (data principal). Accounting documents must be kept for the statutory period, so
 * erasure = ANONYMISATION: personal identifiers are removed or replaced, the row, its id, GSTIN/PAN-linked tax data and all
 * invoices / payments / ledger lines stay so the books and GST returns still reconcile.
 *
 * Retained on purpose (flag for legal/CA review): customers.gstin, state_code, gst_treatment (GST record keeping),
 * address state + country (place-of-supply evidence), the append-only audit_logs rows (tamper-evident chain, not edited).
 */
class CustomerEraser
{
    /** @return array{customer:array,actions:array<string,int>} planned (dry run) or executed counts */
    public function run(int $companyId, int $customerId, bool $execute, bool $dropGstin = false, string $reason = '', bool $record = true): array
    {
        $customer = DB::table('customers')->where('company_id', $companyId)->where('id', $customerId)->first();
        if (! $customer) {
            throw new \InvalidArgumentException('Customer '.$customerId.' not found in company '.$companyId);
        }

        $already = property_exists($customer, 'anonymised_at') && $customer->anonymised_at;
        $actions = [
            'customer_row_anonymised' => $already ? 0 : 1,
            'contacts_deleted' => Schema::hasTable('customer_contacts') ? DB::table('customer_contacts')->where('customer_id', $customerId)->count() : 0,
            'addresses_blanked' => DB::table('addresses')->where('customer_id', $customerId)->count(),
            'custom_field_values_deleted' => DB::table('custom_field_values')->where('custom_field_valuable_type', 'Crater\\Models\\Customer')->where('custom_field_valuable_id', $customerId)->count(),
            'email_log_recipients_blanked' => $this->emailLogQuery($customerId)->count(),
        ];

        $info = ['id' => $customerId, 'name_before' => $customer->name, 'already_anonymised' => (bool) $already];

        if (! $execute || $already) {
            return ['customer' => $info, 'actions' => $actions, 'executed' => false];
        }

        DB::transaction(function () use ($companyId, $customerId, $dropGstin, $reason, $customer, $actions, $record) {
            $update = [
                'name' => 'Erased customer #'.$customerId,
                'email' => null,
                'phone' => null,
                'password' => null,
                'remember_token' => null,
                'facebook_id' => null,
                'google_id' => null,
                'github_id' => null,
                'contact_name' => null,
                'company_name' => null,
                'website' => null,
                'enable_portal' => false,
                'updated_at' => now(),
            ];
            if (Schema::hasColumn('customers', 'anonymised_at')) {
                $update['anonymised_at'] = now();
            }
            if ($dropGstin && Schema::hasColumn('customers', 'gstin')) {
                $update['gstin'] = null;
            }
            DB::table('customers')->where('company_id', $companyId)->where('id', $customerId)->update($update);

            if (Schema::hasTable('customer_contacts')) {
                DB::table('customer_contacts')->where('customer_id', $customerId)->delete();
            }

            DB::table('addresses')->where('customer_id', $customerId)->update([
                'name' => null, 'address_street_1' => null, 'address_street_2' => null, 'city' => null,
                'zip' => null, 'phone' => null, 'fax' => null, 'updated_at' => now(),
            ]);

            DB::table('custom_field_values')->where('custom_field_valuable_type', 'Crater\\Models\\Customer')
                ->where('custom_field_valuable_id', $customerId)->delete();

            $this->emailLogQuery($customerId)->update(['to' => 'erased@invalid', 'body' => '[erased]', 'updated_at' => now()]);

            if ($record && Schema::hasTable('privacy_requests')) {
                DB::table('privacy_requests')->insert([
                    'company_id' => $companyId, 'subject_type' => 'customer', 'subject_id' => $customerId, 'type' => 'ERASURE',
                    'status' => 'completed', 'summary' => json_encode(['reason' => $reason, 'actions' => $actions]),
                    'requested_at' => now(), 'completed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        try {
            AuditService::event('anonymised', $companyId, 'Customer', $customerId, 'Customer anonymised (DPDP erasure)', null, ['reason' => $reason], ['dpdp_erasure']);
        } catch (\Throwable $e) {
            // the audit trail must never block the operation
        }

        return ['customer' => $info, 'actions' => $actions, 'executed' => true];
    }

    private function emailLogQuery(int $customerId)
    {
        // mailable_id is a varchar column: compare as strings (Postgres will not compare varchar with integer)
        $ids = DB::table('invoices')->where('customer_id', $customerId)->pluck('id')->map(function ($id) {
            return (string) $id;
        })->all();

        return DB::table('email_logs')->where('mailable_type', 'Crater\\Models\\Invoice')->whereIn('mailable_id', $ids ?: ['-1']);
    }
}
