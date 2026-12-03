# Minidot — guia do repositório

Sites personalizados para pequenos negócios, profissionais autônomos e MEIs.
Cada cliente tem um ou mais sites; o painel mostra métricas próprias e os
dados do plano.

**Duas pessoas desenvolvem este projeto.** Leia este arquivo antes de mexer:
boa parte do que parece arbitrário aqui é consequência de uma restrição real,
e várias decisões foram tomadas depois de um erro.

---

## O que é cada coisa

```
index.html              site de vendas. CSS PRÓPRIO E EMBUTIDO (~76 KB),
                        não usa assets/painel.css
friends/                programa de indicação — AINDA EM SUPABASE (ver abaixo)
painel/index.html       área do CLIENTE: métricas e plano dos próprios sites
admin/index.html        administração da FERRAMENTA (equipe Minidot)
assets/painel.css       sistema visual COMPARTILHADO por /painel/ e /admin/
assets/track.js         rastreamento instalado no site de cada cliente
api/                    API em PHP 8.5 + PDO, sem framework e sem Composer
sql/                    migrações MySQL, aplicar em ordem numérica
tests/isolamento.sh     teste de isolamento entre clientes — leia por quê
infra/                  configuração que vive no servidor, versionada aqui
docs/painel-mysql.md    arquitetura, guia de operação e LGPD
docs/desenvolvimento.md como rodar local
```

---

## Restrições que não se negociam

**Sem build.** Não há npm, Vite, Tailwind, Sass nem pré-processador. HTML, CSS
e JS puros; PHP sem Composer. O site é servido como arquivo estático. Se você
pensar em adicionar dependência, pare: não existe pipeline para compilar nada,
e introduzir um muda a forma de publicar.

**Sem framework no backend.** `api/` é PHP puro com PDO. Não é bonito, é
pequeno e auditável. Não traga Laravel.

**UTF-8 em tudo.** Já houve problema aqui; mantenha.

**Nada de segredo no repositório.** `api/config.php` está no `.gitignore` e
guarda a senha do banco. Credenciais de pagamento e SMTP vivem na tabela
`platform_settings`, preenchidas pela tela de admin — nunca no código.

---

## Arquitetura

Dois servidores Ubuntu, **um único IP público**:

```
Internet ──TLS Let's Encrypt──▶ 20.20.20.245 = 177.152.67.38 (borda, nginx)
                                      │ proxy HTTPS com proxy_ssl_verify
                                      ▼
                                20.20.20.155 (nginx + PHP-FPM + MySQL)
                                  /            \
                      site estático            /api/ → api/index.php → MySQL
```

- **`.245`** termina todo o TLS e roteia por nome de host. Também serve
  `euconvido.com.br` localmente, que é **outro produto** — não mexa nele.
- **`.155`** tem IP privado, inalcançável da internet. `ufw` só aceita 80/443
  vindos da `.245`.
- A `.155` **não aceita SSH direto**; só via jump host na `.245`.

```bash
PJ="ssh -i ~/.ssh/SUA_CHAVE -W %h:%p administrador@177.152.67.38"
ssh -o ProxyCommand="$PJ" -i ~/.ssh/SUA_CHAVE administrador@20.20.20.155
```

`administrador` tem `sudo` sem senha nas duas. O SSH da `.245` é intermitente:
às vezes precisa de 2–3 tentativas.

---

## Publicar

```bash
sudo minidot-deploy            # reimplanta a ref atual
sudo minidot-deploy main       # troca de ref
```

Na `.155`. O script busca do GitHub, corrige permissões, valida `nginx -t`,
restaura `640` em `api/config.php` e faz smoke test HTTP. Código em
`infra/minidot-deploy.sh`.

**Pela tela:** aba **Publicar** do `/admin/` (publica `main`). O PHP só grava
um pedido; o cron de root `infra/minidot-pedidos.sh` executa o
`minidot-deploy`. Precisa ser instalado uma vez — ver `infra/README.md`.

**Ele descarta alterações locais no servidor** (`reset --hard` + `clean -fd`),
anunciando no log. Editar arquivo direto na `.155` é trabalho que desaparece
no próximo deploy.

### Deploy automático — hoje QUEBRADO

`.github/workflows/deploy.yml` publica a cada push na branch de
`vars.DEPLOY_BRANCH`. **Está falhando**, e a causa é topológica: o workflow
abre SSH no `DEPLOY_HOST` e roda `sudo /usr/local/bin/minidot-deploy`, mas
esse script só existe na `.155` — e a `.155` tem IP privado, inalcançável do
GitHub Actions. A `.245`, que é alcançável, não tem o script.

Conserto possível (ainda não aplicado): fazer o workflow saltar pela `.245`
com `ProxyJump`:

```bash
ssh -J "$DEPLOY_USER@$DEPLOY_HOST" "$DEPLOY_USER@20.20.20.155"     "sudo /usr/local/bin/minidot-deploy '$REF'"
```

Isso exige que a chave de deploy esteja no `authorized_keys` das **duas**
máquinas. Até consertar, **publique à mão** e não confie no verde do Actions.
Um CI que falha em silêncio é pior que não ter CI: dá a impressão de que o
push foi publicado.

---

## Armadilhas que já custaram tempo

**`opcache` com `revalidate_freq=2`.** Depois de enviar PHP para a `.155`,
espere ~2 segundos. Testar antes disso devolve o bytecode antigo, e o sintoma
é rota nova retornando 404 — parece bug, é cache.

**`.seg` × `.tabs` no CSS.** `.seg` é controle segmentado: cápsula única,
`border-radius:99px`, para **2 a 3 opções em uma linha**. Com muitos itens
quebrando em várias linhas, o raio corta os botões das pontas. Para muitos
itens use `.tabs` (chips com raio próprio). Esse bug já aconteceu.

