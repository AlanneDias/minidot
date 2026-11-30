-- Localizacao aproximada do visitante.
--
-- PRIVACIDADE: nao existe coluna de IP, e isso e deliberado. O endereco e
-- resolvido pelo nginx (modulo geoip2, base local) e chega ao PHP ja como
-- pais/estado/cidade; o IP e descartado e nunca persistido. Sob a LGPD o IP
-- e dado pessoal -- a localizacao derivada, sem ele, e bem menos sensivel.
--
-- Cidade e mais identificante que pais: num site de pouco trafego, cidade +
-- dispositivo + horario pode apontar para uma pessoa. Isso precisa constar
-- da politica de privacidade (ver docs/painel-mysql.md).
--
-- Colunas NULL para os eventos ja gravados antes desta migracao e para IPs
-- que a base nao resolve (VPN, proxy corporativo, faixa nova).

USE minidot;

ALTER TABLE site_events
  ADD COLUMN country CHAR(2)     NULL COMMENT 'ISO 3166-1 alpha-2, ex: BR',
  ADD COLUMN region  VARCHAR(60) NULL COMMENT 'estado/subdivisao, ex: Paraiba',
  ADD COLUMN city    VARCHAR(80) NULL COMMENT 'cidade, ex: Campina Grande';

-- Suporta os agrupamentos por periodo do painel.
CREATE INDEX site_events_geo_idx ON site_events (site_id, created_at, country);
