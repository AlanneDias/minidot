<?php
declare(strict_types=1);

/** Responde JSON e encerra. */
function respond(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Erro padronizado: {error: {code, message}}. */
function fail(int $status, string $code, string $message): never
{
    respond($status, ['error' => ['code' => $code, 'message' => $message]]);
}

/** Corpo JSON da requisicao. */
function body(): array
{
    static $data = null;
    if ($data !== null) {
        return $data;
    }
    $raw = file_get_contents('php://input') ?: '';
    if ($raw === '') {
        return $data = [];
    }
    $parsed = json_decode($raw, true);
    if (!is_array($parsed)) {
        fail(400, 'invalid_json', 'corpo da requisicao nao e JSON valido');
    }
    return $data = $parsed;
}

/**
 * CORS para o painel e para o script de rastreamento.
 * Responde o preflight e encerra.
 */
function cors(): void
{
    $origin  = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowed = config('allowed_origins') ?: [];
    if ($origin !== '' && in_array($origin, $allowed, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Allow-Credentials: true');
        header('Vary: Origin');
    }
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

/**
 * CORS da rota publica de coleta (/track), chamada de qualquer dominio de
 * cliente. Nao envia Allow-Credentials: a rota nao le cookie nem sessao,
 * e quem autoriza de verdade e sites.allowed_hosts, por site.
 */
function cors_public(): void
{
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Max-Age: 86400');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

/**
 * Protecao CSRF para metodos que alteram estado. O cookie de sessao e
 * SameSite=Lax, mas uma checagem explicita de Origin fecha o caso de
 * formulario cross-site com navegador antigo.
 */
function require_same_origin(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return;
    }
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '') {
        return; // requisicao sem Origin (curl, server-to-server)
    }
    if (!in_array($origin, config('allowed_origins') ?: [], true)) {
        fail(403, 'bad_origin', 'origem nao autorizada');
    }
}

/** Parametro de query obrigatorio. */
function query(string $name, ?string $default = null): string
{
    $v = $_GET[$name] ?? $default;
    if ($v === null || $v === '') {
        fail(400, 'missing_param', "parametro obrigatorio ausente: $name");
    }
    return (string) $v;
}
