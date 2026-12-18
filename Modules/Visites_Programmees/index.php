<?php
declare(strict_types=1);

/** MODULE 2 – Visites programmées : demandes, circuit de validation, dérogations, décision, note, tâches */

$uid = user_id();
$id = input_int('id');

// =====================================================================
// Actions POST
// =====================================================================
if (is_post()) {
    switch ($action) {
        case 'save':
            require_perm('visits.create');
            $id = tx(function () use ($id, $uid) {
                $data = visit_validate_input();
                if ($id) {
                    $v = visit_get($id);
                    if (!in_array($v['status'], ['brouillon', 'complement_demande'], true)) {
                        throw new BusinessRuleException('Seule une demande en brouillon ou en complément peut être modifiée.');
                    }
                    update('visit_requests', $data, 'id = ?', [$id]);
                    audit('modification', 'Visites programmées', 'visit_request', $id, array_intersect_key($v, $data), $data);
                } else {
                    $id = visit_create($data, $uid);
                }
                foreach (['official_letter' => 'official_letter_path', 'participants_list' => 'participants_list_path'] as $field => $col) {
                    if ($f = store_upload($field, 'documents/visites')) {
                        update('visit_requests', [$col => $f['path']], 'id = ?', [$id]);
                        audit('piece_jointe', 'Visites programmées', 'visit_request', $id, null, [$col => $f['name']]);
                    }
               }
                return $id;
            });
            flash('success', 'Demande enregistrée.');
            redirect('visits', ['action' => 'view', 'id' => $id]);

        case 'submit':
            require_perm('visits.create');
            visit_submit_to_dg($id, $uid);
            flash('success', 'Demande transmise à la Direction Générale.');
            redirect('visits', ['action' => 'view', 'id' => $id]);

        case 'transmit':
            require_perm('visits.transmit');
            visit_transmit_to_di($id, $uid);
            flash('success', 'Demande transmise à la Direction Industrielle. Le circuit d\'avis est ouvert.');
            redirect('visits', ['action' => 'view', 'id' => $id]);

        case 'opinion':
            $step = (string) input('step');
            require_perm('visits.opinion.' . strtolower($step));
            visit_give_opinion($id, $step, (string) input('opinion'), input('comment'), $uid, [
                'blocking_danger' => input('blocking_danger'),
                'epi_required' => input('epi_required'),
                'induction_instructions' => input('induction_instructions'),
            ]);
            flash('success', 'Avis enregistré.');
            redirect('visits', ['action' => 'view', 'id' => $id]);

        case 'derogate':
            require_perm('visits.derogate');
            $validUntil = input_datetime('valid_until');
            visit_create_derogation($id, (string) input('step'), [
                'reason' => input('reason'), 'conditions' => input('conditions'), 'valid_until' => $validUntil,
                'urgency_justification' => input('urgency_justification'), 'delegation_reference' => input('delegation_reference'),
            ], $uid);
            flash('warning', 'Dérogation enregistrée et historisée. L\'avis initial est conservé.');
            redirect('visits', ['action' => 'view', 'id' => $id]);

        case 'decide':
            require_perm('visits.decide');
            visit_decide($id, (string) input('decision'), [
                'comment' => input('comment'), 'authorized_count' => input_int('authorized_count'),
                'prestations' => (array) ($_POST['prestations'] ?? []), 'special_instructions' => input('special_instructions'),
                'postponed_to' => input_date('postponed_to'), 'zones' => (array) ($_POST['zones'] ?? []), 'category_id' => input_int('category_id'),
            ], $uid);
            flash('success', 'Décision enregistrée et transmise aux services concernés.');
            redirect('visits', ['action' => 'view', 'id' => $id]);

        case 'note':
            require_perm('visits.note');
            visit_generate_note($id, $uid);
            flash('success', 'Note officielle générée et archivée.');
            redirect('visits', ['action' => 'view', 'id' => $id]);

        case 'task':
            require_perm('visits.tasks');
            $task = one('SELECT t.*, d.code FROM visit_services_tasks t JOIN departments d ON d.id = t.department_id WHERE t.id = ?', [input_int('task_id')]);
            if (!$task) {
                throw new BusinessRuleException('Tâche introuvable.');
            }
            $myDept = current_user()['department_id'] ?? null;
            if ((int) $task['department_id'] !== (int) $myDept && !can('visits.decide', 'admin.users')) {
                throw new BusinessRuleException('Seul le service concerné peut mettre à jour cette tâche.');
            }
            visit_update_task('visit_services_tasks', (int) $task['id'], [
                'status' => input('status'), 'observations' => input('observations'), 'responsible_name' => input('responsible_name'),
            ], $uid);
            flash('success', 'Tâche mise à jour.');
            redirect('visits', ['action' => 'view', 'id' => $task['visit_request_id']]);

        case 'regularize':
            require_perm('visits.decide');
            $v = visit_get($id);
            update('visit_requests', ['regularized_at' => now(), 'regularization_required' => 0], 'id = ?', [$id]);
            audit('regularisation', 'Visites programmées', 'visit_request', $id, null, ['commentaire' => input('comment')]);
            flash('success', 'Régularisation administrative enregistrée.');
            redirect('visits', ['action' => 'view', 'id' => $id]);

        case 'cancel':
            require_perm('visits.create');
            $v = visit_get($id);
            if (in_array($v['status'], ['refusee', 'annulee', 'cloturee'], true)) {
                throw new BusinessRuleException('Cette demande ne peut plus être annulée.');
            }
            if (!input('comment')) {
                throw new BusinessRuleException('Le motif d\'annulation est obligatoire.');
            }
            update('visit_requests', ['status' => 'annulee'], 'id = ?', [$id]);
            audit('annulation', 'Visites programmées', 'visit_request', $id, ['status' => $v['status']], ['status' => 'annulee', 'motif' => input('comment')]);
            flash('success', 'Demande annulée.');
            redirect('visits', ['action' => 'view', 'id' => $id]);
    }
    abort(404);
}

