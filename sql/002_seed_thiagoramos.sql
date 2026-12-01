-- Primeiro cliente do painel (rodar uma vez, depois de 001_schema.sql).
-- Porte de supabase/seed_thiagoramos.sql.
-- A chave de rastreamento e a mesma usada em /thiagoramos/index.html.
--
-- ATENCAO: started_at e renews_at ficam NULL, como no original. Com datas
-- nulas a contagem regressiva de renovacao no painel nao aparece. Ajuste
-- conforme o contrato antes de rodar, por exemplo:
--     SET @inicio = '2026-09-01', @renova = '2026-12-01';
--
-- UUIDs sao gerados aqui com UUID(): o MySQL nao tem gen_random_uuid(),
-- e a aplicacao gera os seus em PHP (uuid4()).

USE minidot;

SET @client_id = UUID();
SET @site_id   = UUID();

INSERT INTO clients (id, name) VALUES (@client_id, 'Thiago Ramos');

INSERT INTO sites
    (id, client_id, name, url, allowed_hosts, plan, billing, status, started_at, renews_at, tracking_key)
VALUES
    (@site_id, @client_id,
     'Thiago Ramos · Transporte Executivo',
     'https://minidot.me/thiagoramos/',
     JSON_ARRAY('minidot.me'),
     'flow', 'mensal', 'active',
     NULL, NULL,
     '6b4fa36560473285ffe8d2dc');

SELECT c.name AS cliente, s.name AS site, s.tracking_key, s.id AS site_id
  FROM sites s JOIN clients c ON c.id = s.client_id
 WHERE s.tracking_key = '6b4fa36560473285ffe8d2dc';
