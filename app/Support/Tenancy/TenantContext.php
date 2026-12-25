<?php

namespace Crater\Support\Tenancy;

/**
 * The company a request or job acts for. Set by the `tenant` middleware, read by the Eloquent TenantScope and by the Postgres
 * connection (RLS). `bypass()` marks trusted system work (cron, platform admin) that legitimately spans tenants.
 */
final class TenantContext
{
    /** @var int|null */
    private static $companyId;

    /** @var int */
    private static $bypass = 0;

    public static function set($companyId): void
    {
        self::$companyId = is_numeric($companyId) && (int) $companyId > 0 ? (int) $companyId : null;
    }

    public static function id(): ?int
    {
        return self::$companyId;
    }

    public static function clear(): void
    {
        self::$companyId = null;
        self::$bypass = 0;
    }

    /** Run $callback with row level security and the tenant scope bypassed; nests safely. */
    public static function bypass(callable $callback)
    {
        self::$bypass++;
        try {
            return $callback();
        } finally {
            self::$bypass--;
        }
    }

    /** Run $callback as another company (e.g. a one-off copy script), then restore. */
    public static function as($companyId, callable $callback)
    {
        $previous = self::$companyId;
        self::set($companyId);
        try {
            return $callback();
        } finally {
            self::$companyId = $previous;
        }
    }

    public static function isBypassing(): bool
    {
        return self::$bypass > 0;
    }

    /**
     * What the database session should carry: [company id or null, bypass flag]. A trusted console run without a tenant bypasses.
     *
     * @return array{0:?int,1:bool}
     */
    public static function effective(): array
    {
        if (self::$bypass > 0) {
            return [null, true];
        }

        if (self::$companyId !== null) {
            return [self::$companyId, false];
        }

        $console = function_exists('app') && app()->runningInConsole() && ! app()->runningUnitTests();

        return [null, $console && (bool) config('tenancy.rls.console_bypass', true)];
    }
}
