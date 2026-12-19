<?php
declare(strict_types=1);

/** MODULE 9 – Entrées et sorties (14), refus (34), sorties non enregistrées (35), sans pièce (36), registre de secours (37) */

$uid = user_id();
$id = input_int('id');

if (is_post()) {
    switch ($action) {
        case 'entry':
            require_perm('movements.entry');
            $mid = register_entry([
                'person_type' => input('person_type'), 'visitor_id' => input_int('visitor_id'), 'worker_id' => input_int('worker_id'),
                'visit_request_id' => input_int('visit_request_id'), 'spontaneous_visit_id' => input_int('spontaneous_visit_id'),
                'participant_id' => input_int('participant_id'), 'entry_point' => input('entry_point'), 'badge_id' => input_int('badge_id'),
                'vehicle_plate' => input('vehicle_plate'), 'observations' => input('observations'),
                'offline_entry_at' => input_datetime('offline_entry_at'), 'offline_reason' => input('offline_reason'),
            ], $uid);
            $_SESSION['last_entry_point'] = input('entry_point');
            flash('success', 'Entrée enregistrée. Présence actualisée.');
            redirect('movements', ['action' => 'view', 'id' => $mid]);

        case 'exit':
            require_perm('movements.exit');
            register_exit($id, ['badge_return' => input('badge_return'), 'badge_observations' => input('badge_observations'),
                'exit_point' => input('exit_point'), 'observations' => input('observations')], $uid);
            $m = movement_get($id);
            flash($m['status'] === 'anomalie_sortie' ? 'warning' : 'success', $m['status'] === 'anomalie_sortie'
                ? 'Sortie enregistrée avec anomalie de badge : un incident a été créé.' : 'Sortie enregistrée. Présence clôturée.');
            redirect('movements', ['action' => 'present']);

        case 'regularize':
            require_perm('movements.correct');
            $at = input_datetime('exit_at');
            if (!$at) {
                throw new BusinessRuleException('Heure de sortie invalide.');
            }
            regularize_exit($id, $at, (string) input('reason'), ['badge_return' => input('badge_return'), 'exit_point' => input('exit_point'),
                'create_incident' => input('create_incident')], $uid);
            flash('success', 'Sortie régularisée. L\'historique initial est conservé.');
            redirect('movements', ['action' => 'view', 'id' => $id]);

        case 'correct':
            require_perm('movements.correct');
            $field = (string) input('field');
            $value = in_array($field, ['entry_at', 'exit_at'], true) ? input_datetime('value') : input('value');
            correct_movement($id, $field, $value, (string) input('reason'), $uid);
            flash('success', 'Correction historisée.');
            redirect('movements', ['action' => 'view', 'id' => $id]);

        case 'zone_check':
            require_perm('zones.check');
            [$ok, $reason, $inc] = zone_check($id, (int) input_int('zone_id'), $uid);
            flash($ok ? 'success' : 'danger', ($ok ? 'ACCÈS AUTORISÉ – ' : 'ACCÈS REFUSÉ – anomalie enregistrée. ') . $reason);
            redirect('movements', ['action' => 'view', 'id' => $id]);

        case 'refuse':
            require_perm('movements.refuse');
            record_refusal(['visitor_id' => input_int('visitor_id'), 'worker_id' => input_int('worker_id'), 'full_name' => input('full_name'),
                'reason' => input('reason'), 'context' => input('context'), 'observations' => input('observations')], $uid);
            flash('success', 'Refus d\'accès enregistré.');
            redirect('movements', ['action' => 'refusals']);

        case 'validate_noid':
            require_perm('movements.validate_noid');
            visitor_validate_without_id((int) input_int('visitor_id'), $uid);
            flash('success', 'Enregistrement exceptionnel validé.');
            redirect('movements', ['action' => 'noid']);
    }
    abort(404);
}

/** Bloc d'identité d'une personne (mouvement). */
function person_block(array $m): string
{
    return '<div class="d-flex gap-3 align-items-center">' . photo_tag($m['photo_id'] ? (int) $m['photo_id'] : null, 'avatar-lg')
        . '<div><h5 class="mb-1">' . e(person_name($m)) . '</h5>' . status_badge('person_type', $m['person_type']) . ' ' . status_badge('movement_status', $m['status'])
        . '<div class="text-muted">' . e($m['contractor_name'] ?? $m['organization']) . '</div>'
        . '<div class="small">' . e($m['visit_reference'] ?? $m['spontaneous_reference'] ?? $m['authorization_reference'] ?? '') . '</div></div></div>';
}

