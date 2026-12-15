<?php
declare(strict_types=1);

/** MODULE 8 – Zones d'accès (13) */

$uid = user_id();
$id = input_int('id');

if (is_post()) {
    require_perm('zones.manage');
    switch ($action) {
        case 'save':
            $code = strtoupper((string) input('code'));
            if (!preg_match('/^[A-Z0-9_]{2,30}$/', $code) || !input('name') || !isset(LABELS['zone_level'][input('access_level')])) {
                throw new BusinessRuleException('Code (2 à 30 caractères), nom et niveau d\'accès obligatoires.');
            }
            $row = ['code' => $code, 'name' => input('name'), 'access_level' => input('access_level'), 'description' => input('description'),
                'conditions' => input('conditions'), 'is_active' => input('is_active') ? 1 : 0];
            if ($id) {
                $old = one('SELECT * FROM zones WHERE id = ?', [$id]);
                update('zones', $row, 'id = ?', [$id]);
                audit('modification', 'Zones', 'zone', $id, $old, $row);
            } else {
                $id = insert('zones', $row);
                audit('creation', 'Zones', 'zone', $id, null, $row);
            }
            flash('success', 'Zone enregistrée.');
            redirect('zones', ['action' => 'view', 'id' => $id]);

        case 'grant':
            $from = input_datetime('valid_from');
            $to = input_datetime('valid_to');
            if (!$from || !$to || $to < $from) {
                throw new BusinessRuleException('Période de validité invalide.');
            }
            $subject = (string) input('subject');
            $sid = input_int('subject_id');
            $col = ['visitor' => 'visitor_id', 'visit' => 'visit_request_id', 'authorization' => 'contractor_authorization_id', 'spontaneous' => 'spontaneous_visit_id'][$subject] ?? null;
            if (!$col || !$sid) {
                throw new BusinessRuleException('Bénéficiaire invalide.');
            }
            $table = ['visitor_id' => 'visitors', 'visit_request_id' => 'visit_requests', 'contractor_authorization_id' => 'contractor_authorizations', 'spontaneous_visit_id' => 'spontaneous_visits'][$col];
            if (!val("SELECT id FROM `$table` WHERE id = ?", [$sid])) {
                throw new BusinessRuleException('Bénéficiaire introuvable.');
            }
            $row = ['zone_id' => $id, $col => $sid, 'valid_from' => $from, 'valid_to' => $to, 'conditions' => input('conditions'), 'granted_by' => $uid];
            $pid = insert('access_permissions', $row);
            audit('autorisation_zone', 'Zones', 'access_permission', $pid, null, $row);
            flash('success', 'Autorisation d\'accès à la zone enregistrée.');
            redirect('zones', ['action' => 'view', 'id' => $id]);

        case 'revoke':
            $pid = input_int('permission_id');
            q('UPDATE access_permissions SET revoked_at = NOW(), revoked_by = ? WHERE id = ? AND revoked_at IS NULL', [$uid, $pid]);
            audit('revocation_zone', 'Zones', 'access_permission', $pid, null, ['motif' => input('reason')]);
            flash('success', 'Autorisation révoquée.');
            redirect('zones', ['action' => 'view', 'id' => $id]);
    }
    abort(404);
}

if ($action === 'new' || $action === 'edit') {
    require_perm('zones.manage');
    $z = $id ? one('SELECT * FROM zones WHERE id = ?', [$id]) : ['is_active' => 1];
    echo page_header($id ? 'Modifier la zone' : 'Nouvelle zone', btn_link(url('zones'), 'Retour', 'arrow-left', 'btn-light'));
    echo '<form method="post" class="card shadow-sm" action="' . e(url('zones', ['action' => 'save', 'id' => $id])) . '"><div class="card-body row g-3">' . csrf_field()
        . field('code', 'Code', $z['code'] ?? null, ['required' => true, 'col' => 'col-md-2'])
        . field('name', 'Nom', $z['name'] ?? null, ['required' => true, 'col' => 'col-md-5'])
        . field('access_level', 'Classification', null, ['type' => 'select', 'required' => true, 'col' => 'col-md-3', 'options' => label_options('zone_level', $z['access_level'] ?? null)])
        . field('is_active', 'Active', $z['is_active'], ['type' => 'checkbox', 'col' => 'col-md-2'])
        . field('description', 'Description', $z['description'] ?? null, ['col' => 'col-12'])
        . field('conditions', 'Conditions d\'accès (EPI, accompagnement, habilitation…)', $z['conditions'] ?? null, ['type' => 'textarea', 'col' => 'col-12'])
        . '</div><div class="card-footer text-end"><button class="btn btn-neo">Enregistrer</button></div></form>';
    return;
}

