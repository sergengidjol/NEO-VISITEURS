<?php
declare(strict_types=1);

/** Mon compte : changement de mot de passe, double authentification, sessions personnelles. */

$uid = user_id();
$me = one('SELECT u.*, d.name dept FROM users u LEFT JOIN departments d ON d.id = u.department_id WHERE u.id = ?', [$uid]);

if (is_post()) {
    switch ($action) {
        case 'password':
            $current = (string) ($_POST['current_password'] ?? '');
            $new = (string) ($_POST['new_password'] ?? '');
            $confirm = (string) ($_POST['confirm_password'] ?? '');
            if (!password_verify($current, $me['password_hash'])) {
                audit('echec_changement_mdp', 'Authentification', 'user', $uid);
                throw new BusinessRuleException('Mot de passe actuel incorrect.');
            }
            if ($new !== $confirm) {
                throw new BusinessRuleException('La confirmation ne correspond pas au nouveau mot de passe.');
            }
            if ($e = password_policy_errors($new)) {
                throw new BusinessRuleException('Le mot de passe doit contenir : ' . implode(', ', $e) . '.');
            }
            if (password_verify($new, $me['password_hash'])) {
                throw new BusinessRuleException('Le nouveau mot de passe doit être différent de l\'actuel.');
            }
            if (stripos($new, $me['username']) !== false) {
                throw new BusinessRuleException('Le mot de passe ne doit pas contenir votre identifiant.');
            }
            update('users', ['password_hash' => hash_password($new), 'must_change_password' => 0, 'password_changed_at' => now()], 'id = ?', [$uid]);
            // Fermeture des autres sessions ouvertes
            q('UPDATE user_sessions SET revoked_at = NOW(), revoked_by = ? WHERE user_id = ? AND session_hash <> ? AND revoked_at IS NULL', [$uid, $uid, session_hash()]);
            unset($_SESSION['must_change_password']);
            audit('changement_mdp', 'Authentification', 'user', $uid);
            flash('success', 'Mot de passe modifié. Vos autres sessions ont été fermées.');
            redirect('dashboard');

        case 'contact':
            $phone = input('phone');
            if ($phone !== null && !phone_e164($phone)) {
                throw new BusinessRuleException('Numéro de téléphone invalide.');
            }
            $row = ['phone' => $phone];
            if (messaging_ready()) {
                $row += ['notify_sms' => input('notify_sms') ? 1 : 0, 'notify_whatsapp' => input('notify_whatsapp') ? 1 : 0];
            }
            update('users', $row, 'id = ?', [$uid]);
            audit('preferences_alertes', 'Authentification', 'user', $uid, array_intersect_key($me, $row), $row);
            flash('success', 'Coordonnées et préférences d\'alerte enregistrées.');
            redirect('profile');

        case 'totp_start':
            require_internal_network();
            $_SESSION['totp_setup'] = totp_generate_secret();
            redirect('profile', ['action' => 'totp']);

        case 'totp_confirm':
            require_internal_network();
            $secret = $_SESSION['totp_setup'] ?? null;
            if (!$secret) {
                throw new BusinessRuleException('Aucune activation en cours.');
            }
            $step = totp_verify($secret, (string) input('code', ''));
            if ($step === null) {
                throw new BusinessRuleException('Code incorrect : vérifiez l\'heure de votre téléphone et réessayez.');
            }
            update('users', ['totp_secret' => $secret, 'totp_enabled' => 1, 'totp_last_step' => $step], 'id = ?', [$uid]);
            unset($_SESSION['totp_setup']);
            audit('activation_double_auth', 'Authentification', 'user', $uid);
            flash('success', 'Double authentification activée.');
            redirect('profile');

        case 'totp_disable':
            require_internal_network();
            if (!password_verify((string) ($_POST['current_password'] ?? ''), $me['password_hash'])) {
                throw new BusinessRuleException('Mot de passe incorrect.');
            }
            update('users', ['totp_secret' => null, 'totp_enabled' => 0, 'totp_last_step' => null], 'id = ?', [$uid]);
            audit('desactivation_double_auth', 'Authentification', 'user', $uid);
            flash('success', 'Double authentification désactivée.');
            redirect('profile');
    }
    abort(404);
}

