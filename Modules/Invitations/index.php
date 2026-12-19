<?php
declare(strict_types=1);

/** Pré-enregistrement des visiteurs (invitation avec code d'accès et QR code) */

$uid = user_id();
$id = input_int('id');
if (!messaging_ready() || !db_table_exists('invitations')) {
    echo page_header('Visiteurs attendus');
    echo '<div class="alert alert-warning"><i class="bi bi-database-exclamation"></i> La base de données doit être mise à jour pour utiliser le pré-enregistrement : '
        . (can('admin.settings') ? '<a href="' . e(url('admin', ['action' => 'diagnostic'])) . '">Administration → Diagnostic → Mettre à jour la base</a>' : 'contactez l\'administrateur')
        . ' (ou <code>php Database/migrate.php</code>).</div>';
    return;
}
$channelsOn = array_filter(MSG_CHANNELS, fn ($c) => msg_channel_enabled($c), ARRAY_FILTER_USE_KEY);

/** Invitation visible par l'utilisateur, ou 404. */
$load = function (int $id): array {
    $inv = invitation_get($id);
    [$scope, $p] = invitation_scope_sql('i');
    if (!val("SELECT 1 FROM invitations i WHERE i.id = ? AND $scope", array_merge([$id], $p)) && !can('spontaneous.create')) {
        abort(404, 'Invitation introuvable.');
    }
    return $inv;
};

if (is_post()) {
    switch ($action) {
        case 'save':
            require_perm('invitations.create');
            require_fields(['last_name' => 'Nom', 'first_name' => 'Prénom', 'expected_date' => 'Date de la visite', 'motif' => 'Motif']);
            $newId = invitation_create([
                'visitor_id' => input_int('visitor_id'),
                'last_name' => input('last_name'), 'first_name' => input('first_name'), 'organization' => input('organization'),
                'phone' => input('phone'), 'email' => input('email'), 'id_type' => input('id_type'), 'id_number' => input('id_number'),
                'host_user_id' => input_int('host_user_id') ?: $uid, 'department_id' => input_int('department_id'),
                'motif' => input('motif'), 'motif_details' => input('motif_details'),
                'expected_date' => input_date('expected_date'), 'expected_time' => input_time('expected_time'), 'valid_to' => input_date('valid_to'),
                'visitor_message' => input('visitor_message'), 'channels' => (array) ($_POST['channels'] ?? []),
            ], $uid);
            $inv = invitation_get($newId);
            flash('success', 'Visiteur pré-enregistré. Code d\'accès : ' . invitation_code_display($inv['code'])
                . ($inv['sent_channels'] ? ' – invitation envoyée par ' . implode(' et ', array_map(fn ($c) => MSG_CHANNELS[$c] ?? $c, explode(',', $inv['sent_channels']))) . '.' : ' – transmettez-le au visiteur.'));
            redirect('invitations', ['action' => 'view', 'id' => $newId]);

        case 'resend':
            $inv = $load($id);
            if (!invitation_can_manage($inv)) {
                abort(403);
            }
            $n = invitation_send($id, (array) ($_POST['channels'] ?? []));
            flash($n ? 'success' : 'warning', $n ? 'Invitation renvoyée.' : 'Aucun message envoyé : choisissez un canal configuré.');
            redirect('invitations', ['action' => 'view', 'id' => $id]);

        case 'cancel':
            $inv = $load($id);
            if (!invitation_can_manage($inv)) {
                abort(403);
            }
            invitation_cancel($id, (string) input('reason'), $uid, (bool) input('tell_visitor'));
            flash('success', 'Invitation annulée : le code n\'est plus accepté à l\'accueil.');
            redirect('invitations', ['action' => 'view', 'id' => $id]);

        case 'checkin':
            require_perm('spontaneous.create');
            $svId = tx(function () use ($id, $uid) {
                $svId = invitation_checkin($id, [
                    'last_name' => input('last_name'), 'first_name' => input('first_name'), 'organization' => input('organization'), 'phone' => input('phone'),
                    'id_type' => input('id_type'), 'id_number' => input('id_number'),
                    'without_id' => input('without_id'), 'without_id_justification' => input('without_id_justification'),
                ], ['transport_mode' => input('transport_mode', 'pieton'), 'vehicle_plate' => input('vehicle_plate')], $uid);
                if ($photo = input('photo_data')) {
                    identification_save_photo('visitor', (int) val('SELECT visitor_id FROM invitations WHERE id = ?', [$id]), $photo, $uid);
                }
                return $svId;
            });
            $inv = invitation_get($id);
            flash('success', 'Arrivée enregistrée : visite acceptée d\'avance par ' . $inv['host_name'] . ', qui est prévenu(e). Enregistrez maintenant l\'entrée et le badge.');
            if (can('movements.entry')) {
                redirect('movements', ['action' => 'entry', 'visitor_id' => $inv['visitor_id'], 'person_type' => 'visiteur', 'spontaneous_visit_id' => $svId]);
            }
            redirect('spontaneous', ['action' => 'view', 'id' => $svId]);
    }
    abort(404);
}