// =====================================================================
// Nouvelle entrée
// =====================================================================
if ($action === 'entry') {
    require_perm('movements.entry');
    $q = input('q');
    $type = input('person_type', input_int('worker_id') ? 'travailleur' : 'visiteur');
    $visitorId = input_int('visitor_id');
    $workerId = input_int('worker_id');
    echo page_header('Nouvelle entrée', btn_link(url('movements', ['action' => 'present']), 'Personnes présentes', 'people', 'btn-light')
        . (can('spontaneous.create') && messaging_ready() ? btn_link(url('invitations', ['action' => 'scan']), 'Visiteur pré-enregistré (QR)', 'qr-code-scan', 'btn-outline-primary') : '')
        . (can('spontaneous.create') ? btn_link(url('spontaneous', ['action' => 'new']), 'Nouveau visiteur', 'person-plus', 'btn-outline-primary') : ''));
    ?>
    <div class="card shadow-sm mb-3"><div class="card-body">
      <form class="row g-2 align-items-end" method="get" action="index.php">
        <input type="hidden" name="page" value="movements"><input type="hidden" name="action" value="entry">
        <div class="col-md-9"><label class="form-label">Rechercher une personne</label>
          <input class="form-control form-control-lg" name="q" value="<?= e($q) ?>" placeholder="Nom, prénom, n° de dossier (VIS-/VSP-/AUT-), entreprise, téléphone, n° de pièce…" autofocus></div>
        <div class="col-md-3"><button class="btn btn-neo btn-lg w-100"><i class="bi bi-search"></i> Rechercher</button></div>
      </form>
    <?php
    if ($q && !$visitorId && !$workerId) {
        $like = "%$q%";
        $visitors = all("SELECT DISTINCT v.id, v.first_name, v.last_name, v.organization, v.current_photo_id FROM visitors v
                         LEFT JOIN spontaneous_visits s ON s.visitor_id = v.id
                         LEFT JOIN visit_participants p ON p.visitor_id = v.id LEFT JOIN visit_requests vr ON vr.id = p.visit_request_id
                         WHERE CONCAT(v.last_name,' ',v.first_name) LIKE ? OR CONCAT(v.first_name,' ',v.last_name) LIKE ? OR v.organization LIKE ? OR v.phone LIKE ? OR v.id_number LIKE ? OR s.reference = ? OR vr.reference = ?
                         LIMIT 20", [$like, $like, $like, $like, $like, $q, $q]);
        $workers = all("SELECT DISTINCT w.id, w.first_name, w.last_name, c.name contractor, w.current_photo_id, w.status FROM contractor_workers w JOIN contractors c ON c.id = w.contractor_id
                        LEFT JOIN contractor_authorizations a ON a.worker_id = w.id
                        WHERE CONCAT(w.last_name,' ',w.first_name) LIKE ? OR CONCAT(w.first_name,' ',w.last_name) LIKE ? OR c.name LIKE ? OR w.id_number LIKE ? OR a.reference = ? LIMIT 20",
            [$like, $like, $like, $like, $q]);
        $participants = all("SELECT p.*, vr.reference, vr.organization FROM visit_participants p JOIN visit_requests vr ON vr.id = p.visit_request_id
                             WHERE vr.status = 'autorisee' AND COALESCE(vr.postponed_to, vr.desired_date) = CURDATE() AND (p.full_name LIKE ? OR vr.reference = ? OR vr.organization LIKE ?) AND p.visitor_id IS NULL LIMIT 20",
            [$like, $q, $like]);
        echo '<div class="row g-3 mt-1"><div class="col-md-6"><h6>Visiteurs</h6><div class="list-group">';
        foreach ($visitors as $v) {
            $present = person_is_present('visiteur', (int) $v['id']);
            echo '<a class="list-group-item list-group-item-action d-flex gap-2 align-items-center" href="' . e(url('movements', ['action' => 'entry', 'visitor_id' => $v['id'], 'person_type' => 'visiteur'])) . '">'
                . photo_tag($v['current_photo_id'] ? (int) $v['current_photo_id'] : null) . '<div><strong>' . e(person_name($v)) . '</strong><div class="small text-muted">' . e($v['organization']) . '</div></div>'
                . ($present ? '<span class="badge bg-success ms-auto">Déjà présent</span>' : '') . '</a>';
        }
        foreach ($participants as $p) {
            echo '<a class="list-group-item list-group-item-action" href="' . e(url('groups', ['action' => 'view', 'id' => $p['visit_request_id']])) . '"><i class="bi bi-people"></i> <strong>' . e($p['full_name']) . '</strong> <span class="small text-muted">participant ' . e($p['reference']) . ' – ' . e($p['organization']) . '</span></a>';
        }
        if (!$visitors && !$participants) {
            echo '<div class="text-muted small">Aucun visiteur.</div>';
        }
        echo '</div></div><div class="col-md-6"><h6>Travailleurs externes</h6><div class="list-group">';
        foreach ($workers as $w) {
            echo '<a class="list-group-item list-group-item-action d-flex gap-2 align-items-center" href="' . e(url('movements', ['action' => 'entry', 'worker_id' => $w['id'], 'person_type' => 'travailleur'])) . '">'
                . photo_tag($w['current_photo_id'] ? (int) $w['current_photo_id'] : null) . '<div><strong>' . e(person_name($w)) . '</strong><div class="small text-muted">' . e($w['contractor']) . '</div></div><span class="ms-auto">' . status_badge('worker_status', $w['status']) . '</span></a>';
        }
        echo $workers ? '' : '<div class="text-muted small">Aucun travailleur.</div>';
        echo '</div></div></div>';
    }
    echo '</div></div>';

    if ($visitorId || $workerId) {
        $isWorker = $type === 'travailleur';
        $person = $isWorker ? worker_get((int) $workerId) : visitor_get((int) $visitorId);
        $photo = $person['current_photo_id'] ? (int) $person['current_photo_id'] : null;
        $presentMv = person_is_present($type, (int) ($workerId ?: $visitorId));
        $contexts = [];
        $checkResult = null;
        if ($isWorker) {
            $checkResult = worker_entry_check((int) $workerId);
        } else {
            foreach (all("SELECT id, reference, motif, status FROM spontaneous_visits WHERE visitor_id = ? AND DATE(arrival_at) = CURDATE() AND status IN ('en_attente','acceptee','refusee') ORDER BY arrival_at DESC", [$visitorId]) as $s) {
                $contexts['s' . $s['id']] = ['spontaneous_visit_id' => $s['id'], 'label' => $s['reference'] . ' – ' . label('spontaneous_motif', $s['motif']) . ' (' . label('spontaneous_status', $s['status']) . ')'];
            }
            foreach (all("SELECT id, reference, organization FROM visit_requests WHERE status IN ('autorisee') AND COALESCE(postponed_to, desired_date) = CURDATE() ORDER BY desired_time") as $r) {
                $contexts['v' . $r['id']] = ['visit_request_id' => $r['id'], 'label' => $r['reference'] . ' – visite programmée ' . $r['organization']];
            }
            $sel = input('ctx', $contexts ? array_key_first($contexts) : null);
            if (input_int('spontaneous_visit_id')) {
                $sel = 's' . input_int('spontaneous_visit_id');
            }
            if ($sel && isset($contexts[$sel])) {
                $checkResult = entry_eligibility(['person_type' => 'visiteur', 'visitor_id' => $visitorId] + $contexts[$sel]);
            } else {
                $checkResult = [false, ['Aucune visite autorisée du jour pour ce visiteur : enregistrez une visite spontanée ou rattachez une visite programmée.'], []];
            }
        }
        [$ok, $reasons] = $checkResult;
        if ($presentMv) {
            $ok = false;
            $reasons = ['Cette personne est déjà enregistrée comme présente (entrée du ' . fmt_dt($presentMv['entry_at']) . ').'];
        }
        $badges = all("SELECT id, CONCAT(number, ' – ', category) n FROM badges WHERE status = 'disponible' ORDER BY category = ? DESC, number", [$isWorker ? 'prestataire' : 'visiteur']);
        $vehicles = all('SELECT v.plate FROM vehicle_movements vm JOIN vehicles v ON v.id = vm.vehicle_id WHERE vm.exit_at IS NULL ORDER BY v.plate');
        ?>
        <div class="row g-3">
          <div class="col-lg-4">
            <div class="card shadow-sm"><div class="card-body text-center">
              <?= photo_tag($photo, 'avatar-lg mb-2') ?>
              <h5 class="mb-0"><?= e(person_name($person)) ?></h5>
              <div class="text-muted"><?= e($isWorker ? $person['contractor_name'] : $person['organization']) ?></div>
              <?php if (!$isWorker && $person['id_number']): ?><div class="small"><?= e(ID_TYPES[$person['id_type']] ?? $person['id_type']) ?> n° <?= e($person['id_number']) ?></div><?php endif; ?>
              <?php if (!$isWorker && $person['without_id']): ?><div class="badge bg-warning text-dark mt-1">Sans pièce d'identité</div><?php endif; ?>
              <?php if (can('identification.capture')): ?><div class="mt-2"><a class="btn btn-sm btn-light" href="<?= e(url('identification', ['action' => 'capture', 'type' => $isWorker ? 'worker' : 'visitor', 'id' => $person['id'], 'back' => 'entry'])) ?>"><i class="bi bi-camera"></i> Photographier</a></div><?php endif; ?>
            </div></div>
          </div>
          <div class="col-lg-8">
            <?php if (!$isWorker && $contexts): ?>
              <form class="mb-3" method="get" action="index.php"><input type="hidden" name="page" value="movements"><input type="hidden" name="action" value="entry"><input type="hidden" name="visitor_id" value="<?= (int) $visitorId ?>"><input type="hidden" name="person_type" value="visiteur">
                <label class="form-label">Autorisation de référence</label>
                <select class="form-select" name="ctx" onchange="this.form.submit()"><?= options(array_map(fn ($c) => $c['label'], $contexts), $sel, false) ?></select></form>
            <?php endif; ?>
            <div class="check-result mb-3 <?= $ok ? 'bg-success-subtle text-success-emphasis' : 'bg-danger-subtle text-danger-emphasis' ?>">
              <i class="bi bi-<?= $ok ? 'check-circle' : 'x-octagon' ?>"></i> <?= $ok ? 'ACCÈS AUTORISÉ – vérifications conformes' : 'ACCÈS NON AUTORISÉ' ?>
              <?php if (!$ok): ?><ul class="mb-0 mt-1 fw-normal"><?php foreach ($reasons as $r): ?><li><?= e($r) ?></li><?php endforeach; ?></ul><?php endif; ?>
            </div>
            <?php if ($ok): ?>
            <form method="post" action="<?= e(url('movements', ['action' => 'entry'])) ?>" class="card shadow-sm"><div class="card-body">
              <?= csrf_field() ?>
              <input type="hidden" name="person_type" value="<?= e($type) ?>">
              <input type="hidden" name="<?= $isWorker ? 'worker_id' : 'visitor_id' ?>" value="<?= (int) ($workerId ?: $visitorId) ?>">
              <?php if (!$isWorker && isset($contexts[$sel])): foreach ($contexts[$sel] as $k => $v): if ($k !== 'label'): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endif; endforeach; endif; ?>
              <div class="row g-3">
                <?= field('entry_point', 'Point d\'entrée', null, ['type' => 'select', 'required' => true, 'col' => 'col-md-6', 'options' => options(array_combine(entry_points(), entry_points()), $_SESSION['last_entry_point'] ?? null, false)]) ?>
                <?= field('badge_id', 'Badge attribué', null, ['type' => 'select', 'required' => setting('badge_required', '1') === '1', 'col' => 'col-md-6', 'options' => options(array_column($badges, 'n', 'id'))]) ?>
                <?= field('vehicle_plate', 'Véhicule associé (si nécessaire)', null, ['type' => 'select', 'col' => 'col-md-6', 'options' => options(array_combine(array_column($vehicles, 'plate'), array_column($vehicles, 'plate')), null, true, 'Aucun')]) ?>
                <?= field('observations', 'Observations', null, ['col' => 'col-md-6']) ?>
                <?php if (can('movements.correct')): ?>
                <div class="col-12"><details><summary class="small">Saisie différée depuis le registre papier de secours (section 37)</summary><div class="row g-2 mt-1">
                  <?= field('offline_entry_at', 'Heure réelle d\'entrée', null, ['type' => 'datetime-local', 'col' => 'col-md-5']) ?>
                  <?= field('offline_reason', 'Justification', null, ['col' => 'col-md-7', 'attrs' => ['placeholder' => 'Indisponibilité réseau du … – registre papier p. …']]) ?>
                </div></details></div>
                <?php endif; ?>
              </div>
            </div><div class="card-footer text-end"><button class="btn btn-success btn-lg"><i class="bi bi-box-arrow-in-right"></i> Enregistrer l'entrée</button></div></form>
            <?php elseif (can('movements.refuse') && !$presentMv): ?>
            <form method="post" action="<?= e(url('movements', ['action' => 'refuse'])) ?>" class="card shadow-sm border-danger"><div class="card-body">
              <?= csrf_field() ?>
              <input type="hidden" name="<?= $isWorker ? 'worker_id' : 'visitor_id' ?>" value="<?= (int) ($workerId ?: $visitorId) ?>">
              <input type="hidden" name="full_name" value="<?= e(person_name($person)) ?>">
              <input type="hidden" name="context" value="Contrôle à l'entrée">
              <h6 class="text-danger">Enregistrer le refus d'accès</h6>
              <textarea class="form-control mb-2" name="reason" rows="2" required><?= e(implode(' ', $reasons)) ?></textarea>
              <input class="form-control mb-2" name="observations" placeholder="Observations">
              <button class="btn btn-outline-danger"><i class="bi bi-slash-circle"></i> Enregistrer le refus</button>
            </div></form>
            <?php endif; ?>
          </div>
        </div>
        <?php
    }
    return;
}

// =====================================================================
// Sortie d'une personne
// =====================================================================
if ($action === 'exit') {
    require_perm('movements.exit');
    $m = movement_get($id);
    if ($m['exit_at']) {
        throw new BusinessRuleException('Sortie déjà enregistrée.');
    }
    $badge = movement_active_badge($id);
    echo page_header('Enregistrer une sortie', btn_link(url('movements', ['action' => 'present']), 'Retour', 'arrow-left', 'btn-light'));
    ?>
    <div class="row g-3"><div class="col-lg-5"><div class="card shadow-sm"><div class="card-body"><?= person_block($m) ?><hr><?= kv(['Entrée' => fmt_dt($m['entry_at']) . ' – ' . e($m['entry_point']), 'Durée' => duration_since($m['entry_at'])]) ?></div></div></div>
    <div class="col-lg-7"><form method="post" action="<?= e(url('movements', ['action' => 'exit', 'id' => $id])) ?>" class="card shadow-sm"><div class="card-body"><?= csrf_field() ?>
      <div class="row g-3">
        <?= field('exit_point', 'Point de sortie', null, ['type' => 'select', 'required' => true, 'options' => options(array_combine(entry_points(), entry_points()), $m['entry_point'], false)]) ?>
        <?php if ($badge): ?>
          <div class="col-md-6"><label class="form-label">Badge <strong><?= e($badge['number']) ?></strong> <span class="text-danger">*</span></label>
            <select class="form-select" name="badge_return" required><?= label_options('badge_return', 'bon', true) ?></select>
            <div class="form-text">« Perdu » ou « Non restitué » crée une anomalie de sortie et un incident.</div></div>
          <?= field('badge_observations', 'État du badge / observations', null, ['col' => 'col-12']) ?>
        <?php endif; ?>
        <?= field('observations', 'Observations', null, ['type' => 'textarea', 'rows' => 2, 'col' => 'col-12']) ?>
      </div></div><div class="card-footer text-end"><button class="btn btn-neo btn-lg"><i class="bi bi-box-arrow-right"></i> Enregistrer la sortie</button></div></form></div></div>
    <?php
    return;
}

// =====================================================================
// Fiche mouvement
// =====================================================================
if ($action === 'view') {
    $m = movement_get($id);
    $badges = all('SELECT ba.*, b.number, u.full_name assigned_name FROM badge_assignments ba JOIN badges b ON b.id = ba.badge_id JOIN users u ON u.id = ba.assigned_by WHERE ba.movement_id = ?', [$id]);
    $corrections = all('SELECT c.*, u.full_name FROM movement_corrections c JOIN users u ON u.id = c.corrected_by WHERE c.movement_id = ? ORDER BY c.corrected_at', [$id]);
    $zoneLogs = all('SELECT l.*, z.name zone, u.full_name FROM zone_access_logs l JOIN zones z ON z.id = l.zone_id JOIN users u ON u.id = l.agent_id WHERE l.movement_id = ? ORDER BY l.created_at DESC', [$id]);
    $agents = one('SELECT a.full_name entry_agent, b.full_name exit_agent FROM visitor_movements m JOIN users a ON a.id = m.entry_agent_id LEFT JOIN users b ON b.id = m.exit_agent_id WHERE m.id = ?', [$id]);
    $vehicle = $m['vehicle_movement_id'] ? val('SELECT v.plate FROM vehicle_movements vm JOIN vehicles v ON v.id = vm.vehicle_id WHERE vm.id = ?', [$m['vehicle_movement_id']]) : null;
    $actions = btn_link(url('movements'), 'Mouvements', 'arrow-left', 'btn-light');
    if (!$m['exit_at'] && can('movements.exit')) {
        $actions .= btn_link(url('movements', ['action' => 'exit', 'id' => $id]), 'Enregistrer la sortie', 'box-arrow-right', 'btn-neo');
    }
    echo page_header('Mouvement n° ' . $id, $actions);
    ?>
    <div class="row g-3">
      <div class="col-lg-6">
        <div class="card shadow-sm mb-3"><div class="card-body"><?= person_block($m) ?></div></div>
        <?= card('Traçabilité', kv([
            'Entrée' => fmt_dt($m['entry_at']) . ' – ' . e($m['entry_point']) . ' – ' . e($agents['entry_agent']) . ($m['is_offline_entry'] ? ' <span class="badge bg-warning text-dark">saisie différée</span>' : ''),
            'Sortie' => $m['exit_at'] ? fmt_dt($m['exit_at']) . ' – ' . e($m['exit_point']) . ' – ' . e($agents['exit_agent']) : '<span class="text-success fw-semibold">Présent sur site depuis ' . duration_since($m['entry_at']) . '</span>',
            'Autorisation' => e($m['visit_reference'] ?? $m['spontaneous_reference'] ?? $m['authorization_reference']),
            'Dérogation' => $m['derogation_id'] ? '<span class="badge bg-warning text-dark">Entrée sous dérogation n° ' . (int) $m['derogation_id'] . '</span>' : null,
            'Véhicule' => e($vehicle),
            'Observations entrée' => e($m['entry_observations']),
            'Observations sortie' => e($m['exit_observations']),
            'Régularisation' => $m['regularized'] ? '<span class="text-pre">' . e($m['regularization_reason']) . '</span>' : null,
        ])) ?>
        <?php
        $h = '';
        foreach ($badges as $b) {
            $h .= '<li class="list-group-item"><strong>' . e($b['number']) . '</strong> attribué le ' . fmt_dt($b['assigned_at']) . ' par ' . e($b['assigned_name'])
                . ' → ' . ($b['return_state'] ? status_badge('badge_return', $b['return_state']) . ' ' . fmt_dt($b['returned_at']) : '<span class="badge bg-primary">en cours</span>') . '</li>';
        }
        echo card('Badges', $h ? '<ul class="list-group list-group-flush">' . $h . '</ul>' : empty_state('Aucun badge'));
        ?>
      </div>
      <div class="col-lg-6">
        <?php
        $zs = zones_status_for_movement($m);
        $h = '';
        foreach ($zs as $z) {
            $h .= '<span class="zone-chip ' . ($z['allowed'] ? 'ok' : 'ko') . '" title="' . e($z['reason']) . '"><i class="bi bi-' . ($z['allowed'] ? 'check-circle' : 'x-circle') . '"></i> ' . e($z['zone']['name']) . '</span>';
        }
        if (!$m['exit_at'] && can('zones.check')) {
            $h .= '<form method="post" action="' . e(url('movements', ['action' => 'zone_check', 'id' => $id])) . '" class="d-flex gap-2 mt-2">' . csrf_field()
                . '<select class="form-select" name="zone_id" required>' . options(array_column(all('SELECT id, name FROM zones WHERE is_active = 1 ORDER BY name'), 'name', 'id')) . '</select>'
                . '<button class="btn btn-outline-primary text-nowrap"><i class="bi bi-shield-check"></i> Contrôler l\'accès</button></form>'
                . '<div class="form-text">Le contrôle informatique ne constitue pas un verrouillage physique : il complète la surveillance humaine.</div>';
        }
        foreach ($zoneLogs as $l) {
            $h .= '<div class="small mt-1">' . fmt_dt($l['created_at']) . ' – ' . e($l['zone']) . ' : ' . ($l['result'] === 'autorise' ? '<span class="text-success">autorisé</span>' : '<span class="text-danger">refusé</span>') . ' (' . e($l['full_name']) . ')</div>';
        }
        echo card('<i class="bi bi-diagram-3"></i> Zones autorisées / interdites', $h);

        if (can('movements.correct')) {
            if (!$m['exit_at']) {
                echo card('<i class="bi bi-clock-history"></i> Régulariser une sortie non enregistrée',
                    '<form method="post" action="' . e(url('movements', ['action' => 'regularize', 'id' => $id])) . '" class="row g-2" data-confirm="Régulariser la sortie ? L\'historique initial reste consultable.">' . csrf_field()
                    . field('exit_at', 'Heure réelle de sortie', date('Y-m-d\TH:i'), ['type' => 'datetime-local', 'required' => true])
                    . field('exit_point', 'Point de sortie', null, ['type' => 'select', 'options' => options(array_combine(entry_points(), entry_points()), $m['entry_point'], false)])
                    . (movement_active_badge($id) ? field('badge_return', 'Badge', null, ['type' => 'select', 'required' => true, 'options' => label_options('badge_return')]) : '')
                    . field('reason', 'Justification', null, ['type' => 'textarea', 'rows' => 2, 'required' => true, 'col' => 'col-12'])
                    . field('create_incident', 'Déclarer un incident « sortie non enregistrée »', '1', ['type' => 'checkbox', 'col' => 'col-12'])
                    . '<div class="col-12"><button class="btn btn-warning">Régulariser</button></div></form>');
            }
            $fields = ['entry_at' => 'Heure d\'entrée', 'entry_point' => 'Point d\'entrée', 'entry_observations' => 'Observations d\'entrée'];
            if ($m['exit_at']) {
                $fields += ['exit_at' => 'Heure de sortie', 'exit_point' => 'Point de sortie', 'exit_observations' => 'Observations de sortie'];
            }
            echo card('<i class="bi bi-pencil-square"></i> Correction historisée',
                '<form method="post" action="' . e(url('movements', ['action' => 'correct', 'id' => $id])) . '" class="row g-2" data-confirm="Cette correction sera historisée. Confirmer ?">' . csrf_field()
                . field('field', 'Champ', null, ['type' => 'select', 'required' => true, 'col' => 'col-md-5', 'options' => options($fields)])
                . field('value', 'Nouvelle valeur', null, ['col' => 'col-md-7', 'help' => 'Dates au format AAAA-MM-JJ HH:MM', 'attrs' => ['placeholder' => date('Y-m-d H:i')]])
                . field('reason', 'Justification', null, ['required' => true, 'col' => 'col-12'])
                . '<div class="col-12"><button class="btn btn-outline-secondary">Corriger</button></div></form>');
        }
        if ($corrections) {
            $h = '<ul class="timeline small">';
            foreach ($corrections as $c) {
                $h .= '<li><strong>' . e($c['field_name']) . '</strong> : ' . e($c['old_value'] ?? '∅') . ' → ' . e($c['new_value']) . '<br>' . e($c['reason']) . ' <span class="text-muted">– ' . e($c['full_name']) . ', ' . fmt_dt($c['corrected_at']) . '</span></li>';
            }
            echo card('Historique des corrections', $h . '</ul>');
        }
        ?>
      </div>
    </div>
    <?php
    return;
}

// =====================================================================
// Visiteurs sans pièce à valider (36)
// =====================================================================
if ($action === 'noid') {
    $rows = all('SELECT v.*, u.full_name validator FROM visitors v LEFT JOIN users u ON u.id = v.without_id_validated_by WHERE v.without_id = 1 ORDER BY v.without_id_validated_at IS NULL DESC, v.created_at DESC LIMIT 200');
    echo page_header('Visiteurs sans pièce d\'identité', '', 'Mode d\'enregistrement exceptionnel soumis à validation, avec justification et niveau d\'accès adapté.');
    echo '<div class="card shadow-sm"><div class="card-body table-responsive"><table class="table"><thead><tr><th>Visiteur</th><th>Justification</th><th>Enregistré le</th><th>Validation</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr><td>' . e(person_name($r)) . '<div class="small text-muted">' . e($r['organization']) . ' ' . e($r['phone']) . '</div></td><td>' . e($r['without_id_justification']) . '</td><td>' . fmt_dt($r['created_at']) . '</td><td>'
            . ($r['without_id_validated_at'] ? '<span class="text-success">Validé par ' . e($r['validator']) . ' le ' . fmt_dt($r['without_id_validated_at']) . '</span>'
                : (can('movements.validate_noid') ? post_button(url('movements', ['action' => 'validate_noid']), 'Valider', ['visitor_id' => $r['id']], 'btn-sm btn-warning', 'Valider l\'enregistrement exceptionnel de ce visiteur ?') : '<span class="text-warning">En attente</span>'))
            . '</td></tr>';
    }
    echo $rows ? '' : '<tr><td colspan="4">' . empty_state('Aucun visiteur sans pièce.') . '</td></tr>';
    echo '</tbody></table></div></div>';
    return;
}

