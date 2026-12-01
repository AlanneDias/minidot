<?php
declare(strict_types=1);

/*
 * Pagamentos via Mercado Pago.
 *
 * A Minidot cobra os proprios clientes pelos planos dos sites, recebendo na
 * SUA conta. Isso e diferente do euconvido, que e marketplace (cada dono de
 * evento conecta a propria conta por OAuth e recebe dos convidados).
 *
 * Consequencia: aqui basta UM access token, lido do platform_settings. Token
 * de conta propria nao expira, entao nao existe OAuth, callback nem comando
 * de renovacao -- tres pecas a menos para quebrar.
 *
 * Credenciais ficam em platform_settings marcadas como secretas: nunca sao
 * devolvidas pela API nem exibidas na tela.
 */

const MP_API     = 'https://api.mercadopago.com';
const MP_GATEWAY = 'mercadopago';

/** Tabela de precos por plano e periodicidade, editavel no admin. */
function precos_padrao(): array
{
    return [
        'basic' => ['mensal' => 0,  'anual' => 0,  'avulso' => 0],
        'flow'  => ['mensal' => 0,  'anual' => 0,  'avulso' => 0],
        'own'   => ['mensal' => 0,  'anual' => 0,  'avulso' => 0],
    ];
}

function mp_token(): ?string
{
    $t = setting('pagamentos.mercadopago.access_token');
    $t = is_string($t) ? trim($t) : '';
    return $t === '' ? null : $t;
}

function mp_configurado(): bool
{
    return mp_token() !== null;
}

/**
 * Token de teste e de producao tem prefixo diferente. Saber em qual modo
 * esta evita o pior erro possivel: cobrar de verdade pensando que e teste,
 * ou achar que recebeu quando o dinheiro era de brincadeira.
 */
function mp_modo(): string
{
    $t = (string) mp_token();
    if (str_starts_with($t, 'TEST-')) {
        return 'teste';
    }
    if (str_starts_with($t, 'APP_USR-')) {
        return 'producao';
    }
    return 'desconhecido';
}

/** Chamada HTTP ao Mercado Pago. Lanca RuntimeException em falha. */
function mp_call(string $metodo, string $caminho, ?array $corpo = null, array $extraHeaders = []): array
{
    $token = mp_token();
    if ($token === null) {
        throw new RuntimeException('access token do Mercado Pago nao configurado');
    }

    $ch = curl_init(MP_API . $caminho);
    $headers = array_merge([
        'Authorization: Bearer ' . $token,
        'Content-Type: application/json',
        'Accept: application/json',
    ], $extraHeaders);

    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $metodo,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        // Verificacao de certificado ligada: desligar aqui abriria a porta
        // para alguem no caminho forjar a resposta do gateway.
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    if ($corpo !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($corpo, JSON_UNESCAPED_UNICODE));
    }

    $resposta = curl_exec($ch);
    $http     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $erroCurl = curl_error($ch);
    curl_close($ch);

    if ($resposta === false) {
        throw new RuntimeException('falha de rede ao falar com o Mercado Pago: ' . $erroCurl);
    }

    $dados = json_decode((string) $resposta, true);
    if (!is_array($dados)) {
        throw new RuntimeException('resposta do Mercado Pago nao e JSON (HTTP ' . $http . ')');
    }
    if ($http >= 400) {
        $msg = $dados['message'] ?? ($dados['error'] ?? 'erro HTTP ' . $http);
        throw new RuntimeException('Mercado Pago recusou: ' . $msg . ' (HTTP ' . $http . ')');
    }

    return $dados;
}

/** Dados da conta conectada. Usado no teste de conexao do admin. */
function mp_conta(): array
{
    $u = mp_call('GET', '/users/me');
    return [
        'id'        => $u['id']           ?? null,
        'nickname'  => $u['nickname']     ?? null,
        'email'     => $u['email']        ?? null,
        'nome'      => trim((string) (($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''))),
        'pais'      => $u['site_id']      ?? null,
        'tipo'      => $u['user_type']    ?? null,
    ];
}

/** Preco configurado para um plano e periodicidade, em reais. */
function preco_de(string $plano, ?string $cobranca): float
{
    $tabela = setting('pagamentos.precos', precos_padrao()) ?: precos_padrao();
    $per    = $cobranca ?: 'mensal';
    return (float) ($tabela[$plano][$per] ?? 0);
}

