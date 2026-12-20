# Audit log (edit log) — backend

TUC Book keeps a tamper-evident, append-only audit trail of who changed what and when. It supports the
"audit trail / edit log" requirement for accounting software in India (Companies (Accounts) Rules, in force since
1 April 2023) and enterprise buyers' expectations.

## What is recorded

| Source | Events |
|---|---|
| Models (observers) | `created`, `updated`, `deleted`, `restored` for invoices, estimates, payments, expenses, expense categories, customers, customer contacts, addresses, items, tax types, units, payment methods, recurring invoices, company settings, global settings, companies, users, custom fields, notes, file disks, exchange-rate providers, accounts, journal entries (manual only), bank accounts, bank transactions, categorisation rules, Bouncer roles/abilities, and — once their models exist — vendors, bills, bill payments, bill items, vendor credits, credit notes |
| Derived events | `status_changed` (only status/paid-status/due-amount changed), `void` and `reverse` (journal entries) |
| Auth | `login`, `logout`, `failed_login` (one row per company the user belongs to; the attempted password is never stored) |
| Actions | `sent_email` (invoice/estimate/payment mail: recipients, subject), `created`/`deleted`/`exported` for database backups, `exported` for PDF/CSV reports and the audit log itself, `updated` (roles) for user/role assignment, mail configuration changes |

**Invoices and estimates are folded.** Crater rewrites line items, taxes and custom-field values on every
save. One request therefore produces **one** row per document containing the document diff plus an
`items` / `taxes` / `custom_fields` diff (only when they really changed).
Journals auto-posted from invoices/payments/expenses are not audited on their own (the source document is).

Not captured by design: bulk query-builder updates/deletes that bypass Eloquent events
(`Model::where(...)->update()`), raw SQL, and role *assignment* pivots changed outside
`UsersController` (the user/role route is audited at action level).

## Row layout (`audit_logs`)

`id, company_id, user_id, user_name (snapshot), event, auditable_type, auditable_id, auditable_label,
old_values (jsonb), new_values (jsonb), changed_fields (text[]), ip, user_agent, url, method, request_id,
prev_hash, hash, created_at (UTC, microseconds)`

* Sensitive keys (`password`, `*token*`, `secret`, `credentials`, `authorization`, `private_key`, `smtp_pass`, …) and
  setting values whose option name matches are stored as `[REDACTED]`. Strings longer than 2 KB are truncated with a marker.
* Deliberately **no foreign keys**: history must outlive the company/user it describes.

## Tamper evidence

Each company has its own chain (`company_id IS NULL` is the global chain):

```
hash = sha256( prev_hash || canonical_json(payload) )      prev_hash of the first row = 64 zeros
```

`payload` is every audited column in a fixed order with keys sorted recursively. Writers take a per-chain
advisory lock, so the chain is gap-free under concurrency. `GET /audit-logs/verify` recomputes the whole chain and
returns the first row that breaks it (altered content, removed row, or inserted row).

A database trigger rejects `UPDATE`, `DELETE` and `TRUNCATE` on `audit_logs`
(`audit_logs is append-only (...)`). The application role could still switch the trigger off, which is why the
chain exists: any edit made that way is detected by `verify`.

### Retention procedure (the only supported deletion)

Rows may be removed only from the oldest end of a chain, inside one transaction, deliberately:

```sql
BEGIN;
SET LOCAL audit.retention = 'on';
DELETE FROM audit_logs
 WHERE company_id = :company AND created_at < :cut_off_date;   -- keep >= 8 years for statutory books
COMMIT;
```

`verify` treats the first remaining row as the new start of the chain (it reports `chain_starts_at_id`).
Take an export (`/audit-logs/export`) before purging. Indian statutory guidance requires the audit trail to be
retained as long as the books of account (8 years).

## API (owner only — gate `view audit log`; scoped by the `company` header)

| Method & path | Notes |
|---|---|
| `GET /api/v1/audit-logs` | filters: `from_date`, `to_date` (Y-m-d), `user_id`, `event`, `auditable_type` (e.g. `Invoice`), `auditable_id`, `search` (label / user / type, case-insensitive), `limit` (default 25, or `all`), `page`. Newest first. |
| `GET /api/v1/audit-logs/{id}` | one row |
| `GET /api/v1/audit-logs/for/{type}/{id}` | history timeline of one record, e.g. `/for/Invoice/257` |
| `GET /api/v1/audit-logs/verify?from_date&to_date` | `{verified, checked, first_break:{id,reason}|null, chain_starts_at_id}` |
| `GET /api/v1/audit-logs/export?...same filters` | streamed CSV (UTF-8 BOM), max 50,000 rows; the export is itself audited |

There are no write endpoints. Timestamps are UTC (`2026-12-21T10:04:05.123456Z`).

## Operations

* Disable (e.g. bulk backfills): `AuditService::withoutAuditing(fn () => ...)` or env `AUDIT_ENABLED=false`.
* Failures never break a request: the audit write runs in a savepoint; errors go to the log channel (`audit-log write failed: ...`).
* Cost: one audited save = savepoint + advisory lock + select previous hash + insert (+ release) — about 4 cheap
  statements; folded documents write once per request.
* Source: `app/Services/Audit/*`, `app/Providers/AuditServiceProvider.php`, `app/Models/AuditLog.php`,
  `app/Http/Controllers/V1/Admin/Audit/AuditLogsController.php`, migration `2026_12_21_100000_create_audit_logs_table`.
