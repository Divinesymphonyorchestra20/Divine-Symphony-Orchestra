#!/bin/bash
# Creates deploy/.env with fresh random secrets (once). Existing values are never overwritten.
# Usage: ./setup-server.sh staging.dsorchestra.org
set -euo pipefail
cd "$(dirname "$0")"
host="${1:?give the public hostname, e.g. staging.dsorchestra.org}"
if [ -f .env ]; then echo ".env already exists; leaving it unchanged."; exit 0; fi
rand() { openssl rand -base64 48 | tr -dc 'A-Za-z0-9' | head -c "${1:-40}"; }
umask 077
cat > .env <<ENV
# Generated $(date -u +%Y-%m-%dT%H:%MZ). Keep private; back it up somewhere safe.
DSO_HOSTNAME=${host}
APP_KEY=base64:$(openssl rand -base64 32)
MYSQL_ROOT_PASSWORD=$(rand 40)
DB_MIGRATION_PASSWORD=$(rand 40)
DB_PASSWORD=$(rand 40)
DSO_PROXY_SECRET=$(rand 64)
DSO_FINGERPRINT_PEPPER=$(rand 64)
DSO_OWNER_EMAIL=
DSO_OWNER_SETUP_TOKEN=
# From Cloudflare Zero Trust → Networks → Tunnels → the DSO tunnel → install command.
TUNNEL_TOKEN=
ENV
echo "Created $(pwd)/.env (readable only by $(whoami))."
