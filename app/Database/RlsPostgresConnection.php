<?php

namespace Crater\Database;

use Closure;
use Crater\Support\Tenancy\Rls;
use Crater\Support\Tenancy\TenantContext;
use Illuminate\Database\PostgresConnection;

/**
 * Postgres connection that carries the tenant into the database session for RLS (registered only when RLS_ENFORCE=true).
 *
 * pgbouncer in transaction mode hands every transaction to any backend, so a plain `SET app.company_id` would leak to or vanish for
 * other requests. We use set_config(..., true) (SET LOCAL semantics) immediately after BEGIN, and a query that runs outside any
 * transaction is wrapped in its own short transaction. Nothing ever stays open between queries (no idle-in-transaction sessions).
 */
class RlsPostgresConnection extends PostgresConnection
{
    /** @var bool re-entrancy guard for the per-query transaction */
    private $wrapping = false;

    public function beginTransaction()
    {
        parent::beginTransaction();

        if ($this->transactionLevel() === 1) {
            $this->applyTenantContext();
        }
    }

    protected function run($query, $bindings, Closure $callback)
    {
        if ($this->transactionLevel() > 0 || $this->wrapping || $this->pretending() || ! $this->hasTenantContext()) {
            return parent::run($query, $bindings, $callback);
        }

        $this->wrapping = true;

        try {
            $this->beginTransaction();

            try {
                $result = parent::run($query, $bindings, $callback);
                $this->commit();

                return $result;
            } catch (\Throwable $e) {
                if ($this->transactionLevel() > 0) {
                    $this->rollBack();
                }

                throw $e;
            }
        } finally {
            $this->wrapping = false;
        }
    }

    private function hasTenantContext(): bool
    {
        [$companyId, $bypass] = TenantContext::effective();

        return $companyId !== null || $bypass;
    }

    private function applyTenantContext(): void
    {
        [$companyId, $bypass] = TenantContext::effective();

        if ($companyId === null && ! $bypass) {
            return; // no tenant: the policies see no setting and match nothing (fail closed)
        }

        $this->getPdo()->exec(Rls::contextSql($companyId, $bypass));
    }
}