// =====================================================================
// Refus d'accès (34)
// =====================================================================
if ($action === 'refusals') {
    $where = [];
    $params = [];
    period_filter('r.refused_at', $where, $params, date('Y-m-d', strtotime('-30 days')));
    $rows = all('SELECT r.*, u.full_name AS decider FROM access_refusals r JOIN users u ON u.id = r.decided_by' . where_sql($where) . ' ORDER BY r.refused_at DESC', $params);
    echo page_header('Refus d\'accès', btn_link(url('movements'), 'Mouvements', 'arrow-left', 'btn-light'));
    echo filter_bar([ffield('date_from', 'Du', 'date'), ffield('date_to', 'Au', 'date')], 'movements', ['action' => 'refusals']);
    if (can('movements.refuse')) {
        echo '<details class="mb-3"><summary>Enregistrer un refus pour une personne non enregistrée</summary><form method="post" action="' . e(url('movements', ['action' => 'refuse'])) . '" class="row g-2 mt-2">' . csrf_field()
            . field('full_name', 'Identité', null, ['required' => true, 'col' => 'col-md-4']) . field('reason', 'Motif du refus', null, ['required' => true, 'col' => 'col-md-5'])
            . field('context', 'Contexte', 'Poste de garde', ['col' => 'col-md-3']) . field('observations', 'Observations', null, ['col' => 'col-md-9'])
            . '<div class="col-md-3 d-flex align-items-end"><button class="btn btn-outline-danger w-100">Enregistrer</button></div></form></details>';
    }
    echo '<div class="card shadow-sm"><div class="card-body table-responsive"><table class="table datatable" data-order=\'[[0,"desc"]]\'><thead><tr><th>Date</th><th>Identité</th><th>Motif</th><th>Contexte</th><th>Décideur</th><th>Observations</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr><td data-order="' . e($r['refused_at']) . '">' . fmt_dt($r['refused_at']) . '</td><td>' . e($r['full_name']) . '</td><td>' . e($r['reason']) . '</td><td>' . e($r['context']) . '</td><td>' . e($r['decider']) . '</td><td>' . e($r['observations']) . '</td></tr>';
    }
    echo $rows ? '' : '<tr><td colspan="6">' . empty_state('Aucun refus.') . '</td></tr>';
    echo '</tbody></table></div></div>';
    return;
}

