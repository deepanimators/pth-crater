<?php

namespace Crater\Support\Tenancy;

/**
 * Pure SQL builder for the Postgres row level security policies (no database access, unit testable on sqlite).
 *
 * Policy `tenant_isolation`: a row is visible/writable when its company_id equals the session setting `app.company_id`, or when
 * the session carries `app.rls_bypass = on` (trusted system work). Both settings are transaction-local (set_config(..., true)),
 * which is what makes this safe behind pgbouncer in transaction pooling mode. With no setting the policy matches nothing (fail closed).
 */
class Rls
{
    public const POLICY = 'tenant_isolation';

    public static function quote(string $identifier): string
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier)) {
            throw new \InvalidArgumentException('Unsafe identifier: '.$identifier);
        }

        return '"'.$identifier.'"';
    }

    private static function match(string $column): string
    {
        return $column.' = NULLIF(current_setting(\'app.company_id\', true), \'\')::bigint';
    }

    private static function bypass(): string
    {
        return 'COALESCE(current_setting(\'app.rls_bypass\', true), \'\') = \'on\'';
    }

    /** @return string[] statements that (re)create the policy; inert until enableStatements() runs */
    public static function policyStatements(string $table, string $column = 'company_id', bool $allowNullInsert = false): array
    {
        $t = self::quote($table);
        $c = self::quote($column);
        $using = '('.self::match($c).' OR '.self::bypass().')';
        $check = $allowNullInsert ? '('.self::match($c).' OR '.$c.' IS NULL OR '.self::bypass().')' : $using;

        return [
            'DROP POLICY IF EXISTS '.self::POLICY.' ON '.$t,
            'CREATE POLICY '.self::POLICY.' ON '.$t.' USING '.$using.' WITH CHECK '.$check,
        ];
    }

    /** FORCE makes the policy apply to the table owner too (Neon's default app role owns the tables). */
    public static function enableStatements(string $table): array
    {
        $t = self::quote($table);

        return ['ALTER TABLE '.$t.' ENABLE ROW LEVEL SECURITY', 'ALTER TABLE '.$t.' FORCE ROW LEVEL SECURITY'];
    }

    public static function disableStatements(string $table): array
    {
        $t = self::quote($table);

        return ['ALTER TABLE '.$t.' NO FORCE ROW LEVEL SECURITY', 'ALTER TABLE '.$t.' DISABLE ROW LEVEL SECURITY'];
    }

    public static function dropPolicyStatements(string $table): array
    {
        return ['DROP POLICY IF EXISTS '.self::POLICY.' ON '.self::quote($table)];
    }

    /**
     * The statement run right after BEGIN. Integer-only interpolation, executed with PDO::exec (simple protocol, no prepared
     * statement, which matters behind pgbouncer).
     */
    public static function contextSql(?int $companyId, bool $bypass): string
    {
        $id = $companyId === null ? '' : (string) (int) $companyId;

        return "SELECT set_config('app.company_id', '".$id."', true), set_config('app.rls_bypass', '".($bypass ? 'on' : 'off')."', true)";
    }
}
