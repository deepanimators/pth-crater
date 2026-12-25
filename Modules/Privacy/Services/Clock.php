<?php

namespace Modules\Privacy\Services;

use Carbon\Carbon;
use Crater\Models\CompanySetting;
use Modules\Privacy\Models\PrivacyBreach;
use Modules\Privacy\Models\PrivacyRequest;

/** The two statutory-style clocks: data-principal request SLA and breach notification. */
class Clock
{
    public static function requestSlaDays(int $companyId): int
    {
        $own = (int) CompanySetting::getSetting('privacy_request_sla_days', $companyId);

        return $own > 0 ? min($own, 365) : max(1, (int) config('privacy.request_sla_days', 30));
    }

    public static function dueAt(int $companyId, $receivedAt = null): Carbon
    {
        return Carbon::parse($receivedAt ?: now())->addDays(self::requestSlaDays($companyId));
    }

    /** closed | overdue | due_soon | on_track, plus whole days left (negative when overdue). */
    public static function requestState(PrivacyRequest $request, $now = null): array
    {
        $now = $now ? Carbon::parse($now) : now();
        $deadline = $request->deadline();

        if (! $request->isOpen() || ! $deadline) {
            return ['state' => 'closed', 'days_left' => null];
        }

        $left = (int) floor($now->diffInSeconds($deadline, false) / 86400);
        $state = $now->greaterThan($deadline) ? 'overdue' : ($left <= (int) config('privacy.due_soon_days', 5) ? 'due_soon' : 'on_track');

        return ['state' => $state, 'days_left' => $left];
    }

    public static function breachDueAt($discoveredAt): Carbon
    {
        return Carbon::parse($discoveredAt)->addHours(max(1, (int) config('privacy.breach_notify_hours', 72)));
    }

    /** notified | overdue | due_soon (<= 12 h left) | on_track, plus hours left (negative when overdue). */
    public static function breachState(PrivacyBreach $breach, $now = null): array
    {
        $now = $now ? Carbon::parse($now) : now();

        if ($breach->board_notified_at) {
            return ['state' => 'notified', 'hours_left' => null];
        }

        $left = (int) floor($now->diffInSeconds($breach->board_notify_due_at, false) / 3600);
        $state = $now->greaterThan($breach->board_notify_due_at) ? 'overdue' : ($left <= 12 ? 'due_soon' : 'on_track');

        return ['state' => $state, 'hours_left' => $left];
    }
}
