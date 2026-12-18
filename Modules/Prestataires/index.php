<?php
declare(strict_types=1);

/** MODULE 5 – Prestataires : entreprises, travailleurs, référents, équipes et autorisations (10) */

$uid = user_id();
$id = input_int('id');

/** Un référent ne gère que les prestataires dont il a la charge (sauf gestionnaires sécurité / admin). */
function contractor_can_manage(array $c): bool
{
    return can('contractors.manage') && (can('contractors.authorize', 'admin.users', 'movements.entry') || (int) $c['referent_user_id'] === user_id());
}

if (is_post()) {
    switch ($action) {
        case 'save_contractor':
            require_perm('contractors.manage');
            require_fields(['name' => 'Raison sociale', 'referent_user_id' => 'Référent NEO']);
            if (!valid_email(input('email'))) {
                throw new BusinessRuleException('Adresse électronique invalide.');
            }
            $row = [
                'name' => input('name'), 'address' => input('address'), 'phone' => input('phone'), 'email' => input('email'),
                'manager_name' => input('manager_name'), 'services_nature' => input('services_nature'), 'contract_reference' => input('contract_reference'),
                'contract_start' => input_date('contract_start'), 'contract_end' => input_date('contract_end'),
                'contract_status' => isset(LABELS['contract_status'][input('contract_status')]) ? input('contract_status') : 'actif',
            ];
            if ($row['contract_start'] && $row['contract_end'] && $row['contract_end'] < $row['contract_start']) {
                throw new BusinessRuleException('La fin du contrat doit être postérieure à son début.');
            }
            $ref = (int) input_int('referent_user_id');
            tx(function () use (&$id, $row, $ref, $uid) {
                if ($id) {
                    $old = contractor_get($id);
                    update('contractors', $row, 'id = ?', [$id]);
                    audit('modification', 'Prestataires', 'contractor', $id, array_intersect_key($old, $row), $row);
                    contractor_set_referent($id, $ref, $uid, input('referent_reason') ?? 'Mise à jour de la fiche');
                } else {
                    $id = insert('contractors', $row + ['referent_user_id' => $ref, 'created_by' => $uid]);
                    insert('contractor_referents', ['contractor_id' => $id, 'user_id' => $ref, 'start_at' => now(), 'assigned_by' => $uid, 'reason' => 'Création']);
                    audit('creation', 'Prestataires', 'contractor', $id, null, $row);
                }
            });
            flash('success', 'Entreprise enregistrée.');
            redirect('contractors', ['action' => 'view', 'id' => $id]);

        case 'save_worker':
            require_perm('contractors.manage');
            require_fields(['last_name' => 'Nom', 'first_name' => 'Prénom', 'contractor_id' => 'Entreprise employeur']);
            $c = contractor_get((int) input_int('contractor_id'));
            $row = [
                'contractor_id' => (int) $c['id'], 'last_name' => mb_strtoupper((string) input('last_name')), 'first_name' => input('first_name'),
                'phone' => input('phone'), 'id_type' => input('id_type'), 'id_number' => input('id_number'), 'function_title' => input('function_title'),
                'external_manager' => input('external_manager'), 'referent_user_id' => input_int('referent_user_id') ?? $c['referent_user_id'],
                'intervention_start' => input_date('intervention_start'), 'intervention_end' => input_date('intervention_end'), 'notes' => input('notes'),
            ];
            $id = tx(function () use ($id, $row, $uid) {
                if ($id) {
                    $old = worker_get($id);
                    update('contractor_workers', $row, 'id = ?', [$id]);
                    audit('modification', 'Prestataires', 'contractor_worker', $id, array_intersect_key($old, $row), $row);
                } else {
                    $id = insert('contractor_workers', $row + ['created_by' => $uid]);
                    audit('creation', 'Prestataires', 'contractor_worker', $id, null, $row);
                }
                if ($photo = input('photo_data')) {
                    identification_save_photo('worker', $id, $photo, $uid);
                }
                return $id;
            });
            flash('success', 'Fiche du travailleur enregistrée.');
            redirect('contractors', ['action' => 'worker', 'id' => $id]);

        case 'worker_status':
            require_perm('contractors.manage');
            worker_set_status((int) $id, (string) input('status'), $uid, input('reason'));
            flash('success', 'Statut du travailleur mis à jour.');
            redirect_back('contractors');

        case 'save_authorization':
            require_perm('contractors.manage');
            require_fields(['worker_id' => 'Travailleur', 'activity' => 'Activité', 'start_date' => 'Début', 'end_date' => 'Fin', 'referent_user_id' => 'Référent']);
            $aid = authorization_create([
                'worker_id' => input_int('worker_id'), 'intervention_id' => input_int('intervention_id'), 'activity' => input('activity'),
                'start_date' => input_date('start_date'), 'end_date' => input_date('end_date'), 'start_time' => input_time('start_time'), 'end_time' => input_time('end_time'),
                'referent_user_id' => input_int('referent_user_id'), 'qhse_conditions' => input('qhse_conditions'), 'zones' => (array) ($_POST['zones'] ?? []),
            ], $uid);
            if (input('submit_now')) {
                authorization_transition($aid, 'en_attente_validation', $uid);
            }
            flash('success', 'Autorisation créée.');
            redirect('contractors', ['action' => 'authorization', 'id' => $aid]);

        case 'auth_transition':
            $to = (string) input('to');
            require_perm(in_array($to, ['autorise', 'suspendu', 'cloture'], true) && !($to === 'cloture' && can('contractors.manage')) ? 'contractors.authorize' : 'contractors.manage');
            authorization_transition((int) $id, $to, $uid, input('reason'));
            flash('success', 'Autorisation : ' . label('authorization_status', $to) . '.');
            redirect('contractors', ['action' => 'authorization', 'id' => $id]);

        case 'auth_renew':
            require_perm('contractors.manage');
            $end = input_date('end_date');
            if (!$end) {
                throw new BusinessRuleException('Nouvelle date de fin obligatoire.');
            }
            $nid = authorization_renew((int) $id, $end, $uid, input_date('start_date'));
            flash('success', 'Demande de prolongation créée : soumettez-la à validation.');
            redirect('contractors', ['action' => 'authorization', 'id' => $nid]);

        case 'save_intervention':
            require_perm('contractors.manage');
            require_fields(['contractor_id' => 'Entreprise', 'title' => 'Intitulé', 'start_date' => 'Début', 'end_date' => 'Fin', 'referent_user_id' => 'Référent']);
            if (input_date('end_date') < input_date('start_date')) {
                throw new BusinessRuleException('Période invalide.');
            }
            $row = ['contractor_id' => input_int('contractor_id'), 'title' => input('title'), 'description' => input('description'),
                'referent_user_id' => input_int('referent_user_id'), 'start_date' => input_date('start_date'), 'end_date' => input_date('end_date')];
            $iid = insert('contractor_interventions', $row + ['reference' => next_reference('INT'), 'created_by' => $uid]);
            audit('creation', 'Prestataires', 'contractor_intervention', $iid, null, $row);
            flash('success', 'Intervention créée : ajoutez les membres de l\'équipe.');
            redirect('contractors', ['action' => 'intervention', 'id' => $iid]);

        case 'team_add':
            require_perm('contractors.manage');
            $iv = one('SELECT * FROM contractor_interventions WHERE id = ?', [$id]) ?? throw new BusinessRuleException('Intervention introuvable.');
            $zones = array_column(all('SELECT DISTINCT ap.zone_id FROM access_permissions ap JOIN contractor_authorizations a ON a.id = ap.contractor_authorization_id WHERE a.intervention_id = ? AND ap.revoked_at IS NULL', [$id]), 'zone_id');
            $zones = $_POST['zones'] ?? $zones;
            $workerIds = array_map('intval', (array) ($_POST['worker_ids'] ?? []));
            if (!$workerIds) {
                throw new BusinessRuleException('Sélectionnez au moins un travailleur.');
            }
            foreach ($workerIds as $wid) {
                $aid = authorization_create(['worker_id' => $wid, 'intervention_id' => $id, 'activity' => input('activity') ?? $iv['title'],
                    'start_date' => max($iv['start_date'], today()), 'end_date' => $iv['end_date'], 'start_time' => input_time('start_time'), 'end_time' => input_time('end_time'),
                    'referent_user_id' => $iv['referent_user_id'], 'zones' => (array) $zones], $uid);
                authorization_transition($aid, 'en_attente_validation', $uid);
                if ($rep = input_int('replaces_worker_id')) {
                    worker_set_status($rep, 'retire', $uid, 'Remplacé dans l\'intervention ' . $iv['reference'] . ' – ' . (input('reason') ?? ''));
                }
            }
            flash('success', count($workerIds) . ' travailleur(s) ajouté(s) à l\'équipe ; autorisations soumises à validation.');
            redirect('contractors', ['action' => 'intervention', 'id' => $id]);

        case 'team_remove':
            require_perm('contractors.manage');
            $aid = (int) input_int('authorization_id');
            $a = authorization_get($aid);
            if ((int) $a['intervention_id'] !== (int) $id) {
                throw new BusinessRuleException('Cette autorisation n\'appartient pas à l\'intervention.');
            }
            authorization_transition($aid, 'cloture', $uid, input('reason') ?? 'Retrait de l\'équipe');
            flash('success', 'Travailleur retiré de l\'intervention.');
            redirect('contractors', ['action' => 'intervention', 'id' => $id]);

        case 'referent':
            require_perm('contractors.manage');
            contractor_set_referent((int) $id, (int) input_int('referent_user_id'), $uid, input('reason'));
            flash('success', 'Référent NEO modifié ; l\'historique est conservé.');
            redirect('contractors', ['action' => 'view', 'id' => $id]);
    }
    abort(404);
}