$tabs = function (string $active): string {
    $t = ['list' => ['Aujourd\'hui', 'calendar-check'], 'upcoming' => ['À venir', 'calendar-week'], 'history' => ['Historique', 'clock-history']];
    $h = '<ul class="nav nav-tabs mb-3">';
    foreach ($t as $k => [$l, $i]) {
        $h .= '<li class="nav-item"><a class="nav-link' . ($k === $active ? ' active' : '') . '" href="' . e(url('invitations', ['action' => $k])) . '"><i class="bi bi-' . $i . '"></i> ' . $l . '</a></li>';
    }
    return $h . '</ul>';
};
$headActions = function (): string {
    return (can('spontaneous.create') ? btn_link(url('invitations', ['action' => 'scan']), 'Scanner un QR code', 'qr-code-scan', 'btn-outline-primary') : '')
        . (can('invitations.create') ? btn_link(url('invitations', ['action' => 'new']), 'Pré-enregistrer un visiteur', 'person-plus') : '');
};

// =====================================================================
// Scan / saisie du code à l'accueil
// =====================================================================
if ($action === 'scan') {
    require_perm('spontaneous.create');
    $pageScripts = ['Assets/vendor/jsqr/jsQR.js', 'Assets/js/invitations.js'];
    echo page_header('Accueil d\'un visiteur pré-enregistré', btn_link(url('invitations'), 'Visiteurs attendus', 'list-check', 'btn-light'));
    echo '<div class="row g-3"><div class="col-lg-6">';
    echo card('<i class="bi bi-qr-code-scan"></i> Code d\'accès du visiteur',
        '<form method="get" action="index.php" id="scan-form" autocomplete="off"><input type="hidden" name="page" value="invitations"><input type="hidden" name="action" value="checkin">'
        . '<label class="form-label" for="scan-code">Scannez le QR code (douchette) ou saisissez le code</label>'
        . '<div class="input-group input-group-lg"><input class="form-control scan-input" id="scan-code" name="code" placeholder="XXXX-XXXX" required autofocus>'
        . '<button class="btn btn-neo"><i class="bi bi-arrow-right-circle"></i> Valider</button></div>'
        . '<div class="form-text">La référence du dossier (INV-…) est aussi acceptée.</div></form>'
        . '<hr><button type="button" class="btn btn-outline-primary" id="scan-start"><i class="bi bi-camera-video"></i> Lire avec la caméra</button>'
        . '<div id="qr-scan" class="mt-3 d-none"><video muted playsinline></video></div><div id="scan-status" class="small text-muted mt-2"></div>');
    echo '</div><div class="col-lg-6">';
    $today = all("SELECT i.id, i.reference, i.code, i.expected_time, i.status, v.first_name, v.last_name, v.organization, h.full_name host
                  FROM invitations i JOIN visitors v ON v.id = i.visitor_id JOIN users h ON h.id = i.host_user_id
                  WHERE i.status IN ('prevue','arrivee') AND CURDATE() BETWEEN i.expected_date AND i.valid_to ORDER BY i.status = 'arrivee', i.expected_time IS NULL, i.expected_time");
    $h = '<div class="list-group list-group-flush">';
    foreach ($today as $r) {
        $h .= '<a class="list-group-item list-group-item-action d-flex align-items-center gap-2" href="' . e(url('invitations', ['action' => 'checkin', 'id' => $r['id']])) . '">'
            . '<span class="badge bg-light text-dark border">' . e($r['expected_time'] ? substr($r['expected_time'], 0, 5) : '—') . '</span>'
            . '<div><strong>' . e(person_name($r)) . '</strong> <span class="small text-muted">' . e($r['organization']) . '</span><div class="small text-muted">pour ' . e($r['host']) . '</div></div>'
            . '<span class="ms-auto">' . status_badge('invitation_status', $r['status']) . '</span></a>';
    }
    echo card('<i class="bi bi-people"></i> Attendus aujourd\'hui (' . count($today) . ')', $today ? $h . '</div>' : empty_state('Aucun visiteur pré-enregistré aujourd\'hui.', 'calendar'));
    echo '</div></div>';
    return;
}

// =====================================================================
// Arrivée : vérification et fiche pré-remplie
// =====================================================================
if ($action === 'checkin') {
    require_perm('spontaneous.create');
    if (!$id && ($raw = (string) input('code', ''))) {
        $ref = strtoupper(trim($raw));
        $id = (int) (preg_match('/^INV-\d{4}-\d+$/', $ref) ? val('SELECT id FROM invitations WHERE reference = ?', [$ref])
            : (($c = invitation_code_candidates($raw)) ? val('SELECT id FROM invitations WHERE code IN (' . implode(',', array_fill(0, count($c), '?')) . ') LIMIT 1', $c) : 0));
        if (!$id) {
            audit('code_inconnu', 'Pré-enregistrement', 'invitation', null, null, ['code' => mb_substr($raw, 0, 40)]);
            flash('danger', 'Code inconnu : « ' . $raw . ' ». Vérifiez la saisie ou enregistrez une visite spontanée.');
            redirect('invitations', ['action' => 'scan']);
        }
    }
    $inv = invitation_get((int) $id);
    [$ok, $reasons] = invitation_checkin_check($inv);
    $pageScripts = ['Assets/js/camera.js'];
    echo page_header('Arrivée de ' . person_name($inv), btn_link(url('invitations', ['action' => 'scan']), 'Autre code', 'qr-code-scan', 'btn-light'), e($inv['reference']));
    $info = kv([
        'Personne visitée' => '<strong>' . e($inv['host_name']) . '</strong>' . ($inv['host_job'] ? ' <span class="text-muted">' . e($inv['host_job']) . '</span>' : ''),
        'Service' => e($inv['department_name']),
        'Motif' => e(label('spontaneous_motif', $inv['motif'])) . ($inv['motif_details'] ? ' : ' . e($inv['motif_details']) : ''),
        'Attendu le' => e(date('d/m/Y', strtotime($inv['expected_date']))) . ($inv['expected_time'] ? ' à ' . e(substr($inv['expected_time'], 0, 5)) : '')
            . ($inv['valid_to'] !== $inv['expected_date'] ? ' (jusqu\'au ' . e(date('d/m/Y', strtotime($inv['valid_to']))) . ')' : ''),
        'Statut' => status_badge('invitation_status', $inv['status']),
    ]);
    echo '<div class="check-result mb-3 ' . ($ok ? 'bg-success-subtle text-success-emphasis' : 'bg-danger-subtle text-danger-emphasis') . '"><i class="bi bi-' . ($ok ? 'check-circle' : 'x-octagon') . '"></i> '
        . ($ok ? 'INVITATION VALABLE – visite déjà acceptée par ' . e($inv['host_name']) : 'INVITATION NON VALABLE')
        . ($ok ? '' : '<ul class="mb-0 mt-1 fw-normal">' . implode('', array_map(fn ($r) => '<li>' . e($r) . '</li>', $reasons)) . '</ul>') . '</div>';
    if (!$ok) {
        echo card('Invitation', $info, can('spontaneous.create') ? btn_link(url('spontaneous', ['action' => 'new', 'visitor_id' => $inv['visitor_id']]), 'Visite spontanée', 'person-walking', 'btn-sm btn-outline-primary') : '');
        return;
    }
    ?>
    <form method="post" action="<?= e(url('invitations', ['action' => 'checkin', 'id' => $inv['id']])) ?>" id="photo-form">
      <?= csrf_field() ?>
      <input type="hidden" name="photo_data" id="photo_data">
      <div class="row g-3">
        <div class="col-lg-8">
          <?= card('<i class="bi bi-calendar-check"></i> Invitation', $info) ?>
          <?php ob_start(); ?>
          <div class="alert alert-light border small mb-3"><i class="bi bi-person-vcard"></i> Fiche pré-remplie par <?= e($inv['created_by_name']) ?> : <strong>vérifiez la pièce d'identité</strong> et corrigez si besoin.</div>
          <div class="row g-3">
            <?= field('last_name', 'Nom', $inv['last_name'], ['required' => true, 'col' => 'col-md-4']) ?>
            <?= field('first_name', 'Prénom', $inv['first_name'], ['required' => true, 'col' => 'col-md-4']) ?>
            <?= field('phone', 'Téléphone', $inv['phone'], ['type' => 'tel', 'col' => 'col-md-4']) ?>
            <?= field('organization', 'Organisation', $inv['organization'], ['col' => 'col-md-12']) ?>
            <?= field('id_type', 'Type de pièce d\'identité', null, ['type' => 'select', 'col' => 'col-md-4', 'options' => options(ID_TYPES, $inv['id_type'])]) ?>
            <?= field('id_number', 'Référence de la pièce', $inv['id_number'], ['col' => 'col-md-4']) ?>
            <?= field('without_id', 'Sans pièce d\'identité', $inv['without_id'], ['type' => 'checkbox', 'col' => 'col-md-4']) ?>
            <div class="col-12" data-show-when="without_id=1"><div class="alert alert-warning small mb-2">Enregistrement exceptionnel : l'entrée nécessitera la validation du Responsable Sécurité.</div>
              <?= field('without_id_justification', 'Justification', $inv['without_id_justification'], ['col' => '']) ?></div>
            <?= field('transport_mode', 'Moyen de déplacement', null, ['type' => 'select', 'col' => 'col-md-4', 'options' => label_options('transport_mode', 'pieton', false)]) ?>
            <div class="col-md-4" data-show-when="transport_mode=vehicule,moto"><?= field('vehicle_plate', 'Immatriculation', null, ['col' => '']) ?></div>
          </div>
          <?php echo card('<i class="bi bi-person"></i> Identité du visiteur', (string) ob_get_clean()); ?>
        </div>
        <div class="col-lg-4">
          <?php if (can('identification.capture')): ?>
            <?= card('<i class="bi bi-camera"></i> Photographie (selon protocole)', ($inv['current_photo_id'] ? '<div class="text-center mb-2">' . photo_tag((int) $inv['current_photo_id'], 'avatar-lg') . '<div class="small text-muted">Photo actuelle</div></div>' : '') . camera_widget(false)) ?>
          <?php endif; ?>
          <button class="btn btn-success btn-lg w-100"><i class="bi bi-check2-circle"></i> Confirmer l'arrivée</button>
          <p class="small text-muted mt-2">La visite est créée « acceptée », <?= e($inv['host_name']) ?> est prévenu(e)<?= $channelsOn ? ' par message' : '' ?>. Vous passerez ensuite à l'enregistrement de l'entrée (badge).</p>
        </div>
      </div>
    </form>
    <?php
    return;
}

// =====================================================================
// Nouveau pré-enregistrement
// =====================================================================
if ($action === 'new') {
    require_perm('invitations.create');
    $pre = null;
    if ($vid = input_int('visitor_id')) {
        $pre = one('SELECT v.* FROM visitors v WHERE v.id = ? AND (' . visitor_scope_sql('v') . ' OR EXISTS (SELECT 1 FROM invitations ix WHERE ix.visitor_id = v.id AND (ix.host_user_id = ? OR ix.created_by = ?)))', [$vid, $uid, $uid]);
    }
    $vq = input('visitor_q');
    $found = $vq ? all("SELECT v.id, v.first_name, v.last_name, v.organization, v.phone FROM visitors v
                        WHERE (CONCAT(v.last_name, ' ', v.first_name) LIKE ? OR CONCAT(v.first_name, ' ', v.last_name) LIKE ? OR v.phone LIKE ?)
                          AND (" . visitor_scope_sql('v') . " OR EXISTS (SELECT 1 FROM invitations ix WHERE ix.visitor_id = v.id AND (ix.host_user_id = ? OR ix.created_by = ?)))
                        ORDER BY v.last_name LIMIT 15", ["%$vq%", "%$vq%", "%$vq%", $uid, $uid]) : [];
    echo page_header('Pré-enregistrer un visiteur', btn_link(url('invitations'), 'Retour', 'arrow-left', 'btn-light'));
    ?>
    <div class="card shadow-sm mb-3"><div class="card-body">
      <form class="row g-2 align-items-end" method="get" action="index.php">
        <input type="hidden" name="page" value="invitations"><input type="hidden" name="action" value="new">
        <div class="col-md-8"><label class="form-label">Visiteur déjà venu ?</label><input class="form-control" name="visitor_q" value="<?= e($vq) ?>" placeholder="Nom ou téléphone"></div>
        <div class="col-md-4"><button class="btn btn-outline-primary w-100"><i class="bi bi-search"></i> Rechercher</button></div>
      </form>
      <?php if ($vq): ?><div class="list-group mt-2">
        <?php foreach ($found as $f): ?><a class="list-group-item list-group-item-action" href="<?= e(url('invitations', ['action' => 'new', 'visitor_id' => $f['id']])) ?>"><strong><?= e(person_name($f)) ?></strong> <small class="text-muted"><?= e($f['organization']) ?> · <?= e($f['phone']) ?></small></a><?php endforeach; ?>
        <?php if (!$found): ?><div class="text-muted small p-2">Aucun visiteur trouvé : remplissez le formulaire ci-dessous.</div><?php endif; ?>
      </div><?php endif; ?>
    </div></div>
    <form method="post" action="<?= e(url('invitations', ['action' => 'save'])) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="visitor_id" value="<?= e($pre['id'] ?? '') ?>">
      <div class="row g-3">
        <div class="col-lg-7">
          <?php ob_start(); ?>
          <div class="row g-3">
            <?= field('last_name', 'Nom', $pre['last_name'] ?? null, ['required' => true, 'col' => 'col-md-6']) ?>
            <?= field('first_name', 'Prénom', $pre['first_name'] ?? null, ['required' => true, 'col' => 'col-md-6']) ?>
            <?= field('phone', 'Téléphone (pour l\'envoi du QR code)', $pre['phone'] ?? null, ['type' => 'tel', 'col' => 'col-md-6', 'attrs' => ['placeholder' => '6 99 00 00 00']]) ?>
            <?= field('email', 'E-mail', $pre['email'] ?? null, ['type' => 'email', 'col' => 'col-md-6']) ?>
            <?= field('organization', 'Organisation', $pre['organization'] ?? null, ['col' => 'col-12']) ?>
            <?= field('id_type', 'Type de pièce (si connu)', null, ['type' => 'select', 'col' => 'col-md-6', 'options' => options(ID_TYPES, $pre['id_type'] ?? old('id_type'))]) ?>
            <?= field('id_number', 'Référence de la pièce (si connue)', $pre['id_number'] ?? null, ['col' => 'col-md-6']) ?>
          </div>
          <?php echo card('<i class="bi bi-person"></i> Visiteur', (string) ob_get_clean()); ?>
          <?php ob_start(); ?>
          <div class="row g-3">
            <?= field('host_user_id', 'Personne visitée', null, ['type' => 'select', 'required' => true, 'col' => 'col-md-6', 'options' => user_options(old('host_user_id', $uid))]) ?>
            <?= field('department_id', 'Service', null, ['type' => 'select', 'col' => 'col-md-6', 'options' => dept_options(old('department_id')), 'help' => 'Vide = le service de la personne visitée.']) ?>
            <?= field('motif', 'Motif', null, ['type' => 'select', 'required' => true, 'col' => 'col-md-6', 'options' => label_options('spontaneous_motif', old('motif', 'rencontre_professionnelle'))]) ?>
            <div class="col-md-6" data-show-when="motif=autre"><?= field('motif_details', 'Précisez le motif', null, ['col' => '']) ?></div>
            <?= field('expected_date', 'Date de la visite', old('expected_date', date('Y-m-d')), ['type' => 'date', 'required' => true, 'col' => 'col-md-4', 'attrs' => ['min' => date('Y-m-d')]]) ?>
            <?= field('expected_time', 'Heure prévue', null, ['type' => 'time', 'col' => 'col-md-4']) ?>
            <?= field('valid_to', 'Valable jusqu\'au', null, ['type' => 'date', 'col' => 'col-md-4', 'attrs' => ['min' => date('Y-m-d')], 'help' => 'Vide = le jour de la visite seulement.']) ?>
            <?= field('visitor_message', 'Message au visiteur (facultatif)', null, ['col' => 'col-12', 'attrs' => ['maxlength' => 255, 'placeholder' => 'Ex. : parking visiteurs à droite de l\'entrée principale']]) ?>
          </div>
          <?php echo card('<i class="bi bi-calendar-event"></i> Visite', (string) ob_get_clean()); ?>
        </div>
        <div class="col-lg-5">
          <?php ob_start(); ?>
          <?php if ($channelsOn): ?>
            <p class="small">Le visiteur reçoit son code d'accès et le lien vers son QR code :</p>
            <?php foreach ($channelsOn as $ch => $lbl): ?>
              <div class="form-check"><input class="form-check-input" type="checkbox" name="channels[]" value="<?= e($ch) ?>" id="ch_<?= e($ch) ?>" <?= $ch === 'sms' ? 'checked' : '' ?>><label class="form-check-label" for="ch_<?= e($ch) ?>">Par <?= e($lbl) ?></label></div>
            <?php endforeach; ?>
          <?php else: ?>
            <p class="small text-muted mb-0">L'envoi automatique par SMS / WhatsApp n'est pas configuré. Après l'enregistrement, vous pourrez copier le lien, l'envoyer par WhatsApp depuis ce poste ou l'imprimer.</p>
          <?php endif; ?>
          <?php echo card('<i class="bi bi-send"></i> Envoi de l\'invitation', (string) ob_get_clean()); ?>
          <div class="alert alert-light border small"><i class="bi bi-shield-check"></i> À l'accueil, l'agent scanne le QR code : la visite est déjà acceptée, mais la pièce d'identité, la photo (selon protocole) et le badge restent contrôlés.</div>
          <button class="btn btn-neo btn-lg w-100"><i class="bi bi-qr-code"></i> Pré-enregistrer</button>
        </div>
      </div>
    </form>
    <?php
    return;
}

// =====================================================================
// Fiche d'une invitation
// =====================================================================
if ($action === 'view') {
    $inv = $load((int) $id);
    $manage = invitation_can_manage($inv);
    $pageScripts = ['Assets/vendor/qrcode/qrcode.js', 'Assets/js/invitations.js'];
    $link = abs_url('invitation', ['t' => $inv['access_token']]);
    $active = in_array($inv['status'], ['prevue', 'arrivee'], true) && $inv['valid_to'] >= date('Y-m-d');
    $acts = '';
    if ($active && can('spontaneous.create')) {
        $acts .= btn_link(url('invitations', ['action' => 'checkin', 'id' => $inv['id']]), 'Enregistrer l\'arrivée', 'box-arrow-in-right', 'btn-success');
    }
    echo page_header('Invitation ' . $inv['reference'], btn_link(url('invitations'), 'Retour', 'arrow-left', 'btn-light') . $acts,
        e(person_name($inv)) . ' ' . status_badge('invitation_status', $inv['status']));
    echo '<div class="row g-3"><div class="col-lg-5">';
    $qr = '<div class="text-center">' . ($active ? '<div class="qr-box qr-box-sm mx-auto" data-qr="' . e($inv['code']) . '"></div>' : '')
        . '<div class="invitation-code mt-2">' . e(invitation_code_display($inv['code'])) . '</div><div class="small text-muted mb-3">Code d\'accès à présenter à l\'accueil</div></div>';
    if ($active && $manage) {
        $msg = invitation_message($inv);
        $wa = whatsapp_link($inv['phone'], $msg);
        $qr .= '<label class="form-label small mb-1" for="inv-link">Lien personnel du visiteur (page du QR code)</label>'
            . '<div class="input-group input-group-sm mb-2"><input class="form-control" id="inv-link" value="' . e($link) . '" readonly>'
            . '<button type="button" class="btn btn-outline-secondary" data-copy="#inv-link"><i class="bi bi-clipboard"></i> Copier</button></div>'
            . '<textarea class="d-none" id="inv-msg">' . e($msg) . '</textarea>'
            . '<div class="d-flex flex-wrap gap-2">'
            . '<a class="btn btn-sm btn-outline-secondary" href="' . e($link) . '" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right"></i> Ouvrir / imprimer</a>'
            . '<button type="button" class="btn btn-sm btn-outline-secondary" data-copy="#inv-msg"><i class="bi bi-chat-text"></i> Copier le message</button>'
            . ($wa ? '<a class="btn btn-sm btn-outline-success" href="' . e($wa) . '" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i> WhatsApp (depuis ce poste)</a>' : '')
            . '</div>';
        if ($channelsOn) {
            $qr .= '<form method="post" class="mt-3 d-flex flex-wrap gap-2 align-items-center" action="' . e(url('invitations', ['action' => 'resend', 'id' => $inv['id']])) . '">' . csrf_field()
                . '<span class="small">Renvoyer par :</span>';
            foreach ($channelsOn as $ch => $lbl) {
                $qr .= '<div class="form-check form-check-inline mb-0"><input class="form-check-input" type="checkbox" name="channels[]" value="' . e($ch) . '" id="rs_' . e($ch) . '"' . ($ch === 'sms' ? ' checked' : '') . '><label class="form-check-label small" for="rs_' . e($ch) . '">' . e($lbl) . '</label></div>';
            }
            $qr .= '<button class="btn btn-sm btn-neo"><i class="bi bi-send"></i> Envoyer</button></form>';
        }
    }
    echo card('<i class="bi bi-qr-code"></i> Code d\'accès', $qr);
    if ($manage && $inv['status'] === 'prevue') {
        echo card('<i class="bi bi-x-circle"></i> Annuler l\'invitation', '<form method="post" action="' . e(url('invitations', ['action' => 'cancel', 'id' => $inv['id']])) . '" data-confirm="Annuler cette invitation ? Le code ne sera plus accepté.">' . csrf_field()
            . '<input class="form-control form-control-sm mb-2" name="reason" required maxlength="255" placeholder="Motif de l\'annulation">'
            . ($inv['sent_channels'] ? '<div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="tell_visitor" value="1" id="tv" checked><label class="form-check-label small" for="tv">Prévenir le visiteur par message</label></div>' : '')
            . '<button class="btn btn-sm btn-outline-danger">Annuler l\'invitation</button></form>');
    }
    echo '</div><div class="col-lg-7">';
    echo card('<i class="bi bi-person"></i> Visiteur', kv([
        'Nom' => (can('identification.view', 'identification.capture', 'movements.view', 'spontaneous.view') ? '<a href="' . e(url('visitors', ['action' => 'view', 'id' => $inv['visitor_id']])) . '">' . e(person_name($inv)) . '</a>' : e(person_name($inv))),
        'Organisation' => e($inv['organization']), 'Téléphone' => e($inv['phone']), 'E-mail' => e($inv['email']),
        'Pièce d\'identité' => $inv['id_number'] ? e((ID_TYPES[$inv['id_type']] ?? $inv['id_type']) . ' n° ' . $inv['id_number']) : '',
    ]));
    echo card('<i class="bi bi-calendar-event"></i> Visite', kv([
        'Personne visitée' => e($inv['host_name']), 'Service' => e($inv['department_name']),
        'Motif' => e(label('spontaneous_motif', $inv['motif'])) . ($inv['motif_details'] ? ' : ' . e($inv['motif_details']) : ''),
        'Date' => e(date('d/m/Y', strtotime($inv['expected_date']))) . ($inv['expected_time'] ? ' à ' . e(substr($inv['expected_time'], 0, 5)) : ''),
        'Valable jusqu\'au' => e(date('d/m/Y', strtotime($inv['valid_to']))),
        'Message au visiteur' => e($inv['visitor_message']),
        'Pré-enregistré par' => e($inv['created_by_name']) . ' le ' . fmt_dt($inv['created_at']),
        'Envoyé' => $inv['sent_at'] ? fmt_dt($inv['sent_at']) . ' (' . e(implode(', ', array_map(fn ($c) => MSG_CHANNELS[$c] ?? $c, explode(',', (string) $inv['sent_channels'])))) . ')' : '',
        'Arrivée' => $inv['arrived_at'] ? fmt_dt($inv['arrived_at']) . ' – accueil : ' . e($inv['checked_in_by_name']) . ($inv['checkin_count'] > 1 ? ' (' . (int) $inv['checkin_count'] . ' passages)' : '')
            . ($inv['spontaneous_visit_id'] && can('spontaneous.view') ? ' – <a href="' . e(url('spontaneous', ['action' => 'view', 'id' => $inv['spontaneous_visit_id']])) . '">visite</a>' : '') : '',
        'Annulation' => $inv['cancelled_at'] ? fmt_dt($inv['cancelled_at']) . ' par ' . e($inv['cancelled_by_name']) . ' : ' . e($inv['cancel_reason']) : '',
    ]));
    $msgs = all("SELECT * FROM message_outbox WHERE related_type = 'invitation' AND related_id = ? ORDER BY id DESC", [$inv['id']]);
    if ($msgs) {
        $h = '<table class="table table-sm small mb-0"><tbody>';
        foreach ($msgs as $m) {
            $h .= '<tr><td>' . fmt_dt($m['created_at']) . '</td><td>' . e(MSG_CHANNELS[$m['channel']] ?? $m['channel']) . '</td><td>' . e($m['recipient']) . '</td><td>' . status_badge('message_status', $m['status'])
                . ($m['last_error'] ? '<div class="text-danger">' . e($m['last_error']) . '</div>' : '') . '</td></tr>';
        }
        echo card('<i class="bi bi-chat-dots"></i> Messages', $h . '</tbody></table>');
    }
    echo '</div></div>';
    return;
}

// =====================================================================
// Listes
// =====================================================================
[$scope, $sp] = invitation_scope_sql('i');
$where = [$scope];
$params = $sp;
if ($action === 'upcoming') {
    $where[] = "i.status = 'prevue' AND i.expected_date > CURDATE()";
    $order = 'i.expected_date, i.expected_time';
} elseif ($action === 'history') {
    period_filter('i.created_at', $where, $params, date('Y-m-d', strtotime('-30 days')));
    if (($st = input('status')) && isset(LABELS['invitation_status'][$st])) {
        $where[] = 'i.status = ?';
        $params[] = $st;
    }
    if ($q = input('q')) {
        $where[] = "(CONCAT(v.last_name, ' ', v.first_name) LIKE ? OR CONCAT(v.first_name, ' ', v.last_name) LIKE ? OR v.organization LIKE ? OR i.reference = ?)";
        array_push($params, "%$q%", "%$q%", "%$q%", strtoupper($q));
    }
    $order = 'i.id DESC';
} else {
    $action = 'list';
    $where[] = "i.status IN ('prevue','arrivee') AND CURDATE() BETWEEN i.expected_date AND i.valid_to";
    $order = "i.status = 'arrivee', i.expected_time IS NULL, i.expected_time";
}
$rows = all('SELECT i.*, v.first_name, v.last_name, v.organization, h.full_name host, d.name dept FROM invitations i JOIN visitors v ON v.id = i.visitor_id
             JOIN users h ON h.id = i.host_user_id JOIN departments d ON d.id = i.department_id' . where_sql($where) . " ORDER BY $order LIMIT 1000", $params);
echo page_header('Visiteurs attendus', $headActions(), 'Pré-enregistrement avec code d\'accès et QR code');
echo $tabs($action);
if ($action === 'history') {
    echo filter_bar([ffield('q', 'Recherche'), ffield('date_from', 'Créées du', 'date'), ffield('date_to', 'au', 'date'),
        ffield('status', 'Statut', 'select', label_options('invitation_status', input('status')))], 'invitations', ['action' => 'history']);
}
$h = '<table class="table table-hover align-middle datatable"><thead><tr><th>Date</th><th>Visiteur</th><th>Personne visitée</th><th>Motif</th><th>Statut</th><th>Réf.</th></tr></thead><tbody>';
foreach ($rows as $r) {
    $h .= '<tr><td data-order="' . e($r['expected_date'] . ' ' . $r['expected_time']) . '">' . e(date('d/m/Y', strtotime($r['expected_date']))) . ($r['expected_time'] ? ' <strong>' . e(substr($r['expected_time'], 0, 5)) . '</strong>' : '')
        . ($r['valid_to'] !== $r['expected_date'] ? '<div class="small text-muted">→ ' . e(date('d/m', strtotime($r['valid_to']))) . '</div>' : '') . '</td>'
        . '<td><a href="' . e(url('invitations', ['action' => 'view', 'id' => $r['id']])) . '"><strong>' . e(person_name($r)) . '</strong></a><div class="small text-muted">' . e($r['organization']) . '</div></td>'
        . '<td>' . e($r['host']) . '<div class="small text-muted">' . e($r['dept']) . '</div></td><td class="small">' . e(label('spontaneous_motif', $r['motif'])) . '</td>'
        . '<td>' . status_badge('invitation_status', $r['status']) . '</td><td class="small">' . e($r['reference']) . '</td></tr>';
}
echo card(['list' => 'Attendus aujourd\'hui', 'upcoming' => 'Visites à venir', 'history' => 'Historique'][$action] . ' (' . count($rows) . ')',
    $rows ? $h . '</tbody></table>' : empty_state($action === 'list' ? 'Aucun visiteur pré-enregistré pour aujourd\'hui.' : 'Aucune invitation.', 'calendar'));
