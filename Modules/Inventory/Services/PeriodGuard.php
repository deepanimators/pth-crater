<?php

namespace Modules\Inventory\Services;

use Carbon\Carbon;
use Crater\Models\CompanySetting;

/**
 * Period lock for stock and COGS: nothing may be posted, reversed or moved on or before the company's
 * `accounting_lock_date` (the same setting the general-ledger hardening spec uses, docs/general-ledger/08).
 */
class PeriodGuard
{
    public function lockDate(int $companyId): ?string
    {
        $value = CompanySetting::getSetting('accounting_lock_date', $companyId);

        return $value ? Carbon::parse($value)->toDateString() : null;
    }

    public function assertOpen(int $companyId, $date): void
    {
        $lock = $this->lockDate($companyId);

        if ($lock && Carbon::parse($date)->toDateString() <= $lock) {
            throw new InventoryException('Period is locked until '.Carbon::parse($lock)->format('d/m/Y'));
        }
    }
}