/** Quantos dias um periodo de cobranca cobre. */
function dias_do_periodo(?string $cobranca): int
{
    return match ($cobranca) {
        'anual'  => 365,
        'avulso' => 0,   // pagamento unico, nao renova
        default  => 30,  // mensal
    };
}

/**
 * Cria uma cobranca para um site e devolve a linha de payments.
 *
 * Usa Checkout Pro (preference): o cliente abre o init_point e paga por
 * cartao, PIX ou boleto. Preferi isso a criar pagamento PIX direto porque
 * cobre todos os meios sem o painel tocar em dado de cartao -- nenhum
 * requisito de PCI cai sobre este servidor.
 */
function criar_cobranca(string $siteId, ?float $valor = null, ?string $vencimento = null): array
{
    $st = db()->prepare(
        'SELECT s.id, s.name, s.plan, s.billing, s.renews_at, c.name AS cliente
           FROM sites s JOIN clients c ON c.id = s.client_id
          WHERE s.id = ?'
    );
    $st->execute([$siteId]);
    $site = $st->fetch();
    if (!$site) {
        fail(404, 'site_not_found', 'site nao encontrado');
    }

    $valor = $valor ?? preco_de((string) $site['plan'], $site['billing']);
    if ($valor <= 0) {
        fail(400, 'preco_ausente', 'defina o preco deste plano em Pagamentos, ou informe o valor da cobranca');
    }

    $dias = dias_do_periodo($site['billing']);
    // O periodo cobrado comeca na renovacao vigente, se ela for futura --
    // assim pagar adiantado estende o prazo em vez de encurtar.
    $hoje  = new DateTimeImmutable('today', new DateTimeZone(TZ_NAME));
    $base  = $site['renews_at'] ? new DateTimeImmutable((string) $site['renews_at'], new DateTimeZone(TZ_NAME)) : $hoje;
    $inicio = $base > $hoje ? $base : $hoje;
    $fim    = $dias > 0 ? $inicio->modify('+' . $dias . ' day') : null;

    $referencia = 'mdot-' . bin2hex(random_bytes(10));
    $token      = bin2hex(random_bytes(16));
    $descricao  = sprintf(
        'Minidot %s (%s) - %s',
        ucfirst((string) $site['plan']),
        $site['billing'] ?: 'avulso',
        $site['name']
    );

    $base_url = rtrim((string) config('site_url'), '/');
    $pref = mp_call('POST', '/checkout/preferences', [
        'items' => [[
            'id'          => $site['id'],
            'title'       => mb_substr($descricao, 0, 250),
            'quantity'    => 1,
            'currency_id' => 'BRL',
            'unit_price'  => round($valor, 2),
        ]],
        'external_reference' => $referencia,
        // O Mercado Pago chama esta URL a cada mudanca de status.
        'notification_url'   => $base_url . '/api/webhooks/mercadopago',
        'back_urls' => [
            'success' => $base_url . '/painel/?pagamento=ok',
            'pending' => $base_url . '/painel/?pagamento=pendente',
            'failure' => $base_url . '/painel/?pagamento=falhou',
        ],
        'auto_return' => 'approved',
        'metadata' => [
            'site_id'    => $site['id'],
            'site'       => $site['name'],
            'cliente'    => $site['cliente'],
            'plano'      => $site['plan'],
            'cobranca'   => $site['billing'],
            'referencia' => $referencia,
        ],
    ]);

    // Em modo de teste o link e o sandbox_init_point; usar o de producao
    // levaria a um checkout que recusa o cartao de teste.
    $link = mp_modo() === 'teste'
        ? ($pref['sandbox_init_point'] ?? $pref['init_point'] ?? null)
        : ($pref['init_point'] ?? null);

    db()->prepare(
        'INSERT INTO payments
            (token, site_id, gateway, external_id, referencia, descricao,
             amount, moeda, status, periodo_ini, periodo_fim, vencimento,
             init_point, metadata)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CAST(? AS JSON))'
    )->execute([
        $token,
        $site['id'],
        MP_GATEWAY,
        // A preference nao e o pagamento: o external_id real chega no
        // webhook. Guardar o id da preference aqui causaria colisao com o
        // UNIQUE(gateway, external_id) quando o pagamento vier.
        null,
        $referencia,
        $descricao,
        round($valor, 2),
        'BRL',
        'pending',
        $inicio->format('Y-m-d'),
        $fim?->format('Y-m-d'),
        $vencimento ?: $inicio->modify('+7 day')->format('Y-m-d'),
        $link,
        json_encode(['preference_id' => $pref['id'] ?? null], JSON_UNESCAPED_UNICODE),
    ]);

    $id = (int) db()->lastInsertId();
    audit('pagamentos.criou_cobranca', $site['id'], [
        'payment_id' => $id,
        'site'       => $site['name'],
        'valor'      => round($valor, 2),
        'modo'       => mp_modo(),
    ]);

    return [
        'id'         => $id,
        'token'      => $token,
        'referencia' => $referencia,
        'valor'      => round($valor, 2),
        'init_point' => $link,
        'periodo'    => ['de' => $inicio->format('Y-m-d'), 'ate' => $fim?->format('Y-m-d')],
        'modo'       => mp_modo(),
    ];
}

