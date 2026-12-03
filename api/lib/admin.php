<?php
declare(strict_types=1);

/*
 * Superficie administrativa da API.
 *
 * Espelha o /admin/ do euconvido. Nao inclui newsletter, que no minidot nao
 * tem dado por baixo (sem lista de inscritos).
 *
 * Pagamentos existe (ver lib/pagamentos.php), mas com modelo DIFERENTE do
 * euconvido: la e marketplace, cada dono de evento conecta a propria conta
 * por OAuth e recebe dos convidados; aqui a Minidot recebe na sua conta, com
 * uma credencial so. Por isso nao ha OAuth, callback nem renovacao de token.
 *
 * TODA rota aqui passa por require_admin(). TODA rota que altera estado
 * chama audit() -- com duas pessoas administrando, sem isso nao ha como
 * saber quem fez o que.
 */

const GEOIP_DB      = '/var/lib/geoip/dbip-city-lite.mmdb';
const GEOIP_PEDIDO  = '/var/lib/minidot/pedidos/geoip-update';
const DEPLOY_PEDIDO = '/var/lib/minidot/pedidos/deploy';
// Escrito pelo processo de root (infra/minidot-pedidos.sh) ao fim de cada
// publicacao; o PHP so le.
const DEPLOY_STATUS = '/var/lib/minidot/deploy-status.json';
// Publicar pela tela so troca para esta ref. Aceitar ref vinda do navegador
// deixaria qualquer conta admin colocar no ar uma branch arbitraria.
const DEPLOY_REF    = 'main';

/** Despacha /admin/*. Encerra a requisicao. Nunca retorna. */
function admin_dispatch(string $method, string $path): never
{
    require_admin();

    $rotas = [
        'GET /admin/dashboard'              => 'admin_dashboard',
        'GET /admin/overview'               => 'admin_overview_route',
        'POST /admin/members'               => 'admin_members_add',

        'GET /admin/users'                  => 'admin_users_index',
        'GET /admin/users/{id}'             => 'admin_users_show',
        'POST /admin/users/{id}/admin'      => 'admin_users_toggle_admin',
        'POST /admin/users/{id}/sessions'   => 'admin_users_end_sessions',
        'POST /admin/users/{id}/verification' => 'admin_users_verification',
        'DELETE /admin/users/{id}'          => 'admin_users_destroy',

        'GET /admin/clients'                => 'admin_clients_index',
        'POST /admin/clients'               => 'admin_clients_store',
        'DELETE /admin/clients/{id}'        => 'admin_clients_destroy',
        'PUT /admin/sites/{id}'             => 'admin_sites_update',
        'POST /admin/sites/{id}/tracking-key' => 'admin_sites_rekey',

        'GET /admin/access'                 => 'admin_access_index',
        'GET /admin/audit'                  => 'admin_audit_index',

        'GET /admin/traffic'                => 'admin_traffic_index',
        'POST /admin/traffic/update-base'   => 'admin_traffic_update_base',
        'DELETE /admin/traffic'             => 'admin_traffic_reset',

        'GET /admin/reports'                => 'admin_reports_index',
        'GET /admin/reports/csv'            => 'admin_reports_csv',

        'GET /admin/deploy'                 => 'admin_deploy_show',
        'POST /admin/deploy'                => 'admin_deploy_request',

        'GET /admin/backup'                 => 'admin_backup_index',
        'POST /admin/backup/download'       => 'admin_backup_download',

        'GET /admin/mail'                   => 'admin_mail_show',
        'PUT /admin/mail'                   => 'admin_mail_update',
        'POST /admin/mail/test'             => 'admin_mail_test',

        'GET /admin/catalog'                => 'admin_catalog_index',
        'POST /admin/catalog/plans/{id}'    => 'admin_catalog_toggle_plan',

        'GET /admin/support'                => 'admin_support_show',
        'PUT /admin/support'                => 'admin_support_update',

        'GET /admin/payments'               => 'admin_pay_show',
        'PUT /admin/payments'               => 'admin_pay_update',
        'POST /admin/payments/test'         => 'admin_pay_test',
        'GET /admin/payments/list'          => 'admin_pay_list',
        'POST /admin/payments/charge'       => 'admin_pay_charge',
        'POST /admin/payments/{id}/cancel'  => 'admin_pay_cancel',
    ];

    foreach ($rotas as $padrao => $handler) {
        [$m, $p] = explode(' ', $padrao, 2);
        if ($m !== $method) {
            continue;
        }
        // {id} casa um segmento sem barra.
        $regex = '#^' . str_replace('\{id\}', '([^/]+)', preg_quote($p, '#')) . '$#';
        if (preg_match($regex, $path, $m2)) {
            $handler(...array_slice($m2, 1));
        }
    }

    fail(404, 'not_found', 'rota administrativa inexistente: ' . $method . ' ' . $path);
}

/** Periodo pedido na query, com padrao de 30 dias. */
function admin_period(): array
{
    $tz  = new DateTimeZone(TZ_NAME);
    $to  = $_GET['to']   ?? (new DateTimeImmutable('now', $tz))->format('Y-m-d');
    $from = $_GET['from'] ?? (new DateTimeImmutable($to, $tz))->modify('-29 day')->format('Y-m-d');
    return period_bounds((string) $from, (string) $to);
}

/** Paginacao simples e limitada, para a tela nao pedir o banco inteiro. */
function admin_paging(): array
{
    $limite = min(max((int) ($_GET['limit'] ?? 50), 1), 200);
    $offset = max((int) ($_GET['offset'] ?? 0), 0);
    return [$limite, $offset];
}

// ===================================================================
// Dashboard
// ===================================================================

