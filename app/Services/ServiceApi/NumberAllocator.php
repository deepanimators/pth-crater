<?php

namespace Crater\Services\ServiceApi;

use Crater\Services\SerialNumberFormatter;
use Illuminate\Support\Facades\DB;

/**
 * Server-side document numbers for the service API. The number format is always the company's (a request `format`
 * is ignored) and the allocation is atomic: lockCompany() takes the `companies` row lock — the same lock the
 * general ledger and sales notes already use — and the caller inserts the document in the SAME transaction, so two
 * concurrent creations are serialised and can never read the same "next" sequence.
 */
class NumberAllocator
{
    /** must run inside DB::transaction(); keep the transaction short (it blocks other writers of this company) */
    public static function lockCompany(int $companyId): void
    {
        DB::table('companies')->where('id', $companyId)->lockForUpdate()->value('id');
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Model  $model  new Invoice() | new Payment()
     * @return array{number:string,sequence:int,customer_sequence:int}
     */
    public static function next($model, int $companyId, ?int $customerId, string $column): array
    {
        $serial = (new SerialNumberFormatter())
            ->setModel($model)
            ->setCompany($companyId)
            ->setCustomer($customerId)
            ->useCompanyFormatOnly();

        $number = $serial->getNextNumber();
        $table = $model->getTable();

        // never collide with a manually typed number: move on to the next sequence value
        for ($i = 0; $i < 200 && DB::table($table)->where('company_id', $companyId)->where($column, $number)->exists(); $i++) {
            $serial->nextSequenceNumber = (int) $serial->nextSequenceNumber + 1;
            $number = $serial->getNextNumber();
        }

        return [
            'number' => $number,
            'sequence' => (int) $serial->nextSequenceNumber,
            'customer_sequence' => (int) $serial->nextCustomerSequenceNumber,
        ];
    }
}
