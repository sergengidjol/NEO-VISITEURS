<?php
declare(strict_types=1);

/** MODULE 12 – QHSE : préparation des visites, inductions, EPI, formations, habilitations (17) */

$uid = user_id();
$id = input_int('id');

if (is_post()) {
    require_perm('qhse.manage');
    switch ($action) {
        case 'save_prep':
            $rec = one("SELECT * FROM qhse_records WHERE visit_request_id = ? AND record_type = 'preparation_visite'", [$id]);
            $row = ['epi_required' => input('epi_required'), 'epi_available' => input_int('epi_available'), 'induction_video' => input('induction_video'),
                'induction_guide' => input('induction_guide'), 'details' => input('details'), 'risks' => input('risks'),
                'status' => input('ready') ? 'valide' : 'en_attente', 'verified_by' => input('ready') ? $uid : null, 'verified_at' => input('ready') ? now() : null];
            if ($rec) {
                update('qhse_records', $row, 'id = ?', [$rec['id']]);
            } else {
                insert('qhse_records', $row + ['record_type' => 'preparation_visite', 'visit_request_id' => $id, 'label' => 'Préparation QHSE – ' . val('SELECT reference FROM visit_requests WHERE id = ?', [$id]), 'created_by' => $uid]);
            }
            $v = visit_get((int) $id);
            if ((int) $row['epi_available'] < (int) ($v['authorized_count'] ?? 0) && $row['epi_required']) {
                flash('warning', 'Attention : EPI disponibles (' . (int) $row['epi_available'] . ') inférieurs à l\'effectif autorisé (' . (int) $v['authorized_count'] . ').');
            }
            audit('preparation_qhse', 'QHSE', 'visit_request', $id, $rec, $row);
            flash('success', 'Préparation QHSE enregistrée.');
            redirect('qhse', ['action' => 'visit', 'id' => $id]);

        case 'save_induction':
            require_fields(['done_at' => 'Date et heure', 'responsible_name' => 'Responsable']);
            $row = ['visit_request_id' => input_int('visit_request_id'), 'worker_id' => input_int('worker_id'), 'done_at' => input_datetime('done_at') ?? now(),
                'responsible_name' => input('responsible_name'), 'participants' => input('participants'), 'participants_count' => max(1, (int) input_int('participants_count')),
                'support' => input('support'), 'observations' => input('observations'), 'created_by' => $uid];
            if (!$row['visit_request_id'] && !$row['worker_id']) {
                throw new BusinessRuleException('Rattachez l\'induction à une visite ou à un travailleur.');
            }
            $iid = insert('inductions', $row);
            audit('induction', 'QHSE', 'induction', $iid, null, $row);
            flash('success', 'Induction confirmée.');
            redirect_back('qhse');

        case 'save_record':
            require_fields(['record_type' => 'Type', 'label' => 'Libellé']);
            if (!isset(LABELS['qhse_type'][input('record_type')]) || input('record_type') === 'preparation_visite') {
                throw new BusinessRuleException('Type de justificatif invalide.');
            }
            $status = (string) input('status', 'en_attente');
            if (!isset(LABELS['qhse_status'][$status])) {
                throw new BusinessRuleException('Statut invalide.');
            }
            $validUntil = input_date('valid_until');
            if ($status === 'valide' && $validUntil && $validUntil < today()) {
                throw new BusinessRuleException('Un justificatif échu ne peut pas être déclaré valide.');
            }
            $row = ['record_type' => input('record_type'), 'label' => input('label'), 'details' => input('details'), 'epi_required' => input('epi_required'),
                'issued_on' => input_date('issued_on'), 'valid_until' => $validUntil, 'is_mandatory' => input('is_mandatory') ? 1 : 0, 'status' => $status];
            if ($status === 'valide' || $status === 'refuse') {
                $row += ['verified_by' => $uid, 'verified_at' => now()];
            }
            if ($f = store_upload('document', 'documents/qhse')) {
                $row['document_path'] = $f['path'];
            }
            if ($id) {
                $old = one('SELECT * FROM qhse_records WHERE id = ?', [$id]);
                update('qhse_records', $row, 'id = ?', [$id]);
                audit('modification', 'QHSE', 'qhse_record', $id, $old, $row);
                $wid = $old['worker_id'];
            } else {
                $wid = (int) input_int('worker_id');
                worker_get($wid);
                $id = insert('qhse_records', $row + ['worker_id' => $wid, 'created_by' => $uid]);
                audit('creation', 'QHSE', 'qhse_record', $id, null, $row);
            }
            flash('success', 'Justificatif enregistré.');
            redirect('contractors', ['action' => 'worker', 'id' => $wid]);
    }
    abort(404);
}