function admin_dashboard(): never
{
    $p = admin_period();
    $d = db();

    $contagem = static function (string $sql) use ($d): int {
        return (int) $d->query($sql)->fetchColumn();
    };

    $st = $d->prepare(
        'SELECT SUM(type = ?)                                       AS pageviews,
                COUNT(DISTINCT CASE WHEN type = ? THEN visitor END) AS visitors,
                SUM(type = ?)                                       AS clicks
           FROM site_events WHERE created_at >= ? AND created_at < ?'
    );
    $st->execute(['pageview', 'pageview', 'click', $p['start'], $p['end']]);
    $tot = $st->fetch() ?: [];

    // Renovacoes que exigem acao: vencidas ou nos proximos 30 dias.
    $st = $d->query(
        "SELECT s.id, s.name AS site, c.name AS client, s.renews_at, s.status,
                DATEDIFF(s.renews_at, CURRENT_DATE) AS dias
           FROM sites s JOIN clients c ON c.id = s.client_id
          WHERE s.renews_at IS NOT NULL
            AND s.renews_at <= CURRENT_DATE + INTERVAL 30 DAY
          ORDER BY s.renews_at"
    );

    respond(200, [
        'periodo'   => ['from' => $p['from'], 'to' => $p['to']],
        'totais'    => [
            'usuarios'  => $contagem('SELECT COUNT(*) FROM users'),
            'admins'    => $contagem('SELECT COUNT(*) FROM minidot_admins'),
            'clientes'  => $contagem('SELECT COUNT(*) FROM clients'),
            'sites'     => $contagem('SELECT COUNT(*) FROM sites'),
            'vinculos'  => $contagem('SELECT COUNT(*) FROM client_members'),
            'sem_vinculo' => $contagem(
                'SELECT COUNT(*) FROM users u
                  WHERE NOT EXISTS (SELECT 1 FROM client_members m WHERE m.user_id = u.id)
                    AND NOT EXISTS (SELECT 1 FROM minidot_admins a WHERE a.user_id = u.id)'
            ),
            'nao_confirmados' => $contagem('SELECT COUNT(*) FROM users WHERE email_confirmed_at IS NULL'),
            'sessoes_ativas'  => $contagem('SELECT COUNT(*) FROM sessions WHERE expires_at > UTC_TIMESTAMP(6)'),
        ],
        'sites_por_status' => $d->query(
            'SELECT status, COUNT(*) AS n FROM sites GROUP BY status'
        )->fetchAll(),
        'sites_por_plano' => $d->query(
            'SELECT plan, COUNT(*) AS n FROM sites GROUP BY plan'
        )->fetchAll(),
        'trafego_periodo' => [
            'pageviews' => (int) ($tot['pageviews'] ?? 0),
            'visitors'  => (int) ($tot['visitors']  ?? 0),
            'clicks'    => (int) ($tot['clicks']    ?? 0),
        ],
        'renovacoes'  => $st->fetchAll(),
        'logins_7d'   => $d->query(
            "SELECT resultado, COUNT(*) AS n FROM access_log
              WHERE created_at > UTC_TIMESTAMP(6) - INTERVAL 7 DAY
              GROUP BY resultado"
        )->fetchAll(),
    ]);
}

function admin_overview_route(): never
{
    respond(200, ['sites' => admin_overview(query('from'), query('to'))]);
}

/**
 * Vincula um usuario ja cadastrado a um cliente.
 * E ISTO que da acesso: criar conta, por si, nao mostra dado nenhum.
 */
function admin_members_add(): never
{
    $b        = body();
    $clientId = (string) ($b['client_id'] ?? '');
    $email    = strtolower(trim((string) ($b['email'] ?? '')));

    $st = db()->prepare('SELECT name FROM clients WHERE id = ?');
    $st->execute([$clientId]);
    $cliente = $st->fetchColumn();
    if ($cliente === false) {
        fail(404, 'client_not_found', 'cliente nao encontrado');
    }

    $st = db()->prepare('SELECT id FROM users WHERE email = ?');
    $st->execute([$email]);
    $userId = $st->fetchColumn();
    if ($userId === false) {
        fail(404, 'user_not_found', 'usuario nao encontrado: crie a conta em /painel/ primeiro');
    }

    db()->prepare('INSERT IGNORE INTO client_members (client_id, user_id) VALUES (?, ?)')
        ->execute([$clientId, $userId]);

    audit('clientes.vinculou_acesso', $clientId, ['cliente' => $cliente, 'email' => $email]);
    respond(200, ['ok' => true, 'user_id' => $userId]);
}

// ===================================================================
// Usuarios
// ===================================================================

function admin_users_index(): never
{
    [$limite, $offset] = admin_paging();
    $busca = trim((string) ($_GET['q'] ?? ''));

    $where = $busca === '' ? '' : 'WHERE u.email LIKE ?';
    $args  = $busca === '' ? [] : ['%' . $busca . '%'];

    $st = db()->prepare(
        "SELECT u.id, u.email, u.created_at, u.email_confirmed_at,
                EXISTS(SELECT 1 FROM minidot_admins a WHERE a.user_id = u.id) AS is_admin,
                (SELECT COUNT(*) FROM client_members m WHERE m.user_id = u.id) AS vinculos,
                (SELECT COUNT(*) FROM sessions s
                  WHERE s.user_id = u.id AND s.expires_at > UTC_TIMESTAMP(6))  AS sessoes,
                (SELECT MAX(l.created_at) FROM access_log l
                  WHERE l.user_id = u.id AND l.resultado = 'sucesso')          AS ultimo_acesso
           FROM users u $where
          ORDER BY u.created_at DESC
          LIMIT $limite OFFSET $offset"
    );
    $st->execute($args);

    $total = db()->prepare("SELECT COUNT(*) FROM users u $where");
    $total->execute($args);

    respond(200, [
        'users' => array_map(static function (array $r): array {
            $r['is_admin'] = (bool) $r['is_admin'];
            $r['vinculos'] = (int) $r['vinculos'];
            $r['sessoes']  = (int) $r['sessoes'];
            return $r;
        }, $st->fetchAll()),
        'total'  => (int) $total->fetchColumn(),
        'limit'  => $limite,
        'offset' => $offset,
    ]);
}

function admin_users_show(string $id): never
{
    $st = db()->prepare(
        'SELECT u.id, u.email, u.created_at, u.email_confirmed_at,
                EXISTS(SELECT 1 FROM minidot_admins a WHERE a.user_id = u.id) AS is_admin
           FROM users u WHERE u.id = ?'
    );
    $st->execute([$id]);
    $user = $st->fetch();
    if (!$user) {
        fail(404, 'user_not_found', 'usuario nao encontrado');
    }
    $user['is_admin'] = (bool) $user['is_admin'];

    $vinculos = db()->prepare(
        'SELECT c.id, c.name,
                (SELECT COUNT(*) FROM sites s WHERE s.client_id = c.id) AS sites
           FROM client_members m JOIN clients c ON c.id = m.client_id
          WHERE m.user_id = ? ORDER BY c.name'
    );
    $vinculos->execute([$id]);

    $sessoes = db()->prepare(
        'SELECT created_at, expires_at FROM sessions
          WHERE user_id = ? AND expires_at > UTC_TIMESTAMP(6)
          ORDER BY created_at DESC'
    );
    $sessoes->execute([$id]);

    $acessos = db()->prepare(
        'SELECT created_at, resultado, country, region, city, user_agent
           FROM access_log WHERE user_id = ?
          ORDER BY created_at DESC LIMIT 20'
    );
    $acessos->execute([$id]);

    respond(200, [
        'user'     => $user,
        'vinculos' => $vinculos->fetchAll(),
        'sessoes'  => $sessoes->fetchAll(),
        'acessos'  => $acessos->fetchAll(),
    ]);
}

