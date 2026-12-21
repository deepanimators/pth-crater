# Testing module licensing with a DUMMY key (no real marketplace needed)

Everything here uses a **throwaway RSA key pair** and a **dummy install token**. They unlock nothing in production unless you
deliberately switch them on there, and they never replace the real tucnow.in public key.

> Portmytech (company 1) and TUC Now Solutions (company 2) are **grandfathered**: every module is always open for them, so
> they can't show the locked/licensed states. To see those states use a third company (`company 3`) or a local database.

## What was set up (already done in your local `.env`, which is git-ignored)

| `.env` line | Purpose |
|---|---|
| `MARKETPLACE_TEST_MODE=true` | switches the test machinery on |
| `MARKETPLACE_ALLOW_TEST_KEYS_IN_PRODUCTION=false` | extra lock: while `APP_ENV=production` test licences are refused unless this is `true` |
| `MARKETPLACE_TEST_PRIVATE_KEY_PATH=/Users/deepak/Backups/misc/modules-test-keys/tucnow-test-1.private.pem` | signing key (outside the repo, `chmod 600`) |
| `MARKETPLACE_TEST_INSTALL_TOKEN=tnk_test_5887…5a25` | the dummy API / install token (the full value is in `dummy-install-token.txt` next to the keys) |
| `MARKETPLACE_PUBLIC_KEYS='{"tucnow-test-1":{"alg":"RS256","pem":"-----BEGIN PUBLIC KEY-----\n…"}}'` | verification key for kid `tucnow-test-1` (added next to — not instead of — the real key slot `MARKETPLACE_PUBLIC_KEY`) |

How the safety works: a key whose kid starts with `tucnow-test` is dropped from `config('marketplace.keys')` unless
`MARKETPLACE_TEST_MODE=true` **and** (`APP_ENV` is not `production` **or** `MARKETPLACE_ALLOW_TEST_KEYS_IN_PRODUCTION=true`).
`LicenseVerifier` also refuses test kids on its own (`test_key_disabled`) — two independent guards.
Your local `.env` has `APP_ENV=production` and points at the production Neon database, so **right now test licences are refused
and `--store` is refused too**. That is intentional. Use one of the setups below.

## Setup A — fully local (recommended)

1. A throwaway database (local Postgres, or the Neon **test branch**; never production):
   ```bash
   export APP_ENV=local DB_HOST=127.0.0.1 DB_PORT=5432 DB_DATABASE=tucbook_test DB_USERNAME=postgres DB_PASSWORD=secret
   php artisan migrate --force          # creates the schema incl. module_licenses / company_modules / licence_events
   ```
   (Environment variables on the command line override `.env`, so the production values are not used.)
2. Make sure a company 3 exists (create a third company in the app, or `php artisan tinker` →
   `Crater\Models\Company::create(['name'=>'Test Co','slug'=>'test-co','owner_id'=>1]);`).
3. **Dry run** — prints what would be minted and verifies it with the platform's verifier:
   ```bash
   php artisan modules:test-licence --company=3 --modules=accounting,banking
   ```
4. **Store it** (enables licensing for company 3 only):
   ```bash
   php artisan modules:test-licence --company=3 --modules=accounting,banking --store
   php artisan modules:status
   ```
   Licensed is not the same as enabled: the company owner switches the module on in **Settings → Modules → Enable**
   (or `Crater\Models\CompanyModule::updateOrCreate(['company_id'=>3,'slug'=>'accounting'],['enabled'=>true])`).

Options: `--modules=all|slug,slug`, `--days=30`, `--plan=pro`, `--grace-days=14`, `--show` (print the whole JWT),
`--status=active|trial|grace|expired|suspended`, `--revoke`.

| `--status` | What the platform does |
|---|---|
| `active` / `trial` | full function (trial shows `trial`) |
| `grace` | expired 2 days ago → still fully works, `X-Module-Grace-Until` banner header |
| `expired` | past the grace window → **read-only**: reads 200, writes `402 module_read_only` |
| `suspended` | `402 module_not_licensed` (`reason: suspended`) |

## Setup B — dummy marketplace + the real "Connect" screen

Terminal 1 (a stand-in for tucnow.in on 127.0.0.1):
```bash
APP_ENV=local php artisan modules:test-marketplace --port=8899 --modules=none      # nothing granted yet
#   other options: --modules=accounting,banking | all   --status=trial|expired|suspended   --days=30
```
Terminal 2 (the app):
```bash
APP_ENV=local MARKETPLACE_URL=http://127.0.0.1:8899 MARKETPLACE_ALLOW_INSECURE=true php artisan serve
```
Then in the browser (as the owner of a company that is **not** 1 or 2): **Settings → Modules → Connect your installation**,
paste the dummy token (`MARKETPLACE_TEST_INSTALL_TOKEN`, or any `tnk_test_…` value if you didn't pin it) → Save.
The dummy marketplace answers `ping`, `register`, `modules` (5 modules), `entitlements` (licence signed with the test key),
`checkout` and `checkout/{id}`. With `--modules=none` open a module, press **Buy** → the dummy checkout page opens →
click **Mark as paid** → back in the app press **Refresh** → the module is licensed; enable it for the company.

## What the app returns

Not licensed (`402`):
```json
{"error":"module_not_licensed","module":"accounting","reason":"not_entitled","message":"…","buy_url":"https://tucnow.in/catalog/accounting?installation=…","manage_url":"/admin/modules/accounting"}
```
Licensed but switched off for the company (`403`): `{"error":"module_disabled","module":"accounting", …}`
Expired / read-only writes (`402`): `{"error":"module_read_only", …}`. Grace period: reads/writes work and the response carries `X-Module-Grace-Until`.

## Testing on the LIVE site (only if you really want to)

Because production refuses test keys by default you must set **both** on Vercel yourself (I did not touch Vercel):
`MARKETPLACE_TEST_MODE=true` and `MARKETPLACE_ALLOW_TEST_KEYS_IN_PRODUCTION=true`, plus `MARKETPLACE_PUBLIC_KEYS` with the test public key,
redeploy, then mint with `php artisan modules:test-licence --company=<id> --store --force-production --i-know --allow-remote-db`
(this writes to the database that `.env` points at). **Remove all three variables and run `--revoke` when finished.** While the test key
is trusted, anyone holding the private test key could mint licences for that installation — keep the key file private.

## Removing the test keys

1. `php artisan modules:test-licence --revoke` (on each database you stored to) and, if connected, Settings → Modules → Disconnect.
2. Delete the block `# --- TUC Book module TESTING …` (the five `MARKETPLACE_TEST_*` / `MARKETPLACE_PUBLIC_KEYS` / `…ALLOW_TEST_KEYS…` lines) from `.env` and from Vercel if you ever added them.
3. `rm -rf ~/Backups/misc/modules-test-keys`.
4. Optional: generate a fresh pair any time with
   `openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:3072 -out tucnow-test-1.private.pem && openssl pkey -in tucnow-test-1.private.pem -pubout -out tucnow-test-1.public.pem`
   and put the new public key into `MARKETPLACE_PUBLIC_KEYS`.

## Tests

`tests/Unit/Modules/TestLicenceTest.php` (12 tests, sqlite in memory, no network) covers: key gating by environment, test kid rejected when disabled while the
real kid is unaffected, dry-run stores nothing, a verifiable licence for company 3 only, revoke, grace/expired/trial/suspended behaviour
(incl. the 402 responses), increasing `ver`, refusal in production, and the dummy marketplace (token check, catalogue, entitlements, checkout flow, connect through the real client).
Run with `vendor/bin/phpunit tests/Unit/Modules`.
