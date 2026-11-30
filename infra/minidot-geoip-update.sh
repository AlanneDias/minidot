#!/usr/bin/env bash
# Atualiza a base DB-IP Lite City. Valida antes de substituir: base
# corrompida silenciaria o GeoIP sem ninguem notar.
set -euo pipefail
DEST=/var/lib/geoip/dbip-city-lite.mmdb
TMP=$(mktemp -d); trap 'rm -rf "$TMP"' EXIT
MES=$(date +%Y-%m)

curl -sSfL -m 600 -o "$TMP/db.gz" \
  "https://download.db-ip.com/free/dbip-city-lite-$MES.mmdb.gz"
gunzip -f "$TMP/db.gz"

# Sanidade: precisa resolver um IP conhecido.
if ! mmdblookup --file "$TMP/db" --ip 8.8.8.8 country iso_code 2>/dev/null | grep -q '"US"'; then
    echo "base nova nao passou na validacao; mantendo a atual" >&2
    exit 1
fi

install -o root -g root -m 644 "$TMP/db" "$DEST"
nginx -t && systemctl reload nginx
echo "base GeoIP atualizada: $(date -I)"