if ($action === 'view') {
    $z = one('SELECT * FROM zones WHERE id = ?', [$id]) ?? throw new BusinessRuleException('Zone introuvable.');
    $perms = all("SELECT ap.*, u.full_name granted,
                    COALESCE(CONCAT(v.last_name, ' ', v.first_name), CONCAT('Visite ', vr.reference, ' – ', vr.organization), CONCAT(ca.reference, ' – ', w.last_name, ' ', w.first_name), CONCAT('Visite ', sv.reference)) subject
                  FROM access_permissions ap LEFT JOIN users u ON u.id = ap.granted_by
                  LEFT JOIN visitors v ON v.id = ap.visitor_id LEFT JOIN visit_requests vr ON vr.id = ap.visit_request_id
                  LEFT JOIN contractor_authorizations ca ON ca.id = ap.contractor_authorization_id LEFT JOIN contractor_workers w ON w.id = ca.worker_id
                  LEFT JOIN spontaneous_visits sv ON sv.id = ap.spontaneous_visit_id
                  WHERE ap.zone_id = ? ORDER BY ap.revoked_at IS NULL DESC, ap.valid_to DESC LIMIT 500", [$id]);
    $logs = all("SELECT l.*, u.full_name, COALESCE(v.last_name, w.last_name) last_name, COALESCE(v.first_name, w.first_name) first_name FROM zone_access_logs l
                 JOIN users u ON u.id = l.agent_id JOIN visitor_movements m ON m.id = l.movement_id LEFT JOIN visitors v ON v.id = m.visitor_id LEFT JOIN contractor_workers w ON w.id = m.worker_id
                 WHERE l.zone_id = ? ORDER BY l.created_at DESC LIMIT 100", [$id]);
    echo page_header($z['name'], btn_link(url('zones'), 'Liste', 'arrow-left', 'btn-light') . (can('zones.manage') ? btn_link(url('zones', ['action' => 'edit', 'id' => $id]), 'Modifier', 'pencil', 'btn-outline-primary') : ''),
        status_badge('zone_level', $z['access_level']) . ' ' . e($z['code']));
    echo '<div class="row g-3"><div class="col-lg-4">' . card('Zone', kv(['Classification' => status_badge('zone_level', $z['access_level']), 'Description' => e($z['description']), 'Conditions' => '<span class="text-pre">' . e($z['conditions']) . '</span>', 'Active' => $z['is_active'] ? 'Oui' : 'Non']));
    if ($z['access_level'] === 'general') {
        echo '<div class="alert alert-info small">Zone en accès général : accessible à toute personne régulièrement entrée sur le site.</div>';
    }
    if (can('zones.manage')) {
        $subjects = [];
        foreach (all("SELECT a.id, CONCAT(a.reference, ' – ', w.last_name, ' ', w.first_name) n FROM contractor_authorizations a JOIN contractor_workers w ON w.id = a.worker_id WHERE a.status IN ('en_preparation','en_attente_validation','autorise') ORDER BY a.id DESC LIMIT 300") as $r) {
            $subjects['authorization:' . $r['id']] = 'Prestataire : ' . $r['n'];
        }
        foreach (all("SELECT id, CONCAT(reference, ' – ', organization) n FROM visit_requests WHERE status = 'autorisee' AND COALESCE(postponed_to, desired_date) >= CURDATE()") as $r) {
            $subjects['visit:' . $r['id']] = 'Visite : ' . $r['n'];
        }
        foreach (all("SELECT s.id, CONCAT(s.reference, ' – ', v.last_name, ' ', v.first_name) n FROM spontaneous_visits s JOIN visitors v ON v.id = s.visitor_id WHERE DATE(s.arrival_at) = CURDATE() AND s.status IN ('acceptee','entree')") as $r) {
            $subjects['spontaneous:' . $r['id']] = 'Visite spontanée : ' . $r['n'];
        }
        echo card('Accorder un accès', '<form method="post" action="' . e(url('zones', ['action' => 'grant', 'id' => $id])) . '" class="row g-2" onsubmit="const [s,i]=this.target_subject.value.split(\':\');this.subject.value=s;this.subject_id.value=i;">' . csrf_field()
            . '<input type="hidden" name="subject"><input type="hidden" name="subject_id">'
            . field('target_subject', 'Bénéficiaire', null, ['type' => 'select', 'required' => true, 'col' => 'col-12', 'options' => options($subjects)])
            . field('valid_from', 'Du', date('Y-m-d\T00:00'), ['type' => 'datetime-local', 'required' => true])
            . field('valid_to', 'Au', date('Y-m-d\T23:59'), ['type' => 'datetime-local', 'required' => true])
            . field('conditions', 'Conditions', null, ['col' => 'col-12'])
            . '<div class="col-12"><button class="btn btn-neo">Accorder</button></div></form>');
    }
    echo '</div><div class="col-lg-8">';
    $h = '<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Bénéficiaire</th><th>Validité</th><th>Conditions</th><th>Accordé par</th><th></th></tr></thead><tbody>';
    foreach ($perms as $p) {
        $active = !$p['revoked_at'] && $p['valid_to'] >= now();
        $h .= '<tr class="' . ($active ? '' : 'text-muted') . '"><td>' . e($p['subject']) . '</td><td>' . fmt_dt($p['valid_from']) . ' → ' . fmt_dt($p['valid_to']) . '</td><td>' . e($p['conditions']) . '</td><td>' . e($p['granted']) . '</td><td>'
            . ($p['revoked_at'] ? '<span class="badge bg-secondary">Révoquée</span>' : ($active && can('zones.manage') ? post_button(url('zones', ['action' => 'revoke', 'id' => $id]), 'Révoquer', ['permission_id' => $p['id']], 'btn-sm btn-outline-danger', 'Révoquer cet accès ?') : ($active ? '' : '<span class="badge bg-light text-dark">Échue</span>')))
            . '</td></tr>';
    }
    echo card('Autorisations sur la zone', $perms ? $h . '</tbody></table></div>' : empty_state('Aucune autorisation.'));
    $h = '<table class="table table-sm"><thead><tr><th>Date</th><th>Personne</th><th>Résultat</th><th>Motif</th><th>Agent</th></tr></thead><tbody>';
    foreach ($logs as $l) {
        $h .= '<tr><td>' . fmt_dt($l['created_at']) . '</td><td>' . e(person_name($l)) . '</td><td>' . ($l['result'] === 'autorise' ? '<span class="badge bg-success">Autorisé</span>' : '<span class="badge bg-danger">Refusé</span>') . '</td><td class="small">' . e($l['reason']) . '</td><td>' . e($l['full_name']) . '</td></tr>';
    }
    echo card('Contrôles d\'accès enregistrés', $logs ? $h . '</tbody></table>' : empty_state('Aucun contrôle.')) . '</div></div>';
    return;
}

$rows = all("SELECT z.*, (SELECT COUNT(*) FROM access_permissions ap WHERE ap.zone_id = z.id AND ap.revoked_at IS NULL AND NOW() BETWEEN ap.valid_from AND ap.valid_to) active_perms,
             (SELECT COUNT(*) FROM zone_access_logs l WHERE l.zone_id = z.id AND l.result = 'refuse' AND l.created_at >= CURDATE() - INTERVAL 30 DAY) refusals
             FROM zones z ORDER BY z.is_active DESC, z.name");
echo page_header('Zones d\'accès', can('zones.manage') ? btn_link(url('zones', ['action' => 'new']), 'Nouvelle zone', 'plus-lg') : '',
    'Le contrôle informatique des zones ne constitue pas à lui seul un verrouillage physique : il s\'appuie sur la surveillance humaine.');
echo '<div class="row g-3">';
foreach ($rows as $z) {
    echo '<div class="col-md-6 col-xl-3"><a class="kpi-link" href="' . e(url('zones', ['action' => 'view', 'id' => $z['id']])) . '"><div class="card shadow-sm h-100' . ($z['is_active'] ? '' : ' opacity-50') . '"><div class="card-body">'
        . '<div class="d-flex justify-content-between"><h6 class="mb-1">' . e($z['name']) . '</h6><small class="text-muted">' . e($z['code']) . '</small></div>' . status_badge('zone_level', $z['access_level'])
        . '<div class="small text-muted mt-2">' . e(mb_strimwidth((string) $z['conditions'], 0, 90, '…')) . '</div>'
        . '<div class="d-flex gap-3 mt-2 small"><span><i class="bi bi-key"></i> ' . (int) $z['active_perms'] . ' accès actifs</span>' . ($z['refusals'] ? '<span class="text-danger"><i class="bi bi-x-octagon"></i> ' . (int) $z['refusals'] . ' refus (30 j)</span>' : '') . '</div>'
        . '</div></div></a></div>';
}
echo '</div>';