**Tema claro/escuro.** O bloco de modo escuro é emitido **duas vezes** de
propósito em `assets/painel.css`: na media query (preferência do sistema) e em
`html.tema-escuro` (escolha explícita). CSS puro não combina os dois numa
regra. Mudança de cor entra nos dois. Todo valor que muda entre temas é
variável semântica em `:root` — componentes nunca leem a paleta crua.

**`allowed_hosts` do site.** Se não contiver o host real (sem esquema, sem
barra), a coleta **para em silêncio** e o painel mostra zero. Ao trocar o
domínio de um cliente, atualize isso.

**`/api/sites` é escopo de CLIENTE.** Devolve só o que está vinculado em
`client_members`, inclusive para a equipe. A lista completa para admin vem de
`/api/admin/clients`. Isso é deliberado: `/painel/` é do cliente, `/admin/` é
da ferramenta.

**Não existe RLS.** Ver a seção seguinte.

---

## Segurança: o ponto mais importante

Este projeto saiu do Supabase/Postgres, onde **Row Level Security** garantia
no banco que um cliente não lesse dados de outro — consulta sem permissão
simplesmente não retornava linhas.

**MySQL não tem RLS.** O isolamento virou código de aplicação, em
`api/lib/authz.php`:

- `is_admin()`
- `can_view_client()`
- `can_view_site()`

**Toda leitura de dado de cliente tem de passar por uma dessas funções.**
Esquecer uma checagem numa rota nova vaza dado de outro cliente — falha que o
RLS impedia por construção.

Por isso existe `tests/isolamento.sh`, com 27 verificações. **Rode ao mexer em
qualquer rota que leia `clients`, `sites`, `site_events` ou `client_members`:**

```bash
sudo bash /var/www/minidot/tests/isolamento.sh
```

Qualquer `FALHOU` ali é vazamento entre clientes. Não publique com falha.

Outras decisões que não devem ser desfeitas sem pensar:

- **O endereço IP nunca é persistido.** O nginx resolve a localização numa
  base local (`geoip2`) e entrega ao PHP já como país/estado/cidade. Não existe
  coluna de IP em nenhuma tabela, e isso é verificável por
  `information_schema`. IP é dado pessoal sob a LGPD; localização derivada é
  bem menos sensível.
- **A cidade é cortada no parêntese.** A base devolve bairro em algumas faixas
  (`Campina Grande (José Pinheiro)`); gravamos só a cidade. Bairro +
  dispositivo + horário num site de pouco tráfego aproxima de identificar uma
  pessoa.
- **`/api/track` aceita qualquer origem de propósito.** É chamada do domínio de
  cada cliente; quem autoriza é `sites.allowed_hosts`, por site. Não lê cookie.
- **O webhook de pagamento valida HMAC antes de ler o payload** e nunca confia
  no valor que vem na notificação — consulta `/v1/payments`.
- **Ações privilegiadas passam por fila.** O PHP não baixa base GeoIP nem
  recarrega nginx: grava um pedido em `/var/lib/minidot/pedidos` e um cron de
  root executa. Dar `sudo` ao `www-data` entregaria root ao processo que
  atende a internet.
- **Toda ação administrativa é auditada** (`audit_log`), com cópia do e-mail
  para sobreviver à exclusão da conta. Duas pessoas administram.

---

## Pagamentos

Mercado Pago. **Modelo diferente do euconvido, e a diferença importa:**

- euconvido é **marketplace** — cada dono de evento conecta a própria conta por
  OAuth e recebe dos convidados. Por isso lá há `client_id`/`secret`, callback
  e renovação de token.
- minidot: **a Minidot recebe na sua conta**, dos próprios clientes. Uma
  credencial só, em `platform_settings`. Token de conta própria não expira —
  sem OAuth, sem callback, sem renovação.

Usa **Checkout Pro** (preference), não PIX direto: cobre cartão, PIX e boleto
sem o servidor tocar em dado de cartão — nenhum requisito de PCI cai aqui.

`mp_modo()` distingue `TEST-` de `APP_USR-`. **Confira sempre:** o pior erro
possível é cobrar de verdade pensando que é teste.

---

## Pendências conhecidas

- **`friends/index.html` continua em Supabase.** O schema daquele módulo não
  existe neste repositório, só no projeto Supabase. Desligar o Supabase quebra
  o Friends.
- **Três clientes cadastrados não coletam nada** (Bibilica, Renata Alves,
  Legacy): o `track.js` não está nos repositórios deles.
- ~~**`thiagoramos/index.html` usa `src="/assets/track.js"`**~~ — corrigido: agora usa a URL completa.
- **SMTP desligado.** `minidot.me` não tem registro MX. Sem isso não há
  confirmação de e-mail nem autoatendimento de senha; contas nascem confirmadas
  e a troca de senha é feita por um admin.
- **Não existe staging.** Um banco, um vhost. Testar cobrança ou exclusão
  acontece em produção, nos dados de clientes reais.

---

## Convenções

- Comentário explica **por quê**, não o que o código já diz. Se uma decisão foi
  tomada depois de um erro, registre o erro.
- Português nos nomes de domínio do negócio (`clientes`, `cobranca`), inglês no
  que é convenção de framework ou protocolo (`payments`, `status`, `pageview`).
- Textos de interface centralizados no objeto `T` (admin) e `LABELS` (painel) —
  trocar nomenclatura é editar um lugar.
- Escape obrigatório: tudo que vem do banco passa por `esc()` antes de ir para
  `innerHTML`.
- Mensagem de commit explica a decisão, não só a mudança.
