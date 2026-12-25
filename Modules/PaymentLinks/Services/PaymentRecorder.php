<?php

namespace Modules\PaymentLinks\Services;

/**
 * Records a received payment against an invoice (TUC Book Payment + ledger posting) for one company.
 * Swappable so reconciliation can be tested without the full invoice stack.
 */
interface PaymentRecorder
{
    /**
     * @param  int  $amount  minor units actually collected
     * @return int id of the created payment
     */
    public function record(int $companyId, int $invoiceId, int $amount, string $reference): int;
}
