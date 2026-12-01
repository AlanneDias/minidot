<?php
declare(strict_types=1);

/*
 * Auditoria e historico de acesso. Equivale ao AuditLogger do euconvido.
 *
 * Com duas pessoas administrando, sem isso nao ha como responder "quem
 * tornou essa conta admin?" ou "quem apagou esse cliente?". Toda rota de
 * admin que ALTERA estado precisa chamar audit().
 */

/** Registra uma acao administrativa. */
function audit(string $acao, ?string $alvo = null, ?array $meta = null): void
{
    $user = current_user_row();
    db()->prepare(
        'INSERT INTO audit_log (user_id, user_email, acao, alvo, meta)
         VALUES (?, ?, ?, ?, ?)'
    )->execute([
        $user['id'] ?? null,
        // Copia do e-mail: o registro precisa sobreviver a exclusao da conta.
        $user['email'] ?? null,
        $acao,
        $alvo,
        $meta === null ? null : json_encode($meta, JSON_UNESCAPED_UNICODE),
    ]);
}

/**
 * Registra uma tentativa de login.
 *
 * Grava pais/estado/cidade pelo mesmo caminho do site_events (nginx
 * geoip2) e NAO persiste o IP -- a mesma regra vale aqui.
 *
 * O e-mail tentado e gravado mesmo quando a conta nao existe: e assim que
 * se enxerga tentativa de adivinhacao de usuario.
 */
function access_log(string $email, string $resultado, ?string $userId = null): void
{
    $cidade = trim((string) ($_SERVER['GEO_CITY'] ?? ''));
    if ($cidade !== '') {
        // Mesma normalizacao do /track: corta bairro entre parenteses.
        $cidade = trim((string) preg_replace('/\s*\([^)]*\)\s*$/u', '', $cidade));
    }
    $pais = (string) ($_SERVER['GEO_COUNTRY'] ?? '');

    db()->prepare(
        'INSERT INTO access_log
            (user_id, email, resultado, country, region, city, user_agent)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $userId,
        mb_substr(strtolower($email), 0, 255),
        $resultado,
        preg_match('/^[A-Za-z]{2}$/', $pais) ? strtoupper($pais) : null,
        mb_substr(trim((string) ($_SERVER['GEO_REGION'] ?? '')), 0, 60) ?: null,
        mb_substr($cidade, 0, 80) ?: null,
        mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null,
    ]);
}
