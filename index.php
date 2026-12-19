<?php
declare(strict_types=1);

/**
 * NEO VISITEURS – point d'entrée unique : index.php?page=...
 */
require __DIR__ . '/Includes/bootstrap.php';

// En-têtes de sécurité
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(self), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; media-src 'self' blob:; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; frame-ancestors 'none'; form-action 'self'; base-uri 'self'");

if (config('force_https') && !is_https()) {
    header('Location: https://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
    exit;
}
if (is_https()) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

start_secure_session();
$page = preg_replace('/[^a-z_]/', '', (string) ($_GET['page'] ?? 'dashboard')) ?: 'dashboard';

try {
    // Accès distant : HTTPS obligatoire, y compris pour la page de connexion (31.2)
    if (!is_internal_network() && !is_https()) {
        abort(403, 'L\'accès depuis l\'extérieur du réseau de l\'entreprise n\'est autorisé qu\'en HTTPS.');
    }
    if ($page === 'login') {
        require __DIR__ . '/Auth/login.php';
        exit;
    }
    if ($page === 'logout') {
        require __DIR__ . '/Auth/logout.php';
        exit;
    }
    // Pages publiques à lien personnel (jeton aléatoire, sans connexion) :
    // réponse du responsable depuis son téléphone, invitation (QR code) du visiteur.
    if ($page === 'respond') {
        require __DIR__ . '/Modules/Visites_Spontanees/respond.php';
        exit;
    }
    if ($page === 'invitation') {
        require __DIR__ . '/Modules/Invitations/public.php';
        exit;
    }
    if (!current_user()) {
        redirect('login');
    }
    enforce_session_validity();
    refresh_permissions_if_stale();

    // Accès distant : seuls les responsables habilités ; administration réservée au réseau interne.
    if (!is_internal_network()) {
        if (empty($_SESSION['strong_auth']) || !can('remote.access')) {
            logout_user('Accès distant : une connexion avec double authentification est requise.');
        }
    }

    if (!empty($_SESSION['must_change_password']) && !in_array($page, ['profile', 'file'], true)) {
        redirect('profile');
    }

    $routes = require __DIR__ . '/Config/routes.php';
    if (!isset($routes[$page])) {
        abort(404, 'La page demandée n\'existe pas.');
    }
    [$file, $perms, $pageTitle, $pageIcon] = $routes[$page];
    if ($perms !== null) {
        require_perm(...$perms);
    }
    if (is_post()) {
        csrf_verify();
    }
    $action = preg_replace('/[^a-z_]/', '', (string) ($_GET['action'] ?? 'list')) ?: 'list';

    $_SESSION['_old_current'] = $_SESSION['_old'] ?? [];
    unset($_SESSION['_old']);

    ob_start();
    require __DIR__ . '/' . $file;
    $content = ob_get_clean();

    require __DIR__ . '/Includes/header.php';
    echo $content;
    require __DIR__ . '/Includes/footer.php';
} catch (BusinessRuleException $e) {
    flash('danger', $e->getMessage());
    remember_old_input();
    redirect_back();
} catch (Throwable $e) {
    report_fatal($e);
}
