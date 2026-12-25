# 08 - Period lock hardening (spec for B12; service-level enforcement is in [09](09-ledger-hardening.md), settings UI, audit events and document-side pre-checks are still open)

Context: `04-design.md` section 4 specifies a reversible `accounting_lock_date`; as of this writing **no code enforces it** (no reference to `accounting_lock_date` exists in `app/`). Until it ships, an owner can still post, edit or void entries in a closed period, so "audit-ready period close" is not met. The read-only Auditor role (`docs/ai-enterprise/06-india-compliance-implementation.md`) is independent of this.

## Required behaviour
1. **One choke point.** `LedgerService::post`, `replaceForSource`, `void`, `reverse` and `bulkReplace` reject any entry whose `entry_date <= accounting_lock_date` with `LedgerException('Period is locked until DD/MM/YYYY')` (HTTP 422). Posting from documents (`PostingService`, `PurchasePostingService`, bank matching) goes through these methods, so one check covers all sources. Check the date of the **old** entry as well as the new one (moving a document out of a locked period is also an edit).
2. **Document side.** Invoice/payment/expense/bill update and delete controllers call the same guard before saving so the document keeps its old data (otherwise the document changes while the ledger refuses).
3. **Who may change the lock.** Owner only, never the Auditor; every change writes an audit event (`event=updated`, `auditable_type=Setting`) with old/new date. Lowering the date (re-opening a period) requires a reason and is logged separately.
4. **Exceptions.** Optional role ability `post-in-locked-period` (ERPNext style), default nobody; exercised entries are tagged `memo` prefix `[lock override]` and audited.
5. **Hard lock (irreversible)** only on explicit accountant request: a `hard_lock_date` that the API cannot lower; lowering needs a database change by the owner with a backup (document it in the runbook).
6. **Year-end.** Closing journal + carry-forward report (roadmap item 7) should set the lock date automatically after the owner confirms.
7. **GST interplay.** Once a GSTR-1/3B for a month is filed, set the lock date past that month: amendments go through credit/debit notes dated in an open period, not by editing filed invoices.

## Tests to write with the implementation
Locked date rejects post/void/reverse/replace; moving an invoice date into/out of the locked range is rejected; owner can lower the lock with audit entry; auditor and ordinary users cannot change it; backfill commands refuse locked periods unless `--ignore-lock` with owner confirmation; bulk import skips locked rows with a report.

## Not covered by a date lock (tell auditors)
Deleting a document whose ledger entry is outside the lock; direct SQL; the audit log chain is separate and append-only (`docs/audit-log.md`).
