#!/usr/bin/env bash
#
# Teste de isolamento entre clientes.
#
# POR QUE ISTO EXISTE: no Supabase/Postgres o isolamento era garantido pelo
# banco (Row Level Security) -- uma consulta sem permissao nao retornava
# linhas. O MySQL nao tem RLS, entao a garantia passou a ser codigo PHP
# (api/lib/authz.php). Estes testes sao a verificacao dessa garantia.
#
# RODE SEMPRE que adicionar ou alterar uma rota que leia clients, sites,
# site_events ou client_members. Qualquer FALHOU aqui e vazamento de dado
# entre clientes.
#
# Uso (no servidor, com sudo para criar/remover o cenario de teste):
#     sudo bash tests/isolamento.sh
#
# Cria um cliente e usuarios com prefixo "zz-"/"ZZ " e os remove no final.

set -uo pipefail

BASE="${BASE:-https://127.0.0.1}"
HOST="${HOST:-minidot.me}"
CURL=(curl -sSk -m 15 -H "Host:$HOST")
HOJE=$(TZ=America/Sao_Paulo date +%F)
SENHA='senhaTeste123'

PASS=0
FAIL=0

ok() {
    local nome="$1" obtido="$2" esperado="$3"
    if [ "$obtido" = "$esperado" ]; then
        printf '  PASSOU  %-34s (%s)\n' "$nome" "$obtido"
        PASS=$((PASS + 1))
    else
        printf '  FALHOU  %-34s esperado %s, obtido %s\n' "$nome" "$esperado" "$obtido"
        FAIL=$((FAIL + 1))
    fi
}

code() { "${CURL[@]}" -o /dev/null -w '%{http_code}' "$@"; }

limpar() {
    mysql minidot -e "
        DELETE FROM users   WHERE email LIKE 'zz-%@teste.local';
        DELETE FROM clients WHERE name = 'ZZ Cliente Teste B';" 2>/dev/null
}
trap limpar EXIT

# ---------------------------------------------------------------- cenario

echo '=== cenario: cliente B, usuario vinculado a B, usuario sem vinculo ==='
limpar
HASH=$(php -r 'echo password_hash($argv[1], PASSWORD_DEFAULT);' "$SENHA")

mysql minidot -e "
SET @cb = UUID(); SET @sb = UUID();
INSERT INTO clients (id, name) VALUES (@cb, 'ZZ Cliente Teste B');
INSERT INTO sites (id, client_id, name, url, allowed_hosts, plan, status, tracking_key)
VALUES (@sb, @cb, 'Site do B', 'https://b.exemplo.com/',
        JSON_ARRAY('b.exemplo.com'), 'basic', 'active', 'zzteste0000000000000000');

SET @ub = UUID(); SET @us = UUID();
INSERT INTO users (id, email, password_hash, email_confirmed_at)
VALUES (@ub, 'zz-b@teste.local',   '$HASH', UTC_TIMESTAMP(6)),
       (@us, 'zz-sem@teste.local', '$HASH', UTC_TIMESTAMP(6));
INSERT INTO client_members (client_id, user_id) VALUES (@cb, @ub);"

SITE_B=$(mysql -N -B minidot -e "SELECT id FROM sites WHERE tracking_key = 'zzteste0000000000000000';")
SITE_OUTRO=$(mysql -N -B minidot -e "
    SELECT id FROM sites WHERE tracking_key <> 'zzteste0000000000000000' LIMIT 1;")

if [ -z "$SITE_OUTRO" ]; then
    echo '  AVISO: existe apenas o site de teste; o teste de acesso cruzado'
    echo '         precisa de pelo menos um outro site cadastrado. Abortando.'
    exit 1
fi
echo "  site do B:    $SITE_B"
echo "  site alheio:  $SITE_OUTRO"

login() {
    "${CURL[@]}" -c "$2" -o /dev/null -X POST \
        -H 'Content-Type: application/json' -H "Origin: https://$HOST" \
        -d "{\"email\":\"$1\",\"password\":\"$SENHA\"}" "$BASE/api/auth/login"
}

# ------------------------------------------- 1) acesso cruzado entre clientes

echo
echo '=== 1) usuario de um cliente tentando dados de outro ==='
login 'zz-b@teste.local' /tmp/zz-ck-b
ok 'metrics de OUTRO cliente' \
   "$(code "$BASE/api/metrics?site=$SITE_OUTRO&from=$HOJE&to=$HOJE" -b /tmp/zz-ck-b)" 403
ok 'metrics do PROPRIO site' \
   "$(code "$BASE/api/metrics?site=$SITE_B&from=$HOJE&to=$HOJE" -b /tmp/zz-ck-b)" 200
ok 'admin/overview sem ser admin' \
   "$(code "$BASE/api/admin/overview?from=$HOJE&to=$HOJE" -b /tmp/zz-ck-b)" 403
ok 'admin/members sem ser admin' \
   "$(code -b /tmp/zz-ck-b -X POST -H 'Content-Type: application/json' \
        -H "Origin: https://$HOST" -d '{"client_id":"x","email":"y@z.com"}' \
        "$BASE/api/admin/members")" 403

