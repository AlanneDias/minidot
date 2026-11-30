-- Pagamentos: a Minidot cobra os proprios clientes pelos planos dos sites.
--
-- DIFERENCA DE MODELO EM RELACAO AO EUCONVIDO, e ela muda o desenho:
--   euconvido -> marketplace. Cada dono de evento conecta a PROPRIA conta
--                Mercado Pago via OAuth e recebe dos convidados; a
--                plataforma fica com comissao. Por isso aquele projeto tem
--                client_id/client_secret, fluxo de callback, middleware
--                EnsureMercadoPagoConnected e um comando para renovar o
--                token OAuth, que expira.
--   minidot   -> a Minidot recebe na SUA conta. Uma credencial so, no
--                platform_settings. O access token de conta propria nao
--                expira, entao nao ha OAuth nem refresh -- menos peca para
--                quebrar.
--
-- A cobranca pertence ao SITE, nao ao cliente: o plano, a cobranca e a data
-- de renovacao vivem em `sites`, e um cliente pode ter mais de um site com
-- planos diferentes.

USE minidot;

CREATE TABLE IF NOT EXISTS payments (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  -- Identificador publico, para aparecer em link e recibo sem expor o id
  -- sequencial (que revela volume de vendas).
  token         CHAR(32)     NOT NULL,
  site_id       CHAR(36)     NOT NULL,
  gateway       VARCHAR(50)  NOT NULL DEFAULT 'mercadopago',
  -- Id da cobranca no gateway. UNIQUE com gateway e o que garante
  -- IDEMPOTENCIA: o Mercado Pago reenvia o mesmo webhook varias vezes, e
  -- sem isso o mesmo pagamento entraria duplicado no extrato.
  external_id   VARCHAR(191) NULL,
  -- Referencia que enviamos ao gateway e recebemos de volta no webhook;
  -- e como achamos a linha quando o external_id ainda nao foi gravado.
  referencia    VARCHAR(64)  NOT NULL,
  descricao     VARCHAR(200) NOT NULL,
  amount        DECIMAL(10,2) NOT NULL,
  fee           DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT 'taxa do gateway',
  net_amount    DECIMAL(10,2) NOT NULL DEFAULT 0.00 COMMENT 'liquido recebido',
  moeda         CHAR(3)      NOT NULL DEFAULT 'BRL',
  status        ENUM('pending','processing','paid','failed','refunded','cancelled')
                             NOT NULL DEFAULT 'pending',
  payment_method VARCHAR(50) NULL COMMENT 'pix, credit_card, boleto...',
  -- Periodo que a cobranca cobre; e com isso que a renovacao do site avanca.
  periodo_ini   DATE         NULL,
  periodo_fim   DATE         NULL,
  vencimento    DATE         NULL,
  -- URL de checkout do gateway, para o cliente abrir e pagar.
  init_point    VARCHAR(500) NULL,
  paid_at       DATETIME(6)  NULL,
  metadata      JSON         NULL COMMENT 'resposta crua do gateway, para auditoria',
  created_at    DATETIME(6)  NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
  updated_at    DATETIME(6)  NOT NULL DEFAULT (UTC_TIMESTAMP(6))
                             ON UPDATE CURRENT_TIMESTAMP(6),
  UNIQUE KEY payments_token_uk (token),
  UNIQUE KEY payments_referencia_uk (referencia),
  UNIQUE KEY payments_gateway_external_uk (gateway, external_id),
  KEY payments_site_idx (site_id, status, created_at),
  KEY payments_status_idx (status, created_at),
  CONSTRAINT payments_site_fk FOREIGN KEY (site_id) REFERENCES sites (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Toda notificacao recebida, antes de qualquer interpretacao.
--
-- Serve a tres coisas: provar o que o gateway realmente mandou quando um
-- valor nao fecha; nao perder evento cuja cobranca ainda nao existe no
-- banco (corrida entre criar a cobranca e o webhook chegar); e permitir
-- reprocessar sem pedir reenvio ao Mercado Pago.
CREATE TABLE IF NOT EXISTS payment_events (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  created_at   DATETIME(6)  NOT NULL DEFAULT (UTC_TIMESTAMP(6)),
  gateway      VARCHAR(50)  NOT NULL DEFAULT 'mercadopago',
  tipo         VARCHAR(50)  NULL     COMMENT 'payment, merchant_order...',
  external_id  VARCHAR(191) NULL,
  request_id   VARCHAR(191) NULL     COMMENT 'x-request-id, usado na assinatura',
  assinatura_ok TINYINT(1)  NOT NULL DEFAULT 0,
  processado   TINYINT(1)   NOT NULL DEFAULT 0,
  payment_id   BIGINT UNSIGNED NULL,
  erro         VARCHAR(255) NULL,
  payload      JSON         NULL,
  KEY payment_events_time_idx (created_at),
  KEY payment_events_ext_idx (gateway, external_id),
  KEY payment_events_pend_idx (processado, created_at),
  CONSTRAINT payment_events_payment_fk
    FOREIGN KEY (payment_id) REFERENCES payments (id) ON DELETE SET NULL
) ENGINE=InnoDB;