/* ------------------------------------------------------------- webhook */

/**
 * Valida a assinatura da notificacao.
 *
 * Manifesto do Mercado Pago:
 *   id:<data.id>;request-id:<x-request-id>;ts:<ts>;
 * com HMAC-SHA256 da chave secreta, comparado com o v1 do x-signature.
 *
 * O data.id vem da QUERY STRING quando presente -- e assim que o Mercado
 * Pago monta o manifesto. Caio para o corpo so como alternativa, porque a
 * documentacao deles e inconsistente nesse ponto e o payload de pagamento
 * costuma trazer o mesmo id nos dois lugares.
 */
function mp_assinatura_valida(string $corpoBruto): bool
{
    $segredo = setting('pagamentos.mercadopago.webhook_secret');
    $segredo = is_string($segredo) ? trim($segredo) : '';
    if ($segredo === '') {
        return false;
    }

    $assinatura = (string) ($_SERVER['HTTP_X_SIGNATURE'] ?? '');
    $requestId  = (string) ($_SERVER['HTTP_X_REQUEST_ID'] ?? '');
    if ($assinatura === '' || $requestId === '') {
        return false;
    }

    $ts = null;
    $v1 = null;
    foreach (explode(',', $assinatura) as $parte) {
        $par = explode('=', trim($parte), 2);
        if (count($par) !== 2) {
            continue;
        }
        if ($par[0] === 'ts') { $ts = $par[1]; }
        if ($par[0] === 'v1') { $v1 = $par[1]; }
    }
    if ($ts === null || $v1 === null) {
        return false;
    }

    $dataId = (string) ($_GET['data.id'] ?? ($_GET['id'] ?? ''));
    if ($dataId === '') {
        $corpo  = json_decode($corpoBruto, true);
        $dataId = (string) ($corpo['data']['id'] ?? '');
    }
    if ($dataId === '') {
        return false;
    }

    $manifesto = 'id:' . strtolower($dataId) . ';request-id:' . $requestId . ';ts:' . $ts . ';';
    return hash_equals(hash_hmac('sha256', $manifesto, $segredo), $v1);
}

/** Traduz o status do Mercado Pago para o nosso enum. */
function mp_status(string $mp): string
{
    return match ($mp) {
        'approved', 'authorized'           => 'paid',
        'in_process', 'in_mediation', 'pending' => 'processing',
        'rejected'                         => 'failed',
        'refunded', 'charged_back'         => 'refunded',
        'cancelled'                        => 'cancelled',
        default                            => 'processing',
    };
}

/**
 * Processa uma notificacao. Devolve [payment_id|null, mensagem].
 *
 * Registra TODO evento em payment_events antes de interpretar: se a
 * cobranca ainda nao existir no banco (corrida entre criar e notificar), o
 * evento nao se perde e pode ser reprocessado sem pedir reenvio.
 */