if ($action === 'visit') {
    $v = visit_get((int) $id);
    $rec = one("SELECT * FROM qhse_records WHERE visit_request_id = ? AND record_type = 'preparation_visite'", [$id]) ?? [];
    $qa = one("SELECT * FROM visit_approvals WHERE visit_request_id = ? AND step = 'QHSE'", [$id]);
    $inds = all('SELECT i.*, u.full_name FROM inductions i JOIN users u ON u.id = i.created_by WHERE i.visit_request_id = ? ORDER BY i.done_at', [$id]);
    echo page_header('QHSE – ' . $v['reference'], btn_link(url('qhse'), 'QHSE', 'arrow-left', 'btn-light') . btn_link(url('visits', ['action' => 'view', 'id' => $id]), 'Dossier', 'folder2-open', 'btn-outline-secondary'),
        e($v['organization']) . ' – ' . fmt_d(visit_effective_date($v)) . ' – ' . (int) ($v['authorized_count'] ?? $v['announced_count']) . ' personne(s)');
    $ro = !can('qhse.manage');
    echo '<div class="row g-3"><div class="col-lg-7"><form method="post" class="card shadow-sm" action="' . e(url('qhse', ['action' => 'save_prep', 'id' => $id])) . '"><div class="card-header"><strong>Préparation de la visite</strong></div><div class="card-body row g-3">' . csrf_field()
        . ($qa && $qa['status'] !== 'en_attente' ? '<div class="col-12 small alert alert-light border mb-0"><strong>Avis QHSE :</strong> ' . e(label('approval_status', $qa['status'])) . ' – ' . e($qa['comment']) . '</div>' : '')
        . field('epi_required', 'EPI nécessaires', $rec['epi_required'] ?? $qa['epi_required'] ?? null, ['type' => 'textarea', 'rows' => 2, 'col' => 'col-md-8'])
        . field('epi_available', 'Nombre d\'équipements disponibles', $rec['epi_available'] ?? null, ['type' => 'number', 'col' => 'col-md-4', 'attrs' => ['min' => 0]])
        . field('induction_video', 'Vidéo d\'induction (référence / fichier)', $rec['induction_video'] ?? null)
        . field('induction_guide', 'Guide d\'induction', $rec['induction_guide'] ?? null)
        . field('details', 'Consignes particulières', $rec['details'] ?? $qa['induction_instructions'] ?? null, ['type' => 'textarea', 'rows' => 2, 'col' => 'col-12'])
        . field('risks', 'Risques identifiés', $rec['risks'] ?? null, ['type' => 'textarea', 'rows' => 2, 'col' => 'col-12'])
        . field('ready', 'Préparation QHSE terminée', ($rec['status'] ?? '') === 'valide', ['type' => 'checkbox', 'col' => 'col-12'])
        . '</div>' . ($ro ? '' : '<div class="card-footer text-end"><button class="btn btn-neo">Enregistrer</button></div>') . '</form></div><div class="col-lg-5">';
    $h = '<ul class="timeline">';
    foreach ($inds as $i) {
        $h .= '<li class="ok"><strong>' . fmt_dt($i['done_at']) . '</strong> – ' . e($i['responsible_name']) . '<br>' . (int) $i['participants_count'] . ' participant(s) · ' . e($i['support']) . ($i['participants'] ? '<div class="small">' . e($i['participants']) . '</div>' : '') . ($i['observations'] ? '<div class="small text-muted">' . e($i['observations']) . '</div>' : '') . '</li>';
    }
    $h = $inds ? $h . '</ul>' : empty_state('Induction non encore réalisée.');
    if (!$ro) {
        $h .= induction_form(['visit_request_id' => $id], (int) ($v['authorized_count'] ?? $v['announced_count']));
    }
    echo card('Induction', $h) . '</div></div>';
    return;
}

