# 08 - Backend delivered for the store-compliant mobile app

Scope: the backend pieces that `06-parity-and-release-plan.md` (risks 3.8, 3.7, phases 2 and 4) needs. Everything is additive:
three new tables, no change to an existing table, no new module, no change to existing response shapes (the only opt-in
change is `GET /bootstrap?slim=1`). Nothing here was run against Neon; see "Migrations" for how to apply.

All new routes live in `routes/api.php` under `/api/v1`. All except the two flagged "public" sit behind `auth:sanctum` and the
usual `mfa`, `company`, `tenant` middleware; the write ones also behind `bouncer` + `read-only-role` (see each row).

## 1. Account deletion and personal-data export

| Method + path | Auth / RBAC | Limit | Purpose |
|---|---|---|---|
| `POST /me/delete-request` | signed-in user, any role (incl. Auditor) | 5 per 10 min | re-authenticate, start the grace period |
| `GET /me/delete-request` | same | global | status + current blockers + `grace_days` |
| `POST /me/delete-request/cancel` | same | 10 per 10 min | cancel while pending |
| `GET /me/export` | same | 5 per 10 min | JSON download of everything held about the user |

**Request** `POST /me/delete-request` `{password, otp?}`

* Re-authentication = the account password, plus a TOTP code (or a recovery code) when the user enrolled MFA. Errors (HTTP 422):
  `invalid_password`, `mfa_required`, `invalid_otp`. The code is consumed exactly like at login (replay-safe).
* Blocked (HTTP **409**, `error: account_deletion_blocked`): the user owns a company. Body:
  `blockers: [{type: "owned_company", company_id, company_name, other_members, resolutions: [...]}]` where `resolutions` is a subset of
  `transfer_ownership` (use `POST /transfer/ownership/{user}` with the `company` header), `delete_company` (`POST /companies/delete`, only
  possible while the user has more than one company) and `contact_support` (the user is the only member of the only company: the app
  cannot delete a last company, deliberately, because that would destroy statutory records). Nothing is stored when blocked.
* Success: HTTP **202** `{data: {id, status: "pending", requested_at, scheduled_for, already_requested: false}}`, one confirmation e-mail
  (`AccountDeletionMail`). Repeating the call while pending is idempotent: HTTP 200, `already_requested: true`, no second row or e-mail.
* Grace period: `ACCOUNT_DELETION_GRACE_DAYS` (default 14, `0` = erase immediately in the same request). During the grace period the account
  works normally. `POST /me/delete-request/cancel` returns the request as `cancelled` (404 `no_pending_request` when none).
* Execution: `php artisan account:process-deletions` (scheduled daily in `app/Console/Kernel.php`; there is no queue worker, so the
  existing `/cron` trigger must run `schedule:run`). It re-checks blockers: a user who became an owner during the grace period is **not**
  erased, the request becomes `blocked`.

**What erasure does** (`Crater\Services\Privacy\UserEraser`, same philosophy as `CustomerEraser`): anonymise, never delete.
The `users` row and id stay, because invoices, payments, ledger lines, approvals and the append-only audit chain reference it. The row gets
`name = "Deleted user #<id>"`; email, phone, password, remember token, social ids, contact/company/website are nulled; Sanctum tokens, push
device tokens, MFA enrolment, user settings, address data, custom-field values, password-reset tokens, Bouncer roles/abilities, avatar and every
company membership are removed. `audit_logs` is never touched (tamper-evident chain); the only audit writes are appended events
`account_deletion_requested|cancelled|blocked`, `account_erased` (ids only, no values, bounded and never blocking).
For every company the user belonged to, an `ERASURE` row (`subject_type = user`) is opened and closed in that company's privacy register through
`Modules\Privacy\Services\RequestService` (new `completeExternally()`), when the Privacy module's columns exist. The module's own
`PrincipalData::erase('user')` still refuses, on purpose: one company's handler must not erase a user across tenants.
Confirmation e-mails are sent on request, cancel and completion. A failed e-mail is logged and never blocks.

