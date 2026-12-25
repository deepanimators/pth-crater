# 09 - Ledger hardening (P2-1, P2-2)

Status 2026-12-27: implemented on a branch, **not deployed**. Spec for the lock is [08](08-period-lock-hardening.md).

## What changed

| Area | Behaviour now | Code |
|---|---|---|
| Posting retry | A posting that fails after the response is parked in `posting_outbox` (one row per company/source) and retried by the HTTP scheduler task `posting_outbox` with back-off 1 min doubling to 6 h, 8 attempts, then `dead`. Period-locked failures go to `blocked` (no retries). Missing table = old behaviour (log + `accounting:backfill`). | `PostingQueue`, `PostingOutbox`, `SchedulerRunner`, migration `2026_12_27_000000_create_posting_outbox_table.php` |
| Hard period lock | `LedgerService::post/replaceForSource/void` and `PostingService::bulkReplace` refuse any entry dated on or before the later of company settings `accounting_lock_date` / `accounting_hard_lock_date` (`Period is locked until DD/MM/YYYY`, a `LedgerException`, so controllers answer 422). Old **and** new dates are checked on repost. A reversal is dated like the entry it reverses on repost; a manual reversal (`reverse()`) is dated by the caller, so a locked period is corrected with a current-dated reversal. | `PeriodLock`, `PeriodLockedException`, `LedgerService` |
| Repost = reversal | `replaceForSource` never deletes: the live entry is neutralised by a posted reversal (`reverses_entry_id`), then a new entry is posted. Identical content (date, memo, lines) is a no-op, so retries do not create churn. `purgeOrphans` and `accounting:backfill-ap` reverse orphaned journals instead of deleting them. `bulkReplace` (backfill rebuild) is still a hard delete, now removing the reversals that point at the replaced entries and refusing locked periods unless `$ignoreLock`. | `LedgerService`, `PostingService`, `AccountingBackfillAp` |
| GST account | `taxAccountCode(name, companyId, taxTypeId, component)`: (1) company setting `accounting_tax_account_map` = `{"<tax_type_id>":"<account code>"}`; (2) the row's `gst_component` (credit/debit notes); (3) legacy tax-type-name match, kept so unmapped types post exactly as before; (4) 2240. A combined "GST 18%" type must be mapped (or split into CGST/SGST types) to reach the GSTR-3B accounts. There is no UI for the map yet: set the setting per company. | `PostingService`, `SalesNotePostingService` |
| Module gate | Saves are queued for posting only when `ModuleGate::allows('accounting', $companyId, true)`; deletions are never gated (the ledger must not keep entries of deleted documents). Fails open on lookup errors; kill switch `ACCOUNTING_GATE_POSTING=false`. The outbox re-checks before retrying. Audit-log observers are not gated by design (tamper-evidence must not depend on a licence). Purchases/Banking only remove journals on deletion, so nothing to gate there. | `PostingQueue::moduleAllows`, `AccountingServiceProvider`, `config/accounting.php` |
| DB immutability | Postgres-only migration `2026_12_27_100000_add_ledger_immutability_triggers.php`: `journal_entries` DELETE blocked, UPDATE limited to status posted->void and memo; `journal_lines` UPDATE/DELETE blocked. Escape hatch is the transaction-local `app.ledger_maintenance=on` (set by `bulkReplace` only). | migration |

## Behaviour changes to be aware of

* Reports that sum posted lines are unchanged (original + reversal net to zero). Screens listing journal entries will now show reversal rows after an invoice edit.
* Non-grandfathered companies **without** a write entitlement for the `accounting` module stop getting new automatic postings (that is AGENTS.md rule; use the kill switch if the entitlement lookup misbehaves in production).
* Document edit/delete controllers do not pre-check the lock yet (spec 08 point 2): an edit of an invoice in a locked period saves the invoice, the posting is refused and the outbox row is `blocked`. Add the pre-check next.
* Deleting a company or resetting the app with the triggers installed needs `select set_config('app.ledger_maintenance','on',true)` inside the transaction.
* Existing duplicate/stale rows are untouched (no data migration). A partial unique index per source is not added because reversals legitimately keep several rows per source.

## Verification status

* Verified (sqlite :memory:, `tests/Unit/Ledger`): lock comparison and settings, post/void/replace under lock, reversal semantics, idempotent repost, removal, tax-account mapping, outbox enqueue/claim/back-off/blocked/dead, module gate and kill switch; `tests/Unit/Generated` (81 tests) still passes.
* **Not verifiable on sqlite** (needs the Neon TEST branch, after a backup, on the unpooled host): the Postgres-only numbering query path, `bulkReplace`, the deferred balance trigger together with reversals, the immutability triggers (try: invoice save/edit/delete, payment, credit note, bank match, backfill, `UPDATE journal_entries SET total_debit=...` must fail), pgbouncer behaviour of `set_config(..., true)`.
* Rollout order: 1) deploy code (outbox migration is additive; without it everything degrades to the old behaviour), 2) run `2026_12_27_000000` on test branch then production, 3) only after a clean Neon-test run apply `2026_12_27_100000` (triggers), 4) set `accounting_lock_date` per company when the owner closes a period.
