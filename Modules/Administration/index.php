<?php
declare(strict_types=1);

/**
 * MODULE 18 – Administration (23) : utilisateurs, rôles, permissions, référentiels, paramètres,
 * sessions, historique de connexion, sauvegardes. Réservée au réseau interne (31.2).
 */

require_internal_network();
$uid = user_id();
$id = input_int('id');

/** Génère un mot de passe temporaire conforme à la politique. */
function temp_password(): string
{
    $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnpqrstuvwxyz', '23456789', '@#$%&*!?'];
    $p = '';
    foreach ($sets as $s) {
        $p .= $s[random_int(0, strlen($s) - 1)];
    }
    $all = implode('', $sets);
    for ($i = 0; $i < 8; $i++) {
        $p .= $all[random_int(0, strlen($all) - 1)];
    }
    return str_shuffle($p);
}

/** Les rôles SUPERADMIN ne peuvent être attribués / modifiés que par un super-administrateur. */
function admin_role_guard(array $roleIds): void
{
    $codes = $roleIds ? array_column(all('SELECT code FROM roles WHERE id IN (' . implode(',', array_map('intval', $roleIds)) . ')'), 'code') : [];
    if (in_array('SUPERADMIN', $codes, true) && !has_role('SUPERADMIN')) {
        throw new BusinessRuleException('Seul un super-administrateur peut attribuer le rôle Super administrateur.');
    }
}

function admin_target_guard(int $targetId): void
{
    $isSuper = (bool) val("SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.code = 'SUPERADMIN'", [$targetId]);
    if ($isSuper && !has_role('SUPERADMIN')) {
        throw new BusinessRuleException('Ce compte ne peut être modifié que par un super-administrateur.');
    }
}