$referentOpts = fn ($sel = null) => user_options($sel);

// =====================================================================
// Formulaires
// =====================================================================
if ($action === 'new' || $action === 'edit') {
    require_perm('contractors.manage');
    $c = $id ? contractor_get($id) : ['contract_status' => 'actif'];
    echo page_header($id ? 'Modifier ' . $c['name'] : 'Nouvelle entreprise prestataire', btn_link(url('contractors'), 'Retour', 'arrow-left', 'btn-light'));
    echo '<form method="post" class="card shadow-sm" action="' . e(url('contractors', ['action' => 'save_contractor', 'id' => $id])) . '"><div class="card-body row g-3">' . csrf_field()
        . field('name', 'Raison sociale', $c['name'] ?? null, ['required' => true])
        . field('services_nature', 'Nature des prestations', $c['services_nature'] ?? null)
        . field('address', 'Adresse', $c['address'] ?? null, ['col' => 'col-md-6'])
        . field('phone', 'Téléphone', $c['phone'] ?? null, ['col' => 'col-md-3'])
        . field('email', 'Adresse électronique', $c['email'] ?? null, ['type' => 'email', 'col' => 'col-md-3'])
        . field('manager_name', 'Responsable (entreprise)', $c['manager_name'] ?? null, ['col' => 'col-md-6'])
        . field('referent_user_id', 'Référent NEO (obligatoire)', null, ['type' => 'select', 'required' => true, 'col' => 'col-md-6', 'options' => $referentOpts($c['referent_user_id'] ?? null)])
        . ($id ? field('referent_reason', 'Motif en cas de changement de référent', null, ['col' => 'col-12']) : '')
        . field('contract_reference', 'Contrat ou convention', $c['contract_reference'] ?? null, ['col' => 'col-md-3'])
        . field('contract_start', 'Date de début', $c['contract_start'] ?? null, ['type' => 'date', 'col' => 'col-md-3'])
        . field('contract_end', 'Date de fin', $c['contract_end'] ?? null, ['type' => 'date', 'col' => 'col-md-3'])
        . field('contract_status', 'Statut du contrat', null, ['type' => 'select', 'col' => 'col-md-3', 'options' => label_options('contract_status', $c['contract_status'], false)])
        . '</div><div class="card-footer text-end"><button class="btn btn-neo">Enregistrer</button></div></form>';
    return;
}

