#!/usr/bin/env bash
# Smoke test of a deployed MediMind through the web app's own origin (the Vercel proxy), as a browser would:
#   scripts/smoke-live.sh https://<your-app>.vercel.app
#
# 1. waits for /api/health (up to ~3 minutes: Render free instances sleep),
# 2. signs in as each demo role through POST /api/auth/demo-login (session cookie + CSRF, no password),
# 3. calls one read endpoint per role.
# Needs: bash, curl, python3 (only to read JSON). Requires DEMO_MODE=true on the API.
set -euo pipefail

FRONTEND_URL="${1:-${FRONTEND_URL:-}}"
[ -n "$FRONTEND_URL" ] || { echo "usage: $0 <FRONTEND_URL>" >&2; exit 2; }
FRONTEND_URL="${FRONTEND_URL%/}"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
pass=0
fail=0

json() { python3 -c "import json,sys; d=json.load(sys.stdin); print(eval('d'+sys.argv[1]))" "$1"; }
ok()   { echo "  ok   $*"; pass=$((pass + 1)); }
bad()  { echo "  FAIL $*"; fail=$((fail + 1)); }

echo "== health: $FRONTEND_URL/api/health"
healthy=0
for i in $(seq 1 36); do
    body="$(curl -s -m 60 "$FRONTEND_URL/api/health" || true)"
    if [ "$(printf '%s' "$body" | json "['database']" 2>/dev/null || true)" = "ok" ]; then
        healthy=1
        echo "  $body"
        break
    fi
    echo "  waiting for the clinic server to wake up ($i/36)..."
    sleep 5
done
[ "$healthy" -eq 1 ] && ok "API and database are up" || { bad "API never became healthy"; exit 1; }

xsrf() { python3 - "$1" <<'PY'
import sys, urllib.parse
for line in open(sys.argv[1]):
    parts = line.rstrip("\n").split("\t")
    if len(parts) >= 7 and parts[5] == "XSRF-TOKEN":
        print(urllib.parse.unquote(parts[6]))
PY
}

# role, label, read endpoint (path under /api), JSON check
check_role() {
    local role="$1" read_path="$2"
    local jar="$WORK/$role.cookies"
    echo "== $role"
    curl -s -m 60 -c "$jar" -b "$jar" -o /dev/null "$FRONTEND_URL/sanctum/csrf-cookie"
    local token; token="$(xsrf "$jar")"
    [ -n "$token" ] || { bad "$role: no XSRF-TOKEN cookie from /sanctum/csrf-cookie"; return; }

    local code
    code="$(curl -s -m 60 -c "$jar" -b "$jar" -o "$WORK/$role.login" -w '%{http_code}' \
        -H 'Accept: application/json' -H 'Content-Type: application/json' -H "X-XSRF-TOKEN: $token" \
        -H 'X-Requested-With: XMLHttpRequest' -X POST --data "{\"role\":\"$role\"}" "$FRONTEND_URL/api/auth/demo-login")"
    if [ "$code" != "200" ]; then bad "$role: demo-login answered $code: $(head -c 200 "$WORK/$role.login")"; return; fi
    if grep -q access_token "$WORK/$role.login"; then bad "$role: got a bearer token instead of a session cookie (check SANCTUM_STATEFUL_DOMAINS)"; return; fi
    ok "$role: signed in with a session cookie ($(json "['user']['name']" < "$WORK/$role.login"))"

    code="$(curl -s -m 60 -b "$jar" -o "$WORK/$role.read" -w '%{http_code}' -H 'Accept: application/json' \
        -H 'X-Requested-With: XMLHttpRequest' "$FRONTEND_URL/api/$read_path")"
    [ "$code" = "200" ] && ok "$role: GET /api/$read_path" || bad "$role: GET /api/$read_path answered $code: $(head -c 200 "$WORK/$role.read")"
}

check_role reception "patients"
check_role junior    "doctors?level=senior"
check_role senior    "encounters"
check_role admin     "admin/audit-logs?per_page=5"

echo "== $pass passed, $fail failed"
[ "$fail" -eq 0 ]
