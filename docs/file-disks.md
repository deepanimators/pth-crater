# File disks (Settings → File Disk)

TUC Book can save PDFs, uploads and exports on a local disk or on a remote disk. Supported drivers:
Local, Amazon S3, DigitalOcean Spaces, Dropbox and **Cloudflare R2**.

## Cloudflare R2 — setup

1. **Create a bucket** — Cloudflare dashboard → *R2* → *Create bucket*. Keep it **private** (no public access).
2. **Create an API token** — *R2* → *Manage API tokens* → *Create API token* → permission **Object Read & Write**,
   scoped to that bucket. Copy the **Access Key ID** and **Secret Access Key** (the secret is shown only once).
3. **Find the Account ID** — *R2* → *Overview* (right-hand side). The S3 endpoint is
   `https://<ACCOUNT_ID>.r2.cloudflarestorage.com` (EU jurisdiction buckets use `<ACCOUNT_ID>.eu.r2.cloudflarestorage.com`).
   The endpoint never contains the bucket name.
4. In TUC Book: *Settings → File Disk → Add New Disk* → Driver **Cloudflare R2**, then fill in:

| Field | Value |
|---|---|
| Name | any label, e.g. `R2 files` |
| Account ID | optional; fills the endpoint for you |
| Endpoint | `https://<ACCOUNT_ID>.r2.cloudflarestorage.com` (required, https only) |
| Access Key ID / Secret Access Key | from the API token |
| Bucket | bucket name (3–63 lowercase letters, digits, dots, hyphens) |
| Region | `auto` (default) |
| Root / path prefix | optional folder inside the bucket, e.g. `files/` |
| Public URL / custom domain | optional. Leave empty to keep the bucket private (see below) |
| Use path-style endpoint | on (R2 default) |
| Is default | new PDFs are saved on this disk |

Saving runs a real round trip against the bucket (list, write, read back, delete a probe object under
`__crater_check/`, 10 s timeout) and reports the reason when it fails: invalid access key, bucket not found / no
permission, unreachable endpoint, or an endpoint that is not allowed.

### How files are served

* **Private bucket (recommended, public URL empty):** files are served by the app at `/storage/{path}`
  (`AppUrlGenerator` + the route in `routes/web.php`). The route refuses path tricks (`..`) and never serves the
  `backups/` or probe prefixes.
* **Public URL set:** media links point to that URL (R2 public bucket URL or a custom domain you configured in
  Cloudflare) and bypass the app.

### Environment-based default disk (no UI)

The platform-wide media disk is configured by environment variables, not by the File Disk screen:

```
MEDIA_DISK=s3                 # or r2 to use the R2_* variables below
AWS_KEY= / AWS_SECRET= / AWS_BUCKET= / AWS_REGION=auto / AWS_ENDPOINT=https://<ACCOUNT_ID>.r2.cloudflarestorage.com
AWS_USE_PATH_STYLE_ENDPOINT=true

# or, equivalent, the dedicated r2 disk (falls back to the AWS_* values when unset):
R2_ENDPOINT= R2_ACCESS_KEY_ID= R2_SECRET_ACCESS_KEY= R2_BUCKET= R2_REGION=auto R2_ROOT= R2_URL=
```

The in-app Backup page writes encrypted exports to `backups/` on this media disk. Disks added in the UI affect where
**generated PDFs** (*Save PDFs to Disk*) are stored.

## Security notes

* Credentials of every disk are **encrypted at rest** (Laravel `Crypt`, key = `APP_KEY`). Rows written before this
  change stay readable and are encrypted the next time they are saved; run
  `php artisan disks:encrypt-credentials` (dry run) / `--apply` to convert them all. Losing `APP_KEY` makes encrypted
  credentials unreadable.
* The API never returns secrets: `secret` and `token` come back as `********`. Sending the mask back on edit keeps the
  stored value. The audit log redacts `credentials`.
* **SSRF guard:** the endpoint must be `https://` on port 443, without user info, must not be `localhost`/`.local`/
  `.internal` or a private, link-local (169.254.x.x, cloud metadata), carrier-grade NAT or loopback address, and every
  address its name resolves to must be public. A hostname that cannot be resolved is refused. (DNS can change between
  the check and later use — keep R2 endpoints on `*.r2.cloudflarestorage.com`.)
* Use a token scoped to **one bucket** with Object Read & Write only, and rotate it from the Cloudflare dashboard if it
  leaks.
* Objects are private (`visibility = private`); do not turn on public access unless you want files world-readable.

## Tests

`tests/Unit/FileDiskR2Test.php` (phpunit; no database or network — AWS SDK mock handler): SSRF guard, encrypted
credentials and masking, R2 config normalisation, request validation and the bucket round trip with each failure
reason.
