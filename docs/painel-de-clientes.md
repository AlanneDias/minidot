# Painel de clientes (Minidot Core)

Área em `https://minidot.me/painel/` onde cada cliente vê as métricas e os dados do plano do próprio site, e a equipe Minidot (admin) vê todos os clientes.

## O que mostra

- **Plano:** Basic / Flow / Own, status, endereço, cobrança, data de início e de renovação (com contagem regressiva).
- **Números do período (7, 30 ou 90 dias):** visitantes únicos, visualizações, cliques de contato e taxa de contato, comparados com o período anterior.
- **Gráfico diário:** visitantes, visualizações ou cliques, com tabela de apoio.
- **Origem:** Instagram, Google, WhatsApp, acesso direto, indicação (`?ref=` do Friends), `utm_source` etc.
- **Cliques por canal:** WhatsApp, Instagram, telefone, mapa/rota, e-mail.
- **Dispositivo:** celular, tablet, computador.
- **Páginas mais vistas.**
- **Admin:** tabela "Todos os clientes" com renovações próximas/vencidas e o código de rastreamento de cada site.

## Como funciona

```
site do cliente ──(assets/track.js)──► RPC track_event ──► site_events
painel/          ──(login Supabase)──► RPC site_metrics / admin_overview (agregados)
```

- `assets/track.js` não usa cookies. Guarda só um identificador aleatório no `localStorage` para contar visitantes únicos e respeita *Do Not Track* / *Global Privacy Control*. Em `localhost` não envia nada, a menos que a tag tenha `data-dev`.
- Os eventos brutos **não** podem ser lidos pela API; o painel só recebe números agregados.
- Cada cliente só enxerga os sites aos quais está vinculado (RLS + checagem nas funções). Só admins criam/alteram clientes e sites.
- O envio é aceito apenas de hosts em `sites.allowed_hosts` (cabeçalho `Origin`) e limitado a 120 eventos por visitante/hora.

## Implantação (uma vez)

1. **Banco:** no Supabase → SQL Editor, rode `supabase/migrations/20261130120000_painel_clientes.sql`.
2. **Torne-se admin:** crie sua conta em `/painel/` (Primeiro acesso), confirme o e-mail e rode:
   ```sql
   insert into public.minidot_admins (user_id)
   select id from auth.users where lower(email) = lower('SEU_EMAIL');
   ```
3. **URLs de redirecionamento:** em Authentication → URL Configuration, adicione `https://minidot.me/painel/` às *Redirect URLs* (confirmação de e-mail e troca de senha).
4. **Primeiro cliente:** revise e rode `supabase/seed_thiagoramos.sql`. A página `/thiagoramos/` já tem o script com a mesma chave.
5. Publique (push para o GitHub Pages).

## Cadastrar um novo cliente

```sql
-- 1) cliente e site
with c as (insert into public.clients (name) values ('Nome do Cliente') returning id)
insert into public.sites (client_id, name, url, allowed_hosts, plan, billing, status, started_at, renews_at)
select id, 'Nome do site', 'https://dominio.com.br/', '{dominio.com.br,www.dominio.com.br}',
       'basic', 'mensal', 'active', current_date, current_date + 30
  from c
returning tracking_key;
```

2. Cole no site do cliente, antes de `</body>` (o painel admin também mostra este código, pronto para copiar):
   ```html
   <script defer src="https://minidot.me/assets/track.js" data-site="TRACKING_KEY"></script>
   ```
3. Peça ao cliente para criar a conta em `/painel/` e vincule:
   ```sql
   select public.admin_add_member('<client_id>', 'email@cliente.com');  -- logado como admin
   -- ou, no SQL Editor:
   insert into public.client_members (client_id, user_id)
   select '<client_id>', id from auth.users where lower(email) = lower('email@cliente.com');
   ```

Renovação, status e plano são atualizados com `update public.sites set ... where id = '...'`.

## Rastreamento manual

Links `wa.me`, `api.whatsapp.com`, Instagram, `tel:`, `mailto:` e mapas (Google Maps, Waze, Apple Maps) são contados automaticamente. Para outros botões:

```html
<button data-mdot="whatsapp">Fale comigo</button>
<script>window.minidot.track('mapa')</script>
```

## Testar localmente

Adicione `localhost` em `allowed_hosts` do site de teste e `data-dev` na tag do script. Remova os dois ao terminar.

## Privacidade (LGPD)

Não são coletados nome, e-mail, IP ou localização. O identificador é aleatório e fica só no navegador do visitante. Recomenda-se citar na política de privacidade de cada site: "Usamos estatísticas de acesso anônimas da Minidot, sem cookies". Para limitar o histórico, agende no Supabase (pg_cron) a limpeza de eventos antigos, por exemplo:

```sql
delete from public.site_events where created_at < now() - interval '13 months';
```

## Próximos passos sugeridos

- Gestão de clientes e sites pela própria interface admin (hoje via SQL).
- Alertas de renovação por e-mail/WhatsApp.
- Relatório mensal em PDF para o cliente.
- Integração com pagamentos para atualizar `renews_at` automaticamente.
