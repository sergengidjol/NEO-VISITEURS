<?php
declare(strict_types=1);

/**
 * Sessions sécurisées : cookies HttpOnly/SameSite, Secure en HTTPS,
 * expiration après inactivité, révocation côté serveur (table user_sessions).
 */

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' && is_internal_network());
}

function start_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('NEOVISSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}

function session_hash(): string
{
    return hash('sha256', session_id());
}

/** Contrôle d'inactivité et de révocation ; déconnecte si nécessaire. */
function enforce_session_validity(): void
{
    if (empty($_SESSION['user'])) {
        return;
    }
    $idle = (int) setting('session_idle_minutes', '30') * 60;
    $last = $_SESSION['_last_activity'] ?? time();
    if (time() - $last > $idle) {
        logout_user('Session expirée après inactivité.');
    }
    $row = one('SELECT s.revoked_at, u.is_active, u.is_suspended FROM user_sessions s JOIN users u ON u.id = s.user_id WHERE s.session_hash = ?', [session_hash()]);
    if (!$row || $row['revoked_at'] !== null || !$row['is_active'] || $row['is_suspended']) {
        logout_user('Votre session a été fermée.');
    }
    $_SESSION['_last_activity'] = time();
    if (($_SESSION['_seen_update'] ?? 0) < time() - 60) {
        q('UPDATE user_sessions SET last_seen_at = NOW() WHERE session_hash = ?', [session_hash()]);
        $_SESSION['_seen_update'] = time();
    }
}

function login_user(array $user): void
{
    session_regenerate_id(true);
    $_SESSION = [];
    $_SESSION['user'] = [
        'id'        => (int) $user['id'],
        'username'  => $user['username'],
        'full_name' => $user['full_name'],
        'department_id' => $user['department_id'] !== null ? (int) $user['department_id'] : null,
    ];
    $_SESSION['_last_activity'] = time();
    load_permissions((int) $user['id']);
    insert('user_sessions', [
        'user_id' => (int) $user['id'],
        'session_hash' => session_hash(),
        'ip_address' => client_ip(),
        'user_agent' => user_agent(),
    ]);
    q('UPDATE users SET last_login_at = NOW(), last_login_ip = ? WHERE id = ?', [client_ip(), $user['id']]);
}

function logout_user(?string $message = null): never
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        if (!empty($_SESSION['user'])) {
            q('UPDATE user_sessions SET revoked_at = NOW() WHERE session_hash = ? AND revoked_at IS NULL', [session_hash()]);
            audit('deconnexion', 'Authentification', 'user', $_SESSION['user']['id']);
        }
        $_SESSION = [];
        session_regenerate_id(true);
    }
    if ($message) {
        $_SESSION['_flash'][] = ['type' => 'warning', 'message' => $message];
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Location: index.php?page=login');
    exit;
}

function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

function user_id(): ?int
{
    return isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : null;
}
