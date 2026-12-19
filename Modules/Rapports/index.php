<?php
declare(strict_types=1);

/** MODULE 16 – Rapports et statistiques, exports PDF / Excel / CSV (21) */

$seeSensitive = can('incidents.sensitive');
$from = input_date('date_from') ?? date('Y-m-01');
$to = input_date('date_to') ?? today();
if ($to < $from) {
    [$from, $to] = [$to, $from];
}
$p = [$from . ' 00:00:00', $to . ' 23:59:59'];
$dt = fn (?string $v) => $v ? fmt_dt($v) : '';
$lbl = fn (string $g) => fn (?string $v) => $v === null ? '' : label($g, $v);

/**
 * Catalogue des rapports : [titre, groupe, SQL, paramètres, en-têtes, formateurs de colonnes, période utilisée ?]
 * Chaque requête renvoie les colonnes dans l'ordre des en-têtes.
 */
$reports = [
    'presences' => ['Personnes présentes sur le site', 'Sécurité',
        "SELECT CONCAT(COALESCE(v.last_name, w.last_name), ' ', COALESCE(v.first_name, w.first_name)), m.person_type, COALESCE(c.name, v.organization),
                COALESCE(vr.reference, sv.reference, ca.reference), m.entry_at, m.entry_point, b.number, eu.full_name
         FROM visitor_movements m LEFT JOIN visitors v ON v.id = m.visitor_id LEFT JOIN contractor_workers w ON w.id = m.worker_id
         LEFT JOIN contractors c ON c.id = w.contractor_id LEFT JOIN visit_requests vr ON vr.id = m.visit_request_id
         LEFT JOIN spontaneous_visits sv ON sv.id = m.spontaneous_visit_id LEFT JOIN contractor_authorizations ca ON ca.id = m.contractor_authorization_id
         LEFT JOIN badge_assignments ba ON ba.movement_id = m.id AND ba.returned_at IS NULL AND ba.return_state IS NULL LEFT JOIN badges b ON b.id = ba.badge_id
         JOIN users eu ON eu.id = m.entry_agent_id WHERE m.exit_at IS NULL ORDER BY m.entry_at",
        [], ['Nom', 'Type', 'Organisation', 'Dossier', 'Entrée', 'Point d\'entrée', 'Badge', 'Agent'], [1 => $lbl('person_type'), 4 => $dt], false],
    'movements' => ['Journal des entrées et sorties', 'Sécurité',
        "SELECT m.id, CONCAT(COALESCE(v.last_name, w.last_name), ' ', COALESCE(v.first_name, w.first_name)), m.person_type, COALESCE(c.name, v.organization),
                m.entry_at, m.entry_point, eu.full_name, m.exit_at, xu.full_name, m.status, IF(m.regularized, 'Oui', ''), IF(m.is_offline_entry, 'Oui', '')
         FROM visitor_movements m LEFT JOIN visitors v ON v.id = m.visitor_id LEFT JOIN contractor_workers w ON w.id = m.worker_id
         LEFT JOIN contractors c ON c.id = w.contractor_id JOIN users eu ON eu.id = m.entry_agent_id LEFT JOIN users xu ON xu.id = m.exit_agent_id
         WHERE m.entry_at BETWEEN ? AND ? ORDER BY m.entry_at",
        $p, ['N°', 'Nom', 'Type', 'Organisation', 'Entrée', 'Point', 'Agent entrée', 'Sortie', 'Agent sortie', 'Statut', 'Régularisé', 'Registre papier'],
        [2 => $lbl('person_type'), 4 => $dt, 7 => $dt, 9 => $lbl('movement_status')], true],
    'anomalies' => ['Sorties non enregistrées et régularisations', 'Sécurité',
        "SELECT m.id, CONCAT(COALESCE(v.last_name, w.last_name), ' ', COALESCE(v.first_name, w.first_name)), m.entry_at, m.exit_at, m.status, m.regularization_reason
         FROM visitor_movements m LEFT JOIN visitors v ON v.id = m.visitor_id LEFT JOIN contractor_workers w ON w.id = m.worker_id
         WHERE (m.status = 'anomalie_sortie' OR m.regularized = 1 OR (m.exit_at IS NULL AND DATE(m.entry_at) < CURDATE())) AND m.entry_at BETWEEN ? AND ? ORDER BY m.entry_at",
        $p, ['N°', 'Nom', 'Entrée', 'Sortie', 'Statut', 'Motif de régularisation'], [2 => $dt, 3 => $dt, 4 => $lbl('movement_status')], true],
    'refusals' => ['Refus d\'accès', 'Sécurité',
        'SELECT r.refused_at, r.full_name, r.context, r.reason, u.full_name, r.observations FROM access_refusals r JOIN users u ON u.id = r.decided_by WHERE r.refused_at BETWEEN ? AND ? ORDER BY r.refused_at',
        $p, ['Date', 'Personne', 'Contexte', 'Motif', 'Décidé par', 'Observations'], [0 => $dt], true],
    'visits' => ['Visites programmées', 'Visites',
        "SELECT vr.reference, vr.organization, vc.name, COALESCE(vr.postponed_to, vr.desired_date), vr.announced_count, vr.authorized_count, d.name, vr.status,
                (SELECT COUNT(DISTINCT m.visitor_id) FROM visitor_movements m WHERE m.visit_request_id = vr.id), IF(vr.is_urgent, 'Oui', ''),
                IF(EXISTS(SELECT 1 FROM visit_derogations dg WHERE dg.visit_request_id = vr.id), 'Oui', '')
         FROM visit_requests vr JOIN visit_categories vc ON vc.id = vr.category_id LEFT JOIN departments d ON d.id = vr.host_department_id
         WHERE COALESCE(vr.postponed_to, vr.desired_date) BETWEEN ? AND ? ORDER BY 4",
        [$from, $to], ['Référence', 'Organisation', 'Catégorie', 'Date', 'Annoncés', 'Autorisés', 'Service', 'Statut', 'Entrés', 'Urgente', 'Dérogation'],
        [3 => fn ($v) => fmt_d($v), 7 => $lbl('visit_status')], true],
    'derogations' => ['Dérogations accordées', 'Visites',
        'SELECT vr.reference, vr.organization, dg.approval_step, dg.reason, dg.valid_until, u.full_name, dg.decided_at FROM visit_derogations dg JOIN visit_requests vr ON vr.id = dg.visit_request_id JOIN users u ON u.id = dg.decided_by WHERE dg.decided_at BETWEEN ? AND ? ORDER BY dg.decided_at',
        $p, ['Visite', 'Organisation', 'Étape', 'Justification', 'Valable jusqu\'au', 'Accordée par', 'Date'], [2 => $lbl('approval_step'), 4 => $dt, 6 => $dt], true],
    'spontaneous' => ['Visites spontanées', 'Visites',
        "SELECT sv.reference, sv.arrival_at, CONCAT(v.last_name, ' ', v.first_name), v.organization, sv.motif, d.name, sv.status, u.full_name, sv.host_comment
         FROM spontaneous_visits sv JOIN visitors v ON v.id = sv.visitor_id JOIN departments d ON d.id = sv.department_id LEFT JOIN users u ON u.id = sv.host_decision_by
         WHERE sv.arrival_at BETWEEN ? AND ? ORDER BY sv.arrival_at",
        $p, ['Référence', 'Arrivée', 'Visiteur', 'Organisation', 'Motif', 'Service', 'Statut', 'Décision par', 'Commentaire'],
        [1 => $dt, 4 => $lbl('spontaneous_motif'), 6 => $lbl('spontaneous_status')], true],
    'by_department' => ['Fréquentation par service', 'Visites',
        "SELECT d.name, (SELECT COUNT(*) FROM visit_requests vr WHERE vr.host_department_id = d.id AND vr.desired_date BETWEEN ? AND ?),
                (SELECT COUNT(*) FROM spontaneous_visits sv WHERE sv.department_id = d.id AND sv.arrival_at BETWEEN ? AND ?),
                (SELECT COUNT(*) FROM spontaneous_visits sv WHERE sv.department_id = d.id AND sv.status = 'refusee' AND sv.arrival_at BETWEEN ? AND ?),
                (SELECT COUNT(*) FROM deliveries dl WHERE dl.department_id = d.id AND dl.announced_at BETWEEN ? AND ?)
         FROM departments d WHERE d.is_active = 1 ORDER BY d.name",
        [$from, $to, ...$p, ...$p, ...$p], ['Service', 'Visites programmées', 'Visites spontanées', 'Spontanées refusées', 'Livraisons'], [], true],
    'contractors' => ['Travailleurs prestataires et autorisations', 'Prestataires',
        "SELECT c.name, CONCAT(w.last_name, ' ', w.first_name), w.function_title, w.status, ca.reference, ca.activity, ca.start_date, ca.end_date, ca.status, u.full_name
         FROM contractor_workers w JOIN contractors c ON c.id = w.contractor_id
         LEFT JOIN contractor_authorizations ca ON ca.worker_id = w.id AND ca.status IN ('autorise','suspendu','en_attente_validation')
         LEFT JOIN users u ON u.id = ca.referent_user_id ORDER BY c.name, w.last_name",
        [], ['Entreprise', 'Travailleur', 'Fonction', 'Statut', 'Autorisation', 'Activité', 'Début', 'Fin', 'Statut autorisation', 'Référent'],
        [3 => $lbl('worker_status'), 6 => fn ($v) => fmt_d($v), 7 => fn ($v) => fmt_d($v), 8 => $lbl('authorization_status')], false],
    'expiring' => ['Autorisations et justificatifs expirés ou à échéance', 'Prestataires',
        "SELECT 'Autorisation', ca.reference, c.name, CONCAT(w.last_name, ' ', w.first_name), ca.end_date, ca.status FROM contractor_authorizations ca
           JOIN contractor_workers w ON w.id = ca.worker_id JOIN contractors c ON c.id = ca.contractor_id
           WHERE ca.status IN ('autorise','expire') AND ca.end_date <= ?
         UNION ALL
         SELECT 'QHSE', q.label, c.name, CONCAT(w.last_name, ' ', w.first_name), q.valid_until, q.status FROM qhse_records q
           JOIN contractor_workers w ON w.id = q.worker_id JOIN contractors c ON c.id = w.contractor_id
           WHERE q.valid_until IS NOT NULL AND q.valid_until <= ? AND q.status IN ('valide','expire')
         ORDER BY 5",
        [$to, $to], ['Nature', 'Référence', 'Entreprise', 'Travailleur', 'Échéance', 'Statut'], [4 => fn ($v) => fmt_d($v)], true],
    'badges' => ['Utilisation des badges', 'Sécurité',
        "SELECT b.number, b.category, ba.assigned_at, CONCAT(COALESCE(v.last_name, w.last_name), ' ', COALESCE(v.first_name, w.first_name)), ba.returned_at, ba.return_state, ba.observations
         FROM badge_assignments ba JOIN badges b ON b.id = ba.badge_id JOIN visitor_movements m ON m.id = ba.movement_id
         LEFT JOIN visitors v ON v.id = m.visitor_id LEFT JOIN contractor_workers w ON w.id = m.worker_id
         WHERE ba.assigned_at BETWEEN ? AND ? ORDER BY ba.assigned_at",
        $p, ['Badge', 'Catégorie', 'Remis le', 'Porteur', 'Restitué le', 'État', 'Observations'], [1 => $lbl('badge_category'), 2 => $dt, 4 => $dt, 5 => $lbl('badge_return')], true],
    'vehicles' => ['Mouvements de véhicules', 'Logistique',
        'SELECT v.plate, v.company, vm.driver_name, vm.motif, d.name, vm.entry_at, vm.exit_at, u.full_name FROM vehicle_movements vm JOIN vehicles v ON v.id = vm.vehicle_id
         LEFT JOIN departments d ON d.id = vm.department_id JOIN users u ON u.id = vm.entry_agent_id WHERE vm.entry_at BETWEEN ? AND ? ORDER BY vm.entry_at',
        $p, ['Immatriculation', 'Société', 'Conducteur', 'Motif', 'Service', 'Entrée', 'Sortie', 'Agent'], [3 => $lbl('vehicle_motif'), 5 => $dt, 6 => $dt], true],
    'deliveries' => ['Livraisons et réceptions', 'Logistique',
        'SELECT dl.reference, dl.supplier, dl.delivery_type, dl.goods_nature, dl.delivery_note_number, d.name, dl.announced_at, dl.status,
                (SELECT CONCAT(COALESCE(r.received_quantity, \'\'), \' – \', r.receiver_name) FROM delivery_receipts r WHERE r.delivery_id = dl.id ORDER BY r.id DESC LIMIT 1)
         FROM deliveries dl JOIN departments d ON d.id = dl.department_id WHERE dl.announced_at BETWEEN ? AND ? ORDER BY dl.announced_at',
        $p, ['Référence', 'Fournisseur', 'Type', 'Marchandise', 'BL', 'Service', 'Annoncée', 'Statut', 'Réception'], [2 => $lbl('delivery_type'), 6 => $dt, 7 => $lbl('delivery_status')], true],
    'incidents' => ['Incidents de sécurité', 'Sécurité',
        'SELECT i.reference, i.occurred_at, i.incident_type, i.severity, i.person_name, i.nature, i.status, u.full_name FROM incidents i JOIN users u ON u.id = i.reported_by
         WHERE i.occurred_at BETWEEN ? AND ?' . ($seeSensitive ? '' : ' AND i.is_sensitive = 0') . ' ORDER BY i.occurred_at',
        $p, ['Référence', 'Date', 'Type', 'Gravité', 'Personne', 'Nature', 'Statut', 'Déclarant'],
        [1 => $dt, 2 => $lbl('incident_type'), 3 => $lbl('severity'), 6 => $lbl('incident_status')], true],
    'inductions' => ['Inductions QHSE réalisées', 'QHSE',
        "SELECT i.done_at, COALESCE(vr.reference, CONCAT(w.last_name, ' ', w.first_name)), i.responsible_name, i.participants_count, i.support, i.observations
         FROM inductions i LEFT JOIN visit_requests vr ON vr.id = i.visit_request_id LEFT JOIN contractor_workers w ON w.id = i.worker_id
         WHERE i.done_at BETWEEN ? AND ? ORDER BY i.done_at",
        $p, ['Date', 'Visite / travailleur', 'Responsable', 'Participants', 'Support', 'Observations'], [0 => $dt], true],
];

/** Exécute un rapport et formate ses lignes. */
function report_rows(array $r): array
{
    $rows = q($r[2], $r[3])->fetchAll(PDO::FETCH_NUM);
    foreach ($rows as &$row) {
        foreach ($r[5] as $i => $fn) {
            $row[$i] = $fn($row[$i]);
        }
        $row = array_map(fn ($v) => $v ?? '', $row);
    }
    return $rows;
}

$key = (string) input('report', '');
if ($key !== '' && !isset($reports[$key])) {
    abort(404, 'Rapport inconnu.');
}

if ($key !== '') {
    $r = $reports[$key];
    $rows = report_rows($r);
    $period = $r[6] ? 'Période du ' . fmt_d($from) . ' au ' . fmt_d($to) : 'Situation au ' . date('d/m/Y H:i');
    $format = (string) input('format', '');
    if ($format !== '') {
        require_perm('reports.export');
        audit('export_' . $format, 'Rapports', 'report', $key, null, ['from' => $from, 'to' => $to, 'lignes' => count($rows)]);
        $fname = 'neo-' . $key . '-' . date('Ymd-His');
        match ($format) {
            'csv' => export_csv($fname, $r[4], $rows),
            'xlsx' => export_xlsx($fname, $r[0], $r[4], $rows),
            'pdf' => pdf_available() ? export_pdf($fname, $r[0], $period, $r[4], $rows) : throw new BusinessRuleException('Bibliothèque PDF non installée (composer install).'),
            default => abort(400),
        };
    }
    $exp = '';
    if (can('reports.export')) {
        $qs = ['report' => $key, 'date_from' => $from, 'date_to' => $to];
        $exp = btn_link(url('reports', $qs + ['format' => 'pdf']), 'PDF', 'file-earmark-pdf', 'btn-outline-danger')
            . btn_link(url('reports', $qs + ['format' => 'xlsx']), 'Excel', 'file-earmark-excel', 'btn-outline-success')
            . btn_link(url('reports', $qs + ['format' => 'csv']), 'CSV', 'filetype-csv', 'btn-outline-secondary');
    }
    echo page_header($r[0], btn_link(url('reports'), 'Rapports', 'arrow-left', 'btn-light') . $exp, e($period));
    if ($r[6]) {
        echo filter_bar([ffield('date_from', 'Du', 'date'), ffield('date_to', 'Au', 'date')], 'reports', ['report' => $key]);
    }
    $h = '<div class="table-responsive"><table class="table table-sm table-hover datatable"><thead><tr>';
    foreach ($r[4] as $c) {
        $h .= '<th>' . e($c) . '</th>';
    }
    $h .= '</tr></thead><tbody>';
    foreach ($rows as $row) {
        $h .= '<tr>' . implode('', array_map(fn ($v) => '<td>' . e($v) . '</td>', $row)) . '</tr>';
    }
    echo card(count($rows) . ' ligne(s)', $h . '</tbody></table></div>');
    return;
}

// Page d'accueil : statistiques + catalogue
$stat = fn (string $sql, array $params = []) => (int) val($sql, $params);
$kpis = [
    ['Entrées', $stat('SELECT COUNT(*) FROM visitor_movements WHERE entry_at BETWEEN ? AND ?', $p), 'box-arrow-in-right', 'primary'],
    ['Visites programmées', $stat('SELECT COUNT(*) FROM visit_requests WHERE desired_date BETWEEN ? AND ?', [$from, $to]), 'calendar-check', 'info'],
    ['Visites spontanées', $stat('SELECT COUNT(*) FROM spontaneous_visits WHERE arrival_at BETWEEN ? AND ?', $p), 'person-walking', 'secondary'],
    ['Refus d\'accès', $stat('SELECT COUNT(*) FROM access_refusals WHERE refused_at BETWEEN ? AND ?', $p), 'hand-thumbs-down', 'warning'],
    ['Incidents', $stat('SELECT COUNT(*) FROM incidents WHERE occurred_at BETWEEN ? AND ?' . ($seeSensitive ? '' : ' AND is_sensitive = 0'), $p), 'exclamation-octagon', 'danger'],
    ['Livraisons', $stat('SELECT COUNT(*) FROM deliveries WHERE announced_at BETWEEN ? AND ?', $p), 'box-seam', 'success'],
];
echo page_header('Rapports et statistiques', '', 'Période du ' . fmt_d($from) . ' au ' . fmt_d($to));
echo filter_bar([ffield('date_from', 'Du', 'date'), ffield('date_to', 'Au', 'date')], 'reports');
echo '<div class="row g-3 mb-3">';
foreach ($kpis as $k) {
    echo '<div class="col-6 col-md-4 col-xl-2">' . kpi($k[0], $k[1], $k[2], $k[3]) . '</div>';
}
echo '</div>';

$daily = all('SELECT DATE(entry_at) d, SUM(person_type = \'visiteur\') vis, SUM(person_type = \'travailleur\') trav FROM visitor_movements WHERE entry_at BETWEEN ? AND ? GROUP BY DATE(entry_at) ORDER BY d', $p);
$byCat = all('SELECT vc.name, COUNT(*) n FROM visit_requests vr JOIN visit_categories vc ON vc.id = vr.category_id WHERE vr.desired_date BETWEEN ? AND ? GROUP BY vc.id ORDER BY n DESC', [$from, $to]);
$byInc = all('SELECT incident_type t, COUNT(*) n FROM incidents WHERE occurred_at BETWEEN ? AND ?' . ($seeSensitive ? '' : ' AND is_sensitive = 0') . ' GROUP BY incident_type ORDER BY n DESC', $p);
$palette = ['#8a3815', '#c68a2e', '#3f6b3a', '#e9ce8a', '#5e260d', '#b5651d', '#7a6a5e', '#d9a441', '#2e5e6e', '#a63d2f', '#6b8e23', '#c9b8a6'];
$chart = fn (array $cfg) => '<canvas height="140" data-chart="' . e(json_encode($cfg)) . '"></canvas>';
echo '<div class="row g-3 mb-3"><div class="col-lg-8">' . card('Entrées par jour', $daily ? $chart(['type' => 'bar', 'data' => ['labels' => array_map(fn ($r) => fmt_d($r['d']), $daily), 'datasets' => [
        ['label' => 'Visiteurs', 'data' => array_map('intval', array_column($daily, 'vis')), 'backgroundColor' => '#8a3815'],
        ['label' => 'Prestataires', 'data' => array_map('intval', array_column($daily, 'trav')), 'backgroundColor' => '#c68a2e']]],
    'options' => ['responsive' => true, 'scales' => ['x' => ['stacked' => true], 'y' => ['stacked' => true, 'beginAtZero' => true, 'ticks' => ['precision' => 0]]]]]) : empty_state('Aucune entrée sur la période.'))
    . '</div><div class="col-lg-4">' . card('Visites par catégorie', $byCat ? $chart(['type' => 'doughnut', 'data' => ['labels' => array_column($byCat, 'name'), 'datasets' => [['data' => array_map('intval', array_column($byCat, 'n')), 'backgroundColor' => $palette]]], 'options' => ['plugins' => ['legend' => ['position' => 'bottom']]]]) : empty_state('Aucune visite.'))
    . '</div><div class="col-lg-6">' . card('Incidents par type', $byInc ? $chart(['type' => 'bar', 'data' => ['labels' => array_map(fn ($r) => label('incident_type', $r['t']), $byInc), 'datasets' => [['label' => 'Incidents', 'data' => array_map('intval', array_column($byInc, 'n')), 'backgroundColor' => '#dc3545']]], 'options' => ['indexAxis' => 'y', 'plugins' => ['legend' => ['display' => false]], 'scales' => ['x' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]]]]]) : empty_state('Aucun incident.', 'check2-circle'))
    . '</div><div class="col-lg-6">';
$groups = [];
foreach ($reports as $k => $r) {
    $groups[$r[1]][$k] = $r[0];
}
$h = '';
foreach ($groups as $g => $items) {
    $h .= '<h6 class="text-muted small text-uppercase mt-2">' . e($g) . '</h6><div class="list-group mb-2">';
    foreach ($items as $k => $t) {
        $h .= '<a class="list-group-item list-group-item-action d-flex justify-content-between" href="' . e(url('reports', ['report' => $k, 'date_from' => $from, 'date_to' => $to])) . '">' . e($t) . '<i class="bi bi-chevron-right"></i></a>';
    }
    $h .= '</div>';
}
echo card('Rapports disponibles', $h) . '</div></div>';
