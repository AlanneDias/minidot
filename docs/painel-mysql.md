# Painel de clientes — MySQL

Área em `https://minidot.me/painel/` onde cada cliente vê as métricas e os dados do plano do próprio site, e a equipe Minidot vê todos.

Substitui a implementação anterior em Supabase. Tudo roda em servidor próprio: **MySQL 8.4 + PHP 8.5**, sem serviço de terceiros.

---

## Arquitetura

```
Internet ──TLS Let's Encrypt──▶ 20.20.20.245 (nginx, borda)
                                      │ proxy TLS verificado
                                      ▼
                                20.20.20.155 (nginx + PHP-FPM + MySQL)
                                  /            \
                      site estático            /api/  →  api/index.php  →  MySQL
```

```
site do cliente ──(assets/track.js)──▶ POST /api/track    ──▶ site_events
painel/         ──(cookie de sessão)─▶ GET  /api/metrics  ──▶ agregados
```

O painel não carrega SDK nem chave de API: o navegador só conhece `/api`, e a sessão é um cookie `HttpOnly`. Antes, a chave publicável do Supabase ia para o HTML de toda página.

---

## O que mudou em relação ao Postgres

| Recurso original | Aqui |
|---|---|
| `uuid` / `gen_random_uuid()` | `CHAR(36)`, gerado em PHP (`uuid4()`) |
| `timestamptz` | `DATETIME(6)` em **UTC**, default `UTC_TIMESTAMP(6)` |
| `text[]` (`allowed_hosts`) | `JSON` (array de strings) |
| `jsonb` de retorno | montado em PHP |
| `at time zone 'America/Sao_Paulo'` | `CONVERT_TZ(..., '+00:00', '-03:00')` |
| `generate_series` | laço em PHP (`daily_series`) |
| `auth.users` (GoTrue) | tabela `users` + `sessions` + `user_tokens` |
| **Row Level Security** | **`api/lib/authz.php`** — ver o aviso abaixo |

### ⚠️ O ponto mais importante: não existe RLS

No Postgres, uma consulta sem permissão simplesmente **não retornava linhas** — a garantia era do banco. O MySQL não tem Row Level Security, então o isolamento entre clientes passou a ser **código de aplicação**, em `api/lib/authz.php`:

- `is_admin()` ← `public.is_minidot_admin()`
- `can_view_client()` ← `public.can_view_client()`
- `can_view_site()` ← `public.can_view_site()`

**Consequência prática:** toda leitura de dado de cliente tem de passar por uma dessas funções. Esquecer uma checagem em uma rota nova vaza dado de outro cliente — falha que o RLS impedia por construção. É por isso que existe `sql/900_teste_isolamento.sql` e o roteiro de teste mais abaixo: rode-os ao adicionar qualquer rota que leia `clients`, `sites`, `site_events` ou `client_members`.

### Sobre o fuso fixo `-03:00`

As tabelas de fuso do MySQL não estão carregadas nesta instalação, e `CONVERT_TZ` com nome de zona retornaria `NULL`. O offset fixo é correto porque o Brasil não adota horário de verão desde 2019. Se isso mudar, carregue as tabelas e troque a constante:

```bash
mysql_tzinfo_to_sql /usr/share/zoneinfo | sudo mysql mysql
# depois, em api/lib/metrics.php: TZ_OFFSET → 'America/Sao_Paulo'
```

---

## Schema

`sql/001_schema.sql` — 8 tabelas:

| Tabela | Papel |
|---|---|
| `users` | contas (e-mail, hash bcrypt, confirmação) |
| `sessions` | token opaco de 64 hex → cookie `HttpOnly` |
| `user_tokens` | tokens de confirmação e de troca de senha, com expiração |
| `minidot_admins` | **quem é administrador** — no banco, nunca no front |
| `clients` | cliente (marca/pessoa) |
| `client_members` | vínculo usuário ↔ cliente (é isso que dá acesso) |
| `sites` | site, plano, cobrança, status, datas, `tracking_key` |
| `site_events` | `pageview` e `click`, sem dado pessoal |

Preservados do original: 6 constraints `CHECK` (tamanho de nome, `url` começando por `http`, `allowed_hosts` sendo array, tamanho de `visitor`, e a regra de que `target` existe exatamente quando `type = 'click'`) e 7 chaves estrangeiras com `ON DELETE CASCADE`.

### Aplicar

```bash
sudo mysql < sql/001_schema.sql          # idempotente (CREATE ... IF NOT EXISTS)
sudo mysql < sql/002_seed_thiagoramos.sql  # primeiro cliente, roda uma vez
```

---

## API

Base `/api`. Sempre JSON. Erros em `{"error":{"code","message"}}`.

