<?php
declare(strict_types=1);

/*
 * Substitui o Row Level Security do Postgres.
 *
 * ATENCAO: no original, o isolamento era garantido pelo proprio banco via
 * policies — uma consulta sem permissao simplesmente nao retornava linhas.
 * O MySQL nao tem RLS, entao a garantia passa a ser destas funcoes. Toda
 * consulta que leia dados de cliente DEVE passar por uma delas; esquecer
 * uma checagem aqui vaza dado de outro cliente, o que o banco antes impedia.
 */

/** Equivale a public.is_minidot_admin(). */
function is_admin(?string $userId = null): bool
{
    $userId ??= current_user_row()['id'] ?? null;
    if ($userId === null) {
        return false;
    }
    $st = db()->prepare('SELECT 1 FROM minidot_admins WHERE user_id = ?');
    $st->execute([$userId]);
    return (bool) $st->fetchColumn();
}

/** Equivale a public.can_view_client(uuid). */
function can_view_client(string $clientId, ?string $userId = null): bool
{
    $userId ??= current_user_row()['id'] ?? null;
    if ($userId === null) {
        return false;
    }
    if (is_admin($userId)) {
        return true;
    }
    $st = db()->prepare('SELECT 1 FROM client_members WHERE client_id = ? AND user_id = ?');
    $st->execute([$clientId, $userId]);
    return (bool) $st->fetchColumn();
}

/** Equivale a public.can_view_site(uuid). */
function can_view_site(string $siteId, ?string $userId = null): bool
{
    $st = db()->prepare('SELECT client_id FROM sites WHERE id = ?');
    $st->execute([$siteId]);
    $clientId = $st->fetchColumn();
    return $clientId !== false && can_view_client((string) $clientId, $userId);
}

/** Exige privilegio de administrador. */
function require_admin(): array
{
    $user = require_user();
    if (!is_admin($user['id'])) {
        fail(403, 'forbidden', 'acesso negado');
    }
    return $user;
}
