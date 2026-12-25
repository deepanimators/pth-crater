# Runbook: observability (TUC Book)

Last reviewed: 2026-12-27. Closes the code side of P1-7. Nothing here is active until the owner does the steps marked **Owner**.

## Uptime probe: `GET /health`

* `200 {"status":"ok","checks":{"database":"ok"},"db_ms":N}` when `select 1` works; `503 {"status":"degraded",...}` otherwise.
* No secrets, versions, hostnames or tenant data; `Cache-Control: no-store`. It touches the database through the pooled host, so it also keeps a cold Neon compute warm.
* **Owner**: point an external monitor (UptimeRobot / Better Stack / Cloudflare health check) at `https://<primary domain>/health` every minute, alert on non-200
  or `db_ms` consistently above a few seconds. Add a second monitor for the backup trigger result (alert on HTTP 503 from the scheduler job, see [restore](restore.md)).

## Error tracking: Sentry (env-gated)

`App\Exceptions\Handler::register()` sends reported exceptions to Sentry **only if** `SENTRY_LARAVEL_DSN` is set **and** the `sentry/sentry-laravel`
package is installed (it binds `sentry` in the container). With the DSN unset, or the package absent, the hook does nothing and cannot throw into a request.
The package is deliberately not in `composer.json` yet: editing it without regenerating `composer.lock` would make `composer install` run with an out-of-date lock on Vercel.

**Owner / maintainer package step** (needs network, do on a branch, then PR):

```bash
composer require sentry/sentry-laravel:^3   # supports Laravel 8 / PHP 8.1; pick the newest 3.x that resolves
php artisan sentry:publish --dsn=   # optional; the config is not required, env is enough
```

Commit `composer.json` + `composer.lock`, check the Vercel bundle size does not grow past the limit, then set in Vercel (production scope only):
`SENTRY_LARAVEL_DSN`, `SENTRY_ENVIRONMENT=production`, `SENTRY_TRACES_SAMPLE_RATE=0` (start without tracing), and **keep `SENTRY_SEND_DEFAULT_PII=false`** (the default).
Redeploy (env applies to new builds only).

Data rules for what leaves the app (financial and personal data): do not attach request bodies, headers, cookies or user e-mail to events;
the Laravel integration sends none of these with `send_default_pii=false`. If you add `before_send`, strip `Authorization`, `company` header values you do not need,
and anything under `password`, `token`, `access_token_encrypted`. Do not log tenant names or amounts in exception messages.

Alerting: Sentry issue alert "new issue in production" and "regression" to the owner's e-mail/Slack; weekly review of unresolved issues.

## What is still missing

Structured request logs with a request id, DB slow-query alerting on Neon, a status page, and an on-call rota (P1-7 remainder, P1-9).
