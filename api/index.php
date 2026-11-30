<?php
declare(strict_types=1);

/*
 * Minidot Core - API do painel de clientes (MySQL)
 *
 * Substitui o Supabase: PostgREST + GoTrue + RLS + funcoes PL/pgSQL.
 * Rotas abaixo; respostas sempre JSON.
 *
 *   POST /api/auth/register        { email, password }
 *   POST /api/auth/login           { email, password }
 *   POST /api/auth/logout
 *   GET  /api/auth/session
 *   POST /api/auth/confirm         { token }
 *   POST /api/auth/reset-request   { email }
 *   POST /api/auth/reset           { token, password }
 *   POST /api/track                { key, type, visitor, path, source, device, target, host }
 *   GET  /api/sites
 *   GET  /api/metrics?site=&from=&to=
 *   GET  /api/admin/overview?from=&to=
 *   POST /api/admin/members        { client_id, email }
 */

require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/auth.php';
require __DIR__ . '/lib/authz.php';
require __DIR__ . '/lib/metrics.php';
require __DIR__ . '/lib/mail.php';

set_exception_handler(function (Throwable $e): void {
    error_log('[minidot-api] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    fail(500, 'internal_error', 'erro interno');
});

$path   = '/' . trim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '', '/');
$path   = preg_replace('#^/api#', '', $path) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$route  = $method . ' ' . $path;

/*
 * /track e chamada pelo navegador do visitante no site de cada cliente, que
 * roda em dominio proprio. A autorizacao de origem ali e POR SITE, contra
 * sites.allowed_hosts (ver a rota), e nao contra a lista global do painel --
 * usar a lista global aqui bloquearia todo cliente com dominio proprio.
 * Como a rota nao le cookie nem sessao (o track.js envia credentials:'omit'),
 * liberar a origem e seguro.
 */
if ($path === '/track') {
    cors_public();
} else {
    cors();
    require_same_origin();
}

// Limpeza oportunista, ~1 em 50 requisicoes.
if (random_int(1, 50) === 1) {
    prune_expired();
}

