#!/usr/bin/env bash
# EA-7 (A-02): boots a throwaway copy (SQLite, InfoDot sign-in off, mail to an array), seeds one company with a published form
# that carries every complex field, serves it and runs scripts/a11y/sweep.mjs: axe-core (WCAG 2.0-2.2 A/AA, moderate and above)
# over every page, desktop, tablet and phone, light and dark, then a keyboard smoke test and the embed check.
# CI and local use; it never touches .env (settings are exported). Needs vendor/, node_modules/ and public/build, and a Chrome
# (CHROME_BIN, /usr/bin/google-chrome or the macOS app).
set -euo pipefail
cd "$(dirname "$0")/../.."
WORK="$(mktemp -d)"; PORT="${A11Y_PORT:-8491}"; BASE="http://127.0.0.1:$PORT"
trap 'kill "${SERVER:-0}" 2>/dev/null || true; rm -rf "$WORK"' EXIT
[ -f public/build/manifest.json ] || { echo "run npm run build first" >&2; exit 1; }
: > "$WORK/a11y.sqlite"
export APP_ENV=local APP_DEBUG=false APP_URL="$BASE" APP_KEY="base64:$(head -c 32 /dev/urandom | base64)" DB_CONNECTION=sqlite DB_DATABASE="$WORK/a11y.sqlite"
export SESSION_DRIVER=file CACHE_STORE=file QUEUE_CONNECTION=sync MAIL_MAILER=array BROADCAST_CONNECTION=null DOTSSO_ENABLED=false ANTHROPIC_API_KEY='' LOG_CHANNEL=single LOG_LEVEL=warning
export PHP_CLI_SERVER_WORKERS=4
php artisan migrate --force -q
php artisan db:seed --class=A11ySeeder --force -q
php artisan serve --port="$PORT" > "$WORK/serve.log" 2>&1 &
SERVER=$!
for _ in $(seq 1 60); do curl -fs -o /dev/null "$BASE/up" && break; sleep 1; done
curl -fs -o /dev/null "$BASE/up" || { cat "$WORK/serve.log"; exit 1; }
node scripts/a11y/sweep.mjs --base "$BASE" --email test@example.com --password password --max "${A11Y_MAX:-60}" ${A11Y_JSON:+--json "$A11Y_JSON"} ${A11Y_SHOTS:+--shots "$A11Y_SHOTS"}