| Rota | Acesso | Equivale a |
|---|---|---|
| `POST /auth/register` | público | `auth.signUp` |
| `POST /auth/login` | público | `auth.signInWithPassword` |
| `POST /auth/logout` | sessão | `auth.signOut` |
| `GET /auth/session` | público | `auth.getSession` + `is_minidot_admin()` |
| `POST /auth/confirm` | token | link de confirmação |
| `POST /auth/reset-request` | público | `resetPasswordForEmail` |
| `POST /auth/reset` | token | `auth.updateUser` |
| `POST /track` | público | `track_event()` |
| `GET /sites` | sessão | `from('sites')` sob RLS |
| `GET /metrics?site=&from=&to=` | sessão + `can_view_site` | `site_metrics()` |
| `GET /admin/overview?from=&to=` | admin | `admin_overview()` |
| `POST /admin/members` | admin | `admin_add_member()` |

`GET /auth/session` já devolve `is_admin`, então o painel faz **uma** requisição onde antes fazia duas.

### Decisões de segurança

- **Senha**: bcrypt (`password_hash`), mínimo 8 caracteres.
- **Sessão**: token opaco de 32 bytes em cookie `Secure; HttpOnly; SameSite=Lax`, 14 dias. Não é JWT — dá para revogar apagando a linha.
- **Enumeração de usuários**: `/auth/register` e `/auth/reset-request` respondem igual exista ou não a conta. O login compara o hash mesmo sem usuário, para não vazar por tempo de resposta.
- **CSRF**: `Origin` conferido em todo `POST`, além do `SameSite=Lax`.
- **`/track` é a exceção deliberada**: é chamada do domínio de cada cliente, então aceita qualquer origem (`Access-Control-Allow-Origin: *`) e **quem autoriza é `sites.allowed_hosts`, por site**. Não lê cookie (`credentials:'omit'`). Usar a lista global de origens aqui bloquearia todo cliente com domínio próprio.
- **Código nunca é servido**: o nginx devolve 404 para `/api/lib/*` e `/api/config*`.
- **Privilégio mínimo no banco**: o usuário `minidot@127.0.0.1` tem só `SELECT, INSERT, UPDATE, DELETE` na base `minidot` — não altera schema.
- **Segredo fora do Git**: a senha do banco vive em `api/config.php`, listado no `.gitignore`. O repositório traz `api/config.sample.php` e `.env.example`, sem valores.

### Instalar a API

```bash
cp api/config.sample.php api/config.php
# edite api/config.php com a senha do banco
sudo chown www-data:www-data api/config.php && sudo chmod 640 api/config.php
```

No vhost do nginx (já aplicado em produção):

```nginx
location ^~ /api/ {
    try_files $uri /api/index.php$is_args$args;
    location ~ ^/api/index\.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.5-fpm.sock;
        fastcgi_param HTTPS on;
    }
    location ~ ^/api/(lib/|config) { deny all; return 404; }
}
```

O `^~` é necessário: sem ele, `/api/index.php` cairia na regra de cache de `.js`/`.css` e `/api/...` nas regras de `deny` de `.sql`/`.md`.

---

## Guia de operação

### 1. Cadastrar um cliente e o site

```sql
USE minidot;
SET @client_id = UUID();
SET @site_id   = UUID();
SET @chave     = LOWER(HEX(RANDOM_BYTES(12)));   -- 24 hex, como o original

INSERT INTO clients (id, name) VALUES (@client_id, 'Nome do Cliente');

INSERT INTO sites
    (id, client_id, name, url, allowed_hosts, plan, billing, status, started_at, renews_at, tracking_key)
VALUES
    (@site_id, @client_id, 'Nome do site', 'https://dominio.com.br/',
     JSON_ARRAY('dominio.com.br', 'www.dominio.com.br'),
     'basic', 'mensal', 'active', CURRENT_DATE, CURRENT_DATE + INTERVAL 30 DAY,
     @chave);

SELECT @chave AS tracking_key;
```

`plan`: `basic`, `flow`, `own` · `billing`: `mensal`, `anual`, `avulso` · `status`: `pending`, `active`, `suspended`, `canceled`.

**`allowed_hosts` precisa conter o host real do site**, sem `https://` e sem barra — é o que autoriza a coleta. Array vazio aceita qualquer origem; use só em teste.

### 2. Instalar o rastreamento

Antes de `</body>` no site do cliente (o painel admin mostra esse código pronto para copiar):

```html
<script defer src="https://minidot.me/assets/track.js" data-site="TRACKING_KEY"></script>
```

Cada site tem a sua `tracking_key`. **Nunca reutilize a mesma chave entre clientes** — a chave identifica o site e define de quem são os números.

### 3. Dar acesso ao cliente