function admin_users_toggle_admin(string $id): never
{
    $eu = require_admin();

    $st = db()->prepare('SELECT email FROM users WHERE id = ?');
    $st->execute([$id]);
    $email = $st->fetchColumn();
    if ($email === false) {
        fail(404, 'user_not_found', 'usuario nao encontrado');
    }

    $st = db()->prepare('SELECT 1 FROM minidot_admins WHERE user_id = ?');
    $st->execute([$id]);
    $eraAdmin = (bool) $st->fetchColumn();

    /*
     * Nao deixa remover o ultimo admin. Sao duas pessoas administrando:
     * tirar o proprio acesso por engano trancaria as duas fora do painel,
     * e a unica saida seria SQL no servidor.
     */
    if ($eraAdmin) {
        $restantes = (int) db()->query('SELECT COUNT(*) FROM minidot_admins')->fetchColumn();
        if ($restantes <= 1) {
            fail(409, 'last_admin', 'este e o unico administrador; promova outra conta antes de remover');
        }
        if ($id === $eu['id']) {
            fail(409, 'self_demote', 'use outra conta de administrador para remover a sua');
        }
        db()->prepare('DELETE FROM minidot_admins WHERE user_id = ?')->execute([$id]);
    } else {
        db()->prepare('INSERT IGNORE INTO minidot_admins (user_id) VALUES (?)')->execute([$id]);
    }

    audit($eraAdmin ? 'usuarios.removeu_admin' : 'usuarios.tornou_admin', $id, ['email' => $email]);
    respond(200, ['ok' => true, 'is_admin' => !$eraAdmin]);
}

function admin_users_end_sessions(string $id): never
{
    $st = db()->prepare('DELETE FROM sessions WHERE user_id = ?');
    $st->execute([$id]);
    $n = $st->rowCount();

    audit('usuarios.encerrou_sessoes', $id, ['sessoes' => $n]);
    respond(200, ['ok' => true, 'encerradas' => $n]);
}

function admin_users_verification(string $id): never
{
    $st = db()->prepare('SELECT email, email_confirmed_at FROM users WHERE id = ?');
    $st->execute([$id]);
    $user = $st->fetch();
    if (!$user) {
        fail(404, 'user_not_found', 'usuario nao encontrado');
    }
    if ($user['email_confirmed_at'] !== null) {
        respond(200, ['ok' => true, 'message' => 'esta conta ja esta confirmada']);
    }

    if (mail_enabled()) {
        send_confirm_mail($user['email'], issue_token($id, 'confirm'));
        audit('usuarios.reenviou_verificacao', $id, ['email' => $user['email']]);
        respond(200, ['ok' => true, 'message' => 'link de confirmacao reenviado']);
    }

    // Sem SMTP nao ha como reenviar: confirma na mao, e isso fica auditado.
    db()->prepare('UPDATE users SET email_confirmed_at = UTC_TIMESTAMP(6) WHERE id = ?')->execute([$id]);
    audit('usuarios.confirmou_manualmente', $id, [
        'email'  => $user['email'],
        'motivo' => 'SMTP desligado',
    ]);
    respond(200, ['ok' => true, 'message' => 'SMTP desligado: conta confirmada manualmente']);
}

function admin_users_destroy(string $id): never
{
    $eu = require_admin();
    if ($id === $eu['id']) {
        fail(409, 'self_delete', 'nao e possivel excluir a propria conta');
    }

    $st = db()->prepare('SELECT email FROM users WHERE id = ?');
    $st->execute([$id]);
    $email = $st->fetchColumn();
    if ($email === false) {
        fail(404, 'user_not_found', 'usuario nao encontrado');
    }

    $restantes = (int) db()->query('SELECT COUNT(*) FROM minidot_admins')->fetchColumn();
    $st = db()->prepare('SELECT 1 FROM minidot_admins WHERE user_id = ?');
    $st->execute([$id]);
    if ($st->fetchColumn() && $restantes <= 1) {
        fail(409, 'last_admin', 'este e o unico administrador');
    }

    // As FKs cuidam de sessions, user_tokens, client_members e minidot_admins.
    // audit_log e access_log usam ON DELETE SET NULL: o historico fica.
    db()->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);

    audit('usuarios.excluiu', $id, ['email' => $email]);
    respond(200, ['ok' => true]);
}

// ===================================================================
// Clientes e sites  (equivale a area de eventos do euconvido)
// ===================================================================

function admin_clients_index(): never
{
    $st = db()->query(
        "SELECT c.id, c.name, c.created_at,
                (SELECT COUNT(*) FROM client_members m WHERE m.client_id = c.id) AS membros,
                (SELECT COUNT(*) FROM sites s WHERE s.client_id = c.id)          AS sites
           FROM clients c ORDER BY c.name"
    );
    $clientes = $st->fetchAll();

    $sites = db()->query(
        "SELECT s.id, s.client_id, s.name, s.url, s.plan, s.billing, s.status,
                s.started_at, s.renews_at, s.tracking_key, s.allowed_hosts,
                s.source_path,
                (SELECT COUNT(*) FROM site_events e WHERE e.site_id = s.id) AS eventos
           FROM sites s ORDER BY s.name"
    )->fetchAll();

    foreach ($sites as &$s) {
        $s['allowed_hosts'] = json_decode((string) $s['allowed_hosts'], true) ?: [];
        $s['eventos']       = (int) $s['eventos'];
    }

    respond(200, ['clients' => $clientes, 'sites' => $sites]);
}

