<?php
declare(strict_types=1);

/**
 * Contrôle d'accès basé sur les rôles + permissions individuelles (grant / revoke).
 * Les permissions sont TOUJOURS vérifiées côté serveur.
 */

function compute_permissions(int $userId): array
{
    $fromRoles = array_column(all(
        'SELECT DISTINCT p.code FROM user_roles ur
         JOIN role_permissions rp ON rp.role_id = ur.role_id
         JOIN permissions p ON p.id = rp.permission_id
         WHERE ur.user_id = ?',
        [$userId]
    ), 'code');
    $perms = array_fill_keys($fromRoles, true);
    foreach (all('SELECT p.code, up.grant_type FROM user_permissions up JOIN permissions p ON p.id = up.permission_id WHERE up.user_id = ?', [$userId]) as $r) {
        if ($r['grant_type'] === 'grant') {
            $perms[$r['code']] = true;
        } else {
            unset($perms[$r['code']]);
        }
    }
    return $perms;
}

function load_permissions(int $userId): void
{
    $_SESSION['perms'] = compute_permissions($userId);
    $_SESSION['roles'] = array_column(all('SELECT r.code FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?', [$userId]), 'code');
    $_SESSION['perms_loaded_at'] = time();
}

/** Recharge périodiquement les permissions pour prendre en compte les changements. */
function refresh_permissions_if_stale(): void
{
    if (user_id() && (time() - ($_SESSION['perms_loaded_at'] ?? 0)) > 120) {
        load_permissions(user_id());
    }
}

function can(string ...$perms): bool
{
    foreach ($perms as $p) {
        if (!empty($_SESSION['perms'][$p])) {
            return true;
        }
    }
    return false;
}

/**
 * Droits d'un utilisateur donné (acteur d'une opération métier), calculés depuis la base :
 * utilisé par les services, indépendamment de la session courante (web, CLI, tâches planifiées).
 */
function user_can(int $userId, string ...$perms): bool
{
    static $cache = [];
    $p = $cache[$userId] ??= compute_permissions($userId);
    foreach ($perms as $perm) {
        if (!empty($p[$perm])) {
            return true;
        }
    }
    return false;
}

function has_role(string $role): bool
{
    return in_array($role, $_SESSION['roles'] ?? [], true);
}

function require_perm(string ...$perms): void
{
    if (!can(...$perms)) {
        audit('acces_refuse', 'Sécurité', 'permission', null, null, ['permissions' => $perms, 'page' => $_GET['page'] ?? null, 'action' => $_GET['action'] ?? null]);
        abort(403, 'Vous ne disposez pas des droits nécessaires pour cette opération.');
    }
}

/** Opérations sensibles réservées au réseau interne (31.2). */
function require_internal_network(): void
{
    if (!is_internal_network()) {
        abort(403, 'Cette opération n\'est disponible que depuis le réseau interne de l\'entreprise.');
    }
}

function hash_password(string $password): string
{
    return password_hash($password, defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT);
}

/** Politique de mot de passe : 10 caractères min., majuscule, minuscule, chiffre, symbole. */
function password_policy_errors(string $p): array
{
    $err = [];
    if (mb_strlen($p) < 10) $err[] = '10 caractères minimum';
    if (!preg_match('/[A-Z]/', $p)) $err[] = 'une majuscule';
    if (!preg_match('/[a-z]/', $p)) $err[] = 'une minuscule';
    if (!preg_match('/\d/', $p)) $err[] = 'un chiffre';
    if (!preg_match('/[^A-Za-z0-9]/', $p)) $err[] = 'un caractère spécial';
    return $err;
}
