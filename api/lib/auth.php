<?php
declare(strict_types=1);

const SESSION_COOKIE = 'minidot_session';
const SESSION_DAYS   = 14;
const TOKEN_HOURS    = 24;

/** Cria usuario. Retorna [id, token_de_confirmacao|null]. */
function create_user(string $email, string $password): array
{
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        fail(400, 'invalid_email', 'e-mail invalido');
    }
    if (strlen($password) < 8) {
        fail(400, 'weak_password', 'a senha precisa de ao menos 8 caracteres');
    }

    $mailOn = (bool) (config('mail')['enabled'] ?? false);
    $id     = uuid4();

    try {
        db()->prepare(
            'INSERT INTO users (id, email, password_hash, email_confirmed_at)
             VALUES (?, ?, ?, ' . ($mailOn ? 'NULL' : 'UTC_TIMESTAMP(6)') . ')'
        )->execute([$id, $email, password_hash($password, PASSWORD_DEFAULT)]);
    } catch (PDOException $e) {
        // 23000 = violacao de unique. Nao revela se o e-mail ja existe.
        if ($e->getCode() === '23000') {
            return [null, null];
        }
        throw $e;
    }

    $token = null;
    if ($mailOn) {
        $token = issue_token($id, 'confirm');
    }
    return [$id, $token];
}

/** Gera token de confirmacao ou reset. */
function issue_token(string $userId, string $kind): string
{
    $token = token64();
    db()->prepare(
        'INSERT INTO user_tokens (token, user_id, kind, expires_at)
         VALUES (?, ?, ?, UTC_TIMESTAMP(6) + INTERVAL ? HOUR)'
    )->execute([$token, $userId, $kind, TOKEN_HOURS]);
    return $token;
}

/** Consome um token valido e retorna o user_id, ou null. */
function consume_token(string $token, string $kind): ?string
{
    $st = db()->prepare(
        'SELECT user_id FROM user_tokens
          WHERE token = ? AND kind = ? AND used_at IS NULL AND expires_at > UTC_TIMESTAMP(6)'
    );
    $st->execute([$token, $kind]);
    $userId = $st->fetchColumn();
    if (!$userId) {
        return null;
    }
    db()->prepare('UPDATE user_tokens SET used_at = UTC_TIMESTAMP(6) WHERE token = ?')->execute([$token]);
    return (string) $userId;
}

/** Autentica e abre sessao. Retorna o usuario ou encerra com erro. */
function login(string $email, string $password): array
{
    $st = db()->prepare('SELECT id, email, password_hash, email_confirmed_at FROM users WHERE email = ?');
    $st->execute([strtolower(trim($email))]);
    $user = $st->fetch();

    // Compara sempre, mesmo sem usuario, para nao vazar existencia por tempo.
    $hash = $user['password_hash'] ?? '$2y$10$invalidinvalidinvalidinvalidinvalidinvalidinvalidinvalidinv';
    $senhaOk = password_verify($password, $hash);

    // O historico distingue os motivos, que a resposta HTTP nao distingue
    // (de proposito, para nao revelar se a conta existe). E assim que se
    // enxerga tentativa de adivinhacao de usuario em /admin/acessos.
    if (!$user) {
        access_log($email, 'inexistente');
        fail(401, 'invalid_credentials', 'e-mail ou senha incorretos');
    }
    if (!$senhaOk) {
        access_log($email, 'senha_incorreta', $user['id']);
        fail(401, 'invalid_credentials', 'e-mail ou senha incorretos');
    }
    if ($user['email_confirmed_at'] === null) {
        access_log($email, 'nao_confirmado', $user['id']);
        fail(403, 'email_not_confirmed', 'confirme seu e-mail antes de entrar');
    }
    access_log($email, 'sucesso', $user['id']);

    $token = token64();
    db()->prepare(
        'INSERT INTO sessions (token, user_id, expires_at)
         VALUES (?, ?, UTC_TIMESTAMP(6) + INTERVAL ? DAY)'
    )->execute([$token, $user['id'], SESSION_DAYS]);

    setcookie(SESSION_COOKIE, $token, [
        'expires'  => time() + SESSION_DAYS * 86400,
        'path'     => '/',
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    return ['id' => $user['id'], 'email' => $user['email']];
}

/** Encerra a sessao atual. */
function logout(): void
{
    $token = $_COOKIE[SESSION_COOKIE] ?? '';
    if ($token !== '') {
        db()->prepare('DELETE FROM sessions WHERE token = ?')->execute([$token]);
    }
    setcookie(SESSION_COOKIE, '', [
        'expires' => time() - 3600, 'path' => '/', 'secure' => true,
        'httponly' => true, 'samesite' => 'Lax',
    ]);
}

/** Usuario da sessao, ou null. Substitui auth.uid() do Postgres. */
function current_user_row(): ?array
{
    static $cached = false;
    static $user   = null;
    if ($cached) {
        return $user;
    }
    $cached = true;

    $token = $_COOKIE[SESSION_COOKIE] ?? '';
    if ($token === '' || !preg_match('/^[0-9a-f]{64}$/', $token)) {
        return $user = null;
    }
    $st = db()->prepare(
        'SELECT u.id, u.email FROM sessions s
           JOIN users u ON u.id = s.user_id
          WHERE s.token = ? AND s.expires_at > UTC_TIMESTAMP(6)'
    );
    $st->execute([$token]);
    return $user = ($st->fetch() ?: null);
}

/** Exige sessao valida. */
function require_user(): array
{
    $user = current_user_row();
    if ($user === null) {
        fail(401, 'not_authenticated', 'faca login para continuar');
    }
    return $user;
}

/** Remove sessoes e tokens expirados (chamado esporadicamente). */
function prune_expired(): void
{
    db()->exec('DELETE FROM sessions    WHERE expires_at < UTC_TIMESTAMP(6)');
    db()->exec('DELETE FROM user_tokens WHERE expires_at < UTC_TIMESTAMP(6)');
}