if ($action === 'totp' && !empty($_SESSION['totp_setup'])) {
    $secret = $_SESSION['totp_setup'];
    echo page_header('Activer la double authentification', btn_link(url('profile'), 'Annuler', 'x-lg', 'btn-light'));
    echo card('Étapes', '<ol><li>Ouvrez votre application d\'authentification (Google Authenticator, Microsoft Authenticator, FreeOTP…).</li>'
        . '<li>Ajoutez un compte avec la <strong>clé de configuration</strong> ci-dessous (type « basé sur l\'heure »).</li>'
        . '<li>Saisissez le code à 6 chiffres affiché pour confirmer.</li></ol>'
        . '<div class="mb-3"><label class="form-label small">Clé de configuration</label><div class="form-control font-monospace user-select-all">' . e(trim(chunk_split($secret, 4, ' '))) . '</div></div>'
        . '<div class="mb-3 small text-muted">Lien de configuration : <code class="user-select-all">' . e(totp_uri($secret, $me['username'])) . '</code></div>'
        . '<form method="post" class="row g-2" action="' . e(url('profile', ['action' => 'totp_confirm'])) . '">' . csrf_field()
        . '<div class="col-sm-4"><input class="form-control" name="code" inputmode="numeric" maxlength="7" placeholder="Code à 6 chiffres" required autocomplete="one-time-code"></div>'
        . '<div class="col-auto"><button class="btn btn-neo">Confirmer l\'activation</button></div></form>');
    return;
}

$mustChange = !empty($_SESSION['must_change_password']);
echo page_header('Mon compte');
if ($mustChange) {
    echo '<div class="alert alert-warning"><i class="bi bi-shield-exclamation"></i> Pour des raisons de sécurité, vous devez définir un nouveau mot de passe personnel avant d\'utiliser l\'application.</div>';
}
echo '<div class="row g-3"><div class="col-lg-6">';
echo '<form method="post" class="card shadow-sm" action="' . e(url('profile', ['action' => 'password'])) . '"><div class="card-header"><strong>Changer mon mot de passe</strong></div><div class="card-body row g-3">' . csrf_field()
    . field('current_password', 'Mot de passe actuel', '', ['type' => 'password', 'required' => true, 'col' => 'col-12', 'attrs' => ['autocomplete' => 'current-password']])
    . field('new_password', 'Nouveau mot de passe', '', ['type' => 'password', 'required' => true, 'col' => 'col-md-6', 'attrs' => ['autocomplete' => 'new-password', 'minlength' => 10]])
    . field('confirm_password', 'Confirmation', '', ['type' => 'password', 'required' => true, 'col' => 'col-md-6', 'attrs' => ['autocomplete' => 'new-password']])
    . '<div class="col-12 form-text">10 caractères minimum, avec au moins une majuscule, une minuscule, un chiffre et un caractère spécial.</div>'
    . '</div><div class="card-footer text-end"><button class="btn btn-neo">Enregistrer</button></div></form>';
