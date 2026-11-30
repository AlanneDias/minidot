-- Minidot Core · Painel de clientes
-- Clientes, sites, membros, administradores e métricas próprias (visitas e cliques).
-- Rodar no SQL Editor do Supabase (ou via `supabase db push`).
-- Não contém dados pessoais nem credenciais.

create extension if not exists pgcrypto;

-- ---------------------------------------------------------------------------
-- Tabelas
-- ---------------------------------------------------------------------------

create table if not exists public.minidot_admins (
  user_id    uuid primary key references auth.users (id) on delete cascade,
  created_at timestamptz not null default now()
);

create table if not exists public.clients (
  id         uuid primary key default gen_random_uuid(),
  name       text not null check (char_length(name) between 2 and 120),
  created_at timestamptz not null default now()
);

create table if not exists public.client_members (
  client_id  uuid not null references public.clients (id) on delete cascade,
  user_id    uuid not null references auth.users (id) on delete cascade,
  created_at timestamptz not null default now(),
  primary key (client_id, user_id)
);
create index if not exists client_members_user_idx on public.client_members (user_id);

create table if not exists public.sites (
  id            uuid primary key default gen_random_uuid(),
  client_id     uuid not null references public.clients (id) on delete cascade,
  name          text not null check (char_length(name) between 2 and 120),
  url           text not null check (url ~ '^https?://'),
  -- Hosts autorizados a enviar eventos (ex.: {minidot.me} ou {meusite.com.br,www.meusite.com.br}).
  -- Inclua 'localhost' apenas para testes.
  allowed_hosts text[] not null default '{}',
  plan          text not null check (plan in ('basic', 'flow', 'own')),
  billing       text check (billing in ('mensal', 'anual', 'avulso')),
  status        text not null default 'active'
                check (status in ('pending', 'active', 'suspended', 'canceled')),
  started_at    date,
  renews_at     date,
  -- Chave pública usada no script de rastreamento (não é segredo; identifica o site).
  tracking_key  text not null unique default encode(gen_random_bytes(12), 'hex'),
  created_at    timestamptz not null default now()
);
create index if not exists sites_client_idx on public.sites (client_id);

create table if not exists public.site_events (
  id         bigint generated always as identity primary key,
  site_id    uuid not null references public.sites (id) on delete cascade,
  created_at timestamptz not null default now(),
  type       text not null check (type in ('pageview', 'click')),
  visitor    text not null check (char_length(visitor) between 8 and 64),
  path       text not null default '/' check (char_length(path) <= 300),
  source     text not null default 'direto' check (char_length(source) <= 40),
  device     text not null default 'desktop' check (device in ('mobile', 'tablet', 'desktop')),
  target     text check (target in ('whatsapp', 'instagram', 'telefone', 'mapa', 'email', 'outro')),
  check ((type = 'click') = (target is not null))
);
create index if not exists site_events_site_time_idx on public.site_events (site_id, created_at);
create index if not exists site_events_rate_idx on public.site_events (site_id, visitor, created_at);

-- ---------------------------------------------------------------------------
-- Funções de permissão
-- ---------------------------------------------------------------------------

create or replace function public.is_minidot_admin()
returns boolean language sql stable security definer set search_path = public as $$
  select exists (select 1 from public.minidot_admins where user_id = auth.uid());
$$;

create or replace function public.can_view_client(p_client uuid)
returns boolean language sql stable security definer set search_path = public as $$
  select public.is_minidot_admin()
      or exists (select 1 from public.client_members
                 where client_id = p_client and user_id = auth.uid());
$$;

create or replace function public.can_view_site(p_site uuid)
returns boolean language sql stable security definer set search_path = public as $$
  select exists (select 1 from public.sites s
                 where s.id = p_site and public.can_view_client(s.client_id));
$$;

-- ---------------------------------------------------------------------------
-- RLS: leitura só do que é seu; escrita só por administradores.
-- Eventos não são lidos diretamente — apenas via site_metrics/admin_overview.
-- ---------------------------------------------------------------------------

alter table public.minidot_admins enable row level security;
alter table public.clients        enable row level security;
alter table public.client_members enable row level security;
alter table public.sites          enable row level security;
alter table public.site_events    enable row level security;

drop policy if exists "admins: ver o próprio registro" on public.minidot_admins;
create policy "admins: ver o próprio registro" on public.minidot_admins
  for select to authenticated using (user_id = auth.uid());

drop policy if exists "clients: membros e admin leem" on public.clients;
create policy "clients: membros e admin leem" on public.clients
  for select to authenticated using (public.can_view_client(id));
drop policy if exists "clients: admin gerencia" on public.clients;
create policy "clients: admin gerencia" on public.clients
  for all to authenticated using (public.is_minidot_admin()) with check (public.is_minidot_admin());

drop policy if exists "members: ver os próprios vínculos" on public.client_members;
create policy "members: ver os próprios vínculos" on public.client_members
  for select to authenticated using (user_id = auth.uid() or public.is_minidot_admin());
