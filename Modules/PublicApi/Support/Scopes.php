<?php

namespace Modules\PublicApi\Support;

/** Scope catalogue for API keys. Writes never imply reads: grant both explicitly. */
class Scopes
{
    public const RESOURCES = ['customers', 'items', 'invoices', 'estimates', 'payments', 'expenses'];

    /** Resources that also have write scopes in v1. */
    public const WRITABLE = ['customers', 'items', 'expenses', 'invoices', 'estimates', 'payments'];

    public static function all(): array
    {
        $scopes = [];
        foreach (self::RESOURCES as $r) {
            $scopes[] = $r.':read';
            if (in_array($r, self::WRITABLE, true)) {
                $scopes[] = $r.':write';
            }
        }

        return $scopes;
    }
}
