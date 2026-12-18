#!/bin/bash
# Runs every test, E2ETest included, against a local otter-agents engine whose worker uses the
# scripted model of engine/tests/e2e_worker.py, so no model is called.
#
#   tests/e2e.sh <path to otter-agents>
#
# Needs `composer install` done here, the engine's venv (engine/.venv) and the tests' Postgres
# running (`docker compose up -d --wait` in engine/).
set -euo pipefail

repo=$(cd "$(dirname "$0")/.." && pwd)
engine=$(cd "${1:?usage: tests/e2e.sh <path to otter-agents>}/engine" && pwd)
port=18931
work=$(mktemp -d)

stop() {
    kill $(jobs -p) 2>/dev/null || true
    wait 2>/dev/null || true
    rm -rf "$work"
}
trap stop EXIT

mkdir -p "$work/sandboxes"
export DATABASE_URL=postgresql://otter:otter@127.0.0.1:55432/otter_agents PORT=$port PYTHONPATH=$engine \
    LONG_POLL_S=2 E2E_SLOW_S=3 E2E_CALLS_FILE=$work/calls.txt E2E_KEYS_FILE=$work/keys.txt \
    E2E_SANDBOX_DIR=$work/sandboxes ANTHROPIC_API_KEY=unused \
    ADMIN_TOKEN=$("$engine/.venv/bin/python" -c "import secrets; print(secrets.token_urlsafe(32))")

(cd "$engine" && exec .venv/bin/python -m otter_engine api > "$work/api.log" 2>&1) &
(cd "$engine" && exec .venv/bin/python tests/e2e_worker.py > "$work/worker.log" 2>&1) &

for _ in $(seq 40); do
    curl -sf "http://127.0.0.1:$port/healthz" > /dev/null && break
    sleep 0.5
done

admin() { curl -sf -X "$1" "http://127.0.0.1:$port/admin/v1$2" -H "Authorization: Bearer $ADMIN_TOKEN" "${@:3}"; }
admin PUT /tenants/php-e2e -H 'Content-Type: application/json' -d '{}' > /dev/null
key=$(admin POST /tenants/php-e2e/keys | "$engine/.venv/bin/python" -c "import json, sys; print(json.load(sys.stdin)['key'])")

docker run --rm --network host -u "$(id -u):$(id -g)" -v "$repo":/app -w /app \
    -e OTTER_AGENTS_E2E_URL=http://127.0.0.1:$port -e OTTER_AGENTS_E2E_KEY="$key" \
    php:8.3-cli php vendor/bin/phpunit