// =====================================================================
// Personnes présentes / liste des mouvements
// =====================================================================
$present = $action === 'present';
$where = [];
$params = [];
if ($present) {
    $where[] = 'm.exit_at IS NULL';
} else {
    period_filter('m.entry_at', $where, $params, today(), today());
    if (($st = input('status')) && isset(LABELS['movement_status'][$st])) { $where[] = 'm.status = ?'; $params[] = $st; }
    if ($ag = input_int('agent_id')) { $where[] = '(m.entry_agent_id = ? OR m.exit_agent_id = ?)'; array_push($params, $ag, $ag); }
}
if (($t = input('type')) && isset(LABELS['person_type'][$t])) { $where[] = 'm.person_type = ?'; $params[] = $t; }
if ($late = input('late')) { $where[] = "m.exit_at IS NULL AND (DATE(m.entry_at) < CURDATE() OR CURTIME() >= ?)"; $params[] = setting('presence_alert_hour', '19:00') . ':00'; }
$rows = all("SELECT m.*, COALESCE(v.last_name, w.last_name) last_name, COALESCE(v.first_name, w.first_name) first_name, COALESCE(v.current_photo_id, w.current_photo_id) photo_id,
             COALESCE(c.name, v.organization) org, b.number badge, vr.reference vref, sv.reference sref, ca.reference aref
             FROM visitor_movements m LEFT JOIN visitors v ON v.id = m.visitor_id LEFT JOIN contractor_workers w ON w.id = m.worker_id
             LEFT JOIN contractors c ON c.id = w.contractor_id
             LEFT JOIN badge_assignments ba ON ba.movement_id = m.id AND ba.returned_at IS NULL AND ba.return_state IS NULL LEFT JOIN badges b ON b.id = ba.badge_id
             LEFT JOIN visit_requests vr ON vr.id = m.visit_request_id LEFT JOIN spontaneous_visits sv ON sv.id = m.spontaneous_visit_id
             LEFT JOIN contractor_authorizations ca ON ca.id = m.contractor_authorization_id" . where_sql($where) . ' ORDER BY m.entry_at DESC LIMIT 2000', $params);

$actions = (can('movements.entry') ? btn_link(url('movements', ['action' => 'entry']), 'Nouvelle entrée', 'box-arrow-in-right', 'btn-success') : '')
    . btn_link(url('movements', ['action' => $present ? 'list' : 'present']), $present ? 'Historique des mouvements' : 'Personnes présentes', $present ? 'clock-history' : 'people', 'btn-light')
    . btn_link(url('movements', ['action' => 'present', 'late' => 1]), 'Sorties non enregistrées', 'exclamation-triangle', 'btn-outline-warning')
    . btn_link(url('movements', ['action' => 'refusals']), 'Refus', 'slash-circle', 'btn-outline-danger')
    . (can('movements.validate_noid') ? btn_link(url('movements', ['action' => 'noid']), 'Sans pièce', 'person-exclamation', 'btn-outline-secondary') : '');
echo page_header($present ? ($late ? 'Présences sans sortie enregistrée' : 'Personnes présentes sur le site') . ' (' . count($rows) . ')' : 'Historique des entrées et sorties', $actions);
if ($present) {
    echo '<div data-autorefresh="120"></div>';
    echo filter_bar([ffield('type', 'Type', 'select', label_options('person_type', input('type')))], 'movements', ['action' => 'present']);
} else {
    echo filter_bar([ffield('date_from', 'Du', 'date'), ffield('date_to', 'Au', 'date'), ffield('type', 'Type', 'select', label_options('person_type', input('type'))),
        ffield('status', 'Statut', 'select', options(array_intersect_key(array_map(fn ($x) => $x[0], LABELS['movement_status']), array_flip(['present', 'sorti', 'anomalie_sortie'])), input('status'), true, 'Tous')),
        ffield('agent_id', 'Agent', 'select', user_options(input('agent_id'), 'movements.entry'))], 'movements');
}
?>
<div class="card shadow-sm"><div class="card-body table-responsive">
<table class="table table-hover align-middle datatable" data-order='[[3,"desc"]]'>
<thead><tr><th></th><th>Personne</th><th>Organisation</th><th>Entrée</th><th>Sortie</th><th>Badge</th><th>Autorisation</th><th>Statut</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $r): ?>
<tr>
  <td><?= photo_tag($r['photo_id'] ? (int) $r['photo_id'] : null) ?></td>
  <td><a href="<?= e(url('movements', ['action' => 'view', 'id' => $r['id']])) ?>"><strong><?= e(person_name($r)) ?></strong></a><div class="small"><?= status_badge('person_type', $r['person_type']) ?></div></td>
  <td><?= e($r['org']) ?></td>
  <td data-order="<?= e($r['entry_at']) ?>"><?= fmt_dt($r['entry_at']) ?><div class="small text-muted"><?= e($r['entry_point']) ?></div></td>
  <td data-order="<?= e($r['exit_at']) ?>"><?= $r['exit_at'] ? fmt_dt($r['exit_at']) : '<span class="text-success">' . duration_since($r['entry_at']) . '</span>' ?></td>
  <td><?= e($r['badge'] ?? '') ?></td>
  <td class="small"><?= e($r['vref'] ?? $r['sref'] ?? $r['aref']) ?></td>
  <td><?= status_badge('movement_status', $r['status']) ?><?= $r['regularized'] ? ' <i class="bi bi-pencil-square text-warning" title="Régularisé / corrigé"></i>' : '' ?></td>
  <td class="text-end"><?php if (!$r['exit_at'] && can('movements.exit')): ?><a class="btn btn-sm btn-neo" href="<?= e(url('movements', ['action' => 'exit', 'id' => $r['id']])) ?>"><i class="bi bi-box-arrow-right"></i> Sortie</a><?php endif; ?></td>
</tr>
<?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="9"><?= empty_state($present ? 'Aucune personne présente.' : 'Aucun mouvement sur la période.') ?></td></tr><?php endif; ?>
</tbody></table></div></div>
