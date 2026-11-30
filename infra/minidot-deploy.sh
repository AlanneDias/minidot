#!/usr/bin/env bash
# minidot-deploy [ref]
#
# Publica uma ref do github.com/AlanneDias/minidot em /var/www/minidot.
# Sem argumento, reimplanta a branch atualmente publicada.
#   minidot-deploy                       # atualiza a ref atual
#   minidot-deploy main                  # troca para main (apos o merge do PR)
#   minidot-deploy feat/painel-clientes  # volta para a branch do PR
#
# Site estatico: nao ha build. O nginx so e recarregado se a config mudar.

set -euo pipefail

REPO=/var/www/minidot
LOG=/var/log/minidot-deploy.log

log() { echo "[$(date '+%F %T')] $*" | tee -a "$LOG"; }

[ "$(id -u)" -eq 0 ] || { echo "rode com sudo"; exit 1; }
[ -d "$REPO/.git" ] || { echo "$REPO nao e um repositorio git"; exit 1; }

ATUAL_REF=$(git -C "$REPO" rev-parse --abbrev-ref HEAD)
[ "$ATUAL_REF" = "HEAD" ] && ATUAL_REF=$(git -C "$REPO" config --get minidot.ref || echo main)
REF="${1:-$ATUAL_REF}"

ANTES=$(git -C "$REPO" rev-parse HEAD)
log "deploy iniciado | ref=$REF | commit atual=${ANTES:0:8}"

# avisa se houver edicao manual que sera descartada
if ! git -C "$REPO" diff --quiet || ! git -C "$REPO" diff --cached --quiet; then
    log "AVISO: ha alteracoes locais nao versionadas; serao descartadas"
    git -C "$REPO" status --porcelain | tee -a "$LOG"
    # Descarta de fato: sem isso o checkout abaixo aborta em vez de
    # sobrescrever, e o deploy falha justamente quando mais precisa rodar.
    # reset+clean nao tocam em arquivos ignorados (api/config.php sobrevive).
    git -C "$REPO" reset --hard HEAD >>"$LOG" 2>&1
    git -C "$REPO" clean -fd         >>"$LOG" 2>&1
fi

git -C "$REPO" fetch --depth 1 origin "$REF" 2>&1 | tee -a "$LOG"
DEPOIS=$(git -C "$REPO" rev-parse FETCH_HEAD)

if [ "$ANTES" = "$DEPOIS" ] && [ "$REF" = "$ATUAL_REF" ]; then
    log "nada novo: ja em ${ANTES:0:8}"
else
    git -C "$REPO" checkout -B "$REF" FETCH_HEAD 2>&1 | tee -a "$LOG"
    log "atualizado ${ANTES:0:8} -> ${DEPOIS:0:8}"
fi

git -C "$REPO" config minidot.ref "$REF"

# permissoes: nginx le como www-data
chown -R www-data:www-data "$REPO"
find "$REPO" -type d -exec chmod 755 {} +
find "$REPO" -type f -exec chmod 644 {} +

# O chmod 644 acima alcanca o config.php, que guarda a senha do banco e
# nao pode ficar legivel por qualquer usuario do sistema. Restaura 640.
if [ -f "$REPO/api/config.php" ]; then
    chmod 640 "$REPO/api/config.php"
    log "config.php restaurado para 640"
fi

# valida e recarrega
if nginx -t 2>>"$LOG"; then
    systemctl reload nginx
    log "nginx recarregado"
else
    log "ERRO: nginx -t falhou; nao recarreguei"
    exit 1
fi

# smoke test
CODE=$(curl -sSk -m 10 -o /dev/null -w '%{http_code}' -H 'Host: minidot.me' https://127.0.0.1/ || echo 000)
if [ "$CODE" = "200" ]; then
    log "smoke test OK (HTTP 200)"
else
    log "ERRO: smoke test retornou HTTP $CODE"
    exit 1
fi

log "deploy concluido | ref=$REF | commit=$(git -C "$REPO" rev-parse --short HEAD)"