SITES_B=$("${CURL[@]}" -b /tmp/zz-ck-b "$BASE/api/sites")
ok 'sites lista so o proprio' \
   "$(printf '%s' "$SITES_B" | grep -c 'Site do B')" 1
ok 'sites nao vaza outro cliente' \
   "$(printf '%s' "$SITES_B" | grep -c "$SITE_OUTRO")" 0

# ------------------------------------------------- 2) usuario sem vinculo

echo
echo '=== 2) conta criada mas ainda sem vinculo ==='
login 'zz-sem@teste.local' /tmp/zz-ck-s
ok 'sites vem vazio' \
   "$("${CURL[@]}" -b /tmp/zz-ck-s "$BASE/api/sites")" '{"sites":[]}'
ok 'metrics de qualquer site' \
   "$(code "$BASE/api/metrics?site=$SITE_OUTRO&from=$HOJE&to=$HOJE" -b /tmp/zz-ck-s)" 403

# ----------------------------------------------------------- 3) sem sessao

echo
echo '=== 3) sem sessao ==='
ok 'sites'          "$(code "$BASE/api/sites")" 401
ok 'metrics'        "$(code "$BASE/api/metrics?site=$SITE_B&from=$HOJE&to=$HOJE")" 401
ok 'admin/overview' "$(code "$BASE/api/admin/overview?from=$HOJE&to=$HOJE")" 401

# ------------------------------------------------ 4) validacao de parametros

echo
echo '=== 4) validacao de parametros ==='
ok 'periodo invertido' \
   "$(code "$BASE/api/metrics?site=$SITE_B&from=2026-12-31&to=2026-01-01" -b /tmp/zz-ck-b)" 400
ok 'periodo acima de 366 dias' \
   "$(code "$BASE/api/metrics?site=$SITE_B&from=2020-01-01&to=2026-01-01" -b /tmp/zz-ck-b)" 400
ok 'site_id inexistente' \
   "$(code "$BASE/api/metrics?site=nao-existe&from=$HOJE&to=$HOJE" -b /tmp/zz-ck-b)" 403

# -------------------------------------------------- 5) revogacao de sessao

echo
echo '=== 5) sessao revogada no logout ==='
"${CURL[@]}" -b /tmp/zz-ck-b -o /dev/null -X POST -H "Origin: https://$HOST" "$BASE/api/auth/logout"
ok 'sites apos logout' "$(code "$BASE/api/sites" -b /tmp/zz-ck-b)" 401

# ------------------------------------------------ 6) codigo nao e servido

echo
echo '=== 6) codigo e configuracao nao podem ser servidos ==='
for p in /api/config.php /api/config.sample.php /api/lib/db.php /api/lib/authz.php \
         /sql/001_schema.sql /docs/painel-mysql.md /.env.example /.gitignore; do
    ok "$p" "$(code "$BASE$p")" 404
done

# -------------------------------------------------------- 7) coleta por site

echo
echo '=== 7) coleta respeita allowed_hosts do site ==='
track() {
    code -X POST -H 'Content-Type: application/json' -H "Origin: $1" \
        -d "{\"key\":\"zzteste0000000000000000\",\"type\":\"pageview\",\"visitor\":\"$2\"}" \
        "$BASE/api/track"
}
ok 'origem autorizada'     "$(track 'https://b.exemplo.com' 'zz-visitante-ok-1')" 204
ok 'origem nao autorizada' "$(track 'https://invasor.exemplo' 'zz-visitante-mau-1')" 204
ok 'chave inexistente'     "$(track 'https://b.exemplo.com' 'zz-visitante-ok-2')" 204

GRAVADOS=$(mysql -N -B minidot -e "
    SELECT COUNT(*) FROM site_events WHERE visitor = 'zz-visitante-mau-1';")
ok 'evento de origem nao autorizada nao gravou' "$GRAVADOS" 0

rm -f /tmp/zz-ck-b /tmp/zz-ck-s

echo
echo '============================================'
printf '  PASSOU: %d    FALHOU: %d\n' "$PASS" "$FAIL"
echo '============================================'
[ "$FAIL" -eq 0 ]
