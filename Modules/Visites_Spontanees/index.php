<?php
declare(strict_types=1);

/** MODULE 3 – Visites spontanées (8) */

$uid = user_id();
$id = input_int('id');

if (is_post()) {
    switch ($action) {
        case 'save':
            require_perm('spontaneous.create');
            // Fiche visiteur, visite et photo : tout ou rien (aucune visite enregistrée à moitié en cas d'erreur)
            $svId = tx(function () use ($uid) {
                $visitorId = input_int('visitor_id');
                $visitorId = visitor_save([
                    'first_name' => input('first_name'), 'last_name' => input('last_name'), 'organization' => input('organization'),
                    'phone' => input('phone'), 'id_type' => input('id_type'), 'id_number' => input('id_number'),
                    'without_id' => input('without_id'), 'without_id_justification' => input('without_id_justification'),
                ], $uid, $visitorId);
                $svId = spontaneous_create($visitorId, [
                    'motif' => input('motif'), 'motif_details' => input('motif_details'), 'department_id' => input_int('department_id'),
                    'person_sought' => input('person_sought'), 'transport_mode' => input('transport_mode', 'pieton'), 'vehicle_plate' => input('vehicle_plate'),
                    'mail' => [
                        'nature' => input('mail_nature'), 'recipient' => input('mail_recipient'), 'mail_reference' => input('mail_reference'),
                        'subject' => input('mail_subject'), 'attachments_count' => input_int('mail_attachments'), 'deposit_confirmed' => input('mail_confirmed'),
                    ],
                ], $uid);
                if ($photo = input('photo_data')) {
                    identification_save_photo('visitor', $visitorId, $photo, $uid);
                }
                return $svId;
            });
            $nMsg = messaging_ready() ? (int) val("SELECT COUNT(*) FROM message_outbox WHERE related_type = 'spontaneous_visit' AND related_id = ? AND status <> 'ignore'", [$svId]) : 0;
            flash('success', 'Visite enregistrée. Le service sollicité a été notifié' . ($nMsg ? ' dans l\'application et par ' . $nMsg . ' message(s) sur téléphone.' : '.'));
            redirect('spontaneous', ['action' => 'view', 'id' => $svId]);

        case 'decide':
            require_perm('spontaneous.decide');
            spontaneous_decide($id, input('decision') === 'accept', input('comment'), $uid);
            flash('success', 'Décision enregistrée. L\'agent de sécurité est informé.');
            redirect('spontaneous', ['action' => 'view', 'id' => $id]);

        case 'close':
            require_perm('spontaneous.create');
            spontaneous_close_without_access($id, $uid, input('comment'));
            flash('success', 'Visite clôturée sans accès aux bâtiments. L\'historique est conservé.');
            redirect('spontaneous', ['action' => 'view', 'id' => $id]);

        case 'mail_confirm':
            require_perm('spontaneous.create');
            q('UPDATE mail_deposits SET deposit_confirmed = 1, received_by = ?, received_at = NOW() WHERE spontaneous_visit_id = ? AND deposit_confirmed = 0', [$uid, $id]);
            audit('confirmation_depot_courrier', 'Visites spontanées', 'spontaneous_visit', $id);
            flash('success', 'Dépôt du courrier confirmé.');
            redirect('spontaneous', ['action' => 'view', 'id' => $id]);

        case 'refuse':
            require_perm('movements.refuse');
            $s = spontaneous_get($id);
            record_refusal(['visitor_id' => $s['visitor_id'], 'full_name' => person_name($s), 'reason' => input('reason'),
                'context' => 'Visite spontanée ' . $s['reference'], 'observations' => input('observations'), 'spontaneous_visit_id' => $id], $uid);
            flash('success', 'Refus d\'accès enregistré.');
            redirect('spontaneous', ['action' => 'view', 'id' => $id]);
    }
    abort(404);
}

