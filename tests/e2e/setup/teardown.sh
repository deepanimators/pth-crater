#!/usr/bin/env bash
# Stop the throwaway E2E Postgres (data stays in ~/.cache/tucbook-e2e; pass --wipe to delete it).
E2E_HOME="${E2E_HOME:-$HOME/.cache/tucbook-e2e}"
pg_ctl -D "$E2E_HOME/pgdata" stop 2>/dev/null || true
[ "${1:-}" = "--wipe" ] && rm -rf "$E2E_HOME" && echo wiped
exit 0