function admin_clients_store(): never
{
    $b     = body();
    $nome  = trim((string) ($b['name'] ?? ''));
    $site  = $b['site'] ?? null;

    if (mb_strlen($nome) < 2 || mb_strlen($nome) > 120) {
        fail(400, 'invalid_name', 'o nome do cliente precisa ter de 2 a 120 caracteres');
    }

    $clientId = uuid4();
    db()->beginTransaction();
    try {
        db()->prepare('INSERT INTO clients (id, name) VALUES (?, ?)')->execute([$clientId, $nome]);

        $siteId = null;
        if (is_array($site)) {
            $siteId = admin_site_insert($clientId, $site);
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }

    audit('clientes.criou', $clientId, ['name' => $nome, 'site_id' => $siteId]);
    respond(201, ['ok' => true, 'client_id' => $clientId, 'site_id' => $siteId]);
}

/** Valida e insere um site. Usado na criacao de cliente. */
function admin_site_insert(string $clientId, array $s): string
{
    $planos  = ['basic', 'flow', 'own'];
    $cobr    = ['mensal', 'anual', 'avulso'];
    $estados = ['pending', 'active', 'suspended', 'canceled'];

    $nome = trim((string) ($s['name'] ?? ''));
    $url  = trim((string) ($s['url'] ?? ''));
    if (mb_strlen($nome) < 2) {
        fail(400, 'invalid_site_name', 'o nome do site precisa ter ao menos 2 caracteres');
    }
    if (!preg_match('#^https?://#', $url)) {
        fail(400, 'invalid_url', 'a URL precisa comecar com http:// ou https://');
    }

    $hosts = $s['allowed_hosts'] ?? [];
    if (!is_array($hosts)) {
        fail(400, 'invalid_hosts', 'allowed_hosts precisa ser uma lista');
    }
    // Normaliza: so o host, minusculo, sem esquema nem barra.
    $hosts = array_values(array_unique(array_filter(array_map(
        static fn($h): string => strtolower(trim((string) preg_replace('#^https?://|/.*$#', '', (string) $h))),
        $hosts
    ))));
    if ($hosts === []) {
        fail(400, 'empty_hosts', 'informe ao menos um host autorizado, senao a coleta nao registra nada');
    }

    $plano  = in_array($s['plan'] ?? '', $planos, true) ? $s['plan'] : 'basic';
    $status = in_array($s['status'] ?? '', $estados, true) ? $s['status'] : 'pending';
    $cobrar = in_array($s['billing'] ?? '', $cobr, true) ? $s['billing'] : null;

    $siteId = uuid4();
    db()->prepare(
        'INSERT INTO sites
            (id, client_id, name, url, allowed_hosts, plan, billing, status,
             started_at, renews_at, tracking_key, source_path)
         VALUES (?, ?, ?, ?, CAST(? AS JSON), ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $siteId,
        $clientId,
        mb_substr($nome, 0, 120),
        mb_substr($url, 0, 500),
        json_encode($hosts, JSON_UNESCAPED_UNICODE),
        $plano,
        $cobrar,
        $status,
        admin_data($s['started_at'] ?? null),
        admin_data($s['renews_at'] ?? null),
        bin2hex(random_bytes(12)),
        ($sp = trim((string) ($s['source_path'] ?? ''))) === '' ? null : mb_substr($sp, 0, 100),
    ]);

    return $siteId;
}

/** Aceita YYYY-MM-DD ou vazio. Rejeita formato invalido em vez de gravar lixo. */
function admin_data($v): ?string
{
    $v = trim((string) ($v ?? ''));
    if ($v === '') {
        return null;
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) {
        fail(400, 'invalid_date', 'datas devem estar no formato YYYY-MM-DD');
    }
    return $v;
}

function admin_sites_update(string $id): never
{
    $st = db()->prepare('SELECT name FROM sites WHERE id = ?');
    $st->execute([$id]);
    $nomeAtual = $st->fetchColumn();
    if ($nomeAtual === false) {
        fail(404, 'site_not_found', 'site nao encontrado');
    }

    $b       = body();
    $planos  = ['basic', 'flow', 'own'];
    $cobr    = ['mensal', 'anual', 'avulso'];
    $estados = ['pending', 'active', 'suspended', 'canceled'];

    $sets = [];
    $args = [];
    $mudou = [];

    $texto = static function (string $campo, int $max) use ($b, &$sets, &$args, &$mudou): void {
        if (!array_key_exists($campo, $b)) {
            return;
        }
        $sets[]  = "$campo = ?";
        $args[]  = mb_substr(trim((string) $b[$campo]), 0, $max);
        $mudou[] = $campo;
    };
    $texto('name', 120);

    if (array_key_exists('url', $b)) {
        if (!preg_match('#^https?://#', (string) $b['url'])) {
            fail(400, 'invalid_url', 'a URL precisa comecar com http:// ou https://');
        }
        $sets[] = 'url = ?';
        $args[] = mb_substr((string) $b['url'], 0, 500);
        $mudou[] = 'url';
    }

    foreach (['plan' => $planos, 'status' => $estados] as $campo => $validos) {
        if (array_key_exists($campo, $b)) {
            if (!in_array($b[$campo], $validos, true)) {
                fail(400, 'invalid_' . $campo, $campo . ' invalido');
            }
            $sets[] = "$campo = ?";
            $args[] = $b[$campo];
            $mudou[] = $campo;
        }
    }
    if (array_key_exists('billing', $b)) {
        $v = $b['billing'];
        if ($v !== null && !in_array($v, $cobr, true)) {
            fail(400, 'invalid_billing', 'cobranca invalida');
        }
        $sets[] = 'billing = ?';
        $args[] = $v;
        $mudou[] = 'billing';
    }
    foreach (['started_at', 'renews_at'] as $campo) {
        if (array_key_exists($campo, $b)) {
            $sets[] = "$campo = ?";
            $args[] = admin_data($b[$campo]);
            $mudou[] = $campo;
        }
    }
    if (array_key_exists('source_path', $b)) {
        $sp = trim((string) $b['source_path']);
        // Impede sair da arvore do site com ../
        if ($sp !== '' && !preg_match('#^[A-Za-z0-9._-]+$#', $sp)) {
            fail(400, 'invalid_source_path', 'source_path aceita apenas letras, numeros, ponto, hifen e sublinhado');
        }
        $sets[] = 'source_path = ?';
        $args[] = $sp === '' ? null : $sp;
        $mudou[] = 'source_path';
    }
    if (array_key_exists('allowed_hosts', $b)) {
        if (!is_array($b['allowed_hosts'])) {
            fail(400, 'invalid_hosts', 'allowed_hosts precisa ser uma lista');
        }
        $hosts = array_values(array_unique(array_filter(array_map(
            static fn($h): string => strtolower(trim((string) preg_replace('#^https?://|/.*$#', '', (string) $h))),
            $b['allowed_hosts']
        ))));
        if ($hosts === []) {
            fail(400, 'empty_hosts', 'informe ao menos um host, senao a coleta deste site para');
        }
        $sets[] = 'allowed_hosts = CAST(? AS JSON)';
        $args[] = json_encode($hosts, JSON_UNESCAPED_UNICODE);
        $mudou[] = 'allowed_hosts';
    }

    if ($sets === []) {
        fail(400, 'nothing_to_update', 'nenhum campo valido enviado');
    }

    $args[] = $id;
    db()->prepare('UPDATE sites SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($args);

    audit('sites.alterou', $id, ['site' => $nomeAtual, 'campos' => $mudou]);
    respond(200, ['ok' => true, 'campos' => $mudou]);
}

function admin_sites_rekey(string $id): never
{
    $st = db()->prepare('SELECT name, tracking_key FROM sites WHERE id = ?');
    $st->execute([$id]);
    $site = $st->fetch();
    if (!$site) {
        fail(404, 'site_not_found', 'site nao encontrado');
    }

    $nova = bin2hex(random_bytes(12));
    db()->prepare('UPDATE sites SET tracking_key = ? WHERE id = ?')->execute([$nova, $id]);

    audit('sites.trocou_chave', $id, ['site' => $site['name']]);
    respond(200, [
        'ok'           => true,
        'tracking_key' => $nova,
        // Aviso explicito: a chave antiga para de funcionar na hora.
        'aviso'        => 'troque o script no site do cliente; a chave anterior parou de coletar agora',
    ]);
}

function admin_clients_destroy(string $id): never
{
    $st = db()->prepare(
        'SELECT c.name,
                (SELECT COUNT(*) FROM sites s WHERE s.client_id = c.id) AS sites,
                (SELECT COUNT(*) FROM site_events e
                   JOIN sites s2 ON s2.id = e.site_id WHERE s2.client_id = c.id) AS eventos
           FROM clients c WHERE c.id = ?'
    );
    $st->execute([$id]);
    $cli = $st->fetch();
    if (!$cli) {
        fail(404, 'client_not_found', 'cliente nao encontrado');
    }

    // Exclusao em cascata apaga sites e TODO o historico de metricas.
    // Exige confirmacao explicita para nao acontecer por clique errado.
    if ((body()['confirm'] ?? false) !== true) {
        fail(409, 'confirm_required', sprintf(
            'excluir este cliente apaga %d site(s) e %d evento(s) de metrica, '
            . 'sem volta; reenvie com {"confirm":true}',
            (int) $cli['sites'],
            (int) $cli['eventos']
        ));
    }

    db()->prepare('DELETE FROM clients WHERE id = ?')->execute([$id]);

    audit('clientes.excluiu', $id, [
        'name'    => $cli['name'],
        'sites'   => (int) $cli['sites'],
        'eventos' => (int) $cli['eventos'],
    ]);
    respond(200, ['ok' => true]);
}

// ===================================================================
// Acessos e auditoria
// ===================================================================

function admin_access_index(): never
{
    [$limite, $offset] = admin_paging();
    $res = $_GET['resultado'] ?? null;
    $validos = ['sucesso', 'senha_incorreta', 'nao_confirmado', 'inexistente'];

    $where = '';
    $args  = [];
    if ($res !== null && in_array($res, $validos, true)) {
        $where = 'WHERE resultado = ?';
        $args  = [$res];
    }

    $st = db()->prepare(
        "SELECT created_at, email, resultado, country, region, city, user_agent
           FROM access_log $where
          ORDER BY created_at DESC LIMIT $limite OFFSET $offset"
    );
    $st->execute($args);

    $total = db()->prepare("SELECT COUNT(*) FROM access_log $where");
    $total->execute($args);

    respond(200, [
        'acessos' => $st->fetchAll(),
        'total'   => (int) $total->fetchColumn(),
        'resumo'  => db()->query(
            "SELECT resultado, COUNT(*) AS n FROM access_log
              WHERE created_at > UTC_TIMESTAMP(6) - INTERVAL 30 DAY
              GROUP BY resultado"
        )->fetchAll(),
        'limit'   => $limite,
        'offset'  => $offset,
    ]);
}

function admin_audit_index(): never
{
    [$limite, $offset] = admin_paging();
    $st = db()->prepare(
        "SELECT created_at, user_email, acao, alvo, meta
           FROM audit_log ORDER BY created_at DESC LIMIT $limite OFFSET $offset"
    );
    $st->execute();

    $linhas = array_map(static function (array $r): array {
        $r['meta'] = $r['meta'] === null ? null : json_decode((string) $r['meta'], true);
        return $r;
    }, $st->fetchAll());

    respond(200, [
        'registros' => $linhas,
        'total'     => (int) db()->query('SELECT COUNT(*) FROM audit_log')->fetchColumn(),
        'limit'     => $limite,
        'offset'    => $offset,
    ]);
}

// ===================================================================
// Trafego / GeoIP
// ===================================================================

function admin_traffic_index(): never
{
    $existe = is_file(GEOIP_DB);

    respond(200, [
        'base' => [
            'caminho'     => GEOIP_DB,
            'existe'      => $existe,
            'tamanho'     => $existe ? filesize(GEOIP_DB) : null,
            'atualizada'  => $existe ? gmdate('Y-m-d H:i:s', (int) filemtime(GEOIP_DB)) : null,
            'dias'        => $existe ? (int) floor((time() - filemtime(GEOIP_DB)) / 86400) : null,
            'fonte'       => 'DB-IP Lite City (CC-BY)',
            'pedido_pendente' => is_file(GEOIP_PEDIDO),
        ],
        // Quanto do trafego o GeoIP consegue resolver. Se 'sem_local' for
        // alto, a base esta velha ou o trafego vem muito de VPN.
        'cobertura' => db()->query(
            "SELECT SUM(country IS NOT NULL) AS com_local,
                    SUM(country IS NULL)     AS sem_local
               FROM site_events
              WHERE created_at > UTC_TIMESTAMP(6) - INTERVAL 30 DAY"
        )->fetch(),
        'paises' => db()->query(
            "SELECT country AS label, COUNT(DISTINCT visitor) AS value
               FROM site_events
              WHERE country IS NOT NULL
                AND created_at > UTC_TIMESTAMP(6) - INTERVAL 30 DAY
              GROUP BY country ORDER BY value DESC LIMIT 15"
        )->fetchAll(),
        'estados' => db()->query(
            "SELECT region AS label, COUNT(DISTINCT visitor) AS value
               FROM site_events
              WHERE region IS NOT NULL
                AND created_at > UTC_TIMESTAMP(6) - INTERVAL 30 DAY
              GROUP BY region ORDER BY value DESC LIMIT 15"
        )->fetchAll(),
        'cidades' => db()->query(
            "SELECT city AS label, COUNT(DISTINCT visitor) AS value
               FROM site_events
              WHERE city IS NOT NULL
                AND created_at > UTC_TIMESTAMP(6) - INTERVAL 30 DAY
              GROUP BY city ORDER BY value DESC LIMIT 15"
        )->fetchAll(),
    ]);
}

/*
 * Atualizar a base exige escrever em /var/lib/geoip e recarregar o nginx --
 * privilegio de root. O PHP NAO faz isso: ele so cria um arquivo de pedido,
 * e um cron de root executa. Dar sudo ao www-data para nginx/curl seria
 * entregar root ao processo que atende a internet.
 */
function admin_traffic_update_base(): never
{
    $dir = dirname(GEOIP_PEDIDO);
    if (!is_dir($dir) || !is_writable($dir)) {
        fail(503, 'queue_unavailable',
            'a fila de pedidos nao esta disponivel: crie ' . $dir . ' gravavel por www-data');
    }
    file_put_contents(GEOIP_PEDIDO, (string) time());

    audit('trafego.pediu_atualizacao_base');
    respond(202, [
        'ok'      => true,
        'message' => 'pedido registrado; o processo de root executa em até 5 minutos',
    ]);
}

// ===================================================================
// Publicacao
// ===================================================================

/*
 * Publicar exige root (git no /var/www, chown, reload do nginx). Mesmo
 * modelo da base GeoIP: o PHP grava um pedido e o cron de root executa
 * /usr/local/bin/minidot-deploy. Existe porque o deploy automatico do
 * GitHub Actions nao alcanca a .155 (ver CLAUDE.md) e, sem isto, publicar
 * dependia de alguem com chave SSH.
 */
function admin_deploy_show(): never
{
    $ultimo = null;
    if (is_file(DEPLOY_STATUS)) {
        $ultimo = json_decode((string) file_get_contents(DEPLOY_STATUS), true) ?: null;
    }

    respond(200, [
        'ref'             => DEPLOY_REF,
        'pedido_pendente' => is_file(DEPLOY_PEDIDO),
        'pedido_em'       => is_file(DEPLOY_PEDIDO)
            ? gmdate('Y-m-d H:i:s', (int) filemtime(DEPLOY_PEDIDO)) : null,
        'ultimo'          => $ultimo,
        'github'          => deploy_github_head(),
        'fila_ok'         => is_dir(dirname(DEPLOY_PEDIDO)) && is_writable(dirname(DEPLOY_PEDIDO)),
    ]);
}

function admin_deploy_request(): never
{
    $dir = dirname(DEPLOY_PEDIDO);
    if (!is_dir($dir) || !is_writable($dir)) {
        fail(503, 'queue_unavailable',
            'a fila de pedidos nao esta disponivel: crie ' . $dir . ' gravavel por www-data');
    }
    if (is_file(DEPLOY_PEDIDO)) {
        fail(409, 'already_requested', 'ja existe uma publicacao na fila; aguarde terminar');
    }
    // O conteudo e ignorado pelo processo de root: a ref e fixa no script.
    file_put_contents(DEPLOY_PEDIDO, (string) time());

    audit('deploy.pediu_publicacao', DEPLOY_REF);
    respond(202, [
        'ok'      => true,
        'message' => 'publicação solicitada; o servidor executa em até 1 minuto',
    ]);
}

/*
 * Ultimo commit da main no GitHub, para a tela mostrar se ha algo esperando
 * publicacao. Falhar aqui nao pode derrubar a tela: devolve null.
 */
function deploy_github_head(): ?array
{
    $ch = curl_init('https://api.github.com/repos/AlanneDias/minidot/commits/' . DEPLOY_REF);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 5,
        CURLOPT_HTTPHEADER     => ['Accept: application/vnd.github+json', 'User-Agent: minidot-admin'],
    ]);
    $raw  = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $code !== 200) {
        return null;
    }
    $c = json_decode((string) $raw, true);
    if (!is_array($c) || empty($c['sha'])) {
        return null;
    }
    return [
        'commit'   => substr((string) $c['sha'], 0, 8),
        'mensagem' => strtok((string) ($c['commit']['message'] ?? ''), "\n"),
        'data'     => (string) ($c['commit']['committer']['date'] ?? ''),
    ];
}

