-- Cadastro inicial do primeiro cliente no painel (rodar uma vez, depois da migração).
-- A chave de rastreamento abaixo é a mesma usada em /thiagoramos/index.html.
-- Ajuste datas e cobrança conforme o contrato antes de rodar.

with c as (
  insert into public.clients (name) values ('Thiago Ramos') returning id
)
insert into public.sites (client_id, name, url, allowed_hosts, plan, billing, status, started_at, renews_at, tracking_key)
select id, 'Thiago Ramos · Transporte Executivo', 'https://minidot.me/thiagoramos/',
       '{minidot.me}', 'flow', 'mensal', 'active', null, null, '6b4fa36560473285ffe8d2dc'
  from c;

-- Depois que o Thiago criar a conta em https://minidot.me/painel/ (Primeiro acesso),
-- vincule pelo e-mail dele (rodar logado como admin no painel/SQL, ou direto no SQL Editor):
-- insert into public.client_members (client_id, user_id)
-- select c.id, u.id from public.clients c, auth.users u
--  where c.name = 'Thiago Ramos' and lower(u.email) = lower('EMAIL_DO_THIAGO');