if ($action === 'new') {
    require_perm('spontaneous.create');
    $pre = ($vid = input_int('visitor_id')) ? visitor_get($vid) : null;
    $vq = input('visitor_q');
    $found = $vq ? all("SELECT id, first_name, last_name, organization, phone, id_number FROM visitors
                        WHERE CONCAT(last_name, ' ', first_name) LIKE ? OR CONCAT(first_name, ' ', last_name) LIKE ? OR phone LIKE ? OR id_number LIKE ? ORDER BY last_name LIMIT 20",
        ["%$vq%", "%$vq%", "%$vq%", "%$vq%"]) : [];
    echo page_header('Nouvelle visite spontanée', btn_link(url('spontaneous'), 'Retour', 'arrow-left', 'btn-light'));
    ?>
    <div class="card shadow-sm mb-3"><div class="card-body">
      <form class="row g-2 align-items-end" method="get" action="index.php">
        <input type="hidden" name="page" value="spontaneous"><input type="hidden" name="action" value="new">
        <div class="col-md-8"><label class="form-label">Visiteur déjà enregistré ?</label><input class="form-control" name="visitor_q" value="<?= e($vq) ?>" placeholder="Nom, téléphone ou numéro de pièce"></div>
        <div class="col-md-4"><button class="btn btn-outline-primary w-100"><i class="bi bi-search"></i> Rechercher</button></div>
      </form>
      <?php if ($vq): ?>
        <div class="list-group mt-2">
        <?php foreach ($found as $f): ?>
          <a class="list-group-item list-group-item-action" href="<?= e(url('spontaneous', ['action' => 'new', 'visitor_id' => $f['id']])) ?>"><strong><?= e(person_name($f)) ?></strong> <small class="text-muted"><?= e($f['organization']) ?> · <?= e($f['phone']) ?> · <?= e($f['id_number']) ?></small></a>
        <?php endforeach; ?>
        <?php if (!$found): ?><div class="text-muted small p-2">Aucun visiteur trouvé : remplissez le formulaire ci-dessous.</div><?php endif; ?>
        </div>
      <?php endif; ?>
    </div></div>

    <form method="post" action="<?= e(url('spontaneous', ['action' => 'save'])) ?>" id="photo-form">
      <?= csrf_field() ?>
      <input type="hidden" name="visitor_id" value="<?= e($pre['id'] ?? '') ?>">
      <input type="hidden" name="photo_data" id="photo_data">
      <div class="row g-3">
        <div class="col-lg-8">
          <?php ob_start(); ?>
          <div class="row g-3">
            <?= field('last_name', 'Nom', $pre['last_name'] ?? null, ['required' => true, 'col' => 'col-md-4']) ?>
            <?= field('first_name', 'Prénom', $pre['first_name'] ?? null, ['required' => true, 'col' => 'col-md-4']) ?>
            <?= field('phone', 'Téléphone', $pre['phone'] ?? null, ['type' => 'tel', 'col' => 'col-md-4']) ?>
            <?= field('organization', 'Organisation', $pre['organization'] ?? null, ['col' => 'col-md-12']) ?>
            <?= field('id_type', 'Type de pièce d\'identité', null, ['type' => 'select', 'col' => 'col-md-4', 'options' => options(ID_TYPES, $pre['id_type'] ?? old('id_type'))]) ?>
            <?= field('id_number', 'Référence de la pièce', $pre['id_number'] ?? null, ['col' => 'col-md-4']) ?>
            <?= field('without_id', 'Sans pièce d\'identité', $pre['without_id'] ?? null, ['type' => 'checkbox', 'col' => 'col-md-4']) ?>
            <div class="col-12" data-show-when="without_id=1"><div class="alert alert-warning small mb-2">Enregistrement exceptionnel : l'entrée nécessitera la validation du Responsable Sécurité, avec un niveau d'accès adapté.</div>
              <?= field('without_id_justification', 'Justification', $pre['without_id_justification'] ?? null, ['col' => '']) ?></div>
          </div>
          <?php echo card('<i class="bi bi-person"></i> Identité du visiteur', (string) ob_get_clean()); ?>

          <?php ob_start(); ?>
          <div class="row g-3">
            <?= field('motif', 'Motif de la visite', null, ['type' => 'select', 'required' => true, 'col' => 'col-md-6', 'options' => label_options('spontaneous_motif', old('motif'))]) ?>
            <?= field('department_id', 'Service sollicité', null, ['type' => 'select', 'required' => true, 'col' => 'col-md-6', 'options' => dept_options(old('department_id'))]) ?>
            <div class="col-12" data-show-when="motif=autre"><?= field('motif_details', 'Précisez le motif', null, ['col' => '']) ?></div>
            <?= field('person_sought', 'Personne recherchée', null, ['col' => 'col-md-6']) ?>
            <?= field('transport_mode', 'Moyen de déplacement', null, ['type' => 'select', 'col' => 'col-md-3', 'options' => label_options('transport_mode', old('transport_mode', 'pieton'), false)]) ?>
            <div class="col-md-3" data-show-when="transport_mode=vehicule,moto"><?= field('vehicle_plate', 'Immatriculation', null, ['col' => '']) ?></div>
          </div>
          <div class="mt-3 border-top pt-3" data-show-when="motif=depot_courrier,suivi_courrier,depot_facture">
            <h6><i class="bi bi-envelope"></i> Courrier <small class="text-muted">(ne remplace pas l'enregistrement dans NEO COURRIER)</small></h6>
            <div class="row g-2">
              <?= field('mail_nature', 'Nature du courrier', null, ['col' => 'col-md-4', 'attrs' => ['placeholder' => 'Lettre, facture, pli, colis…']]) ?>
              <?= field('mail_recipient', 'Destinataire', null, ['col' => 'col-md-4']) ?>
              <?= field('mail_reference', 'Référence du courrier', null, ['col' => 'col-md-4']) ?>
              <?= field('mail_subject', 'Objet', null, ['col' => 'col-md-8']) ?>
              <?= field('mail_attachments', 'Nombre de pièces jointes', '0', ['type' => 'number', 'col' => 'col-md-2', 'attrs' => ['min' => 0]]) ?>
              <?= field('mail_confirmed', 'Dépôt confirmé', null, ['type' => 'checkbox', 'col' => 'col-md-2']) ?>
            </div>
          </div>
          <?php echo card('<i class="bi bi-signpost"></i> Motif et destination', (string) ob_get_clean()); ?>
        </div>
        <div class="col-lg-4">
          <?php if (can('identification.capture')): ?>
          <?= card('<i class="bi bi-camera"></i> Photographie (selon protocole)', camera_widget(false)) ?>
          <?php endif; ?>
          <div class="alert alert-light border small"><i class="bi bi-info-circle"></i> <?= e(setting('privacy_notice')) ?></div>
          <button class="btn btn-neo btn-lg w-100"><i class="bi bi-send"></i> Enregistrer et notifier le service</button>
        </div>
      </div>
    </form>
    <?php
    $pageScripts = ['Assets/js/camera.js'];
    return;
}

if ($action === 'view') {
    $s = spontaneous_get($id);
    $mail = one('SELECT m.*, u.full_name received_name FROM mail_deposits m LEFT JOIN users u ON u.id = m.received_by WHERE m.spontaneous_visit_id = ?', [$id]);
    $mv = all('SELECT * FROM visitor_movements WHERE spontaneous_visit_id = ? ORDER BY entry_at', [$id]);
    $myDept = (int) (current_user()['department_id'] ?? 0);
    $link = fn ($a) => url('spontaneous', ['action' => $a, 'id' => $id]);
    $actions = btn_link(url('spontaneous'), 'Liste', 'arrow-left', 'btn-light');
    if ($s['status'] === 'acceptee' && can('movements.entry')) {
        $actions .= btn_link(url('movements', ['action' => 'entry', 'visitor_id' => $s['visitor_id'], 'spontaneous_visit_id' => $id]), 'Enregistrer l\'entrée', 'box-arrow-in-right', 'btn-success');
    }
    echo page_header('Visite ' . $s['reference'], $actions, status_badge('spontaneous_status', $s['status']));
    ?>
    <div class="row g-3">
      <div class="col-lg-6">
        <div class="card shadow-sm mb-3"><div class="card-body d-flex gap-3">
          <?= photo_tag($s['current_photo_id'] ? (int) $s['current_photo_id'] : null, 'avatar-lg') ?>
          <div class="flex-fill"><h5 class="mb-1"><?= e(person_name($s)) ?></h5><div class="text-muted"><?= e($s['organization']) ?></div><div><?= e($s['phone']) ?></div>
            <?php if ($s['without_id']): ?><span class="badge <?= $s['without_id_validated_at'] ? 'bg-success' : 'bg-danger' ?>">Sans pièce d'identité <?= $s['without_id_validated_at'] ? '– validé' : '– validation requise' ?></span><?php endif; ?>
            <div class="mt-2 d-flex gap-3">
              <a class="small" href="<?= e(url('visitors', ['action' => 'view', 'id' => $s['visitor_id']])) ?>"><i class="bi bi-person-vcard"></i> Fiche visiteur</a>
              <?php if (can('identification.capture', 'identification.view')): ?><a class="small" href="<?= e(url('identification', ['action' => 'capture', 'type' => 'visitor', 'id' => $s['visitor_id']])) ?>"><i class="bi bi-camera"></i> Photographie</a><?php endif; ?>
            </div>
          </div>
        </div></div>
        <?= card('Visite', kv([
            'Motif' => e(label('spontaneous_motif', $s['motif'])) . ($s['motif_details'] ? ' – ' . e($s['motif_details']) : ''),
            'Service sollicité' => e($s['department_name']),
            'Personne recherchée' => e($s['person_sought']),
            'Arrivée' => fmt_dt($s['arrival_at']),
            'Déplacement' => e(label('transport_mode', $s['transport_mode'])) . ($s['vehicle_plate'] ? ' – ' . e($s['vehicle_plate']) : ''),
            'Enregistrée par' => e($s['registered_by_name']),
            'Décision du service' => $s['host_decision_at'] ? e($s['host_name']) . ' – ' . fmt_dt($s['host_decision_at']) . ($s['host_comment'] ? '<br>' . e($s['host_comment']) : '') : null,
        ])) ?>
        <?php if ($mail): ?>
          <?= card('<i class="bi bi-envelope"></i> Dépôt de courrier', kv([
              'Nature' => e($mail['nature']), 'Destinataire' => e($mail['recipient']), 'Référence' => e($mail['mail_reference']),
              'Objet' => e($mail['subject']), 'Pièces jointes' => (int) $mail['attachments_count'],
              'Dépôt' => $mail['deposit_confirmed'] ? '<span class="text-success">Confirmé</span> par ' . e($mail['received_name']) . ' le ' . fmt_dt($mail['received_at']) : '<span class="text-warning">Non confirmé</span>',
          ]), (!$mail['deposit_confirmed'] && can('spontaneous.create')) ? post_button($link('mail_confirm'), 'Confirmer le dépôt', [], 'btn-sm btn-success') : '') ?>
        <?php endif; ?>
      </div>
      <div class="col-lg-6">
        <?php if ($s['status'] === 'en_attente' && can('spontaneous.decide') && ($myDept === (int) $s['department_id'] || can('visits.decide', 'admin.users'))): ?>
          <?= card('<i class="bi bi-question-circle text-warning"></i> Acceptez-vous de recevoir ce visiteur ?',
              '<form method="post" action="' . e($link('decide')) . '">' . csrf_field()
              . '<textarea class="form-control mb-2" name="comment" rows="2" placeholder="Commentaire (obligatoire en cas de refus)"></textarea>'
              . '<button class="btn btn-success me-2" name="decision" value="accept"><i class="bi bi-check-lg"></i> Accepter</button>'
              . '<button class="btn btn-danger" name="decision" value="refuse"><i class="bi bi-x-lg"></i> Refuser</button></form>') ?>
        <?php elseif ($s['status'] === 'en_attente'): ?>
          <div class="alert alert-warning"><i class="bi bi-hourglass-split"></i> En attente de la réponse du service <?= e($s['department_name']) ?>. L'entrée n'est pas autorisée tant que le service n'a pas accepté.</div>
        <?php endif; ?>
        <?php
        // Alertes téléphone : qui a été prévenu, et contact direct si la réponse tarde
        if (messaging_ready() && can('spontaneous.create', 'spontaneous.decide')) {
            $sms = all("SELECT m.channel, m.status, m.last_error, m.created_at, m.sent_at, u.full_name FROM message_outbox m LEFT JOIN users u ON u.id = m.user_id
                        WHERE m.related_type = 'spontaneous_visit' AND m.related_id = ? ORDER BY m.id", [$id]);
            $h = '';
            foreach ($sms as $m) {
                $h .= '<li class="list-group-item small d-flex gap-2"><i class="bi bi-' . ($m['channel'] === 'whatsapp' ? 'whatsapp' : 'chat-text') . '"></i><span>' . e($m['full_name']) . ' – ' . e(MSG_CHANNELS[$m['channel']] ?? $m['channel']) . '</span>'
                    . '<span class="ms-auto">' . status_badge('message_status', $m['status']) . ($m['sent_at'] ? ' <span class="text-muted">' . fmt_dt($m['sent_at'], 'H:i') . '</span>' : '') . '</span></li>';
            }
            if ($s['status'] === 'en_attente' && can('spontaneous.create')) {
                $txt = 'Bonjour, ' . person_name($s) . ($s['organization'] ? ' (' . $s['organization'] . ')' : '') . ' vous attend à l\'accueil – ' . label('spontaneous_motif', $s['motif']) . '. Dossier ' . $s['reference'] . '.';
                foreach (spontaneous_phone_deciders((int) $s['department_id']) as $u) {
                    $wa = whatsapp_link($u['phone'], $txt);
                    $h .= '<li class="list-group-item small d-flex flex-wrap gap-2 align-items-center"><i class="bi bi-person"></i>' . e($u['full_name'])
                        . '<span class="ms-auto d-flex gap-1"><a class="btn btn-sm btn-outline-secondary py-0" href="tel:' . e(phone_e164($u['phone'])) . '"><i class="bi bi-telephone"></i> ' . e($u['phone']) . '</a>'
                        . ($wa ? '<a class="btn btn-sm btn-outline-success py-0" href="' . e($wa) . '" target="_blank" rel="noopener"><i class="bi bi-whatsapp"></i></a>' : '') . '</span></li>';
                }
            }
            if ($h !== '') {
                echo card('<i class="bi bi-phone"></i> Service prévenu sur téléphone', '<ul class="list-group list-group-flush">' . $h . '</ul>');
            }
        }
        ?>
        <?php if (in_array($s['status'], ['en_attente', 'acceptee', 'refusee'], true) && can('spontaneous.create')): ?>
          <?= card('Traitement à l\'accueil', '<p class="small text-muted">Le visiteur a été reçu au poste de garde sans entrer dans les bâtiments (ex. dépôt de courrier) : clôturez la visite, son historique est conservé.</p>'
              . '<form method="post" action="' . e($link('close')) . '" class="d-flex gap-2 mb-3">' . csrf_field() . '<input class="form-control" name="comment" placeholder="Commentaire"><button class="btn btn-outline-secondary text-nowrap">Clôturer sans accès</button></form>'
              . (can('movements.refuse') ? '<form method="post" action="' . e($link('refuse')) . '" data-confirm="Enregistrer un refus d\'accès ?">' . csrf_field() . '<div class="input-group"><input class="form-control" name="reason" placeholder="Motif du refus d\'accès" required><button class="btn btn-outline-danger">Refuser l\'accès</button></div></form>' : '')) ?>
        <?php endif; ?>
        <?php
        $h = '';
        foreach ($mv as $m) {
            $h .= '<li class="list-group-item"><a href="' . e(url('movements', ['action' => 'view', 'id' => $m['id']])) . '">Entrée ' . fmt_dt($m['entry_at']) . '</a> → ' . ($m['exit_at'] ? 'sortie ' . fmt_dt($m['exit_at']) : '<span class="text-success">présent</span>') . ' ' . status_badge('movement_status', $m['status']) . '</li>';
        }
        echo card('Mouvements', $h ? '<ul class="list-group list-group-flush">' . $h . '</ul>' : empty_state('Aucun mouvement'));
        ?>
      </div>
    </div>
    <?php
    return;
}

// Liste
$where = [];
$params = [];
$q = trim((string) input('q', ''));
if ($q !== '') {
    /* Recherche par nom / organisation / référence : toutes dates confondues, sauf période saisie explicitement */
    $like = "%$q%";
    $where[] = "(CONCAT(v.last_name,' ',v.first_name) LIKE ? OR CONCAT(v.first_name,' ',v.last_name) LIKE ? OR v.organization LIKE ? OR s.reference LIKE ?)";
    array_push($params, $like, $like, $like, $like);
    period_filter('s.arrival_at', $where, $params);
} else {
    period_filter('s.arrival_at', $where, $params, today(), today());
}
$from = input_date('date_from') ?? ($q === '' ? today() : null);
$to = input_date('date_to') ?? ($q === '' ? today() : null);
if (($st = input('status')) && isset(LABELS['spontaneous_status'][$st])) { $where[] = 's.status = ?'; $params[] = $st; }
if (($m = input('motif')) && isset(LABELS['spontaneous_motif'][$m])) { $where[] = 's.motif = ?'; $params[] = $m; }
if ($d = input_int('department_id')) { $where[] = 's.department_id = ?'; $params[] = $d; }
$rows = all('SELECT s.*, v.first_name, v.last_name, v.organization, d.name dept FROM spontaneous_visits s JOIN visitors v ON v.id = s.visitor_id
             JOIN departments d ON d.id = s.department_id' . where_sql($where) . ' ORDER BY s.arrival_at DESC LIMIT 1000', $params);
echo page_header('Visites spontanées', can('spontaneous.create') ? btn_link(url('spontaneous', ['action' => 'new']), 'Nouvelle visite', 'person-plus') : '');
echo filter_bar([
    ffield('q', 'Visiteur, organisation ou réf.', 'text', '', 'col-sm-6 col-md-3'),
    ffield('date_from', 'Du', 'date'), ffield('date_to', 'Au', 'date'),
    ffield('status', 'Statut', 'select', label_options('spontaneous_status', input('status'))),
    ffield('motif', 'Motif', 'select', label_options('spontaneous_motif', input('motif'))),
    ffield('department_id', 'Service', 'select', dept_options(input('department_id'))),
], 'spontaneous');
$periodTxt = !$from && !$to ? 'toutes dates' : ($from === $to ? ($from === today() ? 'aujourd\'hui (' . fmt_dt($from, 'd/m/Y') . ')' : 'le ' . fmt_dt($from, 'd/m/Y')) : 'du ' . ($from ? fmt_dt($from, 'd/m/Y') : '…') . ' au ' . ($to ? fmt_dt($to, 'd/m/Y') : '…'));
echo '<div class="alert alert-light border small py-2"><i class="bi bi-calendar3"></i> Période affichée : <strong>' . e($periodTxt) . '</strong>. '
    . 'Pour retrouver une visite d\'un autre jour, modifiez les dates ou saisissez le nom du visiteur (recherche sur toutes les dates)'
    . ', ou ouvrez le <a href="' . e(url('visitors')) . '">registre des visiteurs</a>.</div>';
?>
<div class="card shadow-sm"><div class="card-body table-responsive">
<table class="table table-hover datatable" data-order='[[1,"desc"]]'>
<thead><tr><th>Réf.</th><th>Arrivée</th><th>Visiteur</th><th>Motif</th><th>Service</th><th>Statut</th></tr></thead><tbody>
<?php foreach ($rows as $r): ?>
<tr><td><a href="<?= e(url('spontaneous', ['action' => 'view', 'id' => $r['id']])) ?>"><?= e($r['reference']) ?></a></td><td data-order="<?= e($r['arrival_at']) ?>"><?= fmt_dt($r['arrival_at']) ?></td>
<td><?= e(person_name($r)) ?><div class="small text-muted"><?= e($r['organization']) ?></div></td><td><?= e(label('spontaneous_motif', $r['motif'])) ?></td><td><?= e($r['dept']) ?></td><td><?= status_badge('spontaneous_status', $r['status']) ?></td></tr>
<?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="6"><?= empty_state($q !== '' ? 'Aucune visite spontanée ne correspond à cette recherche.' : 'Aucune visite spontanée sur la période.') ?></td></tr><?php endif; ?>
</tbody></table></div></div>