/** Empêche de supprimer le dernier super-administrateur actif. */
function last_superadmin_guard(int $targetId): void
{
    $n = (int) val("SELECT COUNT(DISTINCT u.id) FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
                    WHERE r.code = 'SUPERADMIN' AND u.is_active = 1 AND u.is_suspended = 0 AND u.id <> ?", [$targetId]);
    $isSuper = (bool) val("SELECT 1 FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.code = 'SUPERADMIN'", [$targetId]);
    if ($isSuper && $n === 0) {
        throw new BusinessRuleException('Opération impossible : il doit rester au moins un super-administrateur actif.');
    }
}

function revoke_user_sessions(int $userId, int $by): int
{
    return q('UPDATE user_sessions SET revoked_at = NOW(), revoked_by = ? WHERE user_id = ? AND revoked_at IS NULL', [$by, $userId])->rowCount();
}

if (is_post()) {
    switch ($action) {
        case 'save_user':
            require_perm('admin.users');
            require_fields(['username' => 'Identifiant', 'full_name' => 'Nom complet']);
            $username = mb_strtolower(trim((string) input('username')));
            if (!preg_match('/^[a-z0-9._-]{3,60}$/', $username)) {
                throw new BusinessRuleException('Identifiant invalide (3 à 60 caractères : lettres, chiffres, . _ -).');
            }
            if (val('SELECT id FROM users WHERE username = ? AND id <> ?', [$username, (int) $id])) {
                throw new BusinessRuleException('Cet identifiant est déjà utilisé.');
            }
            if (input('email') && !valid_email(input('email'))) {
                throw new BusinessRuleException('Adresse e-mail invalide.');
            }
            $roles = array_map('intval', (array) ($_POST['roles'] ?? []));
            if (!$roles) {
                throw new BusinessRuleException('Attribuez au moins un rôle.');
            }
            admin_role_guard($roles);
            if (input('phone') && !phone_e164(input('phone'))) {
                throw new BusinessRuleException('Numéro de téléphone invalide.');
            }
            $row = ['username' => $username, 'full_name' => input('full_name'), 'email' => input('email'), 'phone' => input('phone'),
                'department_id' => input_int('department_id'), 'job_title' => input('job_title')];
            if (messaging_ready()) {
                $row += ['notify_sms' => input('notify_sms') ? 1 : 0, 'notify_whatsapp' => input('notify_whatsapp') ? 1 : 0];
            }
            $tmp = null;
            tx(function () use (&$id, $row, $roles, $uid, &$tmp) {
                if ($id) {
                    admin_target_guard($id);
                    $old = one('SELECT username, full_name, email, phone, department_id, job_title FROM users WHERE id = ?', [$id]);
                    $oldRoles = array_column(all('SELECT role_id FROM user_roles WHERE user_id = ?', [$id]), 'role_id');
                    $superId = (int) val("SELECT id FROM roles WHERE code = 'SUPERADMIN'");
                    if (in_array($superId, array_map('intval', $oldRoles), true) && !in_array($superId, $roles, true)) {
                        last_superadmin_guard($id);
                    }
                    update('users', $row, 'id = ?', [$id]);
                    audit('modification_utilisateur', 'Administration', 'user', $id, $old + ['roles' => $oldRoles], $row + ['roles' => $roles]);
                } else {
                    $tmp = trim((string) input('password')) ?: temp_password();
                    if ($e = password_policy_errors($tmp)) {
                        throw new BusinessRuleException('Mot de passe non conforme : ' . implode(', ', $e) . '.');
                    }
                    $id = insert('users', $row + ['password_hash' => hash_password($tmp), 'must_change_password' => 1, 'created_by' => $uid]);
                    audit('creation_utilisateur', 'Administration', 'user', $id, null, $row + ['roles' => $roles]);
                }
                q('DELETE FROM user_roles WHERE user_id = ?', [$id]);
                foreach ($roles as $r) {
                    insert('user_roles', ['user_id' => $id, 'role_id' => $r]);
                }
            });
            flash('success', 'Utilisateur enregistré.' . ($tmp && !input('password') ? ' Mot de passe temporaire à communiquer : ' . $tmp . ' (changement obligatoire à la première connexion).' : ''));
            redirect('admin', ['action' => 'user', 'id' => $id]);

        case 'user_status':
            require_perm('admin.users');
            admin_target_guard((int) $id);
            if ((int) $id === $uid) {
                throw new BusinessRuleException('Vous ne pouvez pas modifier le statut de votre propre compte.');
            }
            $op = (string) input('op');
            $reason = trim((string) input('reason'));
            $upd = match ($op) {
                'suspend' => ['is_suspended' => 1, 'suspended_reason' => $reason ?: throw new BusinessRuleException('Motif de suspension obligatoire.')],
                'reactivate' => ['is_suspended' => 0, 'suspended_reason' => null, 'is_active' => 1],
                'deactivate' => ['is_active' => 0],
                default => throw new BusinessRuleException('Opération invalide.'),
            };
            if ($op !== 'reactivate') {
                last_superadmin_guard((int) $id);
                revoke_user_sessions((int) $id, $uid);
            }
            update('users', $upd, 'id = ?', [$id]);
            audit('statut_utilisateur', 'Administration', 'user', $id, null, $upd + ['op' => $op]);
            flash('success', 'Statut du compte mis à jour.');
            redirect('admin', ['action' => 'user', 'id' => $id]);

        case 'reset_password':
            require_perm('admin.users');
            admin_target_guard((int) $id);
            $tmp = temp_password();
            update('users', ['password_hash' => hash_password($tmp), 'must_change_password' => 1, 'password_changed_at' => null], 'id = ?', [$id]);
            revoke_user_sessions((int) $id, $uid);
            audit('reinitialisation_mdp', 'Administration', 'user', $id);
            flash('success', 'Mot de passe réinitialisé. Mot de passe temporaire à communiquer en main propre : ' . $tmp);
            redirect('admin', ['action' => 'user', 'id' => $id]);

        case 'user_perms':
            require_perm('admin.roles');
            admin_target_guard((int) $id);
            $old = all('SELECT permission_id, grant_type FROM user_permissions WHERE user_id = ?', [$id]);
            tx(function () use ($id) {
                q('DELETE FROM user_permissions WHERE user_id = ?', [$id]);
                foreach ((array) ($_POST['perm'] ?? []) as $pid => $type) {
                    if (in_array($type, ['grant', 'revoke'], true) && val('SELECT id FROM permissions WHERE id = ?', [(int) $pid])) {
                        insert('user_permissions', ['user_id' => $id, 'permission_id' => (int) $pid, 'grant_type' => $type]);
                    }
                }
            });
            audit('permissions_individuelles', 'Administration', 'user', $id, $old, all('SELECT permission_id, grant_type FROM user_permissions WHERE user_id = ?', [$id]));
            flash('success', 'Permissions individuelles enregistrées (prises en compte sous 2 minutes).');
            redirect('admin', ['action' => 'user', 'id' => $id]);

        case 'revoke_sessions':
            require_perm('admin.users');
            $target = $id ?: (int) val('SELECT user_id FROM user_sessions WHERE id = ?', [input_int('session_id')]);
            if (input_int('session_id')) {
                q('UPDATE user_sessions SET revoked_at = NOW(), revoked_by = ? WHERE id = ? AND revoked_at IS NULL', [$uid, input_int('session_id')]);
                $n = 1;
            } else {
                $n = revoke_user_sessions((int) $target, $uid);
            }
            audit('revocation_session', 'Administration', 'user', $target, null, ['sessions' => $n]);
            flash('success', 'Session(s) révoquée(s).');
            redirect_back('admin');

        case 'save_role':
            require_perm('admin.roles');
            $role = $id ? one('SELECT * FROM roles WHERE id = ?', [$id]) : null;
            if ($role && $role['code'] === 'SUPERADMIN') {
                throw new BusinessRuleException('Le rôle Super administrateur dispose de toutes les permissions et n\'est pas modifiable.');
            }
            if (!$role) {
                require_fields(['code' => 'Code', 'name' => 'Libellé']);
                $code = strtoupper(preg_replace('/[^A-Za-z0-9_]/', '', (string) input('code')));
                if ($code === '' || val('SELECT id FROM roles WHERE code = ?', [$code])) {
                    throw new BusinessRuleException('Code de rôle invalide ou déjà utilisé.');
                }
                $id = insert('roles', ['code' => $code, 'name' => input('name'), 'description' => input('description')]);
            } else {
                update('roles', ['name' => input('name') ?: $role['name'], 'description' => input('description')], 'id = ?', [$id]);
            }
            $old = array_column(all('SELECT permission_id FROM role_permissions WHERE role_id = ?', [$id]), 'permission_id');
            $new = array_values(array_unique(array_map('intval', (array) ($_POST['perms'] ?? []))));
            tx(function () use ($id, $new) {
                q('DELETE FROM role_permissions WHERE role_id = ?', [$id]);
                foreach ($new as $p) {
                    insert('role_permissions', ['role_id' => $id, 'permission_id' => $p]);
                }
            });
            audit($role ? 'modification_role' : 'creation_role', 'Administration', 'role', $id, $old, $new);
            flash('success', 'Rôle enregistré.');
            redirect('admin', ['action' => 'role', 'id' => $id]);

        case 'save_department':
            require_perm('admin.referentials');
            require_fields(['code' => 'Code', 'name' => 'Libellé']);
            $row = ['code' => strtoupper(trim((string) input('code'))), 'name' => input('name'), 'is_active' => input('is_active') ? 1 : 0];
            if (val('SELECT id FROM departments WHERE code = ? AND id <> ?', [$row['code'], (int) $id])) {
                throw new BusinessRuleException('Code de service déjà utilisé.');
            }
            $id ? update('departments', $row, 'id = ?', [$id]) : ($id = insert('departments', $row));
            audit('referentiel_service', 'Administration', 'department', $id, null, $row);
            flash('success', 'Service enregistré.');
            redirect('admin', ['action' => 'departments']);

        case 'save_category':
            require_perm('admin.referentials');
            require_fields(['code' => 'Code', 'name' => 'Libellé']);
            $row = ['code' => strtolower(preg_replace('/[^A-Za-z0-9_]/', '_', (string) input('code'))), 'name' => input('name'),
                'protocol_level' => max(1, min(5, (int) input_int('protocol_level'))), 'description' => input('description'), 'is_active' => input('is_active') ? 1 : 0];
            if (val('SELECT id FROM visit_categories WHERE code = ? AND id <> ?', [$row['code'], (int) $id])) {
                throw new BusinessRuleException('Code de catégorie déjà utilisé.');
            }
            $id ? update('visit_categories', $row, 'id = ?', [$id]) : ($id = insert('visit_categories', $row));
            audit('referentiel_categorie', 'Administration', 'visit_category', $id, null, $row);
            flash('success', 'Catégorie enregistrée.');
            redirect('admin', ['action' => 'categories']);

        case 'save_settings':
            require_perm('admin.settings');
            $changes = [];
            foreach (all('SELECT setting_key, setting_value FROM system_settings') as $s) {
                $k = $s['setting_key'];
                if (!array_key_exists($k, $_POST['s'] ?? [])) {
                    continue;
                }
                $v = trim((string) $_POST['s'][$k]);
                if (in_array($k, ['msg_alert_spontaneous'], true) && !in_array($v, ['0', '1'], true)) {
                    throw new BusinessRuleException($k . ' doit valoir 0 ou 1.');
                }
                if ($k === 'msg_decision_link_minutes' && (!ctype_digit($v) || (int) $v > 1440)) {
                    throw new BusinessRuleException('Durée du lien invalide (0 à 1440 minutes).');
                }
                if ($k === 'msg_country_code' && !preg_match('/^\d{1,4}$/', $v)) {
                    throw new BusinessRuleException('Indicatif pays invalide (chiffres seulement, ex. 237).');
                }
                if (in_array($k, ['invitation_max_days', 'group_time_max_delay', 'login_max_attempts', 'login_lock_minutes', 'session_idle_minutes', 'authorization_alert_days', 'photo_retention_months', 'data_retention_months'], true) && (!ctype_digit($v) || (int) $v < 1)) {
                    throw new BusinessRuleException('Valeur numérique invalide pour « ' . $k . ' ».');
                }
                if ($k === 'presence_alert_hour' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) {
                    throw new BusinessRuleException('Heure d\'alerte invalide (HH:MM).');
                }
                if ($k === 'badge_required' && !in_array($v, ['0', '1'], true)) {
                    throw new BusinessRuleException('badge_required doit valoir 0 ou 1.');
                }
                if ($v !== (string) $s['setting_value']) {
                    q('UPDATE system_settings SET setting_value = ?, updated_by = ? WHERE setting_key = ?', [$v, $uid, $k]);
                    $changes[$k] = [$s['setting_value'], $v];
                }
            }
            if ($changes) {
                audit('parametres', 'Administration', 'system_settings', null, array_map(fn ($c) => $c[0], $changes), array_map(fn ($c) => $c[1], $changes));
            }
            flash('success', count($changes) . ' paramètre(s) modifié(s).');
            redirect('admin', ['action' => 'settings']);

        case 'migrate':
            require_perm('admin.settings');
            $done = migrations_apply();
            flash('success', $done ? 'Base de données mise à jour : ' . implode(' ; ', $done) . '.' : 'La base de données était déjà à jour.');
            redirect('admin', ['action' => 'diagnostic']);

        case 'msg_test':
            require_perm('admin.settings');
            $ch = (string) input('channel');
            if (!msg_channel_enabled($ch)) {
                throw new BusinessRuleException('Ce canal est désactivé (voir MSG_SMS_DRIVER / MSG_WHATSAPP_DRIVER dans .env).');
            }
            if (!phone_e164(input('phone'))) {
                throw new BusinessRuleException('Numéro de téléphone invalide.');
            }
            $mid = msg_queue($ch, input('phone'), 'NEO VISITEURS : message d\'essai envoyé le ' . date('d/m/Y à H:i') . ' par ' . (current_user()['full_name'] ?? '') . '.', ['related_type' => 'test']);
            [$sent] = msg_send_pending(5);
            $m = one('SELECT status, last_error FROM message_outbox WHERE id = ?', [$mid]);
            audit('essai_message', 'Administration', 'message', $mid, null, ['canal' => $ch]);
            flash($m['status'] === 'envoye' ? 'success' : 'danger', $m['status'] === 'envoye'
                ? 'Message d\'essai envoyé' . (msg_driver($ch) === 'log' ? ' (pilote « journal » : écrit dans storage/logs/messages.log, aucun SMS réel).' : '.')
                : 'Échec de l\'envoi : ' . ($m['last_error'] ?? 'erreur inconnue') . ' (nouvelle tentative automatique).');
            redirect('admin', ['action' => 'messages']);

        case 'msg_retry':
            require_perm('admin.settings');
            msg_retry((int) input_int('message_id'));
            flash('success', 'Message remis en file d\'envoi.');
            redirect('admin', ['action' => 'messages']);

        case 'backup':
            require_perm('admin.backup');
            $files = backup_create(input('with_files') === '1');
            flash('success', 'Sauvegarde réalisée : ' . implode(', ', $files));
            redirect('admin', ['action' => 'backups']);
    }
    abort(404);
}

if ($action === 'download_backup') {
    require_perm('admin.backup');
    $path = backup_path((string) input('name'));
    audit('telechargement_sauvegarde', 'Administration', 'backup', basename($path));
    begin_raw_output();
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . basename($path) . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

// ---------------------------------------------------------------------
// Navigation
// ---------------------------------------------------------------------
$tabs = array_filter([
    'list' => can('admin.users') ? ['Utilisateurs', 'people'] : null,
    'roles' => can('admin.roles') ? ['Rôles et permissions', 'shield-check'] : null,
    'departments' => can('admin.referentials') ? ['Services', 'diagram-2'] : null,
    'categories' => can('admin.referentials') ? ['Catégories de visiteurs', 'tags'] : null,
    'settings' => can('admin.settings') ? ['Paramètres', 'sliders'] : null,
    'sessions' => can('admin.users') ? ['Sessions et connexions', 'pc-display'] : null,
    'messages' => can('admin.settings') ? ['Messages SMS / WhatsApp', 'chat-dots'] : null,
    'backups' => can('admin.backup') ? ['Sauvegardes', 'hdd-stack'] : null,
    'diagnostic' => can('admin.settings') ? ['Diagnostic', 'heart-pulse'] : null,
]);
$current = match ($action) {
    'user', 'new_user' => 'list',
    'role' => 'roles',
    default => $action,
};
if (!isset($tabs[$current])) {
    $current = array_key_first($tabs);
    $action = $current;
}
echo page_header('Administration');
echo '<ul class="nav nav-tabs mb-3">';
foreach ($tabs as $k => [$t, $i]) {
    echo '<li class="nav-item"><a class="nav-link ' . ($k === $current ? 'active' : '') . '" href="' . e(url('admin', ['action' => $k])) . '"><i class="bi bi-' . $i . '"></i> ' . e($t) . '</a></li>';
}
echo '</ul>';

$allRoles = all('SELECT * FROM roles ORDER BY is_system DESC, name');
$permsByModule = [];
foreach (all('SELECT * FROM permissions ORDER BY module, code') as $p) {
    $permsByModule[$p['module']][] = $p;
}

switch ($action) {
    case 'new_user':
    case 'user':
        require_perm('admin.users');
        $u = $id ? (one('SELECT * FROM users WHERE id = ?', [$id]) ?? abort(404)) : ['is_active' => 1];
        $myRoles = $id ? array_column(all('SELECT role_id FROM user_roles WHERE user_id = ?', [$id]), 'role_id') : [];
        echo '<div class="row g-3"><div class="col-xl-7">';
        echo '<form method="post" class="card shadow-sm" action="' . e(url('admin', ['action' => 'save_user', 'id' => $id])) . '"><div class="card-header"><strong>' . ($id ? e($u['full_name']) : 'Nouvel utilisateur') . '</strong>'
            . ($id ? ' ' . ($u['is_active'] ? ($u['is_suspended'] ? '<span class="badge bg-warning text-dark">Suspendu</span>' : '<span class="badge bg-success">Actif</span>') : '<span class="badge bg-secondary">Désactivé</span>') : '') . '</div><div class="card-body row g-3">' . csrf_field()
            . field('username', 'Identifiant', old('username', $u['username'] ?? ''), ['required' => true, 'attrs' => ['autocomplete' => 'off']])
            . field('full_name', 'Nom complet', old('full_name', $u['full_name'] ?? ''), ['required' => true])
            . field('email', 'E-mail', old('email', $u['email'] ?? ''), ['type' => 'email'])
            . field('phone', 'Téléphone portable', old('phone', $u['phone'] ?? ''), ['help' => 'Alertes « visiteur à l\'accueil » et arrivée des visiteurs pré-enregistrés.'])
            . (messaging_ready() ? '<div class="col-md-6"><label class="form-label">Alertes sur le téléphone</label><div>'
                . '<div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="notify_sms" value="1" id="u_sms"' . (($u['notify_sms'] ?? 1) ? ' checked' : '') . '><label class="form-check-label" for="u_sms">SMS</label></div>'
                . '<div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="notify_whatsapp" value="1" id="u_wa"' . (($u['notify_whatsapp'] ?? 0) ? ' checked' : '') . '><label class="form-check-label" for="u_wa">WhatsApp</label></div></div></div>' : '')
            . field('department_id', 'Service', null, ['type' => 'select', 'options' => dept_options(old('department_id', $u['department_id'] ?? null))])
            . field('job_title', 'Fonction', old('job_title', $u['job_title'] ?? ''))
            . field('roles', 'Rôles (plusieurs possibles)', null, ['type' => 'select', 'multiple' => true, 'required' => true, 'col' => 'col-12', 'attrs' => ['size' => 8],
                'options' => options(array_column(array_filter($allRoles, fn ($r) => $r['code'] !== 'SUPERADMIN' || has_role('SUPERADMIN') || in_array($r['id'], $myRoles)), 'name', 'id'), $myRoles, false)])
            . ($id ? '' : field('password', 'Mot de passe initial (laisser vide pour en générer un)', null, ['type' => 'password', 'col' => 'col-12', 'attrs' => ['autocomplete' => 'new-password'], 'help' => '10 caractères minimum avec majuscule, minuscule, chiffre et caractère spécial. Changement obligatoire à la première connexion.']))
            . '</div><div class="card-footer text-end"><button class="btn btn-neo">Enregistrer</button></div></form>';
        if ($id && can('admin.roles')) {
            $up = array_column(all('SELECT permission_id, grant_type FROM user_permissions WHERE user_id = ?', [$id]), 'grant_type', 'permission_id');
            $eff = compute_permissions((int) $id);
            $h = '<form method="post" action="' . e(url('admin', ['action' => 'user_perms', 'id' => $id])) . '">' . csrf_field() . '<p class="small text-muted">Surcharge individuelle des permissions héritées des rôles : « Accorder » ajoute une permission, « Retirer » la supprime même si un rôle la donne.</p><div class="table-responsive" style="max-height:420px"><table class="table table-sm"><tbody>';
            foreach ($permsByModule as $mod => $ps) {
                $h .= '<tr class="table-light"><th colspan="3">' . e($mod) . '</th></tr>';
                foreach ($ps as $p) {
                    $cur = $up[$p['id']] ?? '';
                    $h .= '<tr><td class="small">' . e($p['label']) . ' <code class="small">' . e($p['code']) . '</code></td><td>' . (!empty($eff[$p['code']]) ? '<i class="bi bi-check-circle-fill text-success" title="Effective"></i>' : '<i class="bi bi-dash-circle text-muted"></i>') . '</td>'
                        . '<td><select class="form-select form-select-sm" name="perm[' . (int) $p['id'] . ']">' . options(['' => 'Selon les rôles', 'grant' => 'Accorder', 'revoke' => 'Retirer'], $cur, false) . '</select></td></tr>';
                }
            }
            echo card('Permissions individuelles', $h . '</tbody></table></div><div class="text-end mt-2"><button class="btn btn-sm btn-neo">Enregistrer les permissions</button></div></form>');
        }
        echo '</div><div class="col-xl-5">';
        if ($id) {
            $self = (int) $id === $uid;
            $act = '';
            if (!$self) {
                if ($u['is_suspended'] || !$u['is_active']) {
                    $act .= post_button(url('admin', ['action' => 'user_status', 'id' => $id]), 'Réactiver', ['op' => 'reactivate'], 'btn-success btn-sm', 'Réactiver ce compte ?', 'check-circle') . ' ';
                } else {
                    $act .= '<form method="post" class="d-flex gap-2 mb-2" action="' . e(url('admin', ['action' => 'user_status', 'id' => $id])) . '" data-confirm="Suspendre ce compte ? Ses sessions seront fermées.">' . csrf_field()
                        . '<input type="hidden" name="op" value="suspend"><input class="form-control form-control-sm" name="reason" placeholder="Motif de suspension" required><button class="btn btn-sm btn-warning text-nowrap">Suspendre</button></form>';
                }
                if ($u['is_active']) {
                    $act .= post_button(url('admin', ['action' => 'user_status', 'id' => $id]), 'Désactiver', ['op' => 'deactivate'], 'btn-outline-danger btn-sm', 'Désactiver définitivement ce compte ? (l\'historique est conservé)', 'person-x') . ' ';
                }
            }
            $act .= post_button(url('admin', ['action' => 'reset_password', 'id' => $id]), 'Réinitialiser le mot de passe', [], 'btn-outline-secondary btn-sm', 'Générer un nouveau mot de passe temporaire ?', 'key') . ' '
                . post_button(url('admin', ['action' => 'revoke_sessions', 'id' => $id]), 'Fermer les sessions', [], 'btn-outline-secondary btn-sm', 'Fermer toutes les sessions ouvertes de cet utilisateur ?', 'box-arrow-right');
            echo card('Compte', kv([
                'Créé le' => fmt_dt($u['created_at']), 'Dernière connexion' => fmt_dt($u['last_login_at']) . ' ' . e($u['last_login_ip']),
                'Mot de passe changé le' => fmt_dt($u['password_changed_at']) ?: '—', 'Changement exigé' => $u['must_change_password'] ? 'Oui' : 'Non',
                'Motif de suspension' => e($u['suspended_reason'] ?: '—'),
            ]) . '<div class="mt-3">' . $act . '</div>');
            $lh = all('SELECT * FROM login_history WHERE user_id = ? OR username = ? ORDER BY id DESC LIMIT 15', [$id, $u['username']]);
            $h = '<table class="table table-sm small"><tbody>';
            foreach ($lh as $l) {
                $h .= '<tr><td>' . fmt_dt($l['created_at']) . '</td><td>' . e($l['ip_address']) . '</td><td>' . ($l['success'] ? '<span class="text-success">Succès</span>' : '<span class="text-danger">' . e($l['reason'] ?: 'Échec') . '</span>') . '</td></tr>';
            }
            echo card('Dernières connexions', $lh ? $h . '</tbody></table>' : empty_state('Aucune connexion.'));
        }
        echo '</div></div>';
        break;

    case 'roles':
        $rows = all('SELECT r.*, (SELECT COUNT(*) FROM user_roles ur WHERE ur.role_id = r.id) users, (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = r.id) perms FROM roles r ORDER BY r.is_system DESC, r.name');
        $h = '<table class="table table-hover align-middle"><thead><tr><th>Code</th><th>Rôle</th><th>Description</th><th>Utilisateurs</th><th>Permissions</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $h .= '<tr><td><code>' . e($r['code']) . '</code></td><td><a href="' . e(url('admin', ['action' => 'role', 'id' => $r['id']])) . '">' . e($r['name']) . '</a>' . ($r['is_system'] ? ' <span class="badge bg-light text-dark">système</span>' : '') . '</td><td class="small">' . e($r['description']) . '</td><td>' . (int) $r['users'] . '</td><td>' . ($r['code'] === 'SUPERADMIN' ? 'Toutes' : (int) $r['perms']) . '</td></tr>';
        }
        echo card('Rôles', $h . '</tbody></table>', btn_link(url('admin', ['action' => 'role']), 'Nouveau rôle', 'plus-lg', 'btn-sm btn-neo'));
        break;

    case 'role':
        require_perm('admin.roles');
        $r = $id ? (one('SELECT * FROM roles WHERE id = ?', [$id]) ?? abort(404)) : null;
        $has = $id ? array_map('intval', array_column(all('SELECT permission_id FROM role_permissions WHERE role_id = ?', [$id]), 'permission_id')) : [];
        $locked = $r && $r['code'] === 'SUPERADMIN';
        $h = '<form method="post" action="' . e(url('admin', ['action' => 'save_role', 'id' => $id])) . '">' . csrf_field() . '<div class="row g-3 mb-3">'
            . ($r ? '<div class="col-md-3"><label class="form-label">Code</label><input class="form-control" value="' . e($r['code']) . '" disabled></div>' : field('code', 'Code', null, ['required' => true, 'col' => 'col-md-3']))
            . field('name', 'Libellé', $r['name'] ?? null, ['required' => true, 'col' => 'col-md-4'])
            . field('description', 'Description', $r['description'] ?? null, ['col' => 'col-md-5']) . '</div><div class="row g-3">';
        foreach ($permsByModule as $mod => $ps) {
            $h .= '<div class="col-md-6 col-xl-4"><div class="border rounded p-2 h-100"><strong class="small text-uppercase">' . e($mod) . '</strong>';
            foreach ($ps as $p) {
                $h .= '<div class="form-check"><input class="form-check-input" type="checkbox" name="perms[]" value="' . (int) $p['id'] . '" id="p' . (int) $p['id'] . '"' . (in_array((int) $p['id'], $has, true) || $locked ? ' checked' : '') . ($locked ? ' disabled' : '') . '><label class="form-check-label small" for="p' . (int) $p['id'] . '">' . e($p['label']) . '</label></div>';
            }
            $h .= '</div></div>';
        }
        $h .= '</div>' . ($locked ? '<div class="alert alert-info mt-3 mb-0">Rôle non modifiable.</div>' : '<div class="text-end mt-3"><button class="btn btn-neo">Enregistrer le rôle</button></div>') . '</form>';
        echo card($r ? 'Rôle : ' . e($r['name']) : 'Nouveau rôle', $h, btn_link(url('admin', ['action' => 'roles']), 'Retour', 'arrow-left', 'btn-sm btn-light'));
        break;

    case 'departments':
    case 'categories':
        $isDept = $action === 'departments';
        $rows = $isDept ? all('SELECT * FROM departments ORDER BY name') : all('SELECT * FROM visit_categories ORDER BY protocol_level, name');
        $edit = $id ? (one('SELECT * FROM ' . ($isDept ? 'departments' : 'visit_categories') . ' WHERE id = ?', [$id]) ?? []) : ['is_active' => 1];
        echo '<div class="row g-3"><div class="col-lg-8">';
        $h = '<table class="table table-sm table-hover"><thead><tr><th>Code</th><th>Libellé</th>' . ($isDept ? '' : '<th>Niveau protocolaire</th>') . '<th>Actif</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $h .= '<tr><td><code>' . e($r['code']) . '</code></td><td>' . e($r['name']) . ($isDept ? '' : '<div class="small text-muted">' . e($r['description']) . '</div>') . '</td>' . ($isDept ? '' : '<td>' . (int) $r['protocol_level'] . '</td>')
                . '<td>' . ($r['is_active'] ? '<i class="bi bi-check-lg text-success"></i>' : '<i class="bi bi-x-lg text-muted"></i>') . '</td><td><a class="btn btn-sm btn-light" href="' . e(url('admin', ['action' => $action, 'id' => $r['id']])) . '"><i class="bi bi-pencil"></i></a></td></tr>';
        }
        echo card($isDept ? 'Services / directions' : 'Catégories de visiteurs', $h . '</tbody></table>') . '</div><div class="col-lg-4">';
        echo '<form method="post" class="card shadow-sm" action="' . e(url('admin', ['action' => $isDept ? 'save_department' : 'save_category', 'id' => $id])) . '"><div class="card-header"><strong>' . ($id ? 'Modifier' : 'Ajouter') . '</strong></div><div class="card-body row g-2">' . csrf_field()
            . field('code', 'Code', $edit['code'] ?? null, ['required' => true, 'col' => 'col-12'])
            . field('name', 'Libellé', $edit['name'] ?? null, ['required' => true, 'col' => 'col-12'])
            . ($isDept ? '' : field('protocol_level', 'Niveau protocolaire (1 = le plus élevé)', $edit['protocol_level'] ?? 3, ['type' => 'number', 'col' => 'col-12', 'attrs' => ['min' => 1, 'max' => 5]])
                . field('description', 'Description', $edit['description'] ?? null, ['col' => 'col-12']))
            . field('is_active', 'Actif', $edit['is_active'] ?? 1, ['type' => 'checkbox', 'col' => 'col-12'])
            . '</div><div class="card-footer text-end">' . ($id ? '<a class="btn btn-light" href="' . e(url('admin', ['action' => $action])) . '">Annuler</a> ' : '') . '<button class="btn btn-neo">Enregistrer</button></div></form></div></div>';
        break;

    case 'settings':
        // Paramètres ajoutés après l'installation initiale (bases existantes)
        q("INSERT IGNORE INTO system_settings (setting_key, setting_value, description) VALUES
           ('group_time_max_delay', '120', 'Groupes : retard maximal (minutes) accepté pour l''heure commune d''arrivée / de départ')");
        $rows = all('SELECT s.*, u.full_name FROM system_settings s LEFT JOIN users u ON u.id = s.updated_by ORDER BY s.setting_key');
        $h = '<form method="post" action="' . e(url('admin', ['action' => 'save_settings'])) . '">' . csrf_field() . '<div class="row g-3">';
        foreach ($rows as $s) {
            $long = in_array($s['setting_key'], ['privacy_notice', 'company_address', 'entry_points'], true);
            $h .= '<div class="' . ($long ? 'col-12' : 'col-md-6') . '"><label class="form-label small"><code>' . e($s['setting_key']) . '</code> – ' . e($s['description']) . '</label>'
                . ($long ? '<textarea class="form-control" rows="2" name="s[' . e($s['setting_key']) . ']">' . e($s['setting_value']) . '</textarea>' : '<input class="form-control" name="s[' . e($s['setting_key']) . ']" value="' . e($s['setting_value']) . '">')
                . ($s['updated_at'] ? '<div class="form-text">Modifié le ' . fmt_dt($s['updated_at']) . ' par ' . e($s['full_name']) . '</div>' : '') . '</div>';
        }
        echo card('Paramètres du système', $h . '</div><div class="text-end mt-3"><button class="btn btn-neo">Enregistrer</button></div></form>');
        break;

    case 'sessions':
        $sess = all('SELECT s.*, u.username, u.full_name FROM user_sessions s JOIN users u ON u.id = s.user_id WHERE s.revoked_at IS NULL AND s.last_seen_at >= NOW() - INTERVAL ? MINUTE ORDER BY s.last_seen_at DESC', [(int) setting('session_idle_minutes', '30')]);
        $h = '<table class="table table-sm align-middle"><thead><tr><th>Utilisateur</th><th>Ouverte le</th><th>Dernière activité</th><th>IP</th><th>Navigateur</th><th></th></tr></thead><tbody>';
        foreach ($sess as $s) {
            $h .= '<tr><td>' . e($s['full_name']) . ' <small class="text-muted">' . e($s['username']) . '</small></td><td>' . fmt_dt($s['created_at']) . '</td><td>' . fmt_dt($s['last_seen_at']) . '</td><td>' . e($s['ip_address']) . '</td><td class="small text-truncate" style="max-width:220px">' . e($s['user_agent']) . '</td>'
                . '<td>' . ($s['session_hash'] === session_hash() ? '<span class="badge bg-info">Vous</span>' : post_button(url('admin', ['action' => 'revoke_sessions']), 'Fermer', ['session_id' => $s['id']], 'btn-outline-danger btn-sm', 'Fermer cette session ?')) . '</td></tr>';
        }
        echo card('Sessions actives', $sess ? $h . '</tbody></table>' : empty_state('Aucune session active.'));
        $where = [];
        $params = [];
        period_filter('created_at', $where, $params, date('Y-m-d', strtotime('-7 days')));
        if (input('failed')) {
            $where[] = 'success = 0';
        }
        $lh = all('SELECT * FROM login_history' . where_sql($where) . ' ORDER BY id DESC LIMIT 1000', $params);
        echo filter_bar([ffield('date_from', 'Du', 'date'), ffield('date_to', 'Au', 'date'), ffield('failed', 'Échecs seulement', 'select', options(['1' => 'Oui'], input('failed'), true, 'Non'))], 'admin', ['action' => 'sessions']);
        $h = '<table class="table table-sm datatable"><thead><tr><th>Date</th><th>Identifiant</th><th>IP</th><th>Résultat</th><th>Navigateur</th></tr></thead><tbody>';
        foreach ($lh as $l) {
            $h .= '<tr><td data-order="' . e($l['created_at']) . '">' . fmt_dt($l['created_at'], 'd/m/Y H:i:s') . '</td><td>' . e($l['username']) . '</td><td>' . e($l['ip_address']) . '</td><td>' . ($l['success'] ? '<span class="badge bg-success">Succès</span>' : '<span class="badge bg-danger">' . e($l['reason'] ?: 'Échec') . '</span>') . '</td><td class="small">' . e(mb_substr((string) $l['user_agent'], 0, 80)) . '</td></tr>';
        }
        echo card('Historique des connexions', $h . '</tbody></table>');
        break;

    case 'messages':
        require_perm('admin.settings');
        if (!messaging_ready()) {
            echo '<div class="alert alert-warning">La base de données doit être mise à jour : onglet <a href="' . e(url('admin', ['action' => 'diagnostic'])) . '">Diagnostic</a>.</div>';
            break;
        }
        $icons = ['ok' => '<i class="bi bi-check-circle-fill text-success"></i>', 'warn' => '<i class="bi bi-exclamation-triangle-fill text-warning"></i>', 'error' => '<i class="bi bi-x-circle-fill text-danger"></i>'];
        $h = '<table class="table table-sm align-middle mb-2"><tbody>';
        foreach (msg_config_status() as [$label, $state, $detail]) {
            $h .= '<tr><td style="width:2rem">' . $icons[$state] . '</td><td style="width:20%">' . e($label) . '</td><td class="small">' . e($detail) . '</td></tr>';
        }
        $h .= '</tbody></table><p class="small text-muted mb-0">Le fournisseur et ses identifiants se règlent dans le fichier <code>.env</code> (voir <code>.env.example</code> et le guide d\'administration, § Messages). '
            . 'Paramètres fonctionnels (<code>msg_*</code>, <code>invitation_max_days</code>) : onglet <a href="' . e(url('admin', ['action' => 'settings'])) . '">Paramètres</a>.</p>';
        $enabled = array_filter(MSG_CHANNELS, fn ($c) => msg_channel_enabled($c), ARRAY_FILTER_USE_KEY);
        $test = $enabled ? '<form method="post" class="row g-2 align-items-end" action="' . e(url('admin', ['action' => 'msg_test'])) . '">' . csrf_field()
            . '<div class="col-sm-5"><label class="form-label small mb-0">Numéro</label><input class="form-control form-control-sm" name="phone" required value="' . e(current_user()['phone'] ?? '') . '" placeholder="6 99 00 00 00"></div>'
            . '<div class="col-sm-4"><label class="form-label small mb-0">Canal</label><select class="form-select form-select-sm" name="channel">' . options($enabled, null, false) . '</select></div>'
            . '<div class="col-sm-3"><button class="btn btn-sm btn-neo w-100"><i class="bi bi-send"></i> Essayer</button></div></form>' : empty_state('Aucun canal activé.');
        echo '<div class="row g-3"><div class="col-lg-7">' . card('<i class="bi bi-gear"></i> Configuration', $h) . '</div><div class="col-lg-5">' . card('<i class="bi bi-send-check"></i> Message d\'essai', $test) . '</div></div>';
        $where = [];
        $params = [];
        period_filter('m.created_at', $where, $params, date('Y-m-d', strtotime('-7 days')));
        if (($st = input('status')) && isset(LABELS['message_status'][$st])) {
            $where[] = 'm.status = ?';
            $params[] = $st;
        }
        $msgs = all('SELECT m.*, u.full_name FROM message_outbox m LEFT JOIN users u ON u.id = m.user_id' . where_sql($where) . ' ORDER BY m.id DESC LIMIT 1000', $params);
        $stats = array_column(all("SELECT status, COUNT(*) n FROM message_outbox WHERE created_at >= CURDATE() - INTERVAL 7 DAY GROUP BY status"), 'n', 'status');
        echo filter_bar([ffield('date_from', 'Du', 'date'), ffield('date_to', 'Au', 'date'), ffield('status', 'Statut', 'select', label_options('message_status', input('status')))], 'admin', ['action' => 'messages']);
        $links = ['spontaneous_visit' => ['spontaneous', 'Visite'], 'invitation' => ['invitations', 'Invitation']];
        $h = '<table class="table table-sm datatable small align-middle"><thead><tr><th>Date</th><th>Canal</th><th>Destinataire</th><th>Message</th><th>Statut</th><th>Objet</th><th></th></tr></thead><tbody>';
        foreach ($msgs as $m) {
            $obj = isset($links[$m['related_type']]) ? '<a href="' . e(url($links[$m['related_type']][0], ['action' => 'view', 'id' => $m['related_id']])) . '">' . $links[$m['related_type']][1] . '</a>' : e($m['related_type']);
            $h .= '<tr><td data-order="' . e($m['created_at']) . '">' . fmt_dt($m['created_at'], 'd/m/Y H:i:s') . '</td><td>' . e(MSG_CHANNELS[$m['channel']] ?? $m['channel']) . '</td>'
                . '<td>' . e($m['recipient']) . ($m['full_name'] ? '<div class="text-muted">' . e($m['full_name']) . '</div>' : '') . '</td>'
                . '<td style="max-width:28rem">' . nl2br(e(msg_redact($m['body']))) . '</td>'
                . '<td>' . status_badge('message_status', $m['status']) . ($m['attempts'] > 1 ? ' <span class="text-muted">×' . (int) $m['attempts'] . '</span>' : '')
                . ($m['last_error'] ? '<div class="text-danger">' . e($m['last_error']) . '</div>' : '') . ($m['sent_at'] ? '<div class="text-muted">' . fmt_dt($m['sent_at'], 'H:i:s') . '</div>' : '') . '</td>'
                . '<td>' . $obj . '</td><td>' . ($m['status'] === 'echec' ? post_button(url('admin', ['action' => 'msg_retry']), 'Renvoyer', ['message_id' => $m['id']], 'btn-outline-primary btn-sm') : '') . '</td></tr>';
        }
        echo card('Messages des 7 derniers jours : ' . (int) ($stats['envoye'] ?? 0) . ' envoyé(s), ' . (int) ($stats['echec'] ?? 0) . ' échec(s), ' . (int) (($stats['en_attente'] ?? 0) + ($stats['en_cours'] ?? 0)) . ' en attente',
            $msgs ? $h . '</tbody></table>' : empty_state('Aucun message sur la période.'));
        break;

    case 'backups':
        require_perm('admin.backup');
        $list = backup_list();
        $h = '<form method="post" class="d-flex gap-3 align-items-center mb-3" action="' . e(url('admin', ['action' => 'backup'])) . '" data-confirm="Lancer une sauvegarde maintenant ?">' . csrf_field()
            . '<div class="form-check"><input class="form-check-input" type="checkbox" name="with_files" value="1" id="wf" checked><label class="form-check-label" for="wf">Inclure les fichiers téléversés (photos, documents)</label></div>'
            . '<button class="btn btn-neo"><i class="bi bi-hdd"></i> Sauvegarder maintenant</button></form>'
            . '<div class="alert alert-light border small">Les sauvegardes sont stockées dans <code>storage/backups</code> (non accessible depuis le web). Copiez-les régulièrement sur un support externe. '
            . 'La restauration s\'effectue en ligne de commande : <code>php Database/restore.php &lt;fichier&gt;</code> (voir la documentation de sauvegarde).</div>';
        $h .= '<table class="table table-sm"><thead><tr><th>Fichier</th><th>Date</th><th>Taille</th><th></th></tr></thead><tbody>';
        foreach ($list as $b) {
            $h .= '<tr><td><code>' . e($b['name']) . '</code></td><td>' . date('d/m/Y H:i', $b['mtime']) . '</td><td>' . number_format($b['size'] / 1048576, 2, ',', ' ') . ' Mo</td><td><a class="btn btn-sm btn-outline-secondary" href="' . e(url('admin', ['action' => 'download_backup', 'name' => $b['name']])) . '"><i class="bi bi-download"></i></a></td></tr>';
        }
        echo card('Sauvegardes', $h . '</tbody></table>' . (!$list ? empty_state('Aucune sauvegarde.') : ''));
        break;

    case 'diagnostic':
        require_perm('admin.settings');
        $icons = ['ok' => '<i class="bi bi-check-circle-fill text-success"></i>', 'warn' => '<i class="bi bi-exclamation-triangle-fill text-warning"></i>', 'error' => '<i class="bi bi-x-circle-fill text-danger"></i>'];
        $pendingMig = migrations_pending();
        if ($pendingMig) {
            echo '<div class="alert alert-warning d-flex flex-wrap align-items-center gap-2"><div><i class="bi bi-database-up"></i> <strong>Mise à jour de la base de données disponible :</strong> '
                . e(implode(' ; ', $pendingMig)) . '.<div class="small">Faites d\'abord une sauvegarde. Les données existantes sont conservées.</div></div>'
                . '<div class="ms-auto">' . post_button(url('admin', ['action' => 'migrate']), 'Mettre à jour la base', [], 'btn-warning', 'Mettre à jour la structure de la base de données maintenant ? (une sauvegarde préalable est recommandée)', 'database-up') . '</div></div>';
        }
        $all = diagnostic_checks();
        $errors = 0;
        foreach ($all as $checks) {
            foreach ($checks as $chk) {
                $errors += $chk[1] === 'error' ? 1 : 0;
            }
        }
        echo $errors ? '<div class="alert alert-danger"><i class="bi bi-x-circle"></i> ' . $errors . ' point(s) bloquant(s) : corrigez les lignes marquées d\'une croix rouge.</div>'
            : '<div class="alert alert-success"><i class="bi bi-check-circle"></i> Aucun point bloquant détecté.</div>';
        foreach ($all as $section => $checks) {
            $h = '<table class="table table-sm align-middle mb-0"><tbody>';
            foreach ($checks as [$label, $state, $detail, $fix]) {
                $h .= '<tr><td style="width:2rem">' . $icons[$state] . '</td><td style="width:30%">' . e($label) . '</td><td class="small">' . e($detail)
                    . ($state !== 'ok' && $fix ? '<div class="text-danger-emphasis mt-1"><i class="bi bi-wrench"></i> ' . e($fix) . '</div>' : '') . '</td></tr>';
            }
            echo card(e($section), $h . '</tbody></table>', '', 'mb-3');
        }
        $log = diagnostic_log_tail();
        echo card('<i class="bi bi-bug"></i> Dernières erreurs techniques <small class="text-muted">(storage/logs/php-errors.log)</small>',
            $log !== '' ? '<pre class="small mb-0" style="max-height:28rem;overflow:auto;white-space:pre-wrap">' . e($log) . '</pre>' : empty_state('Aucune erreur journalisée.'));
        break;

    default: // list
        require_perm('admin.users');
        $rows = all("SELECT u.*, d.name dept, GROUP_CONCAT(r.name ORDER BY r.name SEPARATOR ', ') roles FROM users u LEFT JOIN departments d ON d.id = u.department_id
                     LEFT JOIN user_roles ur ON ur.user_id = u.id LEFT JOIN roles r ON r.id = ur.role_id GROUP BY u.id ORDER BY u.full_name");
        $h = '<table class="table table-hover datatable align-middle"><thead><tr><th>Nom</th><th>Identifiant</th><th>Service</th><th>Rôles</th><th>Statut</th><th>Dernière connexion</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $st = !$r['is_active'] ? '<span class="badge bg-secondary">Désactivé</span>' : ($r['is_suspended'] ? '<span class="badge bg-warning text-dark">Suspendu</span>' : '<span class="badge bg-success">Actif</span>');
            $h .= '<tr><td><a href="' . e(url('admin', ['action' => 'user', 'id' => $r['id']])) . '">' . e($r['full_name']) . '</a><div class="small text-muted">' . e($r['job_title']) . '</div></td><td>' . e($r['username']) . '</td><td>' . e($r['dept']) . '</td><td class="small">' . e($r['roles']) . '</td><td>' . $st . ($r['must_change_password'] ? ' <i class="bi bi-key text-warning" title="Changement de mot de passe exigé"></i>' : '') . '</td><td data-order="' . e($r['last_login_at']) . '">' . fmt_dt($r['last_login_at']) . '</td></tr>';
        }
        echo card('Utilisateurs', $h . '</tbody></table>', btn_link(url('admin', ['action' => 'new_user']), 'Nouvel utilisateur', 'person-plus', 'btn-sm btn-neo'));
}