function admin_traffic_reset(): never
{
    if ((body()['confirm'] ?? false) !== true) {
        $n = (int) db()->query('SELECT COUNT(*) FROM site_events')->fetchColumn();
        fail(409, 'confirm_required', sprintf(
            'isto apaga %d evento(s) de TODOS os clientes, sem volta; reenvie com {"confirm":true}',
            $n
        ));
    }

    $n = (int) db()->query('SELECT COUNT(*) FROM site_events')->fetchColumn();
    db()->exec('DELETE FROM site_events');

    audit('trafego.zerou_historico', null, ['eventos' => $n]);
    respond(200, ['ok' => true, 'apagados' => $n]);
}

// ===================================================================
// Relatorios
// ===================================================================

/** Linhas do relatorio: um registro por site no periodo. */
function admin_report_rows(array $p): array
{
    $st = db()->prepare(
        'SELECT c.name AS cliente, s.name AS site, s.url, s.plan, s.billing,
                s.status, s.started_at, s.renews_at,
                COALESCE(m.pageviews, 0) AS visualizacoes,
                COALESCE(m.visitors,  0) AS visitantes,
                COALESCE(m.clicks,    0) AS cliques,
                COALESCE(m.clickers,  0) AS visitantes_que_clicaram,
                (SELECT e.country FROM site_events e
                  WHERE e.site_id = s.id AND e.country IS NOT NULL
                    AND e.created_at >= ? AND e.created_at < ?
                  GROUP BY e.country ORDER BY COUNT(*) DESC LIMIT 1) AS pais,
                (SELECT e.city FROM site_events e
                  WHERE e.site_id = s.id AND e.city IS NOT NULL
                    AND e.created_at >= ? AND e.created_at < ?
                  GROUP BY e.city ORDER BY COUNT(*) DESC LIMIT 1) AS cidade
           FROM sites s
           JOIN clients c ON c.id = s.client_id
           LEFT JOIN (
                SELECT site_id,
                       SUM(type = ?)                                       AS pageviews,
                       COUNT(DISTINCT CASE WHEN type = ? THEN visitor END) AS visitors,
                       SUM(type = ?)                                       AS clicks,
                       COUNT(DISTINCT CASE WHEN type = ? THEN visitor END) AS clickers
                  FROM site_events WHERE created_at >= ? AND created_at < ?
                 GROUP BY site_id
           ) m ON m.site_id = s.id
          ORDER BY c.name, s.name'
    );
    $st->execute([
        $p['start'], $p['end'],
        $p['start'], $p['end'],
        'pageview', 'pageview', 'click', 'click',
        $p['start'], $p['end'],
    ]);
    return $st->fetchAll();
}