function mp_processar_webhook(array $payload, bool $assinaturaOk, string $corpoBruto): array
{
    $tipo       = (string) ($payload['type'] ?? ($payload['topic'] ?? ''));
    $externalId = (string) ($payload['data']['id'] ?? ($_GET['data.id'] ?? ''));
    $requestId  = (string) ($_SERVER['HTTP_X_REQUEST_ID'] ?? '');

    $ev = db()->prepare(
        'INSERT INTO payment_events
            (gateway, tipo, external_id, request_id, assinatura_ok, payload)
         VALUES (?, ?, ?, ?, ?, CAST(? AS JSON))'
    );
    $ev->execute([
        MP_GATEWAY, $tipo ?: null, $externalId ?: null, $requestId ?: null,
        $assinaturaOk ? 1 : 0,
        json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '{}',
    ]);
    $eventoId = (int) db()->lastInsertId();

    $encerrar = static function (int $eventoId, ?int $paymentId, string $msg, bool $ok) {
        db()->prepare(
            'UPDATE payment_events SET processado = ?, payment_id = ?, erro = ? WHERE id = ?'
        )->execute([$ok ? 1 : 0, $paymentId, $ok ? null : mb_substr($msg, 0, 255), $eventoId]);
        return [$paymentId, $msg];
    };

    if (!$assinaturaOk) {
        return $encerrar($eventoId, null, 'assinatura invalida', false);
    }
    if ($tipo !== 'payment' || $externalId === '') {
        // merchant_order e outros tipos nao alteram nada aqui.
        return $encerrar($eventoId, null, 'tipo ignorado: ' . ($tipo ?: 'vazio'), true);
    }

    // Busca o pagamento no gateway: NUNCA confiar no valor que vem no
    // corpo da notificacao, que nao e autenticado linha a linha.
    try {
        $pg = mp_call('GET', '/v1/payments/' . rawurlencode($externalId));
    } catch (Throwable $e) {
        return $encerrar($eventoId, null, 'falha ao consultar o pagamento: ' . $e->getMessage(), false);
    }

    $referencia = (string) ($pg['external_reference'] ?? '');
    $status     = mp_status((string) ($pg['status'] ?? ''));
    $valor      = (float) ($pg['transaction_amount'] ?? 0);
    $liquido    = (float) ($pg['transaction_details']['net_received_amount'] ?? 0);
    $taxa       = 0.0;
    foreach ((array) ($pg['fee_details'] ?? []) as $f) {
        $taxa += (float) ($f['amount'] ?? 0);
    }
    $metodo = (string) ($pg['payment_method_id'] ?? '');
    $pagoEm = $pg['date_approved'] ?? null;

    $st = db()->prepare('SELECT id, site_id, status, periodo_fim FROM payments WHERE referencia = ?');
    $st->execute([$referencia]);
    $linha = $st->fetch();
    if (!$linha) {
        return $encerrar($eventoId, null, 'cobranca nao encontrada para a referencia ' . $referencia, false);
    }

    db()->prepare(
        'UPDATE payments
            SET external_id = ?, status = ?, amount = ?, fee = ?, net_amount = ?,
                payment_method = ?, paid_at = ?, metadata = CAST(? AS JSON)
          WHERE id = ?'
    )->execute([
        $externalId,
        $status,
        $valor > 0 ? $valor : null,
        round($taxa, 2),
        $liquido > 0 ? round($liquido, 2) : round($valor - $taxa, 2),
        $metodo ?: null,
        $status === 'paid' && $pagoEm ? gmdate('Y-m-d H:i:s', strtotime((string) $pagoEm)) : null,
        json_encode($pg, JSON_UNESCAPED_UNICODE) ?: '{}',
        $linha['id'],
    ]);

    /*
     * Efeito de negocio: so avanca a renovacao do site na PRIMEIRA vez que
     * o pagamento passa a pago. O Mercado Pago reenvia a mesma notificacao
     * varias vezes -- sem essa checagem, cada reenvio esticaria o prazo do
     * cliente de novo.
     */
    if ($status === 'paid' && $linha['status'] !== 'paid' && $linha['periodo_fim']) {
        db()->prepare(
            'UPDATE sites
                SET renews_at = ?,
                    status = CASE WHEN status = ? THEN ? ELSE status END
              WHERE id = ?'
        )->execute([$linha['periodo_fim'], 'pending', 'active', $linha['site_id']]);

        audit('pagamentos.confirmou', $linha['site_id'], [
            'payment_id' => (int) $linha['id'],
            'valor'      => $valor,
            'metodo'     => $metodo,
            'renova_em'  => $linha['periodo_fim'],
        ]);
    }

    return $encerrar($eventoId, (int) $linha['id'], 'status ' . $status, true);
}