if ($action === 'new_record' || $action === 'record') {
    require_perm('qhse.manage');
    $r = $id ? one('SELECT * FROM qhse_records WHERE id = ?', [$id]) : ['worker_id' => input_int('worker_id'), 'status' => 'en_attente', 'record_type' => 'formation_securite', 'is_mandatory' => 1];
    $w = worker_get((int) $r['worker_id']);
    echo page_header(($id ? 'Justificatif' : 'Nouveau justificatif') . ' – ' . person_name($w), btn_link(url('contractors', ['action' => 'worker', 'id' => $w['id']]), 'Retour', 'arrow-left', 'btn-light'), e($w['contractor_name']));
    echo '<form method="post" enctype="multipart/form-data" class="card shadow-sm" action="' . e(url('qhse', ['action' => 'save_record', 'id' => $id])) . '"><div class="card-body row g-3">' . csrf_field()
        . '<input type="hidden" name="worker_id" value="' . (int) $w['id'] . '">'
        . field('record_type', 'Type', null, ['type' => 'select', 'required' => true, 'col' => 'col-md-4', 'options' => options(array_map(fn ($x) => $x[0], array_diff_key(LABELS['qhse_type'], ['preparation_visite' => 1])), $r['record_type'], false)])
        . field('label', 'Libellé', $r['label'] ?? null, ['required' => true, 'col' => 'col-md-8', 'attrs' => ['placeholder' => 'Ex. Formation sécurité site NEO, Habilitation électrique B1V…']])
        . field('issued_on', 'Délivré le', $r['issued_on'] ?? null, ['type' => 'date', 'col' => 'col-md-3'])
        . field('valid_until', 'Valable jusqu\'au', $r['valid_until'] ?? null, ['type' => 'date', 'col' => 'col-md-3'])
        . field('status', 'Vérification', null, ['type' => 'select', 'col' => 'col-md-3', 'options' => label_options('qhse_status', $r['status'], false)])
        . field('is_mandatory', 'Obligatoire pour intervenir', $r['is_mandatory'], ['type' => 'checkbox', 'col' => 'col-md-3'])
        . field('epi_required', 'EPI requis', $r['epi_required'] ?? null, ['col' => 'col-md-6'])
        . '<div class="col-md-6"><label class="form-label">Document justificatif</label><input class="form-control" type="file" name="document" accept=".pdf,.jpg,.jpeg,.png">'
        . (!empty($r['document_path']) ? '<div class="form-text"><a href="' . e(file_url('qhse', (int) $id)) . '" target="_blank">Document actuel</a></div>' : '') . '</div>'
        . field('details', 'Observations', $r['details'] ?? null, ['type' => 'textarea', 'rows' => 2, 'col' => 'col-12'])
        . '</div><div class="card-footer text-end"><button class="btn btn-neo">Enregistrer</button></div></form>';
    return;
}

/** Formulaire de confirmation d'induction. */
function induction_form(array $hidden, int $count = 1): string
{
    $h = '<form method="post" class="border-top pt-3 mt-2 row g-2" action="' . e(url('qhse', ['action' => 'save_induction'])) . '">' . csrf_field();
    foreach ($hidden as $k => $v) {
        $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    }
    return $h . '<h6 class="mb-0">Confirmer une induction</h6>'
        . field('done_at', 'Date et heure', date('Y-m-d\TH:i'), ['type' => 'datetime-local', 'required' => true])
        . field('responsible_name', 'Responsable', current_user()['full_name'], ['required' => true])
        . field('participants_count', 'Nombre de participants', (string) $count, ['type' => 'number', 'attrs' => ['min' => 1]])
        . field('support', 'Support utilisé', 'Vidéo d\'induction')
        . field('participants', 'Participants concernés', null, ['col' => 'col-12'])
        . field('observations', 'Observations', null, ['col' => 'col-12'])
        . '<div class="col-12"><button class="btn btn-success">Induction réalisée</button></div></form>';
}