function admin_reports_index(): never
{
    $p = admin_period();
    $linhas = admin_report_rows($p);

    $soma = static fn(string $k): int => array_sum(array_map(
        static fn(array $r): int => (int) $r[$k],
        $linhas
    ));

    respond(200, [
        'periodo' => ['from' => $p['from'], 'to' => $p['to'], 'dias' => $p['days']],
        'linhas'  => $linhas,
        'totais'  => [
            'sites'                   => count($linhas),
            'visualizacoes'           => $soma('visualizacoes'),
            'visitantes'              => $soma('visitantes'),
            'cliques'                 => $soma('cliques'),
            'visitantes_que_clicaram' => $soma('visitantes_que_clicaram'),
        ],
    ]);
}

function admin_reports_csv(): never
{
    $p = admin_period();
    $linhas = admin_report_rows($p);

    audit('relatorios.exportou_csv', null, ['from' => $p['from'], 'to' => $p['to'], 'linhas' => count($linhas)]);

    $nome = sprintf('minidot-relatorio-%s-a-%s.csv', $p['from'], $p['to']);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $nome . '"');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'wb');
    // BOM: sem ele o Excel em pt-BR abre os acentos errados.
    fwrite($out, "\xEF\xBB\xBF");

    $colunas = ['cliente','site','url','plan','billing','status','started_at','renews_at',
                'visualizacoes','visitantes','cliques','visitantes_que_clicaram','pais','cidade'];
    fputcsv($out, $colunas, ';');
    foreach ($linhas as $r) {
        fputcsv($out, array_map(static fn(string $c) => $r[$c] ?? '', $colunas), ';');
    }
    fclose($out);
    exit;
}

// ===================================================================
// Backup
// ===================================================================

function admin_backup_index(): never
{
    $tabelas = db()->query(
        "SELECT TABLE_NAME AS tabela, TABLE_ROWS AS linhas,
                ROUND((DATA_LENGTH + INDEX_LENGTH)/1024, 1) AS kb
           FROM information_schema.tables
          WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME"
    )->fetchAll();

    respond(200, [
        'tabelas' => $tabelas,
        'ultimo_download' => db()->query(
            "SELECT created_at, user_email FROM audit_log
              WHERE acao = 'backup.baixou' ORDER BY created_at DESC LIMIT 1"
        )->fetch() ?: null,
        'aviso' => 'O download cobre apenas a base minidot. Arquivos do site '
                 . 'estao no Git; api/config.php nao esta em lugar nenhum '
                 . 'alem do servidor -- guarde a senha do banco separadamente.',
    ]);
}

