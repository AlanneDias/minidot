-- Fundacao do painel administrativo.
--
-- Tres padroes copiados do admin do euconvido:
--   platform_settings -> configuracao no BANCO, nao em arquivo. Hoje o
--                        api/config.php guarda tudo; o que o admin precisa
--                        editar pela tela (SMTP, chave MaxMind) tem de sair
--                        do arquivo, senao exigiria deploy a cada mudanca.
--                        O config.php continua com o que e de infraestrutura
--                        (senha do banco), que a tela nunca edita.
--   audit_log         -> toda acao administrativa fica registrada. Sem isso,
--                        com duas pessoas administrando, nao da para saber
--                        quem tornou alguem admin ou quem apagou um cliente.
--   access_log        -> historico de login, com resultado e localizacao.

USE minidot;

-- Configuracao editavel pela tela. Valor em JSON para aceitar string,
-- numero, booleano e objeto sem uma coluna por tipo.
CREATE TABLE IF NOT EXISTS platform_settings (
  chave      VARCHAR(100) NOT NULL PRIMARY KEY,
  valor      JSON         NOT NULL,
  -- `secreto` marca o que nunca deve ser devolvido pela API nem exibido:
  -- a tela mostra so "preenchido" e, em branco, MANTEM o valor atual --
  -- mesmo padrao do /admin/email e /admin/pagamentos do euconvido.
  secreto    TINYINT(1)   NOT NULL DEFAULT 0,
  updated_at DATETIME(6)  NOT NULL DEFAULT (UTC_TIMESTAMP(6))
               ON UPDATE CURRENT_TIMESTAMP(6),
  updated_by CHAR(36)     NULL,
  CONSTRAINT platform_settings_user_fk
    FOREIGN KEY (updated_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Trilha de auditoria. user_id fica NULL se a conta for removida depois:
-- o registro do que aconteceu nao pode desaparecer junto.
CREATE TABLE IF NOT EXISTS audit_log (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME(6)  NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
  user_id    CHAR(36)     NULL,
  user_email VARCHAR(255) NULL COMMENT 'copia, para sobreviver a exclusao da conta',
  acao       VARCHAR(80)  NOT NULL COMMENT 'ex: usuarios.tornou_admin',
  alvo       VARCHAR(120) NULL     COMMENT 'id ou nome do objeto afetado',
  meta       JSON         NULL     COMMENT 'detalhes da acao',
  KEY audit_log_time_idx (created_at),
  KEY audit_log_user_idx (user_id, created_at),
  KEY audit_log_acao_idx (acao, created_at),
  CONSTRAINT audit_log_user_fk
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Historico de autenticacao. Guarda pais/estado/cidade pelo mesmo caminho
-- do site_events (nginx geoip2); o IP NAO e persistido aqui tambem.
CREATE TABLE IF NOT EXISTS access_log (
  id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME(6)  NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
  user_id    CHAR(36)     NULL,
  email      VARCHAR(255) NOT NULL COMMENT 'o que foi tentado, exista ou nao',
  resultado  ENUM('sucesso','senha_incorreta','nao_confirmado','inexistente') NOT NULL,
  country    CHAR(2)      NULL,
  region     VARCHAR(60)  NULL,
  city       VARCHAR(80)  NULL,
  user_agent VARCHAR(255) NULL,
  KEY access_log_time_idx (created_at),
  KEY access_log_user_idx (user_id, created_at),
  KEY access_log_res_idx  (resultado, created_at),
  CONSTRAINT access_log_user_fk
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB;