// =====================================================================
// Formulaire de demande
// =====================================================================
if ($action === 'new' || $action === 'edit') {
    require_perm('visits.create');
    $v = $id ? visit_get($id) : [];
    if ($v && !in_array($v['status'], ['brouillon', 'complement_demande'], true)) {
        throw new BusinessRuleException('Cette demande n\'est plus modifiable.');
    }
    $val = fn (string $k, $d = null) => old($k, $v[$k] ?? $d);
    echo page_header($id ? 'Modifier la demande ' . $v['reference'] : 'Nouvelle demande de visite officielle',
        btn_link(url('visits'), 'Retour', 'arrow-left', 'btn-light'), 'La référence (VIS-AAAA-NNNN) est attribuée automatiquement.');
    if ($v && $v['status'] === 'complement_demande') {
        echo '<div class="alert alert-warning"><strong>Complément demandé par la Direction Générale :</strong> ' . e($v['decision_comment']) . '</div>';
    }
    ?>
    <form method="post" action="<?= e(url('visits', ['action' => 'save', 'id' => $id])) ?>" enctype="multipart/form-data" class="card shadow-sm"><div class="card-body">
      <?= csrf_field() ?>
      <div class="row g-3">
        <?= field('organization', 'Organisation demandeuse', $val('organization'), ['required' => true]) ?>
        <?= field('category_id', 'Catégorie', null, ['type' => 'select', 'required' => true, 'col' => 'col-md-3', 'options' => options(array_column(all('SELECT id, name FROM visit_categories WHERE is_active = 1 ORDER BY protocol_level, name'), 'name', 'id'), $val('category_id'))]) ?>
        <?= field('host_department_id', 'Service d\'accueil', null, ['type' => 'select', 'col' => 'col-md-3', 'options' => dept_options($val('host_department_id'))]) ?>
        <?= field('representative_name', 'Représentant / responsable de la délégation', $val('representative_name'), ['required' => true, 'col' => 'col-md-4']) ?>
        <?= field('representative_phone', 'Téléphone', $val('representative_phone'), ['required' => true, 'type' => 'tel', 'col' => 'col-md-4']) ?>
        <?= field('representative_email', 'Adresse électronique', $val('representative_email'), ['type' => 'email', 'col' => 'col-md-4']) ?>
        <?= field('purpose', 'Objet / motif de la visite', $val('purpose'), ['type' => 'textarea', 'required' => true, 'col' => 'col-12']) ?>
        <?= field('desired_date', 'Date souhaitée', $val('desired_date'), ['type' => 'date', 'required' => true, 'col' => 'col-md-3']) ?>
        <?= field('desired_time', 'Heure souhaitée', isset($v['desired_time']) ? substr($v['desired_time'], 0, 5) : old('desired_time'), ['type' => 'time', 'required' => true, 'col' => 'col-md-3']) ?>
        <?= field('announced_count', 'Effectif annoncé', $val('announced_count', 1), ['type' => 'number', 'required' => true, 'col' => 'col-md-3', 'attrs' => ['min' => 1, 'max' => 2000]]) ?>
        <?= field('is_group', 'Délégation / groupe', $val('is_group'), ['type' => 'checkbox', 'col' => 'col-md-3']) ?>
        <div class="col-md-6">
          <label class="form-label">Lettre officielle numérisée <span class="text-danger">*</span></label>
          <input class="form-control" type="file" name="official_letter" accept=".pdf,.jpg,.jpeg,.png">
          <div class="form-text"><?= !empty($v['official_letter_path']) ? '<i class="bi bi-paperclip"></i> Un document est déjà joint (le remplacer si besoin). ' : '' ?>PDF ou image, 5 Mo max. Obligatoire avant transmission à la DG.</div>
        </div>
        <div class="col-md-6">
          <label class="form-label">Liste nominative (facultative selon décision)</label>
          <input class="form-control" type="file" name="participants_list" accept=".pdf,.jpg,.jpeg,.png,.xlsx,.docx">
          <div class="form-text"><?= !empty($v['participants_list_path']) ? '<i class="bi bi-paperclip"></i> Liste déjà jointe. ' : '' ?>Les participants peuvent aussi être saisis dans le module Groupes.</div>
        </div>
        <?= field('observations', 'Observations', $val('observations'), ['type' => 'textarea', 'col' => 'col-12', 'rows' => 2]) ?>
        <?= field('is_urgent', 'Visite urgente (procédure accélérée – section 33)', $val('is_urgent'), ['type' => 'checkbox', 'col' => 'col-md-4']) ?>
        <div class="col-md-8" data-show-when="is_urgent=1"><?= field('urgency_reason', 'Motif de l\'urgence', $val('urgency_reason'), ['type' => 'textarea', 'rows' => 2, 'col' => '']) ?></div>
      </div>
    </div><div class="card-footer text-end"><button class="btn btn-neo"><i class="bi bi-save"></i> Enregistrer</button></div></form>
    <?php
    return;
}

