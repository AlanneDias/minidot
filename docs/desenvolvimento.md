# Como trabalhar neste projeto

Três caminhos, do mais seguro ao mais arriscado. Escolha pelo que você vai
mexer, não pelo que é mais rápido.

Leia o [`CLAUDE.md`](../CLAUDE.md) da raiz antes: ele tem a arquitetura, as
restrições e as armadilhas que já custaram tempo.

---

## Caminho A — design e front, sem backend

**Para:** CSS, tipografia, cores, espaçamento, responsividade, marcação.
**Risco:** zero. Nada sai da sua máquina.

```bash
git clone https://github.com/AlanneDias/minidot.git
cd minidot
git checkout feat/painel-mysql
```

Sirva a pasta e abra no navegador:

```bash
python3 -m http.server 8080      # ou: php -S localhost:8080
```

- `http://localhost:8080/` — site de vendas
- `http://localhost:8080/painel/` — área do cliente
- `http://localhost:8080/admin/` — administração

**O que funciona:** todo o visual. Layout, cores, tema claro/escuro, hover,
foco, responsividade, tipografia.

**O que não funciona:** os dados. As chamadas de API falham e as telas mostram
“Não foi possível conectar”. Isso é esperado neste caminho.

**Para ver com dados reais**, a API de produção precisa aceitar sua origem.
Hoje ela só aceita `https://minidot.me`, então `localhost` volta **403**. Peça
para adicionar `http://localhost:8080` em `allowed_origins` no
`api/config.php` do servidor. É uma linha, e vale só para desenvolvimento.

### Onde mexer no visual

| Quer mudar | Arquivo |
|---|---|
Cores, fontes, botões, cards dos **painéis** | `assets/painel.css` |
Marcação do painel do cliente | `painel/index.html` |
Marcação da administração | `admin/index.html` |
**Site de vendas** | `index.html` — tem CSS próprio embutido, não usa o `painel.css` |

Em `assets/painel.css`, **mexa nas variáveis de `:root`**, não nos
componentes. Eles leem papéis semânticos (`--accent`, `--surface`, `--ink`,
`--line`…), nunca a paleta crua. Trocar a identidade é editar um bloco.

Duas coisas a respeitar:

1. **Não renomeie classes.** O HTML das duas telas depende de `.card`,
   `.btn`, `.pill`, `.kpi`, `.bars`, `.tabs`, `.seg`, `.table-scroll` e outras.
2. **Cor nova entra nos dois blocos de tema.** O modo escuro é emitido duas
   vezes (media query + classe `.tema-escuro`) porque CSS puro não combina os
   dois numa regra.

---

## Caminho B — stack local completa

**Para:** mexer na API, no banco, em autenticação, pagamentos ou métricas.
**Risco:** zero em produção; você trabalha isolada.

### Precisa

- PHP 8.2 ou mais novo, com `pdo_mysql`, `json`, `mbstring`, `openssl`, `curl`
- MySQL 8.0 ou mais novo

### Preparar

```bash
# 1) banco e usuário
mysql -u root -p -e "
  CREATE DATABASE minidot CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
  CREATE USER 'minidot'@'127.0.0.1' IDENTIFIED BY 'senha_local';
  GRANT SELECT, INSERT, UPDATE, DELETE ON minidot.* TO 'minidot'@'127.0.0.1';"

# 2) schema, EM ORDEM
for f in sql/00*.sql; do mysql -u root -p minidot < "$f"; done

# 3) configuração local (este arquivo NÃO vai para o Git)
cp api/config.sample.php api/config.php
```

Edite `api/config.php`:

```php
'db' => ['host'=>'127.0.0.1','port'=>3306,'database'=>'minidot',
         'user'=>'minidot','password'=>'senha_local'],
'allowed_origins' => ['http://localhost:8080'],
'site_url'        => 'http://localhost:8080',
'mail'            => ['enabled'=>false, /* ... */],
```

### Rodar

```bash
php -S localhost:8080 -t .
```

O servidor embutido do PHP serve os arquivos estáticos **e** executa o
`api/index.php`. Note que ele não tem as regras do nginx, então
`/api/lib/*.php` fica acessível — em produção o nginx devolve 404. É só no
local; não tire a conclusão de que a produção está exposta.

