#!/bin/bash
# Saves the Cloudflare tunnel token into deploy/.env without showing it on screen.
# Paste either the bare token or the whole install command copied from the Cloudflare dashboard.
set -euo pipefail
cd "$(dirname "$0")"
[ -f .env ] || { echo "Run ./setup-server.sh first."; exit 1; }
read -rsp "Paste the tunnel token or install command, then press Enter: " pasted; echo
token=$(printf '%s' "$pasted" | grep -oE 'eyJ[A-Za-z0-9_=-]+(\.[A-Za-z0-9_=-]+)*' | head -1 || true)
[ -n "$token" ] || { echo "No tunnel token found in what was pasted. Nothing changed."; exit 1; }
tmp=$(mktemp .env.XXXX); chmod 600 "$tmp"
grep -v '^TUNNEL_TOKEN=' .env > "$tmp"; echo "TUNNEL_TOKEN=$token" >> "$tmp"; mv "$tmp" .env
echo "Saved (token length ${#token}). Start the tunnel with: docker compose --profile tunnel up -d tunnel"