drop policy if exists "members: admin gerencia" on public.client_members;
create policy "members: admin gerencia" on public.client_members
  for all to authenticated using (public.is_minidot_admin()) with check (public.is_minidot_admin());

drop policy if exists "sites: membros e admin leem" on public.sites;
create policy "sites: membros e admin leem" on public.sites
  for select to authenticated using (public.can_view_client(client_id));
drop policy if exists "sites: admin gerencia" on public.sites;
create policy "sites: admin gerencia" on public.sites
  for all to authenticated using (public.is_minidot_admin()) with check (public.is_minidot_admin());

-- Sem políticas em site_events: ninguém lê/escreve direto pela API.
revoke all on public.site_events from anon, authenticated;
revoke all on public.minidot_admins, public.clients, public.client_members, public.sites from anon;

-- ---------------------------------------------------------------------------
-- Coleta: chamada pelo script público (assets/track.js)
-- ---------------------------------------------------------------------------

create or replace function public.track_event(
  p_key     text,
  p_type    text,
  p_visitor text,
  p_path    text default '/',
  p_source  text default 'direto',
  p_device  text default 'desktop',
  p_target  text default null,
  p_host    text default null
) returns void
language plpgsql volatile security definer set search_path = public as $$
declare
  v_site   public.sites%rowtype;
  v_origin text;
  v_host   text;
begin
  select * into v_site from public.sites
   where tracking_key = p_key and status in ('pending', 'active');
  if not found then return; end if;

  -- Host de origem: cabeçalho Origin (definido pelo navegador) com fallback no informado.
  begin
    v_origin := nullif(current_setting('request.headers', true), '')::json ->> 'origin';
  exception when others then v_origin := null;
  end;
  v_host := lower(coalesce(substring(v_origin from '^https?://([^/:]+)'), p_host, ''));
  if cardinality(v_site.allowed_hosts) > 0 and not (v_host = any (v_site.allowed_hosts)) then
    return;
  end if;

  if p_type not in ('pageview', 'click') or p_visitor is null
     or char_length(p_visitor) not between 8 and 64 then
    return;
  end if;

  -- Limite simples contra abuso: 120 eventos por visitante por hora.
  if (select count(*) from public.site_events
       where site_id = v_site.id and visitor = p_visitor
         and created_at > now() - interval '1 hour') >= 120 then
    return;
  end if;

  insert into public.site_events (site_id, type, visitor, path, source, device, target)
  values (
    v_site.id,
    p_type,
    p_visitor,
    left(coalesce(nullif(p_path, ''), '/'), 300),
    left(lower(coalesce(nullif(p_source, ''), 'direto')), 40),
    case when p_device in ('mobile', 'tablet', 'desktop') then p_device else 'desktop' end,
    case when p_type = 'click' then
      case when p_target in ('whatsapp', 'instagram', 'telefone', 'mapa', 'email') then p_target
           else 'outro' end
    end
  );
end;
$$;

-- ---------------------------------------------------------------------------
-- Leitura: métricas de um site no período (datas no fuso de São Paulo)
-- ---------------------------------------------------------------------------

create or replace function public.site_metrics(p_site uuid, p_from date, p_to date)
returns jsonb
language plpgsql stable security definer set search_path = public as $$
declare
  v_tz     constant text := 'America/Sao_Paulo';
  v_start  timestamptz;
  v_end    timestamptz;
  v_pstart timestamptz;
  v_days   int;
  v_result jsonb;
begin
  if not public.can_view_site(p_site) then
    raise exception 'acesso negado' using errcode = '42501';
  end if;
  if p_from is null or p_to is null or p_to < p_from or p_to - p_from > 366 then
    raise exception 'período inválido' using errcode = '22023';
  end if;

  v_days   := p_to - p_from + 1;
  v_start  := (p_from::timestamp) at time zone v_tz;
  v_end    := ((p_to + 1)::timestamp) at time zone v_tz;
  v_pstart := ((p_from - v_days)::timestamp) at time zone v_tz;

  with ev as (
    select type, visitor, path, source, device, target,
           (created_at at time zone v_tz)::date as day
      from public.site_events
     where site_id = p_site and created_at >= v_start and created_at < v_end
  ),
  prev as (
    select type, visitor from public.site_events
     where site_id = p_site and created_at >= v_pstart and created_at < v_start
  ),
  days as (
    select d::date as day from generate_series(p_from, p_to, interval '1 day') d
  )
  select jsonb_build_object(
    'from', p_from, 'to', p_to,
    'totals', (
      select jsonb_build_object(
        'pageviews', count(*) filter (where type = 'pageview'),
        'visitors',  count(distinct visitor) filter (where type = 'pageview'),
        'clicks',    count(*) filter (where type = 'click'),
        'clickers',  count(distinct visitor) filter (where type = 'click'))
      from ev),
    'previous', (
      select jsonb_build_object(
        'pageviews', count(*) filter (where type = 'pageview'),
        'visitors',  count(distinct visitor) filter (where type = 'pageview'),
        'clicks',    count(*) filter (where type = 'click'),
        'clickers',  count(distinct visitor) filter (where type = 'click'))
      from prev),
    'daily', (
      select coalesce(jsonb_agg(jsonb_build_object(
               'day', d.day,
               'pageviews', coalesce(x.pageviews, 0),
               'visitors',  coalesce(x.visitors, 0),
               'clicks',    coalesce(x.clicks, 0)) order by d.day), '[]')
        from days d
        left join (
          select day,
                 count(*) filter (where type = 'pageview') as pageviews,
                 count(distinct visitor) filter (where type = 'pageview') as visitors,
                 count(*) filter (where type = 'click') as clicks
            from ev group by day) x on x.day = d.day),
    'sources', (
      select coalesce(jsonb_agg(jsonb_build_object('label', source, 'value', n) order by n desc, source), '[]')
        from (select source, count(distinct visitor) n from ev
               where type = 'pageview' group by source order by n desc, source limit 8) s),
    'devices', (
      select coalesce(jsonb_agg(jsonb_build_object('label', device, 'value', n) order by n desc, device), '[]')
        from (select device, count(distinct visitor) n from ev
               where type = 'pageview' group by device) s),
    'targets', (
      select coalesce(jsonb_agg(jsonb_build_object('label', target, 'value', n) order by n desc, target), '[]')
        from (select target, count(*) n from ev where type = 'click' group by target) s),
    'pages', (
      select coalesce(jsonb_agg(jsonb_build_object('label', path, 'value', n) order by n desc, path), '[]')
        from (select path, count(*) n from ev where type = 'pageview'
               group by path order by n desc, path limit 8) s)
  ) into v_result;

  return v_result;