// =====================================================================
// Fiche dossier
// =====================================================================
if ($action === 'view') {
    $v = visit_get($id);
    $approvals = array_column(all('SELECT a.*, u.full_name FROM visit_approvals a LEFT JOIN users u ON u.id = a.decided_by WHERE a.visit_request_id = ? ORDER BY step_order', [$id]), null, 'step');
    $derogs = all('SELECT d.*, u.full_name FROM visit_derogations d JOIN users u ON u.id = d.decided_by WHERE d.visit_request_id = ? ORDER BY d.decided_at', [$id]);
    $tasks = all('SELECT t.*, d.name dept, d.code FROM visit_services_tasks t JOIN departments d ON d.id = t.department_id WHERE t.visit_request_id = ? ORDER BY d.name', [$id]);
    $current = visit_current_step($id);
    $prep = visit_preparation_state($id);
    $creator = one('SELECT full_name FROM users WHERE id = ?', [$v['created_by']]);
    $decider = $v['decision_by'] ? val('SELECT full_name FROM users WHERE id = ?', [$v['decision_by']]) : null;
    $zones = all('SELECT z.name, z.access_level FROM access_permissions ap JOIN zones z ON z.id = ap.zone_id WHERE ap.visit_request_id = ? AND ap.revoked_at IS NULL', [$id]);
    $link = fn ($a) => url('visits', ['action' => $a, 'id' => $id]);

    $actions = btn_link(url('visits'), 'Liste', 'arrow-left', 'btn-light');
    if (in_array($v['status'], ['brouillon', 'complement_demande'], true) && can('visits.create')) {
        $actions .= btn_link($link('edit'), 'Modifier', 'pencil', 'btn-outline-primary');
        $actions .= post_button($link('submit'), 'Transmettre à la DG', [], 'btn-neo', 'Transmettre ce dossier à la Direction Générale ?', 'send');
    }
    if ($v['status'] === 'soumise' && can('visits.transmit')) {
        $actions .= post_button($link('transmit'), 'Transmettre à la Direction Industrielle', [], 'btn-neo', 'Ouvrir le circuit d\'avis (DI → Sécurité → QHSE) ?', 'send-check');
    }
    if ($v['status'] === 'autorisee' && can('visits.note')) {
        $actions .= post_button($link('note'), $v['note_path'] ? 'Regénérer la note' : 'Générer la note officielle', [], 'btn-accent', null, 'file-earmark-pdf');
    }
    if ($v['note_path']) {
        $actions .= btn_link(file_url('note', $id), 'Note PDF', 'download', 'btn-outline-danger');
    }
    if ($v['is_group'] && can('groups.view')) {
        $actions .= btn_link(url('groups', ['action' => 'view', 'id' => $id]), 'Groupe', 'people', 'btn-outline-secondary');
    }

    echo page_header('Dossier ' . $v['reference'], $actions, status_badge('visit_status', $v['status']) . ($v['is_urgent'] ? ' <span class="badge bg-danger">URGENTE</span>' : '') . ($v['regularization_required'] ? ' <span class="badge bg-warning text-dark">Régularisation administrative à prévoir</span>' : ''));

    // --- Circuit
    $wf = '<div class="workflow">';
    $wf .= '<div class="step ' . ($v['submitted_at'] ? 'done' : ($v['status'] === 'brouillon' ? 'current' : '')) . '"><strong>Réception DG</strong><br>' . ($v['submitted_at'] ? fmt_dt($v['submitted_at']) : 'À transmettre') . '</div>';
    $wf .= '<div class="step ' . ($v['transmitted_at'] ? 'done' : ($v['status'] === 'soumise' ? 'current' : '')) . '"><strong>1. Transmission DI</strong><br>' . ($v['transmitted_at'] ? fmt_dt($v['transmitted_at']) : '—') . '</div>';
    foreach (APPROVAL_STEPS as $s => $o) {
        $a = $approvals[$s] ?? null;
        $cls = !$a ? '' : ($a['status'] === 'favorable' ? 'done' : ($a['status'] === 'defavorable' ? 'bad' : ($current && $current['step'] === $s ? 'current' : '')));
        $wf .= '<div class="step ' . $cls . '"><strong>' . ($o + 1) . '. ' . e(label('approval_step', $s)) . '</strong><br>' . ($a ? status_badge('approval_status', $a['status']) : '—') . '</div>';
    }
    $wf .= '<div class="step ' . ($v['decision'] ? ($v['status'] === 'autorisee' ? 'done' : 'bad') : ($v['status'] === 'en_attente_decision' ? 'current' : '')) . '"><strong>5. Décision DG</strong><br>' . ($v['decision'] ? status_badge('decision', $v['decision']) : '—') . '</div></div>';
    echo card('Circuit de validation', $wf);
    ?>
    <div class="row g-3">
      <div class="col-lg-5">
        <?= card('Demande', kv([
            'Organisation' => e($v['organization']),
            'Catégorie' => e($v['category_name']) . ' <span class="badge bg-light text-dark">protocole ' . (int) $v['protocol_level'] . '</span>',
            'Représentant' => e($v['representative_name']),
            'Téléphone' => e($v['representative_phone']),
            'Courriel' => e($v['representative_email']),
            'Objet' => '<span class="text-pre">' . e($v['purpose']) . '</span>',
            'Date / heure' => fmt_d($v['desired_date']) . ' à ' . e(substr($v['desired_time'], 0, 5)) . ($v['postponed_to'] ? '<br><span class="badge bg-secondary">Reportée au ' . fmt_d($v['postponed_to']) . '</span>' : ''),
            'Effectif annoncé' => (int) $v['announced_count'] . ($v['authorized_count'] ? ' · <strong>autorisé : ' . (int) $v['authorized_count'] . '</strong>' : ''),
            'Service d\'accueil' => e($v['host_department']),
            'Lettre officielle' => $v['official_letter_path'] ? '<a href="' . e(file_url('visit_letter', $id)) . '" target="_blank"><i class="bi bi-file-earmark"></i> Consulter</a>' : '<span class="text-danger">Non jointe</span>',
            'Liste nominative' => $v['participants_list_path'] ? '<a href="' . e(file_url('visit_list', $id)) . '" target="_blank"><i class="bi bi-file-earmark"></i> Consulter</a>' : null,
            'Observations' => '<span class="text-pre">' . e($v['observations'] ?: '—') . '</span>',
            'Urgence' => $v['is_urgent'] ? '<span class="text-pre text-danger">' . e($v['urgency_reason']) . '</span>' : null,
            'Enregistrée par' => e($creator['full_name'] ?? '') . ' le ' . fmt_dt($v['created_at']),
        ])) ?>
        <?php if ($v['decision']): ?>
          <?= card('Décision de la Direction Générale', kv([
              'Décision' => status_badge('decision', $v['decision']),
              'Par / le' => e($decider) . ' – ' . fmt_dt($v['decision_at']),
              'Commentaire' => '<span class="text-pre">' . e($v['decision_comment']) . '</span>',
              'Prestations accordées' => implode('<br>', array_map(fn ($p) => '<i class="bi bi-check2 text-success"></i> ' . e(PRESTATIONS[$p] ?? $p), visit_prestations($v))) ?: null,
              'Instructions particulières' => '<span class="text-pre">' . e($v['special_instructions']) . '</span>',
              'Zones autorisées' => implode(' ', array_map(fn ($z) => status_badge('zone_level', $z['access_level']) . ' ' . e($z['name']), $zones)) ?: null,
              'Note officielle' => $v['note_reference'] ? e($v['note_reference']) . ' (' . fmt_dt($v['note_generated_at']) . ')' : null,
          ])) ?>
        <?php endif; ?>
      </div>

      <div class="col-lg-7">
        <?php
        // --- Avis
        $h = '<ul class="timeline">';
        foreach (APPROVAL_STEPS as $s => $o) {
            $a = $approvals[$s] ?? null;
            $cls = !$a ? '' : ['favorable' => 'ok', 'defavorable' => 'ko', 'en_attente' => 'wait'][$a['status']];
            $h .= '<li class="' . $cls . '"><strong>' . e(label('approval_step', $s)) . '</strong> ' . ($a ? status_badge('approval_status', $a['status']) : '<span class="text-muted">non sollicité</span>');
            if ($a && $a['status'] !== 'en_attente') {
                $h .= '<div class="small text-muted">' . e($a['full_name']) . ' – ' . fmt_dt($a['decided_at']) . '</div>';
                $h .= $a['comment'] ? '<div class="text-pre">' . e($a['comment']) . '</div>' : '';
                $h .= $a['blocking_danger'] ? '<div class="text-danger fw-semibold"><i class="bi bi-sign-stop"></i> Danger grave / exigence non dérogeable</div>' : '';
                $h .= $a['epi_required'] ? '<div class="small"><strong>EPI :</strong> ' . e($a['epi_required']) . '</div>' : '';
                $h .= $a['induction_instructions'] ? '<div class="small"><strong>Induction :</strong> ' . e($a['induction_instructions']) . '</div>' : '';
            }
            $h .= '</li>';
        }
        $h .= '</ul>';
        if ($current && $v['status'] === 'en_instruction' && can('visits.opinion.' . strtolower($current['step']))) {
            $s = $current['step'];
            $h .= '<hr><form method="post" action="' . e($link('opinion')) . '" data-confirm="Un avis rendu ne pourra plus être modifié. Confirmer ?">' . csrf_field()
                . '<input type="hidden" name="step" value="' . e($s) . '"><h6>Votre avis – ' . e(label('approval_step', $s)) . '</h6>'
                . '<div class="mb-2"><div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="opinion" value="favorable" id="op1" required><label class="form-check-label text-success" for="op1">Favorable</label></div>'
                . '<div class="form-check form-check-inline"><input class="form-check-input" type="radio" name="opinion" value="defavorable" id="op2"><label class="form-check-label text-danger" for="op2">Défavorable</label></div></div>'
                . '<textarea class="form-control mb-2" name="comment" rows="2" placeholder="' . e(['DI' => 'Faisabilité, disponibilité des installations…', 'SEC' => 'Contraintes de sécurité, conditions d\'accès…', 'QHSE' => 'Évaluation des risques…'][$s]) . ' (obligatoire si défavorable)"></textarea>';
            if ($s === 'QHSE') {
                $h .= '<input class="form-control mb-2" name="epi_required" placeholder="EPI nécessaires (casque, chaussures, gilet, bouchons…)">'
                    . '<textarea class="form-control mb-2" name="induction_instructions" rows="2" placeholder="Consignes d\'induction"></textarea>';
            }
            if (in_array($s, ['SEC', 'QHSE'], true)) {
                $h .= '<div class="form-check mb-2" data-show-when="opinion=defavorable"><input class="form-check-input" type="checkbox" name="blocking_danger" value="1" id="bd"><label class="form-check-label text-danger" for="bd">Danger grave / exigence réglementaire non dérogeable (bloque toute dérogation)</label></div>';
            }
            $h .= '<button class="btn btn-neo"><i class="bi bi-check2-circle"></i> Enregistrer l\'avis</button></form>';
        }
        echo card('Avis des services', $h);

        // --- Dérogations
        $h = '';
        foreach ($derogs as $d) {
            $valid = strtotime($d['valid_until']) >= time();
            $h .= '<div class="border rounded p-2 mb-2 ' . ($valid ? 'border-warning' : 'border-secondary opacity-75') . '"><div class="d-flex justify-content-between"><strong>' . e(label('approval_step', $d['approval_step'])) . ' – avis ' . e(label('approval_status', $d['opinion_status_at_decision']) ?: $d['opinion_status_at_decision']) . '</strong>'
                . '<span class="badge ' . ($valid ? 'bg-warning text-dark' : 'bg-secondary') . '">' . ($valid ? 'Valable' : 'Expirée') . ' jusqu\'au ' . fmt_dt($d['valid_until']) . '</span></div>'
                . kv(['Décideur' => e($d['full_name']) . ' – ' . fmt_dt($d['decided_at']), 'Délégation' => e($d['delegation_reference']), 'Motif' => e($d['reason']),
                    'Conditions imposées' => e($d['conditions']), 'Justification' => e($d['urgency_justification']),
                    'Avis disponibles' => '<span class="text-pre">' . e($d['available_opinions']) . '</span>', 'Avis manquants' => '<span class="text-pre">' . e($d['missing_opinions']) . '</span>']) . '</div>';
        }
        $canDerog = can('visits.derogate') && in_array($v['status'], ['en_instruction', 'en_attente_decision', 'reportee', 'autorisee'], true);
        $derogeable = array_filter($approvals, fn ($a) => $a['status'] !== 'favorable' && !$a['blocking_danger'] && !visit_valid_derogation($id, $a['step']));
        if ($canDerog && $derogeable) {
            $h .= '<button class="btn btn-outline-warning btn-sm" data-bs-toggle="collapse" data-bs-target="#derogForm"><i class="bi bi-shield-exclamation"></i> Procédure exceptionnelle de dérogation</button>'
                . '<form id="derogForm" class="collapse mt-2 border rounded p-3 bg-light" method="post" action="' . e($link('derogate')) . '" data-confirm="La dérogation sera historisée et ne pourra pas être modifiée. Confirmer ?">' . csrf_field()
                . '<div class="row g-2">'
                . field('step', 'Avis concerné', null, ['type' => 'select', 'required' => true, 'col' => 'col-md-6', 'options' => options(array_map(fn ($a) => label('approval_step', $a['step']) . ' (' . label('approval_status', $a['status']) . ')', $derogeable))])
                . field('valid_until', 'Validité jusqu\'au', date('Y-m-d\T18:00', strtotime(visit_effective_date($v))), ['type' => 'datetime-local', 'required' => true, 'col' => 'col-md-6'])
                . field('reason', 'Motif de la dérogation', null, ['type' => 'textarea', 'rows' => 2, 'required' => true, 'col' => 'col-12'])
                . field('conditions', 'Conditions particulières imposées', null, ['type' => 'textarea', 'rows' => 2, 'required' => true, 'col' => 'col-12'])
                . field('urgency_justification', 'Justification de l\'urgence ou de l\'exception', $v['urgency_reason'], ['type' => 'textarea', 'rows' => 2, 'required' => true, 'col' => 'col-12'])
                . field('delegation_reference', 'Référence de la délégation de pouvoir (si décideur délégataire)', null, ['col' => 'col-12'])
                . '</div><div class="alert alert-info small mt-2 mb-2">La dérogation ne lève jamais une interdiction de sécurité physique ni une exigence réglementaire non dérogeable.</div>'
                . '<button class="btn btn-warning"><i class="bi bi-shield-check"></i> Enregistrer la dérogation</button></form>';
        }
        if ($h) {
            echo card('Dérogations', $h);
        }

        // --- Décision finale
        if (can('visits.decide') && in_array($v['status'], ['soumise', 'en_instruction', 'en_attente_decision', 'reportee'], true)) {
            $blockers = visit_authorization_blockers($id);
            $h = $blockers
                ? '<div class="alert alert-danger small"><strong>Autorisation définitive bloquée :</strong><ul class="mb-0">' . implode('', array_map(fn ($b) => '<li>' . e($b) . '</li>', $blockers)) . '</ul></div>'
                : '<div class="alert alert-success small mb-2"><i class="bi bi-check2-all"></i> Tous les avis obligatoires sont favorables ou couverts par une dérogation valide.</div>';
            $prestChecks = '';
            foreach (PRESTATIONS as $k => $lbl) {
                $prestChecks .= '<div class="form-check form-check-inline"><input class="form-check-input" type="checkbox" name="prestations[]" value="' . e($k) . '" id="pr_' . e($k) . '"><label class="form-check-label" for="pr_' . e($k) . '">' . e($lbl) . '</label></div>';
            }
            $zoneOpts = options(array_column(all("SELECT id, CONCAT(name, ' (', access_level, ')') n FROM zones WHERE is_active = 1 ORDER BY name"), 'n', 'id'), [], false);
            $h .= '<form method="post" action="' . e($link('decide')) . '" data-confirm="Confirmer la décision de la Direction Générale ?">' . csrf_field() . '<div class="row g-2">'
                . field('decision', 'Décision', null, ['type' => 'select', 'required' => true, 'col' => 'col-md-6', 'options' => options(array_map(fn ($x) => $x[0], array_filter(LABELS['decision'], fn ($k) => !$blockers || $k !== 'autorisation', ARRAY_FILTER_USE_KEY)))])
                . '<div class="col-md-6" data-show-when="decision=report">' . field('postponed_to', 'Nouvelle date', null, ['type' => 'date', 'col' => '']) . '</div>'
                . '<div class="col-12" data-show-when="decision=autorisation"><div class="row g-2">'
                . field('authorized_count', 'Effectif autorisé', $v['announced_count'], ['type' => 'number', 'col' => 'col-md-4', 'attrs' => ['min' => 1]])
                . field('category_id', 'Classification', null, ['type' => 'select', 'col' => 'col-md-8', 'options' => options(array_column(all('SELECT id, name FROM visit_categories WHERE is_active = 1 ORDER BY protocol_level, name'), 'name', 'id'), $v['category_id'], false)])
                . '<div class="col-12"><label class="form-label">Honneurs et prestations accordés</label><div>' . $prestChecks . '</div></div>'
                . field('zones', 'Zones autorisées pour la délégation', null, ['type' => 'select', 'multiple' => true, 'col' => 'col-md-6', 'options' => $zoneOpts, 'attrs' => ['size' => 5]])
                . field('special_instructions', 'Instructions particulières', null, ['type' => 'textarea', 'rows' => 4, 'col' => 'col-md-6'])
                . '</div></div>'
                . field('comment', 'Commentaire / motif (obligatoire pour refus ou complément)', null, ['type' => 'textarea', 'rows' => 2, 'col' => 'col-12'])
                . '</div><button class="btn btn-neo mt-2"><i class="bi bi-hammer"></i> Enregistrer la décision</button></form>';
            echo card('<i class="bi bi-award"></i> Décision finale – Direction Générale', $h);
        }

        // --- Préparation / tâches
        if ($tasks) {
            $myDept = current_user()['department_id'] ?? null;
            $h = '<div class="progress mb-3" style="height: 22px"><div class="progress-bar bg-success" style="width: ' . $prep['percent'] . '%">' . $prep['percent'] . ' % prêt</div></div>';
            $h .= '<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Service</th><th>Tâche</th><th>Responsable</th><th>État</th><th>Réalisé le</th><th></th></tr></thead><tbody>';
            foreach ($tasks as $t) {
                $canEdit = can('visits.tasks') && ((int) $t['department_id'] === (int) $myDept || can('visits.decide', 'admin.users'));
                $h .= '<tr><td>' . e($t['dept']) . '</td><td>' . e($t['task_label']) . ($t['observations'] ? '<div class="small text-muted">' . e($t['observations']) . '</div>' : '') . '</td><td>' . e($t['responsible_name']) . '</td><td>' . status_badge('task_status', $t['status']) . '</td><td>' . fmt_dt($t['done_at']) . '</td><td>';
                if ($canEdit) {
                    $h .= '<button class="btn btn-sm btn-light" data-bs-toggle="collapse" data-bs-target="#t' . $t['id'] . '"><i class="bi bi-pencil"></i></button>';
                }
                $h .= '</td></tr>';
                if ($canEdit) {
                    $h .= '<tr class="collapse" id="t' . $t['id'] . '"><td colspan="6"><form method="post" action="' . e(url('visits', ['action' => 'task'])) . '" class="row g-2">' . csrf_field()
                        . '<input type="hidden" name="task_id" value="' . $t['id'] . '">'
                        . '<div class="col-md-3"><select class="form-select form-select-sm" name="status">' . label_options('task_status', $t['status'], false) . '</select></div>'
                        . '<div class="col-md-3"><input class="form-control form-control-sm" name="responsible_name" placeholder="Responsable désigné" value="' . e($t['responsible_name']) . '"></div>'
                        . '<div class="col-md-4"><input class="form-control form-control-sm" name="observations" placeholder="Observations" value="' . e($t['observations']) . '"></div>'
                        . '<div class="col-md-2"><button class="btn btn-sm btn-neo w-100">Mettre à jour</button></div></form></td></tr>';
                }
            }
            $h .= '</tbody></table></div><div class="small text-muted">Détails : ' . (can('logistics.view') ? '<a href="' . e(url('logistics', ['visit' => $id])) . '">logistique</a> · ' : '') . (can('communication.view') ? '<a href="' . e(url('communication', ['visit' => $id])) . '">communication</a> · ' : '') . (can('qhse.view') ? '<a href="' . e(url('qhse', ['action' => 'visit', 'id' => $id])) . '">QHSE</a>' : '') . '</div>';
            echo card('<i class="bi bi-list-check"></i> État de préparation de la visite', $h);
        }

        if ($v['regularization_required'] && can('visits.decide')) {
            echo card('Régularisation administrative', '<p class="small">Cette visite a été autorisée selon une procédure accélérée ou dérogatoire. Enregistrez la régularisation une fois les avis manquants obtenus.</p>'
                . '<form method="post" action="' . e($link('regularize')) . '" class="d-flex gap-2">' . csrf_field() . '<input class="form-control" name="comment" placeholder="Commentaire" required><button class="btn btn-outline-success">Régulariser</button></form>');
        }
        if (!in_array($v['status'], ['refusee', 'annulee', 'cloturee'], true) && can('visits.create')) {
            echo '<details class="mb-3"><summary class="text-danger small">Annuler la demande</summary><form method="post" action="' . e($link('cancel')) . '" class="d-flex gap-2 mt-2" data-confirm="Annuler définitivement cette demande ?">' . csrf_field()
                . '<input class="form-control" name="comment" placeholder="Motif de l\'annulation" required><button class="btn btn-outline-danger">Annuler</button></form></details>';
        }

        // --- Historique
        $hist = all("SELECT a.created_at, a.action, a.username FROM audit_logs a WHERE (a.entity_type = 'visit_request' AND a.entity_id = ?)
                     OR (a.entity_type = 'visit_approval' AND a.entity_id IN (SELECT id FROM visit_approvals WHERE visit_request_id = ?))
                     OR (a.entity_type = 'visit_derogation' AND a.entity_id IN (SELECT id FROM visit_derogations WHERE visit_request_id = ?)) ORDER BY a.created_at, a.id", [(string) $id, $id, $id]);
        $h = '<ul class="timeline small">';
        foreach ($hist as $hh) {
            $h .= '<li><strong>' . e(str_replace('_', ' ', $hh['action'])) . '</strong> – ' . e($hh['username']) . ' <span class="text-muted">' . fmt_dt($hh['created_at']) . '</span></li>';
        }
        echo card('Historique du dossier', $h . '</ul>');
        ?>
      </div>
    </div>
    <?php
    return;
}

// =====================================================================
// Liste des demandes
// =====================================================================
$where = [];
$params = [];
$status = input('status');
if ($status === 'pending') {
    $where[] = "vr.status IN ('soumise','en_instruction','en_attente_decision')";
} elseif ($status && isset(LABELS['visit_status'][$status])) {
    $where[] = 'vr.status = ?';
    $params[] = $status;
}
if ($c = input_int('category_id')) {
    $where[] = 'vr.category_id = ?';
    $params[] = $c;
}
if ($q = input('q')) {
    $where[] = '(vr.reference LIKE ? OR vr.organization LIKE ? OR vr.representative_name LIKE ?)';
    array_push($params, "%$q%", "%$q%", "%$q%");
}
period_filter('COALESCE(vr.postponed_to, vr.desired_date)', $where, $params);
$rows = all('SELECT vr.*, vc.name cat FROM visit_requests vr JOIN visit_categories vc ON vc.id = vr.category_id' . where_sql($where) . ' ORDER BY vr.created_at DESC LIMIT 1000', $params);

echo page_header('Visites programmées', can('visits.create') ? btn_link(url('visits', ['action' => 'new']), 'Nouvelle demande', 'plus-lg') : '');
echo filter_bar([
    ffield('q', 'Recherche'),
    ffield('status', 'Statut', 'select', options(['pending' => 'En attente (tous circuits)'] + array_map(fn ($x) => $x[0], LABELS['visit_status']), $status, true, 'Tous')),
    ffield('category_id', 'Catégorie', 'select', options(array_column(all('SELECT id, name FROM visit_categories ORDER BY name'), 'name', 'id'), input('category_id'), true, 'Toutes')),
    ffield('date_from', 'Visite du', 'date'), ffield('date_to', 'au', 'date'),
], 'visits');
?>
<div class="card shadow-sm"><div class="card-body table-responsive">
<table class="table table-hover datatable" data-order='[[0,"desc"]]'>
  <thead><tr><th>Référence</th><th>Organisation</th><th>Catégorie</th><th>Date visite</th><th>Effectif</th><th>Statut</th><th>Étape</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): $cur = $r['status'] === 'en_instruction' ? visit_current_step((int) $r['id']) : null; ?>
    <tr>
      <td><a href="<?= e(url('visits', ['action' => 'view', 'id' => $r['id']])) ?>"><strong><?= e($r['reference']) ?></strong></a><?= $r['is_urgent'] ? ' <span class="badge bg-danger">URG</span>' : '' ?></td>
      <td><?= e($r['organization']) ?><div class="small text-muted"><?= e($r['representative_name']) ?></div></td>
      <td><?= e($r['cat']) ?></td>
      <td data-order="<?= e($r['postponed_to'] ?: $r['desired_date']) ?>"><?= fmt_d($r['postponed_to'] ?: $r['desired_date']) ?> <?= e(substr($r['desired_time'], 0, 5)) ?></td>
      <td><?= (int) $r['announced_count'] ?><?= $r['authorized_count'] ? ' / ' . (int) $r['authorized_count'] : '' ?></td>
      <td><?= status_badge('visit_status', $r['status']) ?></td>
      <td class="small"><?= $cur ? 'Avis ' . e(label('approval_step', $cur['step'])) : '' ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="7"><?= empty_state('Aucune demande de visite.') ?></td></tr><?php endif; ?>
  </tbody>
</table>
</div></div>
