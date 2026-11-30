-- Onde os arquivos do site vivem no servidor, relativo ao repositorio.
--
-- Distingue dois tipos de cliente:
--   source_path = 'thiagoramos' -> hospedado na Minidot, servido hoje em
--                                  minidot.me/thiagoramos/ e promovivel a
--                                  dominio proprio
--   source_path = NULL          -> site externo, com dominio proprio em
--                                  outra hospedagem (GitHub Pages etc.)
--
-- Restrito a [A-Za-z0-9._-] na aplicacao: e usado para montar caminho de
-- vhost, e aceitar barra ou '..' permitiria sair da arvore do site.

USE minidot;

ALTER TABLE sites
  ADD COLUMN source_path VARCHAR(100) NULL
      COMMENT 'subpasta do repositorio que contem o site, ex: thiagoramos';

-- O unico cliente hospedado na Minidot hoje.
UPDATE sites SET source_path = 'thiagoramos'
 WHERE url LIKE '%minidot.me/thiagoramos%';
