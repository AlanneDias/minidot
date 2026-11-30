<?php
declare(strict_types=1);

/** Conexao PDO unica, em UTC. */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $cfg = config('db');
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $cfg['host'],
        $cfg['port'],
        $cfg['database']
    );
    $pdo = new PDO($dsn, $cfg['user'], $cfg['password'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    // O schema grava UTC_TIMESTAMP; manter a sessao em UTC evita
    // divergencia entre defaults do banco e comparacoes da aplicacao.
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}

/** Le uma chave do config.php. */
function config(string $key)
{
    static $cfg = null;
    if ($cfg === null) {
        $path = __DIR__ . '/../config.php';
        if (!is_file($path)) {
            fail(500, 'config_missing', 'api/config.php nao existe (copie de config.sample.php)');
        }
        $cfg = require $path;
    }
    return $cfg[$key] ?? null;
}

/** UUID v4 — substitui gen_random_uuid() do Postgres. */
function uuid4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

/** Token opaco de 64 hex (32 bytes). */
function token64(): string
{
    return bin2hex(random_bytes(32));
}