Criar conta **não** dá acesso a nada: sem vínculo em `client_members`, o painel mostra a tela "sem sites". O acesso é concedido em dois passos.

1. O cliente cria a conta em `https://minidot.me/painel/` ("Primeiro acesso").
2. Um admin vincula:

```sql
INSERT IGNORE INTO client_members (client_id, user_id)
SELECT c.id, u.id FROM clients c, users u
 WHERE c.name = 'Nome do Cliente' AND u.email = 'email@cliente.com';
```

Ou, logado como admin, `POST /api/admin/members` com `{"client_id":"...","email":"..."}`.

**Por que esta abordagem e não convite por e-mail:** o convite é mais controlado e evita cliente cadastrando e-mail errado, mas exige SMTP — e `minidot.me` não tem registro MX hoje. Enquanto o envio estiver desligado (`mail.enabled => false`), as contas nascem já confirmadas e o vínculo é manual. Ao configurar SMTP, a confirmação de e-mail passa a valer automaticamente e o convite vira o caminho recomendado.

### 4. Tornar alguém administrador

```sql
INSERT IGNORE INTO minidot_admins (user_id)
SELECT id FROM users WHERE email = 'pessoa@minidot.me';
```

Remover:

```sql
DELETE FROM minidot_admins
 WHERE user_id = (SELECT id FROM users WHERE email = 'pessoa@minidot.me');
```

### 5. Suspender acesso

```sql
-- suspende o site (o cliente vê o status, as métricas param de ser coletadas)
UPDATE sites SET status = 'suspended' WHERE id = '<site_id>';

-- remove o acesso de uma pessoa, mantendo o cliente
DELETE FROM client_members
 WHERE user_id = (SELECT id FROM users WHERE email = 'email@cliente.com');

-- encerra as sessões abertas dessa pessoa agora
DELETE FROM sessions
 WHERE user_id = (SELECT id FROM users WHERE email = 'email@cliente.com');
```

`status` em `suspended` ou `canceled` faz o `/api/track` **parar de aceitar eventos** daquele site (só `pending` e `active` coletam).

### 6. Trocar a senha de alguém sem SMTP

```bash
php -r 'echo password_hash("NOVA_SENHA", PASSWORD_DEFAULT), "\n";'
```

```sql
UPDATE users SET password_hash = '<hash>' WHERE email = 'pessoa@exemplo.com';
DELETE FROM sessions WHERE user_id = (SELECT id FROM users WHERE email = 'pessoa@exemplo.com');
```

---

## Privacidade e LGPD

### O que é coletado

Por evento, em `site_events`: tipo (`pageview`/`click`), identificador aleatório do visitante, caminho da página (máx. 300), origem (máx. 40), dispositivo (`mobile`/`tablet`/`desktop`), canal clicado, **país, estado e cidade aproximados**, e data/hora.

### O que **não** é coletado

Nome, e-mail, telefone, conteúdo de formulário, **endereço IP** e nenhum identificador de pessoa.

### Localização: como funciona sem guardar IP

Esta é a decisão de privacidade mais importante do rastreamento. O IP **é** usado — não há como saber a localização sem ele — mas **nunca é persistido**:

```
visitante → /api/track → nginx resolve o IP contra base local → fastcgi_param GEO_*
                                                                       ↓
                                        PHP grava país/estado/cidade; o IP é descartado
```

- O módulo `libnginx-mod-http-geoip2` consulta um **arquivo local** (`/var/lib/geoip/dbip-city-lite.mmdb`, DB-IP Lite City, licença CC-BY). Nenhuma requisição sai do servidor.
- **Nunca use API externa de geolocalização** aqui: além da latência por pageview, enviaria o IP dos visitantes dos clientes a um terceiro — transferência internacional de dado pessoal, o cenário que a LGPD trata com mais rigor.
- Não existe coluna de IP em nenhuma tabela, e isso é verificável:
  ```sql
  SELECT CONCAT(TABLE_NAME,'.',COLUMN_NAME) FROM information_schema.columns
   WHERE TABLE_SCHEMA='minidot' AND (COLUMN_NAME LIKE '%ip%' OR COLUMN_NAME LIKE '%addr%');
  -- precisa voltar vazio
  ```
- O IP avaliado é o do **visitante**, não o do proxy: o `realip_module` já corrige `$remote_addr` a partir do `X-Forwarded-For` enviado por `20.20.20.245`, e o `geoip2` roda depois disso.
- **A base devolve bairro** em algumas faixas (ex.: `Campina Grande (José Pinheiro)`). O `/track` corta o trecho entre parênteses e grava só a cidade: o bairro não agrega nada à decisão de negócio e, num site de pouco tráfego, bairro + dispositivo + horário aproxima demais de identificar uma pessoa.