// Tableau de bord QHSE
$days = (int) setting('authorization_alert_days', '7');
$visits = all("SELECT vr.id, vr.reference, vr.organization, COALESCE(vr.postponed_to, vr.desired_date) d, vr.authorized_count, q.status prep, q.epi_available,
               (SELECT COUNT(*) FROM inductions i WHERE i.visit_request_id = vr.id) inductions
               FROM visit_requests vr LEFT JOIN qhse_records q ON q.visit_request_id = vr.id AND q.record_type = 'preparation_visite'
               WHERE vr.status = 'autorisee' AND COALESCE(vr.postponed_to, vr.desired_date) >= CURDATE() - INTERVAL 1 DAY ORDER BY d");
$pendingOpinions = all("SELECT vr.id, vr.reference, vr.organization FROM visit_requests vr WHERE vr.status = 'en_instruction'
                        AND (SELECT a.step FROM visit_approvals a WHERE a.visit_request_id = vr.id AND a.status = 'en_attente' ORDER BY a.step_order LIMIT 1) = 'QHSE'");
$docs = all("SELECT q.*, w.first_name, w.last_name, c.name contractor FROM qhse_records q JOIN contractor_workers w ON w.id = q.worker_id JOIN contractors c ON c.id = w.contractor_id
             WHERE q.status = 'en_attente' OR (q.valid_until IS NOT NULL AND q.valid_until <= CURDATE() + INTERVAL ? DAY AND q.status <> 'refuse') ORDER BY q.status = 'en_attente' DESC, q.valid_until", [$days]);
$noTraining = all("SELECT w.id, w.first_name, w.last_name, c.name contractor FROM contractor_workers w JOIN contractors c ON c.id = w.contractor_id
                   WHERE w.status = 'actif' AND NOT EXISTS (SELECT 1 FROM qhse_records q WHERE q.worker_id = w.id AND q.record_type = 'formation_securite' AND q.status = 'valide' AND (q.valid_until IS NULL OR q.valid_until >= CURDATE()))");
echo page_header('Espace QHSE');
echo '<div class="row g-3"><div class="col-xl-7">';
$h = '<table class="table table-sm align-middle"><thead><tr><th>Visite</th><th>Date</th><th>Effectif</th><th>Préparation</th><th>EPI</th><th>Induction</th></tr></thead><tbody>';
foreach ($visits as $v) {
    $h .= '<tr><td><a href="' . e(url('qhse', ['action' => 'visit', 'id' => $v['id']])) . '">' . e($v['reference']) . '</a><div class="small text-muted">' . e($v['organization']) . '</div></td><td>' . fmt_d($v['d']) . '</td><td>' . (int) $v['authorized_count'] . '</td>'
        . '<td>' . ($v['prep'] === 'valide' ? '<span class="badge bg-success">Prête</span>' : '<span class="badge bg-warning text-dark">À préparer</span>') . '</td>'
        . '<td>' . ($v['epi_available'] !== null ? ((int) $v['epi_available'] >= (int) $v['authorized_count'] ? '<span class="text-success">' : '<span class="text-danger">') . (int) $v['epi_available'] . '</span>' : '—') . '</td>'
        . '<td>' . ($v['inductions'] ? '<i class="bi bi-check-circle-fill text-success"></i>' : '<i class="bi bi-circle text-muted"></i>') . '</td></tr>';
}
echo card('Visites autorisées à préparer', $visits ? $h . '</tbody></table>' : empty_state('Aucune visite à venir.'));
$h = '';
foreach ($pendingOpinions as $p) {
    $h .= '<a class="list-group-item list-group-item-action" href="' . e(url('visits', ['action' => 'view', 'id' => $p['id']])) . '">' . e($p['reference']) . ' – ' . e($p['organization']) . '</a>';
}
echo card('Avis QHSE attendus', $h ? '<div class="list-group list-group-flush">' . $h . '</div>' : empty_state('Aucun avis en attente.', 'check2-circle'));
echo '</div><div class="col-xl-5">';
$h = '';
foreach ($docs as $d) {
    $h .= '<a class="list-group-item list-group-item-action" href="' . e(url('qhse', ['action' => 'record', 'id' => $d['id']])) . '"><div class="d-flex justify-content-between"><span>' . e(person_name($d)) . ' <small class="text-muted">' . e($d['contractor']) . '</small></span>' . status_badge('qhse_status', $d['status']) . '</div><small>' . e(label('qhse_type', $d['record_type'])) . ' – ' . e($d['label']) . ($d['valid_until'] ? ' – <span class="' . ($d['valid_until'] < today() ? 'text-danger' : 'text-warning') . '">fin ' . fmt_d($d['valid_until']) . '</span>' : '') . '</small></a>';
}
echo card('Justificatifs à vérifier / arrivant à expiration', $h ? '<div class="list-group list-group-flush">' . $h . '</div>' : empty_state('Rien à signaler.', 'check2-circle'));
$h = '';
foreach ($noTraining as $w) {
    $h .= '<a class="list-group-item list-group-item-action" href="' . e(url('contractors', ['action' => 'worker', 'id' => $w['id']])) . '">' . e(person_name($w)) . ' <small class="text-muted">' . e($w['contractor']) . '</small></a>';
}
echo card('Travailleurs actifs sans formation sécurité valide', $h ? '<div class="list-group list-group-flush">' . $h . '</div>' : empty_state('Tous les travailleurs actifs sont formés.', 'check2-circle'));
echo '</div></div>';
