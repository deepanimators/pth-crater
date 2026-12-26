#!/usr/bin/env bash
# Prepare isolated E2E database: throwaway local Postgres cluster (never Neon/prod). Idempotent.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"; ROOT="$(cd "$HERE/../../.." && pwd)"
E2E_HOME="${E2E_HOME:-$HOME/.cache/tucbook-e2e}"; PGDATA="$E2E_HOME/pgdata"; PGPORT="${E2E_PG_PORT:-54329}"; SOCK=/tmp/e2epg
mkdir -p "$E2E_HOME" "$SOCK"
if [ ! -d "$PGDATA" ]; then initdb -D "$PGDATA" -U e2e --auth=trust >/dev/null; fi
pg_isready -h 127.0.0.1 -p "$PGPORT" >/dev/null 2>&1 || { pg_ctl -D "$PGDATA" -o "-p $PGPORT -k $SOCK -c listen_addresses=127.0.0.1" -l "$E2E_HOME/pg.log" start >/dev/null; sleep 2; }
psql -h 127.0.0.1 -p "$PGPORT" -U e2e -d postgres -tc "select 1 from pg_database where datname='tucbook_e2e'" | grep -q 1 || createdb -h 127.0.0.1 -p "$PGPORT" -U e2e tucbook_e2e
. "$HERE/env.sh"
cd "$ROOT"
touch storage/app/database_created  # install marker (gitignored); enables menu registration in AppServiceProvider
php -d error_reporting=0 artisan migrate:fresh --force >/dev/null
php -d error_reporting=0 artisan db:seed --force >/dev/null
php -d error_reporting=0 "$HERE/seed.php"
php -d error_reporting=0 "$HERE/seed-hub.php"
