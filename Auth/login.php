<?php
declare(strict_types=1);

/**
 * Page de connexion (aucune inscription publique).
 * Limitation des tentatives par identifiant et par adresse IP.
 */

function login_is_locked(string $username): bool
{
    $max = (int) setting('login_max_attempts', '5');
    $minutes = (int) setting('login_lock_minutes', '15');
    $since = date('Y-m-d H:i:s', time() - $minutes * 60);
    $lastSuccess = val('SELECT MAX(created_at) FROM login_history WHERE username = ? AND success = 1', [$username]) ?? '1970-01-01';
    $byUser = (int) val('SELECT COUNT(*) FROM login_history WHERE username = ? AND success = 0 AND created_at >= ? AND created_at > ?', [$username, $since, $lastSuccess]);
    $byIp = (int) val('SELECT COUNT(*) FROM login_history WHERE ip_address = ? AND success = 0 AND created_at >= ?', [client_ip(), $since]);
    return $byUser >= $max || $byIp >= $max * 4;
}

function record_login(?int $userId, string $username, bool $ok, ?string $reason = null): void
{
    insert('login_history', [
        'user_id' => $userId, 'username' => mb_substr($username, 0, 60), 'ip_address' => client_ip(),
        'user_agent' => user_agent(), 'success' => $ok ? 1 : 0, 'reason' => $reason,
    ]);
}

if (current_user()) {
    redirect('dashboard');
}

/** Ouvre la session après authentification complète. */
function finish_login(array $user, bool $strong): never
{
    record_login((int) $user['id'], $user['username'], true, $strong ? 'double_auth' : null);
    login_user($user);
    $_SESSION['strong_auth'] = $strong;
    audit('connexion', 'Authentification', 'user', $user['id'], null, ['ip' => client_ip(), 'interne' => is_internal_network(), 'double_auth' => $strong]);
    if ($user['must_change_password']) {
        $_SESSION['must_change_password'] = true;
        flash('warning', 'Vous devez définir un nouveau mot de passe avant de continuer.');
        redirect('profile');
    }
    redirect('dashboard');
}

$error = null;
$step = ($_GET['step'] ?? '') === 'code' ? 'code' : 'password';

if ($step === 'code' && is_post()) {
    csrf_verify();
    $p = $_SESSION['pending_2fa'] ?? null;
    if (!$p || time() - $p['at'] > 300 || $p['tries'] >= 5) {
        unset($_SESSION['pending_2fa']);
        flash('danger', 'Vérification expirée ou trop de tentatives. Reconnectez-vous.');
        redirect('login');
    }
    $user = one('SELECT * FROM users WHERE id = ? AND is_active = 1 AND is_suspended = 0', [$p['id']]);
    $stepUsed = $user && $user['totp_enabled'] ? totp_verify((string) $user['totp_secret'], (string) input('code', ''), $user['totp_last_step'] !== null ? (int) $user['totp_last_step'] : null) : null;
    if ($stepUsed === null) {
        $_SESSION['pending_2fa']['tries']++;
        record_login($p['id'], (string) ($user['username'] ?? '?'), false, 'code_2fa_invalide');
        $error = 'Code de vérification incorrect.';
    } else {
        q('UPDATE users SET totp_last_step = ? WHERE id = ?', [$stepUsed, $user['id']]);
        unset($_SESSION['pending_2fa']);
        finish_login($user, true);
    }
} elseif (is_post()) {
    csrf_verify();
    $username = mb_strtolower((string) input('username', ''));
    $password = (string) ($_POST['password'] ?? '');
    if ($username === '' || $password === '') {
        $error = 'Veuillez saisir votre identifiant et votre mot de passe.';
    } elseif (login_is_locked($username)) {
        record_login(null, $username, false, 'verrouille');
        $error = 'Trop de tentatives échouées. Réessayez dans ' . (int) setting('login_lock_minutes', '15') . ' minutes.';
    } else {
        $user = one('SELECT * FROM users WHERE username = ?', [$username]);
        // Vérification à temps constant même si l'utilisateur n'existe pas
        $hash = $user['password_hash'] ?? '$2y$10$usesomesillystringforsaltuJ0fBM5wUMmKkp9yRFRbVzVQ9xdKOO';
        $valid = password_verify($password, $hash) && $user !== null;
        if (!$valid) {
            record_login($user['id'] ?? null, $username, false, 'identifiants_invalides');
            $error = 'Identifiant ou mot de passe incorrect.';
        } elseif (!$user['is_active']) {
            record_login((int) $user['id'], $username, false, 'compte_desactive');
            $error = 'Ce compte est désactivé. Contactez l\'administrateur.';
        } elseif ($user['is_suspended']) {
            record_login((int) $user['id'], $username, false, 'compte_suspendu');
            $error = 'Ce compte est suspendu. Contactez l\'administrateur.';
        } else {
            if (password_needs_rehash($user['password_hash'], defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT)) {
                q('UPDATE users SET password_hash = ? WHERE id = ?', [hash_password($password), $user['id']]);
            }
            if (!is_internal_network()) {
                // Accès distant (31.2) : responsables habilités + double authentification obligatoire
                if (empty(compute_permissions((int) $user['id'])['remote.access'])) {
                    record_login((int) $user['id'], $username, false, 'acces_distant_refuse');
                    $error = 'Votre profil n\'est pas autorisé à se connecter depuis l\'extérieur du réseau de l\'entreprise.';
                } elseif (!$user['totp_enabled']) {
                    record_login((int) $user['id'], $username, false, 'double_auth_non_configuree');
                    $error = 'La double authentification doit être activée (depuis le réseau interne, menu « Mon compte ») avant tout accès distant.';
                } else {
                    session_regenerate_id(true);
                    $_SESSION['pending_2fa'] = ['id' => (int) $user['id'], 'at' => time(), 'tries' => 0];
                    redirect('login', ['step' => 'code']);
                }
            } else {
                finish_login($user, false);
            }
        }
    }
}