if ($action === 'new_worker' || $action === 'edit_worker') {
    require_perm('contractors.manage');
    $w = $id ? worker_get($id) : ['contractor_id' => input_int('contractor_id')];
    echo page_header($id ? 'Modifier ' . person_name($w) : 'Nouveau travailleur externe', btn_link($w['contractor_id'] ? url('contractors', ['action' => 'view', 'id' => $w['contractor_id']]) : url('contractors'), 'Retour', 'arrow-left', 'btn-light'));
    ?>
    <form method="post" id="photo-form" action="<?= e(url('contractors', ['action' => 'save_worker', 'id' => $id])) ?>">
      <?= csrf_field() ?><input type="hidden" name="photo_data" id="photo_data">
      <div class="row g-3"><div class="col-lg-8"><div class="card shadow-sm"><div class="card-body row g-3">
        <?= field('contractor_id', 'Entreprise employeur', null, ['type' => 'select', 'required' => true, 'options' => options(array_column(all("SELECT id, name FROM contractors WHERE archived_at IS NULL ORDER BY name"), 'name', 'id'), $w['contractor_id'])]) ?>
        <?= field('function_title', 'Fonction', $w['function_title'] ?? null) ?>
        <?= field('last_name', 'Nom', $w['last_name'] ?? null, ['required' => true, 'col' => 'col-md-4']) ?>
        <?= field('first_name', 'Prénom', $w['first_name'] ?? null, ['required' => true, 'col' => 'col-md-4']) ?>
        <?= field('phone', 'Téléphone', $w['phone'] ?? null, ['col' => 'col-md-4']) ?>
        <?= field('id_type', 'Type de pièce', null, ['type' => 'select', 'col' => 'col-md-4', 'options' => options(ID_TYPES, $w['id_type'] ?? null)]) ?>
        <?= field('id_number', 'Référence de la pièce', $w['id_number'] ?? null, ['col' => 'col-md-4']) ?>
        <?= field('external_manager', 'Responsable externe', $w['external_manager'] ?? null, ['col' => 'col-md-4']) ?>
        <?= field('referent_user_id', 'Référent NEO', null, ['type' => 'select', 'col' => 'col-md-4', 'options' => $referentOpts($w['referent_user_id'] ?? null), 'help' => 'Par défaut : référent de l\'entreprise']) ?>
        <?= field('intervention_start', 'Début d\'intervention', $w['intervention_start'] ?? null, ['type' => 'date', 'col' => 'col-md-4']) ?>
        <?= field('intervention_end', 'Fin', $w['intervention_end'] ?? null, ['type' => 'date', 'col' => 'col-md-4']) ?>
        <?= field('notes', 'Notes', $w['notes'] ?? null, ['type' => 'textarea', 'rows' => 2, 'col' => 'col-12']) ?>
      </div><div class="card-footer text-end"><button class="btn btn-neo">Enregistrer</button></div></div></div>
      <div class="col-lg-4"><?= can('identification.capture') ? card('Photographie', camera_widget(false)) : '' ?>
        <div class="small text-muted">Formations, habilitations et justificatifs se gèrent depuis la fiche du travailleur (espace QHSE).</div></div></div>
    </form>
    <?php
    $pageScripts = ['Assets/js/camera.js'];
    return;
}

if ($action === 'new_authorization') {
    require_perm('contractors.manage');
    $w = worker_get((int) input_int('worker_id'));
    echo page_header('Nouvelle autorisation d\'intervention – ' . person_name($w), btn_link(url('contractors', ['action' => 'worker', 'id' => $w['id']]), 'Retour', 'arrow-left', 'btn-light'), e($w['contractor_name']));
    $issues = worker_qhse_issues((int) $w['id']);
    if ($issues) {
        echo '<div class="alert alert-warning"><strong>Justificatifs QHSE à régulariser avant validation :</strong><ul class="mb-0">' . implode('', array_map(fn ($i) => '<li>' . e($i) . '</li>', $issues)) . '</ul></div>';
    }
    echo '<form method="post" class="card shadow-sm" action="' . e(url('contractors', ['action' => 'save_authorization'])) . '"><div class="card-body row g-3">' . csrf_field()
        . '<input type="hidden" name="worker_id" value="' . (int) $w['id'] . '">'
        . field('activity', 'Activité', null, ['required' => true, 'col' => 'col-md-8'])
        . field('intervention_id', 'Intervention / équipe', null, ['type' => 'select', 'col' => 'col-md-4', 'options' => options(array_column(all("SELECT id, CONCAT(reference, ' – ', title) n FROM contractor_interventions WHERE contractor_id = ? AND status IN ('planifiee','en_cours')", [$w['contractor_id']]), 'n', 'id'), null, true, 'Aucune')])
        . field('start_date', 'Du', today(), ['type' => 'date', 'required' => true, 'col' => 'col-md-3'])
        . field('end_date', 'Au', $w['contract_end'] ?? null, ['type' => 'date', 'required' => true, 'col' => 'col-md-3'])
        . field('start_time', 'Horaires : de', null, ['type' => 'time', 'col' => 'col-md-3'])
        . field('end_time', 'à', null, ['type' => 'time', 'col' => 'col-md-3'])
        . field('referent_user_id', 'Référent NEO', null, ['type' => 'select', 'required' => true, 'options' => $referentOpts($w['referent_user_id'])])
        . field('zones', 'Zones autorisées', null, ['type' => 'select', 'multiple' => true, 'options' => options(array_column(all('SELECT id, name FROM zones WHERE is_active = 1 ORDER BY name'), 'name', 'id'), [], false), 'attrs' => ['size' => 6]])
        . field('qhse_conditions', 'Conditions QHSE (EPI, permis de travail…)', null, ['type' => 'textarea', 'col' => 'col-12'])
        . field('submit_now', 'Soumettre immédiatement à validation', '1', ['type' => 'checkbox', 'col' => 'col-12'])
        . '</div><div class="card-footer text-end"><button class="btn btn-neo">Créer l\'autorisation</button></div></form>';
    return;
}

