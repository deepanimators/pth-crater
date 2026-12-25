<?php

namespace Crater\Services\Accounting;

use Crater\Models\CompanySetting;

/**
 * Hard period lock (spec: docs/general-ledger/08-period-lock-hardening.md). One choke point used by
 * LedgerService: nothing may be posted, voided or replaced on or before the lock date.
 *
 * Company settings (YYYY-MM-DD): `accounting_lock_date` (owner can lower it, audited) and
 * `accounting_hard_lock_date` (never lowered through the API). The effective lock is the later of the two.
 * An unset or malformed value means "no lock" (a bad value must not stop all posting).
 */
class PeriodLock
{
    public const SETTING = 'accounting_lock_date';
    public const HARD_SETTING = 'accounting_hard_lock_date';

    /** @return string|null Y-m-d of the last locked day, or null when nothing is locked */
    public static function lockedUntil(int $companyId): ?string
    {
        $dates = [];

        foreach ([self::SETTING, self::HARD_SETTING] as $key) {
            $value = substr(trim((string) CompanySetting::getSetting($key, $companyId)), 0, 10);

            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                $dates[] = $value;
            }
        }

        return $dates ? max($dates) : null;
    }

    public static function isLocked(int $companyId, ?string $date): bool
    {
        return self::isLockedAgainst(self::lockedUntil($companyId), $date);
    }

    /** Pure comparison, separated for tests. */
    public static function isLockedAgainst(?string $lockedUntil, ?string $date): bool
    {
        if (! $lockedUntil || ! $date) {
            return false;
        }

        return substr($date, 0, 10) <= $lockedUntil;
    }

    /** @throws PeriodLockedException */
    public static function assertOpen(int $companyId, ?string $date): void
    {
        $until = self::lockedUntil($companyId);

        if (self::isLockedAgainst($until, $date)) {
            throw new PeriodLockedException($until);
        }
    }
}
