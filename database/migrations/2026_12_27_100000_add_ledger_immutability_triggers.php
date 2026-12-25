<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * POSTGRES ONLY. DB-level immutability of the ledger (P2-1), mirroring the audit_logs append-only trigger.
 *
 *  journal_entries: DELETE blocked; UPDATE may only (a) flip status posted -> void, (b) change memo / updated_at.
 *                   company_id, entry_date, number, source_*, reverses_entry_id, creator_id and totals are frozen.
 *  journal_lines:   UPDATE and DELETE blocked (lines are only ever inserted with their entry).
 *
 * The explicit maintenance escape hatch is a transaction-local setting, set ONLY by
 * PostingService::bulkReplace (the backfill rebuild) and documented one-off scripts:
 *     select set_config('app.ledger_maintenance', 'on', true);   -- true = local to the transaction (pgbouncer safe)
 * Cascades (company deletion, FK ON DELETE CASCADE from journal_entries to journal_lines) are blocked too unless
 * the flag is on: tenant deletion / app reset scripts must set it.
 *
 * DO NOT RUN ON PRODUCTION WITHOUT: (1) a fresh backup (docs/runbooks/restore.md), (2) a run on the Neon TEST branch
 * that exercises invoice save/edit/delete, payment, credit note, bank match, backfill and the ledger test suite,
 * (3) the UNPOOLED host. Sqlite/other drivers: this migration does nothing (guarded below).
 * Rollback: `php artisan migrate:rollback --path=database/migrations/2026_12_27_100000_add_ledger_immutability_triggers.php`
 * or the DROP statements in down().
 */
class AddLedgerImmutabilityTriggers extends Migration
{
    public function up()
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION journal_entries_guard() RETURNS trigger AS $$
BEGIN
    IF current_setting('app.ledger_maintenance', true) = 'on' THEN
        IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
        RETURN NEW;
    END IF;

    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'journal_entries is append-only: DELETE blocked (post a reversal entry instead)'
            USING ERRCODE = 'insufficient_privilege';
    END IF;

    IF NEW.company_id IS DISTINCT FROM OLD.company_id
       OR NEW.entry_date IS DISTINCT FROM OLD.entry_date
       OR NEW.number IS DISTINCT FROM OLD.number
       OR NEW.source_type IS DISTINCT FROM OLD.source_type
       OR NEW.source_id IS DISTINCT FROM OLD.source_id
       OR NEW.reverses_entry_id IS DISTINCT FROM OLD.reverses_entry_id
       OR NEW.creator_id IS DISTINCT FROM OLD.creator_id
       OR NEW.total_debit IS DISTINCT FROM OLD.total_debit
       OR NEW.total_credit IS DISTINCT FROM OLD.total_credit THEN
        RAISE EXCEPTION 'journal_entries % is immutable (only status posted->void and memo may change)', OLD.id
            USING ERRCODE = 'insufficient_privilege';
    END IF;

    IF NEW.status IS DISTINCT FROM OLD.status AND NOT (OLD.status = 'posted' AND NEW.status = 'void') THEN
        RAISE EXCEPTION 'journal_entries % status may only move posted -> void', OLD.id
            USING ERRCODE = 'insufficient_privilege';
    END IF;

    RETURN NEW;
END;
$$ LANGUAGE plpgsql
SQL);

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION journal_lines_guard() RETURNS trigger AS $$
BEGIN
    IF current_setting('app.ledger_maintenance', true) = 'on' THEN
        IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
        RETURN NEW;
    END IF;

    RAISE EXCEPTION 'journal_lines is append-only (% blocked)', TG_OP
        USING ERRCODE = 'insufficient_privilege';
END;
$$ LANGUAGE plpgsql
SQL);

        DB::unprepared('DROP TRIGGER IF EXISTS journal_entries_immutable_trg ON journal_entries');
        DB::unprepared('CREATE TRIGGER journal_entries_immutable_trg BEFORE UPDATE OR DELETE ON journal_entries FOR EACH ROW EXECUTE FUNCTION journal_entries_guard()');

        DB::unprepared('DROP TRIGGER IF EXISTS journal_lines_immutable_trg ON journal_lines');
        DB::unprepared('CREATE TRIGGER journal_lines_immutable_trg BEFORE UPDATE OR DELETE ON journal_lines FOR EACH ROW EXECUTE FUNCTION journal_lines_guard()');
    }

    public function down()
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS journal_lines_immutable_trg ON journal_lines');
        DB::unprepared('DROP TRIGGER IF EXISTS journal_entries_immutable_trg ON journal_entries');
        DB::unprepared('DROP FUNCTION IF EXISTS journal_lines_guard()');
        DB::unprepared('DROP FUNCTION IF EXISTS journal_entries_guard()');
    }
}
