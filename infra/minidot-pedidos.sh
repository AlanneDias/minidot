#!/usr/bin/env bash
# minidot-pedidos — executa os pedidos de publicacao feitos pela tela de admin.
#
# Roda como root, pelo cron, a cada minuto. O PHP (www-data) so grava o
# arquivo de pedido; quem tem privilegio e este script. Por isso ele mora em
# /usr/local/bin, de dono root: se fosse executado direto do /var/www, que e
# gravavel pelo www-data, qualquer falha no PHP viraria root.
#
# A ref publicada e fixa (main). O conteudo do arquivo de pedido e ignorado
# de proposito: nada que veio do navegador decide o que vai ao ar.

set -euo pipefail

FILA=/var/lib/minidot/pedidos
PEDIDO=$FILA/deploy
STATUS=/var/lib/minidot/deploy-status.json
REF=main

[ "$(id -u)" -eq 0 ] || { echo "rode como root"; exit 1; }
[ -f "$PEDIDO" ] || exit 0

# Um clique durante uma publicacao em andamento nao dispara outra em paralelo.
exec 9>/run/minidot-pedidos.lock
flock -n 9 || exit 0

# Remove antes de executar: se o deploy travar, o proximo minuto nao
# repete o mesmo pedido em loop.
rm -f "$PEDIDO"

INICIO=$(date -u '+%F %T')
SAIDA=$(mktemp); trap 'rm -f "$SAIDA"' EXIT
if /usr/local/bin/minidot-deploy "$REF" >"$SAIDA" 2>&1; then OK=true; else OK=false; fi
FIM=$(date -u '+%F %T')
COMMIT=$(git -C /var/www/minidot rev-parse --short=8 HEAD 2>/dev/null || echo "")

# JSON montado pelo python para escapar a saida do deploy corretamente.
TMP=$(mktemp "$STATUS.XXXX")
python3 - "$INICIO" "$FIM" "$OK" "$REF" "$COMMIT" "$SAIDA" >"$TMP" <<'PY'
import json, sys
inicio, fim, ok, ref, commit, saida = sys.argv[1:7]
with open(saida, encoding="utf-8", errors="replace") as f:
    linhas = f.read().splitlines()[-40:]
print(json.dumps({"inicio": inicio, "fim": fim, "ok": ok == "true", "ref": ref,
                  "commit": commit, "saida": "\n".join(linhas)}, ensure_ascii=False))
PY
chmod 644 "$TMP"
mv -f "$TMP" "$STATUS"
