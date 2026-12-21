# Runbook: secrets rotation (TUC Book)

Last reviewed: 2026-12-21. Secrets live in Vercel environment variables (production) and the local `.env` (never committed).
Env changes apply only to deployments built afterwards: **change, then redeploy**. Keep secrets out of the repo, logs and tickets.
Cadence target: quarterly for credentials, immediately on suspicion of leak or when someone with access leaves.

| Secret | Where used | Rotation notes |
|---|---|---|
| `APP_KEY` | Laravel encryption, cookies, **backup encryption** | Rotating invalidates sessions and encrypted columns, and makes old backups readable only with the old key. Do NOT rotate casually. If you must: take backup, keep old key offline, re-encrypt/handle encrypted settings, expect everyone to be logged out. |
| Neon DB role password (`DATABASE_URL`, `DATABASE_URL_UNPOOLED`, `DB_TEST_*`) | app (pooled), DDL (unpooled), tests | Reset the role password in the Neon console, update all three strings in Vercel, redeploy, verify login. Brief errors until the new build is live; do it off-peak. |
| Cloudflare R2 access key (bucket `pth-crm`, private) | file disks, backups | Create new token, update env + the file-disk settings if stored there, redeploy, verify an upload and a backup download, then delete the old token. |
| SES SMTP/API credentials | mail | Create new IAM key/SMTP creds, update env, redeploy, send a test invoice email, delete old. Check SPF/DKIM/DMARC unaffected. |
| `MARKETPLACE_*` (token, public keys, issuer) | module licensing | The install token is stored encrypted, never in plaintext config, never sent to the frontend. Rotate the token on the hub (tucnow.in portal), reconnect in Settings > Modules. Public-key rotation: add the new kid to `MARKETPLACE_PUBLIC_KEYS` **before** the hub signs with it, keep the old for >= 60 days (see the hub's key-rotation runbook). |
| Cron token (`x-authorization-token`, `/cron` route) | scheduler trigger | Only needed once a caller is configured; rotate with the external trigger. |
| Plaid / Razorpay / other integration keys | if enabled | Rotate in the provider console, update env, redeploy, test one call. |
| GitHub / Vercel access tokens, laptop `~/Backups/pth-crater` | CI, deploys, backups | Rotate PATs, review Vercel team members; keep backups encrypted at rest on disk. |

## Procedure

1. Announce a short window; take a backup (restore.md) if the secret protects data (APP_KEY, DB).
2. Create the new credential (never edit in place without a fallback).
3. Update Vercel env (Production) and local `.env`; redeploy.
4. Run the smoke test from deploy.md plus the feature-specific check in the table.
5. Revoke the old credential. Record date and who rotated (not the value) in the owner's secrets log.

## If a secret leaked

Treat as incident ([incident](incident.md)): rotate first, investigate second; scan git history and logs for the value; review the
audit log and provider access logs for use of the leaked credential.