if (!$mustChange) {
    $roles = array_column(all('SELECT r.name FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ?', [$uid]), 'name');
    echo card('Mes informations', kv([
        'Nom' => e($me['full_name']), 'Identifiant' => e($me['username']), 'Service' => e($me['dept'] ?? '—'), 'Fonction' => e($me['job_title'] ?? '—'),
        'Rôles' => e(implode(', ', $roles)), 'Dernière connexion' => fmt_dt($me['last_login_at']) . ' – ' . e($me['last_login_ip']),
        'Mot de passe changé le' => fmt_dt($me['password_changed_at']) ?: '—',
    ]), '', 'mt-3');
}
echo '</div><div class="col-lg-6">';
if (!$mustChange) {
    if ($me['totp_enabled']) {
        $h = '<p><span class="badge bg-success"><i class="bi bi-shield-check"></i> Activée</span> Un code temporaire est demandé lors de toute connexion depuis l\'extérieur.</p>'
            . (is_internal_network() ? '<form method="post" class="row g-2" action="' . e(url('profile', ['action' => 'totp_disable'])) . '" data-confirm="Désactiver la double authentification ? L\'accès distant ne sera plus possible.">' . csrf_field()
            . '<div class="col-sm-7"><input class="form-control form-control-sm" type="password" name="current_password" placeholder="Mot de passe actuel" required></div><div class="col-auto"><button class="btn btn-sm btn-outline-danger">Désactiver</button></div></form>' : '');
    } else {
        $h = '<p class="small">La double authentification est <strong>obligatoire pour l\'accès distant</strong> (réservé aux responsables habilités). Elle s\'active depuis le réseau interne.</p>'
            . (is_internal_network() ? post_button(url('profile', ['action' => 'totp_start']), 'Activer la double authentification', [], 'btn-neo btn-sm', null, 'shield-lock') : '');
    }
    echo card('Double authentification', $h);
    $canDecide = can('spontaneous.decide');
    $ch = '<form method="post" action="' . e(url('profile', ['action' => 'contact'])) . '" class="row g-2">' . csrf_field()
        . field('phone', 'Téléphone portable', $me['phone'], ['type' => 'tel', 'col' => 'col-12', 'attrs' => ['placeholder' => '6 99 00 00 00']]);
    if (messaging_ready()) {
        $ch .= '<div class="col-12 small text-muted">' . ($canDecide
                ? 'Quand un visiteur se présente à l\'accueil pour votre service, vous recevez un message avec un lien pour l\'accepter ou le refuser depuis votre téléphone. '
                : '') . 'Vous êtes aussi prévenu de l\'arrivée des visiteurs que vous avez pré-enregistrés.</div>'
            . '<div class="col-12"><div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="notify_sms" value="1" id="n_sms"' . ($me['notify_sms'] ? ' checked' : '') . (msg_channel_enabled('sms') ? '' : ' disabled') . '><label class="form-check-label" for="n_sms">Alertes par SMS</label></div>'
            . '<div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="notify_whatsapp" value="1" id="n_wa"' . ($me['notify_whatsapp'] ? ' checked' : '') . (msg_channel_enabled('whatsapp') ? '' : ' disabled') . '><label class="form-check-label" for="n_wa">Alertes par WhatsApp</label></div>'
            . (!msg_channel_enabled('sms') && !msg_channel_enabled('whatsapp') ? '<div class="small text-muted">L\'envoi de messages n\'est pas encore configuré par l\'administrateur.</div>' : '')
            . '</div>';
    }
    echo card('<i class="bi bi-phone"></i> Alertes sur mon téléphone', $ch . '<div class="col-12 text-end"><button class="btn btn-sm btn-neo">Enregistrer</button></div></form>', '', 'mt-3');
    $sess = all('SELECT * FROM user_sessions WHERE user_id = ? AND revoked_at IS NULL ORDER BY last_seen_at DESC LIMIT 10', [$uid]);
    $t = '<table class="table table-sm small"><tbody>';
    foreach ($sess as $s) {
        $t .= '<tr><td>' . fmt_dt($s['last_seen_at']) . '</td><td>' . e($s['ip_address']) . '</td><td>' . e(mb_substr((string) $s['user_agent'], 0, 60)) . '</td><td>' . ($s['session_hash'] === session_hash() ? '<span class="badge bg-info">Cette session</span>' : '') . '</td></tr>';
    }
    echo card('Mes sessions ouvertes', $t . '</tbody></table>', '', 'mt-3');
}
echo '</div></div>';