/*
 * Dump em PHP puro, sem exec() nem mysqldump: o usuario do banco tem apenas
 * SELECT/INSERT/UPDATE/DELETE, e chamar shell a partir do processo web e
 * superficie de ataque que nao se paga para uma base desse tamanho.
 */
function admin_backup_download(): never
{
    $tabelas = db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

    audit('backup.baixou', null, ['tabelas' => count($tabelas)]);

    $nome = 'minidot-backup-' . gmdate('Ymd-His') . '.sql';
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $nome . '"');
    header('Cache-Control: no-store');

    $linha = static function (string $s): void {
        echo $s . "\n";
    };

    $linha('-- Backup da base minidot');
    $linha('-- Gerado em ' . gmdate('Y-m-d H:i:s') . ' UTC pelo painel administrativo.');
    $linha('-- Restauracao: mysql minidot < este-arquivo.sql');
    $linha('SET NAMES utf8mb4;');
    $linha('SET FOREIGN_KEY_CHECKS = 0;');
    $linha('');

    foreach ($tabelas as $t) {
        $cria = db()->query('SHOW CREATE TABLE `' . $t . '`')->fetch(PDO::FETCH_NUM)[1] ?? '';
        $linha('DROP TABLE IF EXISTS `' . $t . '`;');
        $linha($cria . ';');
        $linha('');

        $st = db()->query('SELECT * FROM `' . $t . '`');
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $vals = array_map(static function ($v): string {
                if ($v === null) {
                    return 'NULL';
                }
                return db()->quote((string) $v);
            }, $r);
            $linha('INSERT INTO `' . $t . '` (`' . implode('`,`', array_keys($r)) . '`) VALUES ('
                 . implode(',', $vals) . ');');
        }
        $linha('');
        flush();
    }

    $linha('SET FOREIGN_KEY_CHECKS = 1;');
    exit;
}

// ===================================================================
// E-mail (SMTP)
// ===================================================================

const MAIL_CAMPOS = [
    'mail.enabled'  => ['enabled',  false],
    'mail.from'     => ['from',     false],
    'mail.host'     => ['host',     false],
    'mail.port'     => ['port',     false],
    'mail.user'     => ['user',     false],
    'mail.password' => ['password', true],
];

function admin_mail_show(): never
{
    respond(200, [
        'config' => settings_for_screen(array_keys(MAIL_CAMPOS)),
        'efetivo' => [
            // O que de fato vale agora, somando banco e api/config.php.
            'enabled' => mail_enabled(),
            'origem'  => setting('mail.enabled') === null ? 'api/config.php' : 'banco',
        ],
        'aviso' => 'Enquanto o envio estiver desligado, contas nascem '
                 . 'confirmadas e a troca de senha e feita por um administrador. '
                 . 'O dominio minidot.me nao tem registro MX: use um remetente '
                 . 'de dominio que receba e-mail.',
    ]);
}

function admin_mail_update(): never
{
    $alteradas = settings_apply(MAIL_CAMPOS, body());
    if ($alteradas === []) {
        fail(400, 'nothing_to_update', 'nenhum campo valido enviado');
    }
    audit('email.salvou_configuracao', null, ['campos' => $alteradas]);
    respond(200, ['ok' => true, 'campos' => $alteradas]);
}

function admin_mail_test(): never
{
    $para = trim((string) (body()['to'] ?? ''));
    if (!filter_var($para, FILTER_VALIDATE_EMAIL)) {
        fail(400, 'invalid_email', 'informe um e-mail de destino valido');
    }
    if (!mail_enabled()) {
        fail(409, 'mail_disabled', 'o envio esta desligado; ligue antes de testar');
    }

    $cfg = mail_config();
    try {
        smtp_send(
            (string) $cfg['host'], (int) $cfg['port'], (string) $cfg['user'],
            (string) $cfg['password'], (string) $cfg['from'], $para,
            'Teste de envio do painel Minidot',
            "Se voce recebeu esta mensagem, o SMTP do painel esta funcionando.\n"
        );
    } catch (Throwable $e) {
        audit('email.teste_falhou', null, ['to' => $para, 'erro' => $e->getMessage()]);
        // A mensagem do SMTP ajuda a diagnosticar e nao expoe segredo.
        fail(502, 'smtp_error', 'falha no envio: ' . $e->getMessage());
    }

    audit('email.teste_enviado', null, ['to' => $para]);
    respond(200, ['ok' => true, 'message' => 'mensagem enviada para ' . $para]);
}

// ===================================================================
// Catalogo de planos
// ===================================================================

function admin_catalog_index(): never
{
    $desligados = setting('catalog.planos_desligados', []) ?: [];

    $uso = db()->query('SELECT plan, COUNT(*) AS n FROM sites GROUP BY plan')
        ->fetchAll(PDO::FETCH_KEY_PAIR);

    $planos = [];
    foreach (['basic' => 'Basic', 'flow' => 'Flow', 'own' => 'Own'] as $id => $nome) {
        $planos[] = [
            'id'     => $id,
            'nome'   => $nome,
            'ativo'  => !in_array($id, $desligados, true),
            'em_uso' => (int) ($uso[$id] ?? 0),
        ];
    }

    respond(200, [
        'planos' => $planos,
        'nota'   => 'Desligar um plano impede escolhe-lo em site novo. '
                  . 'Sites que ja o usam continuam intactos.',
    ]);
}

function admin_catalog_toggle_plan(string $id): never
{
    if (!in_array($id, ['basic', 'flow', 'own'], true)) {
        fail(404, 'plan_not_found', 'plano inexistente');
    }

    $desligados = setting('catalog.planos_desligados', []) ?: [];
    $estava = in_array($id, $desligados, true);

    if ($estava) {
        $desligados = array_values(array_diff($desligados, [$id]));
    } else {
        // Nao deixa desligar todos: sem plano ativo nao se cadastra site.
        if (count($desligados) >= 2) {
            fail(409, 'last_plan', 'mantenha ao menos um plano ativo');
        }
        $desligados[] = $id;
    }

    setting_set('catalog.planos_desligados', $desligados);
    audit($estava ? 'catalogo.ligou_plano' : 'catalogo.desligou_plano', $id);
    respond(200, ['ok' => true, 'ativo' => $estava]);
}

// ===================================================================
// Pagamentos (Mercado Pago)
// ===================================================================

const PAG_CAMPOS = [
    'pagamentos.mercadopago.access_token'   => ['access_token',   true],
    'pagamentos.mercadopago.public_key'     => ['public_key',     false],
    'pagamentos.mercadopago.webhook_secret' => ['webhook_secret', true],
];