if ($step === 'code' && $error === null && is_post() === false && empty($_SESSION['pending_2fa'])) {
    redirect('login');
}

$flashes = take_flashes();
?>
<!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Connexion – <?= e(config('app_name')) ?></title>
  <link rel="icon" href="<?= e(asset('favicon.ico')) ?>" sizes="any">
  <link rel="icon" href="<?= e(asset('Assets/images/favicon.png')) ?>" type="image/png">
  <link rel="apple-touch-icon" href="<?= e(asset('Assets/images/apple-touch-icon.png')) ?>">
  <meta name="theme-color" content="#8a3815">
  <link rel="stylesheet" href="<?= e(asset('Assets/vendor/bootstrap/css/bootstrap.min.css')) ?>">
  <link rel="stylesheet" href="Assets/vendor/bootstrap-icons/font/bootstrap-icons.min.css">
  <link rel="stylesheet" href="<?= e(asset('Assets/css/app.css')) ?>">
</head>
<body class="login-page">
  <main class="login-card shadow-lg">
    <div class="login-brand">
      <img src="<?= e(asset('Assets/images/logo-neo.png')) ?>" alt="NEO INDUSTRY SA">
      <h1 class="h4 mt-3 mb-0">NEO VISITEURS</h1>
      <p class="small text-white-50 mb-0"><?= e(config('app_tagline')) ?></p>
    </div>
    <div class="p-4">
      <?php foreach ($flashes as $f): ?>
        <div class="alert alert-<?= e($f['type']) ?> py-2"><?= e($f['message']) ?></div>
      <?php endforeach; ?>
      <?php if ($error): ?><div class="alert alert-danger py-2"><i class="bi bi-exclamation-triangle"></i> <?= e($error) ?></div><?php endif; ?>
      <?php if ($step === 'code'): ?>
      <form method="post" action="index.php?page=login&amp;step=code" autocomplete="off">
        <?= csrf_field() ?>
        <p class="small">Accès distant : saisissez le code à 6 chiffres affiché par votre application d'authentification.</p>
        <div class="mb-4">
          <label class="form-label" for="code">Code de vérification</label>
          <input class="form-control form-control-lg text-center" id="code" name="code" inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" required autofocus autocomplete="one-time-code">
        </div>
        <button class="btn btn-neo w-100" type="submit"><i class="bi bi-shield-check"></i> Vérifier</button>
        <a class="d-block text-center small mt-3" href="index.php?page=login">Annuler</a>
      </form>
      <?php else: ?>
      <form method="post" action="index.php?page=login" autocomplete="off" novalidate>
        <?= csrf_field() ?>
        <div class="mb-3">
          <label class="form-label" for="username">Identifiant</label>
          <div class="input-group"><span class="input-group-text"><i class="bi bi-person"></i></span>
            <input class="form-control" id="username" name="username" required autofocus value="<?= e($_POST['username'] ?? '') ?>"></div>
        </div>
        <div class="mb-4">
          <label class="form-label" for="password">Mot de passe</label>
          <div class="input-group"><span class="input-group-text"><i class="bi bi-lock"></i></span>
            <input class="form-control" type="password" id="password" name="password" required autocomplete="current-password"></div>
        </div>
        <button class="btn btn-neo w-100" type="submit"><i class="bi bi-box-arrow-in-right"></i> Se connecter</button>
      </form>
      <?php endif; ?>
      <p class="text-muted small mt-4 mb-0 text-center">Accès réservé au personnel habilité de NEO INDUSTRY SA.<br>Toutes les opérations sont journalisées.</p>
    </div>
  </main>
</body>
</html>