switch ($route) {

    // ---------------------------------------------------------------- auth

    case 'POST /auth/register': {
        $b = body();
        [$id, $token] = create_user((string) ($b['email'] ?? ''), (string) ($b['password'] ?? ''));

        // Resposta identica exista ou nao a conta, para nao enumerar e-mails.
        if ($id !== null && $token !== null) {
            send_confirm_mail((string) $b['email'], $token);
        }
        respond(200, [
            'ok'      => true,
            'message' => mail_enabled()
                ? 'Se o e-mail estiver disponivel, enviamos um link de confirmacao.'
                : 'Conta criada. Voce ja pode entrar.',
        ]);
    }

    case 'POST /auth/login': {
        $b    = body();
        $user = login((string) ($b['email'] ?? ''), (string) ($b['password'] ?? ''));
        respond(200, ['user' => $user, 'is_admin' => is_admin($user['id'])]);
    }

    case 'POST /auth/logout': {
        logout();
        respond(200, ['ok' => true]);
    }

    case 'GET /auth/session': {
        $user = current_user_row();
        if ($user === null) {
            respond(200, ['user' => null, 'is_admin' => false]);
        }
        respond(200, ['user' => $user, 'is_admin' => is_admin($user['id'])]);
    }

    case 'POST /auth/confirm': {
        $userId = consume_token((string) (body()['token'] ?? ''), 'confirm');
        if ($userId === null) {
            fail(400, 'invalid_token', 'link invalido ou expirado');
        }
        db()->prepare('UPDATE users SET email_confirmed_at = UTC_TIMESTAMP(6) WHERE id = ?')
            ->execute([$userId]);
        respond(200, ['ok' => true]);
    }

    case 'POST /auth/reset-request': {
        $email = strtolower(trim((string) (body()['email'] ?? '')));
        $st    = db()->prepare('SELECT id FROM users WHERE email = ?');
        $st->execute([$email]);
        $userId = $st->fetchColumn();

        if ($userId) {
            send_reset_mail($email, issue_token((string) $userId, 'reset'));
        }
        // Mesma resposta em qualquer caso.
        respond(200, ['ok' => true, 'message' => 'Se a conta existir, enviamos as instrucoes.']);
    }

    case 'POST /auth/reset': {
        $b        = body();
        $password = (string) ($b['password'] ?? '');
        if (strlen($password) < 8) {
            fail(400, 'weak_password', 'a senha precisa de ao menos 8 caracteres');
        }
        $userId = consume_token((string) ($b['token'] ?? ''), 'reset');
        if ($userId === null) {
            fail(400, 'invalid_token', 'link invalido ou expirado');
        }
        db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
        // Invalida sessoes abertas apos troca de senha.
        db()->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$userId]);
        respond(200, ['ok' => true]);
    }

    // ------------------------------------------------------- coleta publica

    // Equivale a public.track_event(). Falha sempre em silencio (204):
    // e chamada pelo navegador do visitante e nao deve revelar nada.
    case 'POST /track': {
        $b   = body();
        $key = (string) ($b['key'] ?? '');

        $st = db()->prepare(
            'SELECT id, allowed_hosts FROM sites
              WHERE tracking_key = ? AND status IN (?, ?)'
        );
        $st->execute([$key, 'pending', 'active']);
        $site = $st->fetch();
        if (!$site) {
            respond(204, []);
        }

        // Host de origem: cabecalho Origin (definido pelo navegador), com
        // fallback no host informado pelo script.
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $host   = strtolower((string) (parse_url($origin, PHP_URL_HOST) ?: ($b['host'] ?? '')));

        $allowed = json_decode((string) $site['allowed_hosts'], true);
        if (is_array($allowed) && $allowed !== [] && !in_array($host, $allowed, true)) {
            respond(204, []);
        }

        $type    = (string) ($b['type'] ?? '');
        $visitor = (string) ($b['visitor'] ?? '');
        $len     = strlen($visitor);
        if (!in_array($type, ['pageview', 'click'], true) || $len < 8 || $len > 64) {
            respond(204, []);
        }

        // Limite contra abuso: 120 eventos por visitante por hora.
        $st = db()->prepare(
            'SELECT COUNT(*) FROM site_events
              WHERE site_id = ? AND visitor = ?
                AND created_at > UTC_TIMESTAMP(6) - INTERVAL 1 HOUR'
        );
        $st->execute([$site['id'], $visitor]);
        if ((int) $st->fetchColumn() >= 120) {
            respond(204, []);
        }

        $devices = ['mobile', 'tablet', 'desktop'];
        $targets = ['whatsapp', 'instagram', 'telefone', 'mapa', 'email'];
        $device  = (string) ($b['device'] ?? 'desktop');
        $target  = (string) ($b['target'] ?? '');

        /*
         * Localizacao aproximada: o nginx resolve o IP contra a base local
         * (conf.d/geoip2.conf) e entrega o resultado aqui como GEO_*.
         * So o derivado e gravado -- o IP nao vai para o banco.
         * Vem vazio quando a base nao resolve (VPN, faixa nova).
         */
        $geo = static function (string $param, int $max): ?string {
            $v = trim((string) ($_SERVER[$param] ?? ''));
            return $v === '' ? null : mb_substr($v, 0, $max);
        };

        db()->prepare(
            'INSERT INTO site_events
                (id, site_id, type, visitor, path, source, device, target, country, region, city)
             VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $site['id'],
            $type,
            $visitor,
            substr(((string) ($b['path'] ?? '')) ?: '/', 0, 300),
            substr(strtolower(((string) ($b['source'] ?? '')) ?: 'direto'), 0, 40),
            in_array($device, $devices, true) ? $device : 'desktop',
            $type === 'click' ? (in_array($target, $targets, true) ? $target : 'outro') : null,
            // Pais so e aceito no formato ISO alpha-2; o resto e truncado.
            preg_match('/^[A-Za-z]{2}$/', (string) ($_SERVER['GEO_COUNTRY'] ?? ''))
                ? strtoupper($_SERVER['GEO_COUNTRY']) : null,
            $geo('GEO_REGION', 60),
            // A base chega a devolver bairro: "Campina Grande (Jose Pinheiro)".
            // Guardamos so a cidade -- o bairro nao agrega nada ao negocio e,
            // num site de pouco trafego, bairro + dispositivo + horario
            // aproxima demais de identificar uma pessoa.
            (function () use ($geo): ?string {
                $cidade = $geo('GEO_CITY', 120);
                if ($cidade === null) {
                    return null;
                }
                $cidade = trim(preg_replace('/\s*\([^)]*\)\s*$/u', '', $cidade));
                return $cidade === '' ? null : mb_substr($cidade, 0, 80);
            })(),
        ]);

        respond(204, []);
    }

    // ------------------------------------------------------- leitura logada

    // Sites visiveis ao usuario. Substitui o SELECT com RLS em public.sites.
    case 'GET /sites': {
        $user = require_user();

        if (is_admin($user['id'])) {
            $sql = 'SELECT s.id, s.name, s.url, s.plan, s.billing, s.status,
                           s.started_at, s.renews_at, s.tracking_key, c.name AS client
                      FROM sites s JOIN clients c ON c.id = s.client_id
                     ORDER BY c.name, s.name';
            $st  = db()->prepare($sql);
            $st->execute();
        } else {
            $sql = 'SELECT s.id, s.name, s.url, s.plan, s.billing, s.status,
                           s.started_at, s.renews_at, s.tracking_key, c.name AS client
                      FROM sites s
                      JOIN clients c        ON c.id = s.client_id
                      JOIN client_members m ON m.client_id = s.client_id
                     WHERE m.user_id = ?
                     ORDER BY c.name, s.name';
            $st  = db()->prepare($sql);
            $st->execute([$user['id']]);
        }

        respond(200, ['sites' => $st->fetchAll()]);
    }

    case 'GET /metrics': {
        require_user();
        $siteId = query('site');
        if (!can_view_site($siteId)) {
            fail(403, 'forbidden', 'acesso negado');
        }
        respond(200, site_metrics($siteId, query('from'), query('to')));
    }

    case 'GET /admin/overview': {
        require_admin();
        respond(200, ['sites' => admin_overview(query('from'), query('to'))]);
    }

    // Equivale a public.admin_add_member(uuid, text).
    case 'POST /admin/members': {
        require_admin();
        $b        = body();
        $clientId = (string) ($b['client_id'] ?? '');
        $email    = strtolower(trim((string) ($b['email'] ?? '')));

        $st = db()->prepare('SELECT id FROM users WHERE email = ?');
        $st->execute([$email]);
        $userId = $st->fetchColumn();
        if (!$userId) {
            fail(404, 'user_not_found', 'usuario nao encontrado: crie a conta em /painel/ primeiro');
        }

        db()->prepare('INSERT IGNORE INTO client_members (client_id, user_id) VALUES (?, ?)')
            ->execute([$clientId, $userId]);

        respond(200, ['ok' => true, 'user_id' => $userId]);
    }

    default:
        fail(404, 'not_found', 'rota inexistente: ' . $route);
}