A base é substituída mensalmente por `/usr/local/bin/minidot-geoip-update` (cron em `/etc/cron.d/minidot-geoip`, dia 5 às 04:17). O script **valida a base nova antes de trocar** — uma base corrompida silenciaria o GeoIP sem ninguém notar.

Precisão melhor é possível com a GeoLite2 da MaxMind, mas exige criar conta e uma *license key*. A DB-IP Lite foi escolhida por não exigir credencial nenhuma.

### O ponto que precisa de atenção jurídica

O `assets/track.js` **não usa cookies, mas grava um identificador aleatório no `localStorage`** do navegador para contar visitantes únicos. Isso é **armazenamento no dispositivo do usuário** — tecnicamente diferente de cookie, mas sujeito à mesma discussão de consentimento. O texto anterior dizia "métricas sem cookies", o que sugeria ausência de rastreamento; foi corrigido.

O script respeita `Do Not Track` e Global Privacy Control, e não envia nada em `localhost` sem o atributo `data-dev`.

**Recomendação objetiva:** trate o identificador em `localStorage` como tecnologia de armazenamento sujeita a aviso. Para o site da Minidot e os dos clientes, inclua na política de privacidade algo como:

> Utilizamos estatísticas de acesso próprias da Minidot. Para contar visitantes únicos, armazenamos no seu navegador um identificador aleatório, que não permite identificá-lo e não é compartilhado. Registramos também sua **localização aproximada (país, estado e cidade)**, obtida a partir do endereço IP em consulta a uma base local — **o endereço IP não é armazenado**. Não coletamos nome, e-mail, telefone ou conteúdo de formulários. Respeitamos os sinais "Do Not Track" e "Global Privacy Control".

A menção explícita à localização aproximada **é necessária**: ainda que o IP não seja guardado, a cidade derivada dele é informação sobre a pessoa e precisa ser declarada.

Avalie com orientação jurídica a necessidade de banner de consentimento conforme a operação de cada cliente — a decisão depende do contexto, não só da tecnologia.

### Retenção

Não há expurgo automático. Para limitar o histórico, agende no servidor (`cron`):

```sql
DELETE FROM site_events WHERE created_at < UTC_TIMESTAMP() - INTERVAL 18 MONTH;
```

Defina o prazo de retenção antes de publicar para clientes — é informação que a política de privacidade precisa declarar.

---

## Testar o isolamento entre clientes

Como não há RLS, **estes testes são a garantia**. Rode-os ao adicionar qualquer rota que leia dado de cliente.

```bash
# 1) sem sessão, nada é acessível
curl -s https://minidot.me/api/sites                      # 401
curl -s "https://minidot.me/api/admin/overview?from=2026-01-01&to=2026-01-31"  # 401

# 2) login de um cliente comum (não admin)
curl -s -c /tmp/ck -X POST -H 'Content-Type: application/json' -H 'Origin: https://minidot.me' \
  -d '{"email":"cliente@exemplo.com","password":"..."}' https://minidot.me/api/auth/login

# 3) tentar ler o site de OUTRO cliente trocando o id na URL → precisa dar 403
curl -s -b /tmp/ck "https://minidot.me/api/metrics?site=<ID_DE_OUTRO_CLIENTE>&from=2026-01-01&to=2026-01-31"

# 4) tentar a visão de admin sem ser admin → precisa dar 403
curl -s -b /tmp/ck "https://minidot.me/api/admin/overview?from=2026-01-01&to=2026-01-31"

# 5) código da API não pode ser servido
curl -s -o /dev/null -w '%{http_code}\n' https://minidot.me/api/config.php    # 404
curl -s -o /dev/null -w '%{http_code}\n' https://minidot.me/api/lib/db.php    # 404
```

Qualquer `200` nos passos 3, 4 ou 5 é falha de segurança — corrija antes de publicar.

---

## Pendências

- **`friends/index.html` continua no Supabase.** O módulo Minidot Friends tem autenticação e tabelas próprias, e **não existe migration dele neste repositório** — o schema vive só no projeto Supabase. Portar exige ou acesso àquele projeto para extrair o schema, ou uma especificação das tabelas. Enquanto isso, desligar o projeto Supabase quebra o Friends.
- **SMTP desligado.** Sem MX em `minidot.me`, confirmação de e-mail e autoatendimento de senha não funcionam. Ligar exige um remetente (ex.: Google Workspace do `alannedias.com`, com app password) e `mail.enabled => true`.
- **Datas do contrato do primeiro cliente.** `sql/002_seed_thiagoramos.sql` grava `started_at` e `renews_at` como `NULL`, como o original. Com datas nulas a contagem regressiva de renovação não aparece no painel.
- **Expurgo de eventos** não agendado (ver Retenção).
