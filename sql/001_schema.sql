-- Minidot Core · painel de clientes — schema MySQL
-- Traducao do original Postgres/Supabase (20261130120000_painel_clientes.sql).
--
-- Diferencas estruturais, por ausencia de equivalente no MySQL:
--   uuid            -> CHAR(36), gerado na aplicacao (nao ha gen_random_uuid())
--   timestamptz     -> DATETIME(6) em UTC (default UTC_TIMESTAMP, nao CURRENT_TIMESTAMP,
--                      que depende do fuso da sessao). Conversao para America/Sao_Paulo
--                      usa offset fixo -03:00: as tabelas de fuso do MySQL nao estao
--                      carregadas e o Brasil nao tem horario de verao desde 2019.
--   text[]          -> JSON (array de strings)
--   jsonb           -> montado em PHP, nao no banco
--   RLS + policies  -> autorizacao na camada PHP (MySQL nao tem row level security)
--   auth.users      -> tabela `users` propria, com sessoes e tokens

CREATE DATABASE IF NOT EXISTS minidot
  CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
USE minidot;

-- Substitui auth.users. A collation _ai_ci torna o UNIQUE de email
-- insensivel a maiusculas, como o lower(email) do original.
CREATE TABLE IF NOT EXISTS users (
  id                 CHAR(36)     NOT NULL PRIMARY KEY,
  email              VARCHAR(255) NOT NULL,
  password_hash      VARCHAR(255) NOT NULL,
  email_confirmed_at DATETIME(6)  NULL,
  created_at         DATETIME(6)  NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
  UNIQUE KEY users_email_uk (email)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sessions (
  token      CHAR(64)    NOT NULL PRIMARY KEY,
  user_id    CHAR(36)    NOT NULL,
  expires_at DATETIME(6) NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
  KEY sessions_user_idx (user_id),
  CONSTRAINT sessions_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS user_tokens (
  token      CHAR(64)    NOT NULL PRIMARY KEY,
  user_id    CHAR(36)    NOT NULL,
  kind       ENUM('confirm','reset') NOT NULL,
  expires_at DATETIME(6) NOT NULL,
  used_at    DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
  KEY user_tokens_user_idx (user_id, kind),
  CONSTRAINT user_tokens_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS minidot_admins (
  user_id    CHAR(36)    NOT NULL PRIMARY KEY,
  created_at DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
  CONSTRAINT minidot_admins_user_fk FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS clients (
  id         CHAR(36)     NOT NULL PRIMARY KEY,
  name       VARCHAR(120) NOT NULL,
  created_at DATETIME(6)  NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
  CONSTRAINT clients_name_ck CHECK (CHAR_LENGTH(name) BETWEEN 2 AND 120)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS client_members (
  client_id  CHAR(36)    NOT NULL,
  user_id    CHAR(36)    NOT NULL,
  created_at DATETIME(6) NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
  PRIMARY KEY (client_id, user_id),
  KEY client_members_user_idx (user_id),
  CONSTRAINT client_members_client_fk FOREIGN KEY (client_id) REFERENCES clients (id) ON DELETE CASCADE,
  CONSTRAINT client_members_user_fk   FOREIGN KEY (user_id)   REFERENCES users   (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sites (
  id            CHAR(36)     NOT NULL PRIMARY KEY,
  client_id     CHAR(36)     NOT NULL,
  name          VARCHAR(120) NOT NULL,
  url           VARCHAR(500) NOT NULL,
  -- Hosts autorizados a enviar eventos, ex.: ["minidot.me"].
  allowed_hosts JSON         NOT NULL,
  plan          ENUM('basic','flow','own')                        NOT NULL,
  billing       ENUM('mensal','anual','avulso')                   NULL,
  status        ENUM('pending','active','suspended','canceled')   NOT NULL DEFAULT 'active',
  started_at    DATE         NULL,
  renews_at     DATE         NULL,
  -- Chave publica do script de rastreamento; 24 hex = 12 bytes, como o original.
  tracking_key  CHAR(24)     NOT NULL,
  created_at    DATETIME(6)  NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
  UNIQUE KEY sites_tracking_key_uk (tracking_key),
  KEY sites_client_idx (client_id),
  CONSTRAINT sites_client_fk FOREIGN KEY (client_id) REFERENCES clients (id) ON DELETE CASCADE,
  CONSTRAINT sites_name_ck  CHECK (CHAR_LENGTH(name) BETWEEN 2 AND 120),
  CONSTRAINT sites_url_ck   CHECK (REGEXP_LIKE(url, '^https?://')),
  CONSTRAINT sites_hosts_ck CHECK (JSON_TYPE(allowed_hosts) = 'ARRAY')
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS site_events (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  site_id    CHAR(36)     NOT NULL,
  created_at DATETIME(6)  NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
  type       ENUM('pageview','click') NOT NULL,
  visitor    VARCHAR(64)  NOT NULL,
  path       VARCHAR(300) NOT NULL DEFAULT '/',
  source     VARCHAR(40)  NOT NULL DEFAULT 'direto',
  device     ENUM('mobile','tablet','desktop') NOT NULL DEFAULT 'desktop',
  target     ENUM('whatsapp','instagram','telefone','mapa','email','outro') NULL,
  KEY site_events_site_time_idx (site_id, created_at),
  KEY site_events_rate_idx (site_id, visitor, created_at),
  CONSTRAINT site_events_site_fk    FOREIGN KEY (site_id) REFERENCES sites (id) ON DELETE CASCADE,
  CONSTRAINT site_events_visitor_ck CHECK (CHAR_LENGTH(visitor) BETWEEN 8 AND 64),
  -- equivale ao check ((type = 'click') = (target is not null)) do original
  CONSTRAINT site_events_target_ck  CHECK ((type = 'click') = (target IS NOT NULL))
) ENGINE=InnoDB;