end;
$$;

-- ---------------------------------------------------------------------------
-- Visão geral (somente administradores Minidot)
-- ---------------------------------------------------------------------------

create or replace function public.admin_overview(p_from date, p_to date)
returns jsonb
language plpgsql stable security definer set search_path = public as $$
declare
  v_tz    constant text := 'America/Sao_Paulo';
  v_start timestamptz;
  v_end   timestamptz;
begin
  if not public.is_minidot_admin() then
    raise exception 'acesso negado' using errcode = '42501';
  end if;
  if p_from is null or p_to is null or p_to < p_from or p_to - p_from > 366 then
    raise exception 'período inválido' using errcode = '22023';
  end if;
  v_start := (p_from::timestamp) at time zone v_tz;
  v_end   := ((p_to + 1)::timestamp) at time zone v_tz;

  return (
    select coalesce(jsonb_agg(jsonb_build_object(
             'site_id', s.id, 'site', s.name, 'url', s.url,
             'client', c.name, 'plan', s.plan, 'status', s.status,
             'renews_at', s.renews_at,
             'pageviews', coalesce(m.pageviews, 0),
             'visitors',  coalesce(m.visitors, 0),
             'clicks',    coalesce(m.clicks, 0))
           order by c.name, s.name), '[]')
      from public.sites s
      join public.clients c on c.id = s.client_id
      left join (
        select site_id,
               count(*) filter (where type = 'pageview') as pageviews,
               count(distinct visitor) filter (where type = 'pageview') as visitors,
               count(*) filter (where type = 'click') as clicks
          from public.site_events
         where created_at >= v_start and created_at < v_end
         group by site_id) m on m.site_id = s.id
  );
end;
$$;

-- ---------------------------------------------------------------------------
-- Utilitário de administração: vincular um usuário (já cadastrado) a um cliente
-- ---------------------------------------------------------------------------

create or replace function public.admin_add_member(p_client uuid, p_email text)
returns uuid
language plpgsql volatile security definer set search_path = public, auth as $$
declare v_user uuid;
begin
  if not public.is_minidot_admin() then
    raise exception 'acesso negado' using errcode = '42501';
  end if;
  select id into v_user from auth.users where lower(email) = lower(trim(p_email));
  if v_user is null then
    raise exception 'usuário não encontrado: crie a conta em /painel/ primeiro' using errcode = 'P0002';
  end if;
  insert into public.client_members (client_id, user_id) values (p_client, v_user)
    on conflict do nothing;
  return v_user;
end;
$$;

-- ---------------------------------------------------------------------------
-- Permissões de execução
-- ---------------------------------------------------------------------------

revoke all on function public.track_event(text, text, text, text, text, text, text, text) from public;
revoke all on function public.site_metrics(uuid, date, date) from public;
revoke all on function public.admin_overview(date, date) from public;
revoke all on function public.admin_add_member(uuid, text) from public;
revoke all on function public.is_minidot_admin() from public;
revoke all on function public.can_view_client(uuid) from public;
revoke all on function public.can_view_site(uuid) from public;

grant execute on function public.track_event(text, text, text, text, text, text, text, text) to anon, authenticated;
grant execute on function public.site_metrics(uuid, date, date) to authenticated;
grant execute on function public.admin_overview(date, date) to authenticated;
grant execute on function public.admin_add_member(uuid, text) to authenticated;
grant execute on function public.is_minidot_admin() to authenticated;
grant execute on function public.can_view_client(uuid) to authenticated;
grant execute on function public.can_view_site(uuid) to authenticated;