function admin_pay_show(): never
{
    $cfg = settings_for_screen(array_keys(PAG_CAMPOS));

    $resumo = db()->query(
        "SELECT status, COUNT(*) AS n, COALESCE(SUM(amount),0) AS total
           FROM payments GROUP BY status"
    )->fetchAll();

    $recebido = db()->query(
        "SELECT COALESCE(SUM(net_amount),0) AS liquido,
                COALESCE(SUM(amount),0)     AS bruto,
                COALESCE(SUM(fee),0)        AS taxas,
                COUNT(*)                    AS n
           FROM payments
          WHERE status = 'paid'
            AND paid_at > UTC_TIMESTAMP(6) - INTERVAL 30 DAY"
    )->fetch();

    respond(200, [
        'config'     => $cfg,
        'configurado'=> mp_configurado(),
        'modo'       => mp_modo(),
        'precos'     => setting('pagamentos.precos', precos_padrao()) ?: precos_padrao(),
        'resumo'     => $resumo,
        'ultimos_30' => $recebido,
        'webhook_url'=> rtrim((string) config('site_url'), '/') . '/api/webhooks/mercadopago',
        'eventos_com_erro' => (int) db()->query(
            "SELECT COUNT(*) FROM payment_events WHERE processado = 0"
        )->fetchColumn(),
        'aviso' => 'Cole o access token da conta que vai RECEBER. Token que '
                 . 'comeca com TEST- cobra em modo de teste; APP_USR- cobra de '
                 . 'verdade. Configure a URL de webhook acima no painel do '
                 . 'Mercado Pago, em Suas integracoes > Webhooks, e guarde a '
                 . 'chave secreta que ele gera: sem ela toda notificacao e '
                 . 'recusada.',
    ]);
}

function admin_pay_update(): never
{
    $b = body();
    $alteradas = settings_apply(PAG_CAMPOS, $b);

    // Tabela de precos: plano x periodicidade, em reais.
    if (isset($b['precos']) && is_array($b['precos'])) {
        $limpo = [];
        foreach (['basic', 'flow', 'own'] as $plano) {
            foreach (['mensal', 'anual', 'avulso'] as $per) {
                $v = $b['precos'][$plano][$per] ?? 0;
                $v = is_numeric($v) ? round((float) $v, 2) : 0.0;
                if ($v < 0) {
                    fail(400, 'preco_invalido', 'preco nao pode ser negativo');
                }
                $limpo[$plano][$per] = $v;
            }
        }
        setting_set('pagamentos.precos', $limpo);
        $alteradas[] = 'pagamentos.precos';
    }

    if ($alteradas === []) {
        fail(400, 'nothing_to_update', 'nenhum campo valido enviado');
    }

    audit('pagamentos.salvou_configuracao', null, ['campos' => $alteradas, 'modo' => mp_modo()]);
    respond(200, ['ok' => true, 'campos' => $alteradas, 'modo' => mp_modo()]);
}

function admin_pay_test(): never
{
    if (!mp_configurado()) {
        fail(409, 'nao_configurado', 'cole o access token antes de testar');
    }
    try {
        $conta = mp_conta();
    } catch (Throwable $e) {
        audit('pagamentos.teste_falhou', null, ['erro' => $e->getMessage()]);
        fail(502, 'mp_error', $e->getMessage());
    }

    audit('pagamentos.teste_ok', null, ['conta' => $conta['id'] ?? null, 'modo' => mp_modo()]);
    respond(200, ['ok' => true, 'conta' => $conta, 'modo' => mp_modo()]);
}

function admin_pay_list(): never
{
    [$limite, $offset] = admin_paging();
    $status = $_GET['status'] ?? null;
    $validos = ['pending', 'processing', 'paid', 'failed', 'refunded', 'cancelled'];

    $where = '';
    $args  = [];
    if ($status !== null && in_array($status, $validos, true)) {
        $where = 'WHERE p.status = ?';
        $args  = [$status];
    }

    $st = db()->prepare(
        "SELECT p.id, p.token, p.descricao, p.amount, p.fee, p.net_amount,
                p.status, p.payment_method, p.periodo_ini, p.periodo_fim,
                p.vencimento, p.paid_at, p.created_at, p.init_point,
                p.external_id, s.name AS site, c.name AS cliente
           FROM payments p
           JOIN sites s   ON s.id = p.site_id
           JOIN clients c ON c.id = s.client_id
           $where
          ORDER BY p.created_at DESC
          LIMIT $limite OFFSET $offset"
    );
    $st->execute($args);

    $total = db()->prepare("SELECT COUNT(*) FROM payments p $where");
    $total->execute($args);

    respond(200, [
        'pagamentos' => $st->fetchAll(),
        'total'      => (int) $total->fetchColumn(),
        'limit'      => $limite,
        'offset'     => $offset,
    ]);
}

function admin_pay_charge(): never
{
    if (!mp_configurado()) {
        fail(409, 'nao_configurado', 'configure o access token do Mercado Pago antes de cobrar');
    }
    $b = body();
    $siteId = (string) ($b['site_id'] ?? '');
    if ($siteId === '') {
        fail(400, 'missing_param', 'informe o site_id');
    }
    $valor = isset($b['valor']) && is_numeric($b['valor']) ? round((float) $b['valor'], 2) : null;

    try {
        $cobranca = criar_cobranca($siteId, $valor, $b['vencimento'] ?? null);
    } catch (RuntimeException $e) {
        fail(502, 'mp_error', $e->getMessage());
    }

    respond(201, ['ok' => true, 'cobranca' => $cobranca]);
}

function admin_pay_cancel(string $id): never
{
    $st = db()->prepare('SELECT id, status, descricao, external_id FROM payments WHERE id = ?');
    $st->execute([$id]);
    $pag = $st->fetch();
    if (!$pag) {
        fail(404, 'payment_not_found', 'cobranca nao encontrada');
    }
    if ($pag['status'] === 'paid') {
        fail(409, 'ja_pago', 'esta cobranca foi paga; para devolver, estorne no painel do Mercado Pago');
    }

    db()->prepare("UPDATE payments SET status = 'cancelled' WHERE id = ?")->execute([$id]);
    audit('pagamentos.cancelou', (string) $pag['id'], ['descricao' => $pag['descricao']]);
    respond(200, ['ok' => true]);
}

// ===================================================================
// Suporte
// ===================================================================

const SUPORTE_CAMPOS = [
    'suporte.email'    => ['email',    false],
    'suporte.whatsapp' => ['whatsapp', false],
    'suporte.horario'  => ['horario',  false],
    'suporte.aviso'    => ['aviso',    false],
];

function admin_support_show(): never
{
    respond(200, [
        'config' => settings_for_screen(array_keys(SUPORTE_CAMPOS)),
        'nota'   => 'Estes dados aparecem no rodape do painel do cliente. '
                  . 'O campo "aviso" exibe um recado para todos os clientes '
                  . 'quando preenchido -- use para manutencao programada.',
    ]);
}

function admin_support_update(): never
{
    $alteradas = settings_apply(SUPORTE_CAMPOS, body());
    if ($alteradas === []) {
        fail(400, 'nothing_to_update', 'nenhum campo valido enviado');
    }
    audit('suporte.salvou_configuracao', null, ['campos' => $alteradas]);
    respond(200, ['ok' => true, 'campos' => $alteradas]);
}
