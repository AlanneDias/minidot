<?php
declare(strict_types=1);

/*
 * Configuracao editavel pela tela de admin, guardada no banco.
 * Equivale ao PlatformSettings do euconvido.
 *
 * Divisao de responsabilidade com api/config.php:
 *   config.php (arquivo, fora do Git) -> infraestrutura: senha do banco,
 *                                        origens aceitas. A tela nunca edita.
 *   platform_settings (banco)         -> o que o admin muda no dia a dia:
 *                                        SMTP, chave da MaxMind, planos.
 *
 * Sem isso, trocar o remetente de e-mail exigiria editar arquivo no servidor
 * e refazer deploy -- inviavel para quem administra pela tela.
 */

/** Le uma configuracao. Retorna $padrao se nao existir. */
function setting(string $chave, $padrao = null)
{
    static $cache = [];
    if (array_key_exists($chave, $cache)) {
        return $cache[$chave];
    }
    $st = db()->prepare('SELECT valor FROM platform_settings WHERE chave = ?');
    $st->execute([$chave]);
    $raw = $st->fetchColumn();

    return $cache[$chave] = ($raw === false ? $padrao : json_decode((string) $raw, true));
}

/**
 * Grava uma configuracao.
 *
 * $secreto marca valores que nunca devem ser devolvidos pela API nem
 * exibidos na tela (senha de SMTP, license key). A tela mostra apenas se
 * esta preenchido; em branco, MANTEM o valor atual -- mesmo padrao do
 * /admin/email e /admin/pagamentos do euconvido, para que salvar o
 * formulario sem retocar a senha nao apague a senha.
 */
function setting_set(string $chave, $valor, bool $secreto = false): void
{
    $user = current_user_row();
    db()->prepare(
        'INSERT INTO platform_settings (chave, valor, secreto, updated_by)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE valor = VALUES(valor),
                                 secreto = VALUES(secreto),
                                 updated_by = VALUES(updated_by)'
    )->execute([
        $chave,
        json_encode($valor, JSON_UNESCAPED_UNICODE),
        $secreto ? 1 : 0,
        $user['id'] ?? null,
    ]);
}

/**
 * Aplica um formulario de configuracao.
 *
 * $campos: ['chave.no.banco' => ['campo_do_form', bool $secreto]]
 * Campo secreto enviado vazio e IGNORADO (mantem o valor atual).
 * Retorna as chaves efetivamente alteradas, para a auditoria.
 */
function settings_apply(array $campos, array $body): array
{
    $alteradas = [];
    foreach ($campos as $chave => [$campo, $secreto]) {
        if (!array_key_exists($campo, $body)) {
            continue;
        }
        $valor = $body[$campo];
        if ($secreto && (is_string($valor) ? trim($valor) === '' : $valor === null)) {
            continue; // em branco mantem o atual
        }
        setting_set($chave, $valor, $secreto);
        $alteradas[] = $chave;
    }
    return $alteradas;
}

/**
 * Devolve configuracoes para a tela, mascarando os segredos.
 * Um segredo preenchido vira true; vazio, false -- nunca o valor.
 */
function settings_for_screen(array $chaves): array
{
    if ($chaves === []) {
        return [];
    }
    $in = implode(',', array_fill(0, count($chaves), '?'));
    $st = db()->prepare("SELECT chave, valor, secreto FROM platform_settings WHERE chave IN ($in)");
    $st->execute($chaves);

    $out = [];
    foreach ($st->fetchAll() as $r) {
        $valor = json_decode((string) $r['valor'], true);
        $out[$r['chave']] = ((int) $r['secreto'] === 1)
            ? (is_string($valor) ? $valor !== '' : $valor !== null)
            : $valor;
    }
    // Chaves ausentes vem como null, para a tela saber que nunca foram salvas.
    foreach ($chaves as $c) {
        $out[$c] ??= null;
    }
    return $out;
}
