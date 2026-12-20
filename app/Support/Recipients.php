<?php

namespace Crater\Support;

/**
 * Normalises "to"/"cc" values: an array or a comma/semicolon/whitespace
 * separated string becomes a de-duplicated list of valid email addresses.
 */
class Recipients
{
    public static function parse($value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY);
        }

        $emails = [];

        foreach ((array) $value as $email) {
            $email = trim((string) $email);

            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $emails[strtolower($email)] = $email;
            }
        }

        return array_values($emails);
    }

    public static function invalid($value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY);
        }

        return array_values(array_filter(array_map('trim', (array) $value), function ($email) {
            return $email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL);
        }));
    }

    /**
     * Customer's own address plus every contact that receives emails.
     */
    public static function forCustomer($customer): array
    {
        $emails = [$customer->email];

        foreach ($customer->contacts as $contact) {
            if ($contact->receive_emails) {
                $emails[] = $contact->email;
            }
        }

        return self::parse($emails);
    }
}
