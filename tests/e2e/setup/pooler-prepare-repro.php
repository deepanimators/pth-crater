<?php
/**
 * Evidence for the production "bank account create 500 / SQLSTATE 25P02" root cause and its fix.
 *
 * Mechanism: on PHP 8.1 (the Vercel runtime) pdo_pgsql prepares every statement server-side (`pdo_stmt_XXXXXXXX`) and sends a
 * SQL-level `DEALLOCATE pdo_stmt_XXXXXXXX` when the PDOStatement is destroyed. Behind Neon's pgbouncer (transaction
 * pooling) that SQL-level DEALLOCATE targets a name the pooler/backend no longer knows, fails, and Postgres aborts the
 * surrounding transaction: every following statement answers 25P02 "current transaction is aborted".
 * `BankAccountService::create` runs several statements inside DB::transaction, hence the 500.
 *
 * Local PHP 8.4 closes statements at protocol level (PQclosePrepared), and there is no pgbouncer here, so the failure itself
 * cannot be reproduced locally. What this script proves instead is the precondition: with PDO::PGSQL_ATTR_DISABLE_PREPARES
 * (what config/database.php now sets) NO named server-side statement exists, so there is nothing to DEALLOCATE.
 *
 *   php tests/e2e/setup/pooler-prepare-repro.php      (exit 0 = fix effective; local e2e Postgres only)
 */
$host = getenv('DB_HOST') ?: '127.0.0.1';
if (! in_array($host, ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "REFUSING: only the local e2e database\n");
    exit(2);
}
$dsn = 'pgsql:host=127.0.0.1;port='.(getenv('E2E_PG_PORT') ?: '54329').';dbname=tucbook_e2e';
$named = [];
foreach ([false, true] as $disable) {
    $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
    if ($disable) {
        $opts[PDO::PGSQL_ATTR_DISABLE_PREPARES] = true;
    }
    $pdo = new PDO($dsn, 'e2e', '', $opts);
    $pdo->beginTransaction();
    $st = $pdo->prepare('select ?::int as a');
    $st->execute([1]);
    $st->fetchAll();
    $n = (int) $pdo->query('select count(*) from pg_prepared_statements')->fetchColumn();
    $pdo->commit();
    $named[$disable] = $n;
    echo 'PGSQL_ATTR_DISABLE_PREPARES='.($disable ? 'true ' : 'false').": named server-side prepared statements alive = $n\n";
}
exit($named[false] > 0 && $named[true] === 0 ? 0 : 1);