### Criar sua conta de admin

```bash
php -r 'echo password_hash("senha_de_teste", PASSWORD_DEFAULT), "\n";'
```

```sql
USE minidot;
SET @id = UUID();
INSERT INTO users (id, email, password_hash, email_confirmed_at)
VALUES (@id, 'voce@exemplo.com', '<hash>', UTC_TIMESTAMP(6));
INSERT INTO minidot_admins (user_id) VALUES (@id);
```

Entre em `http://localhost:8080/admin/`.

### Dados de brinquedo

Cadastre um cliente pela própria tela de administração: **Clientes e sites →
Novo cliente**. Use `localhost` em *hosts autorizados* para a coleta aceitar
eventos do seu ambiente.

Para gerar tráfego fictício:

```bash
KEY=<tracking_key que a tela mostra>
for i in $(seq 1 20); do
  curl -s -o /dev/null -X POST -H 'Content-Type: application/json' \
    -H 'Origin: http://localhost:8080' \
    -d "{\"key\":\"$KEY\",\"type\":\"pageview\",\"visitor\":\"teste-$i-aaaa\",\"path\":\"/\"}" \
    http://localhost:8080/api/track
done
```

A localização virá vazia: o GeoIP depende do módulo `geoip2` do nginx, que não
existe no servidor embutido do PHP. Não é defeito.

### Antes de abrir PR

```bash
# sintaxe de todo PHP
for f in api/index.php api/lib/*.php; do php -l "$f"; done

# isolamento entre clientes — obrigatório se mexeu em rota que lê dados
sudo bash tests/isolamento.sh
```

---

## Caminho C — direto no servidor

**Não faça.** Está aqui para você saber por quê.

`minidot-deploy` roda `reset --hard` e `clean -fd`: qualquer arquivo editado na
`.155` **desaparece** no próximo deploy. E o banco é o de produção — testar uma
cobrança ou excluir um cliente acontece nos dados reais de clientes reais.

Se precisar investigar algo que só acontece em produção, leia; não edite.

```bash
sudo tail -f /var/log/nginx/minidot.error.log      # erros do PHP e do nginx
sudo tail -f /var/log/minidot-deploy.log           # histórico de deploy
sudo mysql minidot -e "SELECT * FROM audit_log ORDER BY id DESC LIMIT 20\G"
```

---

## Fluxo de trabalho entre duas pessoas

1. **Branch por tarefa**, saindo de `feat/painel-mysql` (ou de `main`, depois
   que ela estiver mergeada):
   ```bash
   git checkout -b feat/o-que-voce-vai-fazer
   ```
2. Commit com mensagem que explica **a decisão**, não só a mudança.
3. `git push origin feat/...` e abra PR.
4. Depois do merge, publique:
   ```bash
   # na .155, via jump host
   sudo minidot-deploy
   ```

   Existe um workflow de deploy automático (`.github/workflows/deploy.yml`),
   mas ele **está falhando** — tenta rodar `minidot-deploy` num host que não
   tem o script (ver `CLAUDE.md`). Enquanto não for consertado, **publique à
   mão** e confira o que está no ar:

   ```bash
   sudo git -C /var/www/minidot log --oneline -1
   ```

**Evitem editar o mesmo arquivo ao mesmo tempo.** `assets/painel.css`,
`painel/index.html` e `admin/index.html` são grandes e sem módulos — conflito
ali é chato de resolver. Combinem antes quem pega o quê.

---

## Pedir ajuda ao Claude

O [`CLAUDE.md`](../CLAUDE.md) da raiz é lido automaticamente pelo Claude Code
quando ele abre este repositório. Não precisa explicar a arquitetura.

Para trabalho só de design, estas URLs bastam:

```
https://raw.githubusercontent.com/AlanneDias/minidot/feat/painel-mysql/assets/painel.css
https://minidot.me/painel/
https://minidot.me/admin/
```

As duas telas abrem sem login — a marcação é estática e os dados chegam por
API, então dá para ler tudo.

> **Atenção à branch.** `assets/painel.css` e `admin/index.html` só existem em
> `feat/painel-mysql`; na `main` dão 404. Depois do merge, troque para `main`.
