<?php

namespace Modules\PublicApi\Support;

/** Event catalogue. `ping` is only sent by the "send test event" action and cannot be subscribed to. */
class WebhookCatalog
{
    public const EVENTS = [
        'customer.created' => 'A customer was created.',
        'customer.updated' => 'A customer was updated.',
        'invoice.created' => 'An invoice was created.',
        'invoice.updated' => 'An invoice was changed (coalesced: one event carries the latest state).',
        'invoice.paid' => 'An invoice became fully paid.',
        'invoice.deleted' => 'An invoice was deleted.',
        'estimate.created' => 'An estimate was created.',
        'payment.received' => 'A payment was recorded.',
        'expense.created' => 'An expense was recorded.',
    ];

    public static function types(): array
    {
        return array_keys(self::EVENTS);
    }

    /** Normalises a client supplied subscription list; null when it contains unknown types. */
    public static function normalise(array $events): ?array
    {
        $events = array_values(array_unique(array_map('strval', $events)));

        if (! $events) {
            return null;
        }
        if (in_array('*', $events, true)) {
            return ['*'];
        }

        return array_diff($events, self::types()) ? null : $events;
    }
}