// =====================================================================
// Fiches
// =====================================================================
if ($action === 'view') {
    $c = contractor_get($id);
    $workers = all("SELECT w.*, (SELECT COUNT(*) FROM visitor_movements m WHERE m.worker_id = w.id AND m.exit_at IS NULL) present,
                    (SELECT CONCAT(a.status, '|', a.end_date) FROM contractor_authorizations a WHERE a.worker_id = w.id ORDER BY a.end_date DESC LIMIT 1) last_auth
                    FROM contractor_workers w WHERE w.contractor_id = ? ORDER BY w.status, w.last_name", [$id]);
    $refs = all('SELECT r.*, u.full_name, a.full_name by_name FROM contractor_referents r JOIN users u ON u.id = r.user_id LEFT JOIN users a ON a.id = r.assigned_by WHERE r.contractor_id = ? ORDER BY r.start_at DESC', [$id]);
    $interventions = all('SELECT i.*, (SELECT COUNT(*) FROM contractor_authorizations a WHERE a.intervention_id = i.id AND a.status NOT IN (\'cloture\')) members FROM contractor_interventions i WHERE i.contractor_id = ? ORDER BY i.start_date DESC', [$id]);
    $manage = contractor_can_manage($c);
    echo page_header($c['name'], btn_link(url('contractors'), 'Liste', 'arrow-left', 'btn-light')
        . ($manage ? btn_link(url('contractors', ['action' => 'edit', 'id' => $id]), 'Modifier', 'pencil', 'btn-outline-primary') . btn_link(url('contractors', ['action' => 'new_worker', 'contractor_id' => $id]), 'Ajouter un travailleur', 'person-plus') . btn_link(url('contractors', ['action' => 'new_intervention', 'contractor_id' => $id]), 'Nouvelle intervention', 'people', 'btn-outline-secondary') : ''),
        status_badge('contract_status', $c['contract_status']));
    $presentCount = array_sum(array_column($workers, 'present'));
    echo '<div class="row g-3"><div class="col-lg-4">' . card('Entreprise', kv([
        'Prestations' => e($c['services_nature']), 'Adresse' => e($c['address']), 'Téléphone' => e($c['phone']), 'Courriel' => e($c['email']),
        'Responsable' => e($c['manager_name']), 'Référent NEO' => '<strong>' . e($c['referent_name']) . '</strong>',
        'Contrat' => e($c['contract_reference']), 'Période' => fmt_d($c['contract_start']) . ' → ' . fmt_d($c['contract_end']),
        'Effectif présent' => '<span class="badge bg-' . ($presentCount ? 'success' : 'secondary') . '">' . $presentCount . '</span>',
    ]));
    $h = '<ul class="timeline small">';
    foreach ($refs as $r) {
        $h .= '<li class="' . ($r['end_at'] ? '' : 'ok') . '"><strong>' . e($r['full_name']) . '</strong><br>' . fmt_d($r['start_at']) . ' → ' . ($r['end_at'] ? fmt_d($r['end_at']) : 'en cours') . ($r['reason'] ? '<br><span class="text-muted">' . e($r['reason']) . '</span>' : '') . '</li>';
    }
    $h .= '</ul>';
    if ($manage) {
        $h .= '<form method="post" action="' . e(url('contractors', ['action' => 'referent', 'id' => $id])) . '" class="mt-2">' . csrf_field() . '<select class="form-select form-select-sm mb-1" name="referent_user_id">' . $referentOpts($c['referent_user_id']) . '</select>'
            . '<input class="form-control form-control-sm mb-1" name="reason" placeholder="Motif du changement" required><button class="btn btn-sm btn-outline-primary">Changer de référent</button></form>';
    }
    echo card('Historique des référents', $h);
    echo '</div><div class="col-lg-8">';
    $h = '<div class="table-responsive"><table class="table table-sm align-middle datatable"><thead><tr><th></th><th>Nom</th><th>Fonction</th><th>Statut</th><th>Dernière autorisation</th><th>Présence</th></tr></thead><tbody>';
    foreach ($workers as $w) {
        [$as, $ae] = $w['last_auth'] ? explode('|', $w['last_auth']) : [null, null];
        $h .= '<tr><td>' . photo_tag($w['current_photo_id'] ? (int) $w['current_photo_id'] : null) . '</td><td><a href="' . e(url('contractors', ['action' => 'worker', 'id' => $w['id']])) . '">' . e(person_name($w)) . '</a></td><td>' . e($w['function_title']) . '</td><td>' . status_badge('worker_status', $w['status']) . '</td>'
            . '<td>' . ($as ? status_badge('authorization_status', $as) . ' <small>' . fmt_d($ae) . '</small>' : '<span class="text-muted">Aucune</span>') . '</td><td>' . ($w['present'] ? '<span class="badge bg-success">Présent</span>' : '') . '</td></tr>';
    }
    echo card('Travailleurs (' . count($workers) . ')', $workers ? $h . '</tbody></table></div>' : empty_state('Aucun travailleur.'));
    $h = '<div class="list-group list-group-flush">';
    foreach ($interventions as $i) {
        $h .= '<a class="list-group-item list-group-item-action" href="' . e(url('contractors', ['action' => 'intervention', 'id' => $i['id']])) . '"><strong>' . e($i['reference']) . '</strong> – ' . e($i['title']) . ' <span class="small text-muted">' . fmt_d($i['start_date']) . ' → ' . fmt_d($i['end_date']) . ' · ' . (int) $i['members'] . ' membre(s)</span></a>';
    }
    echo card('Interventions / équipes', $interventions ? $h . '</div>' : empty_state('Aucune intervention.')) . '</div></div>';
    return;
}

if ($action === 'worker') {
    $w = worker_get($id);
    $c = contractor_get((int) $w['contractor_id']);
    $manage = contractor_can_manage($c);
    $auths = all('SELECT a.*, u.full_name referent FROM contractor_authorizations a JOIN users u ON u.id = a.referent_user_id WHERE a.worker_id = ? ORDER BY a.end_date DESC', [$id]);
    $docs = all('SELECT q.*, u.full_name verifier FROM qhse_records q LEFT JOIN users u ON u.id = q.verified_by WHERE q.worker_id = ? ORDER BY q.record_type, q.valid_until DESC', [$id]);
    $mvs = all('SELECT * FROM visitor_movements WHERE worker_id = ? ORDER BY entry_at DESC LIMIT 20', [$id]);
    [$ok, $reasons] = worker_entry_check($id);
    $present = person_is_present('travailleur', $id);
    $acts = btn_link(url('contractors', ['action' => 'view', 'id' => $w['contractor_id']]), $w['contractor_name'], 'arrow-left', 'btn-light');
    if ($manage) {
        $acts .= btn_link(url('contractors', ['action' => 'edit_worker', 'id' => $id]), 'Modifier', 'pencil', 'btn-outline-primary')
            . btn_link(url('contractors', ['action' => 'new_authorization', 'worker_id' => $id]), 'Nouvelle autorisation', 'file-earmark-check');
    }
    if (can('qhse.manage')) {
        $acts .= btn_link(url('qhse', ['action' => 'new_record', 'worker_id' => $id]), 'Justificatif QHSE', 'file-earmark-plus', 'btn-outline-secondary');
    }
    if (!$present && $ok && can('movements.entry')) {
        $acts .= btn_link(url('movements', ['action' => 'entry', 'worker_id' => $id, 'person_type' => 'travailleur']), 'Entrée', 'box-arrow-in-right', 'btn-success');
    }
    echo page_header(person_name($w), $acts, status_badge('worker_status', $w['status']) . ' ' . e($w['contractor_name']));
    ?>
    <div class="row g-3">
      <div class="col-lg-4">
        <div class="card shadow-sm mb-3"><div class="card-body text-center">
          <?= photo_tag($w['current_photo_id'] ? (int) $w['current_photo_id'] : null, 'avatar-lg mb-2') ?>
          <?php if (can('identification.capture')): ?><div><a class="small" href="<?= e(url('identification', ['action' => 'capture', 'type' => 'worker', 'id' => $id])) ?>"><i class="bi bi-camera"></i> Photographier</a></div><?php endif; ?>
          <div class="check-result mt-3 small <?= $ok ? 'bg-success-subtle text-success-emphasis' : 'bg-danger-subtle text-danger-emphasis' ?>">
            <?= $present ? '<i class="bi bi-geo-alt"></i> Présent sur site' : ($ok ? '<i class="bi bi-check-circle"></i> Entrée autorisée aujourd\'hui' : '<i class="bi bi-x-octagon"></i> Entrée non autorisée') ?>
            <?php if (!$ok): ?><ul class="text-start fw-normal mb-0 mt-1"><?php foreach ($reasons as $r): ?><li><?= e($r) ?></li><?php endforeach; ?></ul><?php endif; ?>
          </div>
        </div></div>
        <?= card('Fiche individuelle', kv([
            'Fonction' => e($w['function_title']), 'Téléphone' => e($w['phone']), 'Pièce' => e((ID_TYPES[$w['id_type']] ?? $w['id_type']) . ' ' . $w['id_number']),
            'Responsable externe' => e($w['external_manager']), 'Référent NEO' => e($w['referent_name']),
            'Intervention' => fmt_d($w['intervention_start']) . ' → ' . fmt_d($w['intervention_end']), 'Statut' => status_badge('worker_status', $w['status']) . ($w['status_reason'] ? '<br><small>' . e($w['status_reason']) . '</small>' : ''),
            'Notes' => e($w['notes']),
        ])) ?>
        <?php if ($manage): ?>
          <?= card('Gestion de l\'équipe', '<form method="post" action="' . e(url('contractors', ['action' => 'worker_status', 'id' => $id])) . '" data-confirm="Modifier le statut de ce travailleur ?">' . csrf_field()
              . '<select class="form-select mb-2" name="status">' . label_options('worker_status', $w['status'], false) . '</select>'
              . '<input class="form-control mb-2" name="reason" placeholder="Motif (obligatoire sauf réactivation)"><button class="btn btn-outline-warning w-100">Appliquer</button>'
              . '<div class="form-text">Suspendre ou retirer un travailleur suspend ou clôture ses autorisations en cours.</div></form>') ?>
        <?php endif; ?>
      </div>
      <div class="col-lg-8">
        <?php
        $h = '<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Référence</th><th>Activité</th><th>Période</th><th>Horaires</th><th>Statut</th></tr></thead><tbody>';
        foreach ($auths as $a) {
            $h .= '<tr><td><a href="' . e(url('contractors', ['action' => 'authorization', 'id' => $a['id']])) . '">' . e($a['reference']) . '</a></td><td>' . e($a['activity']) . '</td><td>' . fmt_d($a['start_date']) . ' → ' . fmt_d($a['end_date']) . '</td><td>'
                . ($a['start_time'] ? e(substr($a['start_time'], 0, 5) . '–' . substr((string) $a['end_time'], 0, 5)) : 'Libres') . '</td><td>' . status_badge('authorization_status', $a['status']) . '</td></tr>';
        }
        echo card('Autorisations d\'intervention', $auths ? $h . '</tbody></table></div>' : empty_state('Aucune autorisation.'));
        $h = '<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Type</th><th>Libellé</th><th>Validité</th><th>Statut</th><th>Vérifié par</th><th></th></tr></thead><tbody>';
        foreach ($docs as $d) {
            $exp = $d['valid_until'] && $d['valid_until'] < today();
            $h .= '<tr><td>' . status_badge('qhse_type', $d['record_type']) . ($d['is_mandatory'] ? ' <i class="bi bi-asterisk text-danger" title="Obligatoire"></i>' : '') . '</td><td>' . e($d['label']) . '</td><td class="' . ($exp ? 'text-danger' : '') . '">' . fmt_d($d['valid_until']) . '</td><td>' . status_badge('qhse_status', $d['status']) . '</td><td>' . e($d['verifier']) . '</td><td>'
                . ($d['document_path'] ? '<a href="' . e(file_url('qhse', (int) $d['id'])) . '" target="_blank"><i class="bi bi-paperclip"></i></a>' : '') . (can('qhse.manage') ? ' <a href="' . e(url('qhse', ['action' => 'record', 'id' => $d['id']])) . '"><i class="bi bi-pencil"></i></a>' : '') . '</td></tr>';
        }
        echo card('Formations, habilitations et justificatifs', $docs ? $h . '</tbody></table></div>' : empty_state('Aucun justificatif. Les justificatifs obligatoires doivent être vérifiés avant l\'autorisation.'));
        $h = '';
        foreach ($mvs as $m) {
            $h .= '<li class="list-group-item"><a href="' . e(url('movements', ['action' => 'view', 'id' => $m['id']])) . '">' . fmt_dt($m['entry_at']) . '</a> → ' . ($m['exit_at'] ? fmt_dt($m['exit_at']) : '<span class="text-success">présent</span>') . ' ' . status_badge('movement_status', $m['status']) . '</li>';
        }
        echo card('Derniers mouvements', $h ? '<ul class="list-group list-group-flush">' . $h . '</ul>' : empty_state('Aucun mouvement.'));
        ?>
      </div>
    </div>
    <?php
    return;
}

if ($action === 'authorization') {
    $a = authorization_get($id);
    $zones = all('SELECT z.name, z.access_level, ap.valid_from, ap.valid_to FROM access_permissions ap JOIN zones z ON z.id = ap.zone_id WHERE ap.contractor_authorization_id = ? AND ap.revoked_at IS NULL', [$id]);
    $validator = $a['validated_by'] ? val('SELECT full_name FROM users WHERE id = ?', [$a['validated_by']]) : null;
    $issues = worker_qhse_issues((int) $a['worker_id'], max(today(), $a['start_date']));
    $link = url('contractors', ['action' => 'auth_transition', 'id' => $id]);
    $btn = function (string $to, string $lbl, string $cls, bool $reason = false) use ($link) {
        return '<form method="post" action="' . e($link) . '" class="d-inline-flex gap-1 me-1 mb-1"' . ($reason ? '' : ' data-confirm="' . e($lbl) . ' ?"') . '>' . csrf_field() . '<input type="hidden" name="to" value="' . e($to) . '">'
            . ($reason ? '<input class="form-control form-control-sm" name="reason" placeholder="Motif" required>' : '') . '<button class="btn btn-sm ' . $cls . ' text-nowrap">' . e($lbl) . '</button></form>';
    };
    $acts = '';
    if (can('contractors.manage') && $a['status'] === 'en_preparation') $acts .= $btn('en_attente_validation', 'Soumettre à validation', 'btn-neo');
    if (can('contractors.authorize') && $a['status'] === 'en_attente_validation') $acts .= $btn('autorise', 'Valider (autoriser)', 'btn-success') . $btn('en_preparation', 'Renvoyer en préparation', 'btn-outline-secondary', true);
    if (can('contractors.authorize') && $a['status'] === 'autorise') $acts .= $btn('suspendu', 'Suspendre', 'btn-warning', true);
    if (can('contractors.authorize') && $a['status'] === 'suspendu') $acts .= $btn('autorise', 'Lever la suspension', 'btn-success');
    if ((can('contractors.manage') || can('contractors.authorize')) && $a['status'] !== 'cloture') $acts .= $btn('cloture', 'Clôturer (fin de prestation)', 'btn-outline-dark', true);
    echo page_header('Autorisation ' . $a['reference'], btn_link(url('contractors', ['action' => 'worker', 'id' => $a['worker_id']]), person_name($a), 'arrow-left', 'btn-light'), status_badge('authorization_status', $a['status']));
    echo '<div class="row g-3"><div class="col-lg-7">' . card('Autorisation d\'intervention', kv([
        'Personne' => '<a href="' . e(url('contractors', ['action' => 'worker', 'id' => $a['worker_id']])) . '">' . e(person_name($a)) . '</a> ' . status_badge('worker_status', $a['worker_status']),
        'Entreprise' => e($a['contractor_name']), 'Activité' => e($a['activity']),
        'Période autorisée' => fmt_d($a['start_date']) . ' → ' . fmt_d($a['end_date']),
        'Horaires' => $a['start_time'] ? e(substr($a['start_time'], 0, 5) . ' – ' . substr((string) $a['end_time'], 0, 5)) : 'Non restreints',
        'Zones autorisées' => implode(' ', array_map(fn ($z) => '<span class="zone-chip ok">' . e($z['name']) . '</span>', $zones)) ?: '<span class="text-muted">Zones en accès général uniquement</span>',
        'Référent' => e($a['referent_name']), 'Conditions QHSE' => '<span class="text-pre">' . e($a['qhse_conditions']) . '</span>',
        'Validation' => $validator ? e($validator) . ' – ' . fmt_dt($a['validated_at']) : null,
        'Motif / statut' => e($a['status_reason']),
        'Renouvellement de' => $a['renewed_from_id'] ? '<a href="' . e(url('contractors', ['action' => 'authorization', 'id' => $a['renewed_from_id']])) . '">autorisation précédente</a>' : null,
    ]), '') . '</div><div class="col-lg-5">';
    if ($issues && in_array($a['status'], ['en_preparation', 'en_attente_validation'], true)) {
        echo '<div class="alert alert-warning small"><strong>Pré-requis QHSE non satisfaits :</strong><ul class="mb-0">' . implode('', array_map(fn ($i) => '<li>' . e($i) . '</li>', $issues)) . '</ul></div>';
    }
    echo card('Actions', $acts ?: '<span class="text-muted">Aucune action disponible.</span>');
    if (can('contractors.manage') && in_array($a['status'], ['autorise', 'expire', 'suspendu'], true)) {
        echo card('Demander une prolongation / un renouvellement', '<form method="post" action="' . e(url('contractors', ['action' => 'auth_renew', 'id' => $id])) . '" class="row g-2">' . csrf_field()
            . field('start_date', 'Nouveau début', null, ['type' => 'date', 'help' => 'Par défaut : lendemain de l\'échéance'])
            . field('end_date', 'Nouvelle fin', null, ['type' => 'date', 'required' => true])
            . '<div class="col-12"><button class="btn btn-outline-primary">Créer la demande</button></div></form>');
    }
    echo '</div></div>';
    return;
}

if ($action === 'new_intervention') {
    require_perm('contractors.manage');
    $cid = input_int('contractor_id');
    echo page_header('Nouvelle intervention', btn_link(url('contractors', ['action' => 'view', 'id' => $cid]), 'Retour', 'arrow-left', 'btn-light'));
    echo '<form method="post" class="card shadow-sm" action="' . e(url('contractors', ['action' => 'save_intervention'])) . '"><div class="card-body row g-3">' . csrf_field()
        . field('contractor_id', 'Entreprise', null, ['type' => 'select', 'required' => true, 'options' => options(array_column(all('SELECT id, name FROM contractors ORDER BY name'), 'name', 'id'), $cid)])
        . field('title', 'Intitulé', null, ['required' => true])
        . field('start_date', 'Début', today(), ['type' => 'date', 'required' => true, 'col' => 'col-md-3'])
        . field('end_date', 'Fin', null, ['type' => 'date', 'required' => true, 'col' => 'col-md-3'])
        . field('referent_user_id', 'Référent NEO', null, ['type' => 'select', 'required' => true, 'options' => $referentOpts($cid ? val('SELECT referent_user_id FROM contractors WHERE id = ?', [$cid]) : null)])
        . field('description', 'Description', null, ['type' => 'textarea', 'col' => 'col-12'])
        . '</div><div class="card-footer text-end"><button class="btn btn-neo">Créer</button></div></form>';
    return;
}

if ($action === 'intervention') {
    $iv = one('SELECT i.*, c.name contractor, u.full_name referent FROM contractor_interventions i JOIN contractors c ON c.id = i.contractor_id JOIN users u ON u.id = i.referent_user_id WHERE i.id = ?', [$id]) ?? throw new BusinessRuleException('Intervention introuvable.');
    $members = all("SELECT a.*, w.first_name, w.last_name, w.status wstatus, w.current_photo_id, (SELECT COUNT(*) FROM visitor_movements m WHERE m.worker_id = w.id AND m.exit_at IS NULL) present
                    FROM contractor_authorizations a JOIN contractor_workers w ON w.id = a.worker_id WHERE a.intervention_id = ? ORDER BY a.status = 'cloture', w.last_name", [$id]);
    $inTeam = array_column(array_filter($members, fn ($m) => $m['status'] !== 'cloture'), 'worker_id');
    $candidates = all("SELECT id, CONCAT(last_name, ' ', first_name) n FROM contractor_workers WHERE contractor_id = ? AND status = 'actif' ORDER BY last_name", [$iv['contractor_id']]);
    $candidates = array_filter($candidates, fn ($c) => !in_array($c['id'], $inTeam));
    echo page_header('Intervention ' . $iv['reference'], btn_link(url('contractors', ['action' => 'view', 'id' => $iv['contractor_id']]), $iv['contractor'], 'arrow-left', 'btn-light'), e($iv['title']));
    $presentNow = array_sum(array_column($members, 'present'));
    echo '<div class="row g-3"><div class="col-lg-8">';
    $h = '<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th></th><th>Membre</th><th>Autorisation</th><th>Statut</th><th>Présence</th><th></th></tr></thead><tbody>';
    foreach ($members as $m) {
        $h .= '<tr class="' . ($m['status'] === 'cloture' ? 'text-muted' : '') . '"><td>' . photo_tag($m['current_photo_id'] ? (int) $m['current_photo_id'] : null) . '</td><td><a href="' . e(url('contractors', ['action' => 'worker', 'id' => $m['worker_id']])) . '">' . e(person_name($m)) . '</a> ' . ($m['wstatus'] !== 'actif' ? status_badge('worker_status', $m['wstatus']) : '') . '</td>'
            . '<td><a href="' . e(url('contractors', ['action' => 'authorization', 'id' => $m['id']])) . '">' . e($m['reference']) . '</a></td><td>' . status_badge('authorization_status', $m['status']) . '</td><td>' . ($m['present'] ? '<span class="badge bg-success">Présent</span>' : '') . '</td><td class="text-end">';
        if ($m['status'] !== 'cloture' && can('contractors.manage')) {
            $h .= '<form method="post" class="d-inline" action="' . e(url('contractors', ['action' => 'team_remove', 'id' => $id])) . '" data-confirm="Retirer ce membre de l\'équipe (clôture de son autorisation) ?">' . csrf_field() . '<input type="hidden" name="authorization_id" value="' . $m['id'] . '"><input type="hidden" name="reason" value="Retrait de l\'équipe"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-person-dash"></i></button></form> '
                . post_button(url('contractors', ['action' => 'worker_status', 'id' => $m['worker_id']]), '', ['status' => 'suspendu', 'reason' => 'Suspension dans l\'intervention ' . $iv['reference']], 'btn-sm btn-outline-warning', 'Suspendre ce travailleur ?', 'pause-circle');
        }
        $h .= '</td></tr>';
    }
    echo card('Équipe – ' . count($inTeam) . ' membre(s) actif(s), ' . $presentNow . ' présent(s)', $members ? $h . '</tbody></table></div>' : empty_state('Aucun membre.'));
    echo '</div><div class="col-lg-4">' . card('Intervention', kv(['Entreprise' => e($iv['contractor']), 'Période' => fmt_d($iv['start_date']) . ' → ' . fmt_d($iv['end_date']), 'Référent' => e($iv['referent']), 'Statut' => status_badge('intervention_status', $iv['status']), 'Description' => e($iv['description'])]));
    $activeMembers = [];
    foreach ($members as $m) {
        if ($m['status'] !== 'cloture') {
            $activeMembers[$m['worker_id']] = person_name($m);
        }
    }
    if (can('contractors.manage') && $candidates) {
        echo card('Ajouter / remplacer un membre', '<form method="post" action="' . e(url('contractors', ['action' => 'team_add', 'id' => $id])) . '">' . csrf_field()
            . '<select class="form-select mb-2" name="worker_ids[]" multiple size="5" required>' . options(array_column($candidates, 'n', 'id'), [], false) . '</select>'
            . '<select class="form-select mb-2" name="replaces_worker_id"><option value="">— Remplace (facultatif) —</option>' . options($activeMembers, null, false) . '</select>'
            . '<input class="form-control mb-2" name="reason" placeholder="Motif du remplacement">'
            . '<div class="form-text mb-2">Les autorisations reprennent la période et les zones de l\'intervention et sont soumises à validation.</div>'
            . '<button class="btn btn-neo w-100"><i class="bi bi-person-plus"></i> Ajouter à l\'équipe</button></form>');
    }
    echo '</div></div>';
    return;
}

// =====================================================================
// Listes
// =====================================================================
if ($action === 'workers') {
    $q = input('q');
    $where = ['1=1'];
    $params = [];
    if ($q) { $where[] = "(CONCAT(w.last_name,' ',w.first_name) LIKE ? OR c.name LIKE ? OR w.id_number LIKE ?)"; array_push($params, "%$q%", "%$q%", "%$q%"); }
    if (($s = input('status')) && isset(LABELS['worker_status'][$s])) { $where[] = 'w.status = ?'; $params[] = $s; }
    $rows = all('SELECT w.*, c.name contractor, (SELECT COUNT(*) FROM visitor_movements m WHERE m.worker_id = w.id AND m.exit_at IS NULL) present
                 FROM contractor_workers w JOIN contractors c ON c.id = w.contractor_id WHERE ' . implode(' AND ', $where) . ' ORDER BY w.last_name LIMIT 1000', $params);
    echo page_header('Travailleurs externes', btn_link(url('contractors'), 'Entreprises', 'building', 'btn-light') . btn_link(url('contractors', ['action' => 'authorizations']), 'Autorisations', 'file-earmark-check', 'btn-light'));
    echo filter_bar([ffield('q', 'Nom, entreprise, pièce', 'text', '', 'col-md-4'), ffield('status', 'Statut', 'select', label_options('worker_status', input('status')))], 'contractors', ['action' => 'workers']);
    echo '<div class="card shadow-sm"><div class="card-body table-responsive"><table class="table table-hover align-middle datatable"><thead><tr><th></th><th>Nom</th><th>Entreprise</th><th>Fonction</th><th>Statut</th><th>Accès aujourd\'hui</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        [$ok] = worker_entry_check((int) $r['id']);
        echo '<tr><td>' . photo_tag($r['current_photo_id'] ? (int) $r['current_photo_id'] : null) . '</td><td><a href="' . e(url('contractors', ['action' => 'worker', 'id' => $r['id']])) . '"><strong>' . e(person_name($r)) . '</strong></a></td><td>' . e($r['contractor']) . '</td><td>' . e($r['function_title']) . '</td><td>' . status_badge('worker_status', $r['status']) . '</td>'
            . '<td>' . ($r['present'] ? '<span class="badge bg-success">Présent</span>' : ($ok ? '<span class="badge bg-info text-dark">Autorisé</span>' : '<span class="badge bg-danger">Non autorisé</span>')) . '</td>'
            . '<td class="text-end">' . (!$r['present'] && $ok && can('movements.entry') ? '<a class="btn btn-sm btn-success" href="' . e(url('movements', ['action' => 'entry', 'worker_id' => $r['id'], 'person_type' => 'travailleur'])) . '"><i class="bi bi-box-arrow-in-right"></i> Entrée</a>' : '') . '</td></tr>';
    }
    echo '</tbody></table></div></div>';
    return;
}

if ($action === 'authorizations') {
    $where = [];
    $params = [];
    if (($s = input('status')) && isset(LABELS['authorization_status'][$s])) { $where[] = 'a.status = ?'; $params[] = $s; }
    if ($cid = input_int('contractor_id')) { $where[] = 'a.contractor_id = ?'; $params[] = $cid; }
    if (input('expiring')) { $where[] = "a.status = 'autorise' AND a.end_date BETWEEN CURDATE() AND CURDATE() + INTERVAL ? DAY"; $params[] = (int) setting('authorization_alert_days', '7'); }
    $rows = all('SELECT a.*, w.first_name, w.last_name, c.name contractor, u.full_name referent FROM contractor_authorizations a JOIN contractor_workers w ON w.id = a.worker_id
                 JOIN contractors c ON c.id = a.contractor_id JOIN users u ON u.id = a.referent_user_id' . where_sql($where) . ' ORDER BY a.end_date DESC LIMIT 2000', $params);
    echo page_header('Autorisations d\'intervention', btn_link(url('contractors'), 'Entreprises', 'building', 'btn-light') . btn_link(url('contractors', ['action' => 'authorizations', 'expiring' => 1]), 'Arrivant à expiration', 'hourglass-bottom', 'btn-outline-warning'));
    echo filter_bar([ffield('status', 'Statut', 'select', label_options('authorization_status', input('status'))),
        ffield('contractor_id', 'Entreprise', 'select', options(array_column(all('SELECT id, name FROM contractors ORDER BY name'), 'name', 'id'), input('contractor_id'), true, 'Toutes'))], 'contractors', ['action' => 'authorizations']);
    echo '<div class="card shadow-sm"><div class="card-body table-responsive"><table class="table table-hover datatable" data-order=\'[[4,"asc"]]\'><thead><tr><th>Référence</th><th>Personne</th><th>Entreprise</th><th>Activité</th><th>Fin</th><th>Référent</th><th>Statut</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr><td><a href="' . e(url('contractors', ['action' => 'authorization', 'id' => $r['id']])) . '">' . e($r['reference']) . '</a></td><td>' . e(person_name($r)) . '</td><td>' . e($r['contractor']) . '</td><td>' . e($r['activity']) . '</td><td data-order="' . e($r['end_date']) . '">' . fmt_d($r['end_date']) . '</td><td>' . e($r['referent']) . '</td><td>' . status_badge('authorization_status', $r['status']) . '</td></tr>';
    }
    echo '</tbody></table></div></div>';
    return;
}

// Liste des entreprises
$rows = all("SELECT c.*, u.full_name referent,
             (SELECT COUNT(*) FROM contractor_workers w WHERE w.contractor_id = c.id AND w.status = 'actif') workers,
             (SELECT COUNT(*) FROM visitor_movements m JOIN contractor_workers w ON w.id = m.worker_id WHERE w.contractor_id = c.id AND m.exit_at IS NULL) present
             FROM contractors c JOIN users u ON u.id = c.referent_user_id WHERE c.archived_at IS NULL ORDER BY c.name");
echo page_header('Entreprises prestataires', btn_link(url('contractors', ['action' => 'workers']), 'Travailleurs', 'people', 'btn-light') . btn_link(url('contractors', ['action' => 'authorizations']), 'Autorisations', 'file-earmark-check', 'btn-light')
    . (can('contractors.manage') ? btn_link(url('contractors', ['action' => 'new']), 'Nouvelle entreprise', 'plus-lg') : ''));
echo '<div class="card shadow-sm"><div class="card-body table-responsive"><table class="table table-hover datatable"><thead><tr><th>Raison sociale</th><th>Prestations</th><th>Référent NEO</th><th>Fin de contrat</th><th>Statut</th><th>Travailleurs actifs</th><th>Présents</th></tr></thead><tbody>';
foreach ($rows as $r) {
    echo '<tr><td><a href="' . e(url('contractors', ['action' => 'view', 'id' => $r['id']])) . '"><strong>' . e($r['name']) . '</strong></a></td><td>' . e($r['services_nature']) . '</td><td>' . e($r['referent']) . '</td><td data-order="' . e($r['contract_end']) . '">' . fmt_d($r['contract_end']) . '</td><td>' . status_badge('contract_status', $r['contract_status']) . '</td><td>' . (int) $r['workers'] . '</td><td>' . ($r['present'] ? '<span class="badge bg-success">' . (int) $r['present'] . '</span>' : '0') . '</td></tr>';
}
echo '</tbody></table></div></div>';
