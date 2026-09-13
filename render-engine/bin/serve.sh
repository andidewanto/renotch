#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PORT="${RENDER_PHP_PORT:-8088}"
HOST="${RENDER_BIND:-127.0.0.1}"

if ! grep -Eq '[[:space:]]render\.test([[:space:]]|$)' /etc/hosts; then
  echo "Adding render.test to /etc/hosts (sudo)..."
  echo '127.0.0.1 render.test' | sudo tee -a /etc/hosts >/dev/null
fi

if [[ ! -f "$ROOT/.env" ]]; then
  cp "$ROOT/.env.example" "$ROOT/.env"
  echo "Created $ROOT/.env from example (set OPENAI_API_KEY to call the image API)."
fi

php "$ROOT/bin/make-sample.php" >/dev/null

echo "Starting PHP built-in server on ${HOST}:${PORT}..."
php -S "${HOST}:${PORT}" -t "$ROOT/public" "$ROOT/public/router.php" &
PHP_PID=$!
trap 'kill "$PHP_PID" 2>/dev/null || true' EXIT

echo "Starting Caddy on http://render.test (port 80, sudo)..."
sudo caddy run --config "$ROOT/Caddyfile" --adapter caddyfile