**Export** `GET /me/export` returns `Content-Disposition: attachment; filename="tuc-book-my-data.json"` with `profile`, `settings`, `companies`
(only the user's own), `mfa.enabled`, `sessions` (name, last used), `devices` (platform, version, last seen; the push token itself is a credential and is
not exported), `records_created` (counts per company and type, the documents belong to the company), `privacy` (consents and privacy requests via
`PrincipalData::export`, per company), `audit_events` (the user's own events, max 500) and `account_deletion_requests`. Never: password hash, tokens, MFA
secret. Each section is capped at 500 rows to stay below the 4.5 MB response limit. The export is itself audit-logged.

## 2. Push: device tokens and notifications

| Method + path | Auth / RBAC | Limit |
|---|---|---|
| `GET /me/devices` | signed-in user, any role | global |
| `POST /me/devices` `{token, platform: ios\|android, app_version?}` | same | 30 per min |
| `POST /me/devices/unregister` `{token}` | same | 30 per min |

* Table `device_tokens(user_id, company_id nullable, platform, token unique, app_version, last_seen)`. Registration is an upsert on the token: 201 first
  time, 200 after (refreshes `last_seen`, `app_version`, active company). If the same token is registered by another user (phone handed over) it moves to
  that user. Tokens must look like `ExponentPushToken[...]`. A user keeps at most `mobile.push.max_devices_per_user` (20) devices (oldest pruned).
* Tenant scoping: `company_id` is the active company (header `company`, already checked against memberships by the `company` middleware, 403 otherwise).
  Users only list/remove their own tokens (`unregister` of someone else's token answers `deleted: 0`). Sending to a company reaches only users who are
  **members of that company**, so a stale token never leaks one tenant's notification to a non-member. Payload always carries `company_id` so the app
  can switch company before deep-linking.
* `Crater\Services\Push\PushNotifier` (interface) with `NullPushNotifier` (default) and `ExpoPushNotifier`, bound in `AppServiceProvider`. **Disabled unless
  `PUSH_ENABLED=true`**; tokens are stored either way. Expo: `POST https://exp.host/--/api/v2/push/send`, batches of 100, 5 s timeout, optional
  `EXPO_ACCESS_TOKEN` bearer, never logs tokens. Tickets are stored in `push_tickets`; `php artisan push:receipts` (hourly) reads receipts at least 15
  minutes later and deletes tokens Expo reports as `DeviceNotRegistered` (the same happens immediately for ticket-level errors). Any failure is logged
  and swallowed: a push must never fail the business operation.
* Events (`Crater\Services\Push\PushEvents`, each gated by `ModuleGate::allows(<module>, company)` and a no-op when disabled):
  * `approval.requested` - `ApprovalService::notifyApprovers` (after commit) to the eligible approvers; module `approvals`.
  * `invoice.paid` - `WebhookProcessor::applyPaid` after the payment was recorded and committed, to the invoice creator and the company owner; module `payment-links`.
    Only gateway (online) payments notify; a payment typed in by a user does not notify that same user. A redelivered webhook (duplicate) does not push again.
  * `payment.failed` - new `payment.failed` case in `WebhookProcessor` (resolved through the payment link entity of the event, so an event for an unknown
    link is `ignored`); module `payment-links`. It changes no link or invoice state.
  * Text lives in `resources/lang/en/mobile.php` (`mobile.push.*`); amounts are minor units / 100.

## 3. Presigned uploads (files above the 64 KB body limit)

| Method + path | Auth / RBAC | Limit |
|---|---|---|
| `POST /uploads/presign` `{purpose: "expense_receipt", content_type, size, filename?}` | `bouncer` + `read-only-role`; needs `create-expense` or `edit-expense` | 30 per min |
| `PUT <url from presign>` | the signature in the URL (straight to R2) | - |
| `POST /uploads/confirm` `{upload_id, expense_id, mode?: add\|replace}` | same, plus the `update` policy on the expense | 60 per min |

* Allow-list: `image/jpeg`, `image/png`, `image/gif`, `application/pdf` (the same types the existing base64 receipt upload accepts), 1 byte to
  `UPLOADS_MAX_BYTES` (10 MB). Anything else is a 422.
* `presign` writes an `upload_intents` row (uuid, company, user, generated key, declared type/size, expiry) and returns
  `{upload_id, method: "PUT", url, headers: {Content-Type}, expires_at, expires_in: 300, max_bytes}`. The key is generated by the server as
  `uploads/<company_id>/<yyyymm>/<uuid>.<ext>` on the upload disk (`UPLOADS_DISK`, default `r2` when `R2_BUCKET` is set, else the media disk) and is never
  accepted from the client. The URL is an S3 SigV4 presigned PUT valid for 5 minutes (`UPLOADS_PRESIGN_SECONDS`). A disk root prefix (`R2_ROOT`) is honoured.
* `confirm` only accepts an intent of the same company **and** user (anything else is a 404, so a foreign `upload_id` is indistinguishable from an unknown one),
  checks the expense belongs to the company, then validates **what actually landed**: object exists (`upload_missing`), size equals the declared size
  (`upload_size_mismatch`) and is within the limit (`upload_too_large`), magic bytes match the declared type (`upload_type_mismatch`). A failing object is
  deleted and the intent is `rejected`. A good object is attached to the expense `receipts` media collection (`mode: replace` clears the old receipt first) and the
  staged object is removed. `confirm` is idempotent (same expense: 200 with the same media; another expense: 409 `upload_already_used`). Confirm is accepted
  until the URL expiry plus 10 minutes, then 410 `upload_expired`. The receipt is then served by the existing `GET /expenses/{id}/show/receipt`.
* **Known limits**: R2 presigned PUTs cannot cap the size or pin the content type (only `host` is signed), so those two are enforced at `confirm`; an
  abandoned upload leaves an object under `uploads/`. Add an **R2 lifecycle rule that expires the `uploads/` prefix after 1 day** (owner action, Cloudflare dashboard).
  Browsers need a CORS rule on the bucket (`PUT`, header `Content-Type`); the native app does not. Bank statements and Tally files remain out of scope (web only).
* Local/test fallback: when the upload disk is not S3/R2 the URL is a signed app route `PUT /api/v1/uploads/local/{upload}` (**public**, signature + intent
  checked, 404 in production unless `UPLOADS_ALLOW_LOCAL=true`; in production without R2 `presign` answers 503 `uploads_unavailable`).

## 4. `GET /app/version-policy?platform=ios|android&version=x.y.z` (public)

Public on purpose: the app asks before sign-in, the answer is only env-driven configuration (no secrets), throttled to 60 per minute per client, cacheable 60 s.
Response `{platform, minimum, latest, store_url, force_update, update_available}`; `force_update` = the platform flag is set **or** `version` < `minimum`
(`version_compare`, so `6.10.0 > 6.9.0`). `version` is optional (then only the flag counts). Invalid platform or version is a 422.

Env (per platform, `ANDROID` / `IOS`): `APP_MIN_VERSION_<P>` (default `0.0.0`), `APP_LATEST_VERSION_<P>` (default = minimum), `APP_STORE_URL_<P>` (Android default is the
Play listing of `com.tucbook.app`; iOS default empty -> `null` until the App Store id exists, see risk (a) in `06`), `APP_FORCE_UPDATE_<P>` (`true` = everyone must update).
Changing them needs a Vercel redeploy (env applies to later builds), not an app release. Do not set a minimum before the store listing is live.

## 5. Bootstrap slimming (`GET /bootstrap?slim=1`)

Measured on the seeded test company (sqlite, default roles; real tenants with custom roles are larger): full payload **143,922 bytes**; per key
`current_company` 94,090 (it embeds the whole role/ability tree under `roles`), `current_user_abilities` 22,838, `config` 11,798, `module_states` 5,159,
`current_company_settings` 3,651, menus 5,020. With `?slim=1`: **33,054 bytes (-77%)**. Slim drops `main_menu`, `setting_menu`, `config`, `global_settings`, `modules`
and `current_company.roles` (it uses `CompanySummaryResource`); `current_user_abilities` (the effective set) and `module_states` stay, role screens already use `GET /roles`.
Same route, same auth/company checks, default unchanged (the web app is unaffected). The mobile client should call `/bootstrap?slim=1`.

## Migrations (additive, idempotent, not applied anywhere)

| File | Creates |
|---|---|
| `2026_12_31_000100_create_device_tokens_and_push_tickets.php` | `device_tokens`, `push_tickets` |
| `2026_12_31_000200_create_upload_intents_table.php` | `upload_intents` |
| `2026_12_31_000300_create_account_deletion_requests_table.php` | `account_deletion_requests` (no FK to `users`: it is the erasure evidence) |

Each is guarded by `Schema::hasTable`, uses only the schema builder (runs on sqlite and Postgres), and does not alter any existing table (so no cached-plan problem on
`users`). Apply with **a backup first** (`backup_neon.py`), on the **unpooled** host, on the Neon TEST branch before production: `php artisan migrate --path=database/migrations/2026_12_31_000100_create_device_tokens_and_push_tickets.php` and the two others (or one `migrate`). Until applied the app degrades: the delete-request, devices, uploads
and `push:receipts` routes/commands cannot work (500 / no-op), and `account:process-deletions` returns 0; nothing else changes. These tables have `company_id`
(`device_tokens`, `upload_intents`): the existing RLS policy migration only covers tables present when it ran, nothing to do unless `rls:apply` is re-run.

## Environment variables

`PUSH_ENABLED` (default false), `EXPO_ACCESS_TOKEN` (optional), `EXPO_PUSH_ENDPOINT` / `EXPO_PUSH_RECEIPTS_ENDPOINT` (defaults to exp.host),
`ACCOUNT_DELETION_GRACE_DAYS` (14), `UPLOADS_DISK`, `UPLOADS_MAX_BYTES` (10485760), `UPLOADS_PRESIGN_SECONDS` (300), `UPLOADS_ALLOW_LOCAL`,
`APP_MIN_VERSION_ANDROID|IOS`, `APP_LATEST_VERSION_ANDROID|IOS`, `APP_STORE_URL_ANDROID|IOS`, `APP_FORCE_UPDATE_ANDROID|IOS`. All read in `config/mobile.php`.

## Behaviour changes to know about

* New schedule entries `account:process-deletions` (daily) and `push:receipts` (hourly) inside the existing `database_created` guard; both are no-ops when nothing is due or push is off.
* `WebhookProcessor` now accepts the `payment.failed` event (previously `ignored`) and pushes after commit.
* `ApprovalService::notifyApprovers` additionally calls `PushEvents` (no-op unless `PUSH_ENABLED=true`).
* `RequestService::completeExternally()` added to the Privacy module (no existing method changed).
* Throttles on the new routes use a named bucket (`throttle:N,M,name`): Laravel keys an authenticated limiter by user only, so an unnamed `throttle:5,10` would share
  one counter with the global `throttle:180,1` and trip after a couple of requests. (Existing unnamed `throttle:10,2` on `auth/password/email` has that quirk; left untouched.)
* The mobile-facing strings are English in `resources/lang/en/mobile.php`, like the rest of the backend; the app should translate the machine-readable `error` codes
  (`invalid_password`, `mfa_required`, `invalid_otp`, `account_deletion_blocked`, `no_pending_request`, `upload_*`, `uploads_unavailable`, `forbidden`). No web or mobile
  JSON locale key was added (no UI was built), so `python3 scripts/i18n-check.py` is unchanged and clean; when the app screens are built, add their keys to all locales.

## Decisions for the owner

1. Sole owner of the only company cannot self-serve deletion (`contact_support`). Options: support-assisted company closure, or allow the last company to be deleted by its sole owner.
2. Grace period 14 days (Apple and Google allow a delay if the user is told); set `ACCOUNT_DELETION_GRACE_DAYS=0` for immediate deletion.
3. Google Play also wants a **web** deletion URL: not built here (the in-app flow needs the app); a web page could call the same endpoints.
4. R2 lifecycle rule for `uploads/` and the Expo account / `EXPO_ACCESS_TOKEN`, Apple/Google push credentials in EAS.

## Tests

`tests/Feature/Api/AccountDeletionApiTest.php`, `DeviceTokensPushApiTest.php`, `PresignedUploadsApiTest.php`, `MobileContractsApiTest.php`; push-event hooks in
`tests/Unit/Modules/Enterprise/ApprovalsTest.php` and `PaymentLinksTest.php`. Contract for the routes: `docs/api/openapi-mobile.yaml`.
