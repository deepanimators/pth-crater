# App updates come from the TUC Now marketplace (tucnow.in)

Status: implemented in source (platform, mobile, marketplace server). Not rebuilt/deployed by this task.

## Why
The stock Crater updater downloaded a ZIP from craterapp.com, unzipped it, copied files over the running code and ran
migrations from the archive. That is impossible on Vercel (read-only filesystem) and a remote-code-execution risk. TUC Book
updates are **deployments**; the marketplace *announces* them (version, notes, mandatory flag, signed package for self-hosters).

## Moving parts
| Where | What |
|---|---|
| Platform `VERSION` | Source of truth for the running version (`6.1.0`). `Crater\Support\Updates\AppVersion::current()`. |
| Platform `ReleaseService` | `GET {MARKETPLACE_URL}/api/v1/products/tuc-book/releases/latest?channel=stable&current=<v>&platform=<platform>` through the hardened `MarketplaceClient` (https only, no redirects, TLS verify, SSRF-safe, short timeouts). Never throws. |
| `GET /api/v1/check/update` (owner) | `{is_available, current, latest, version{…}, connected, marketplace_url, release_notes_url, in_place_enabled, message}`; messages: `update_available`, `up_to_date`, `connect_marketplace`, `marketplace_unreachable`. Never 500. |
| `GET /api/v1/app/version` (public) | `{version, product, platform, marketplace_url, in_place_updates}`. |
| `POST /api/v1/update/{download,unzip,copy,delete,migrate,finish}` | **410 `updates_are_deployed`** unless `UPDATES_ALLOW_IN_PLACE=true` **and** `APP_ENV=local`. |
| Settings → Update App | Says updates come from the TUC Now marketplace; shows current/latest version, release date, channel, sanitised release notes, *Mandatory* badge, PHP requirement check, rollout notice, "View release notes on tucnow.in", signed package link + SHA-256 for self-hosted installs. The old in-browser Download→Unzip→Copy→Migrate steps only appear when in-place updates are enabled. |
| Mobile (`mobile/`) | `GET {marketplaceUrl}/api/v1/products/tuc-book-mobile/releases/latest?platform=android|ios&current=<v>` (public metadata; config `extra.marketplaceUrl`, `extra.enforceAppVersion`). Mandatory → blocking update screen; optional → offered once per version with *Later*. Store link comes from the release (`store_url`). |
| Marketplace | `product_releases` table, public API, admin console (`/admin/releases`), public pages `/products/{slug}/changelog` and `/catalog/{slug}`. |

## Release API contract (marketplace)
`GET /api/v1/products/{slug}/releases/latest` — public; with `Authorization: Bearer tn_…` the response also carries a signed link.

```json
{
  "product": "tuc-book", "version": "6.1.0", "channel": "stable", "released_at": "2026-12-21T10:00:00.000Z",
  "changelog_markdown": "## …", "changelog_html": "<h2>…</h2>",
  "min_supported": "6.0.0", "requires": {"php": ">=8.1", "db": "postgres>=13"},
  "mandatory": false, "update_available": true,
  "download": {"url": "https://tucnow.in/api/v1/products/tuc-book/releases/6.1.0/download?i=…&exp=…&sig=…", "sha256": "…", "size": 12345678, "expires_at": "…"},
  "deploy_notes": "", "store_url": null, "store_urls": {}, "release_url": "https://tucnow.in/products/tuc-book/changelog#v6.1.0"
}
```
* The highest **semantic version** wins (not the newest date); drafts and yanked releases are never served.
* `mandatory` = flagged mandatory **or** `current < min_supported`.
* `download` is `null` for anonymous callers. The link is HMAC-signed, bound to the installation, version and expiry
  (`DOWNLOAD_LINK_TTL_SECONDS`, default 600) and redirects (302) to a presigned R2 URL (120 s) or the configured https URL.
  Tampering, expiry, a revoked installation or a yanked release → error.
* `GET /api/v1/products/{slug}/releases` is the public changelog (no download links).
* Errors use the common envelope `{error:{code,message,status,request_id}}`; unknown product / no release → 404 `not_found`.

## Platform environment
| Variable | Default | Purpose |
|---|---|---|
| `MARKETPLACE_URL` | `https://tucnow.in` | marketplace host (config `marketplace.url`, also served to the UI as `config.base_url`) |
| `PLATFORM_VERSION` | `1.0.0` | platform contract version sent as `platform` |
| `UPDATES_ALLOW_IN_PLACE` | `false` | local-development-only in-place updater (also requires `APP_ENV=local`) |

In-place updater safety (local only): the package URL and SHA-256 come from the marketplace (never from the browser), the
download must match its SHA-256, archive entries with `..`, absolute paths or backslashes are rejected, extraction happens in
a private temp dir under `storage/app`, `.env`, `storage/` and `bootstrap/cache` are never overwritten, and delete lists
cannot touch those paths.

## Marketplace server (TucNow-Marketplace)
* Migration `drizzle/0001_*.sql` (new table `product_releases`, new column `products.kind`: `module` | `application`).
  **Not applied** to any database by this task — run `npm run db:migrate` against the target database.
* Seed: applications `tuc-book`, `tuc-book-mobile` (published) and `tucdesk`, `omni-extractor`, `detiq-data-grabber` (draft);
  first releases 6.1.0 / 1.0.0 (published outside production, otherwise drafts; `SEED_PUBLISH_RELEASES=true` forces).
* Env: `R2_ACCOUNT_ID`, `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`, `R2_BUCKET` (private bucket for packages),
  `DOWNLOAD_LINK_TTL_SECONDS`.
* Admin → Releases: write notes with live markdown preview, upload the package straight to R2 (presigned PUT; SHA-256 is
  computed in the browser), set mandatory / min supported / requirements / store links, Publish, Yank (with reason).
  Publishing a package without a SHA-256 is refused.

## Tests
* Platform: `tests/Unit/Updates/ReleaseServiceTest.php` — 19 tests (semver incl. pre-release, changelog sanitising, https-only download,
  checksum hex, mandatory via `min_supported`, offline/garbage never throws, in-place guard).
* Marketplace: `tests/releases.test.ts` — 20 tests (semver table, markdown can't inject HTML, newest-semver selection, anonymous vs
  installation, signed-link expiry/tamper/yank, channels, mandatory logic, mobile `store_url`, public changelog, module catalogue
  excludes applications, R2 presign shape). Whole suite: 57 tests; `tsc`, `next lint`, `openapi:check` and `next build` pass.
* Mobile: `compareVersion` verified for semver cases; all touched files parse (`@babel/parser`); `scripts/i18n-check.py` reports all locales complete.

## Open items
1. Apply the marketplace migration and seed on the production marketplace database, then publish the real 6.1.0 release.
2. Decide the self-hosted package format (`TucBook/` root folder inside the zip is what the local updater expects).
3. iOS App Store id for `store_urls.ios` once the listing exists (`com.tucbook.app`).
4. Frontend rebuild required before the new Update App screen appears (source only here).
5. Other products (TucDesk, Omni Extractor, Detiq) already have draft product rows and use the same release API.
