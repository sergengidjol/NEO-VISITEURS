<?php
declare(strict_types=1);

/** Recherche globale (14.1) : nom, prénom, dossier, entreprise, badge, référence d'autorisation */

$q = trim((string) input('q', ''));
echo page_header('Recherche : « ' . $q . ' »');
if (mb_strlen($q) < 2) {
    echo empty_state('Saisissez au moins 2 caractères.', 'search');
    return;
}
$like = "%$q%";
$sections = [];

if (can('identification.view') || can('identification.capture') || can('movements.view') || can('spontaneous.view') || can('visits.view')) {
    /* Visiteurs : toutes dates confondues, lien vers la fiche visiteur (registre) */
    $scope = visitor_scope_sql('v');
    $rows = all("SELECT v.id, v.first_name, v.last_name, v.organization, v.current_photo_id,
                 (SELECT m.id FROM visitor_movements m WHERE m.visitor_id = v.id AND m.exit_at IS NULL LIMIT 1) present_id
                 FROM visitors v WHERE $scope AND (CONCAT(v.last_name,' ',v.first_name) LIKE ? OR CONCAT(v.first_name,' ',v.last_name) LIKE ? OR v.organization LIKE ? OR v.id_number LIKE ? OR v.phone LIKE ?) ORDER BY v.id DESC LIMIT 30",
        [$like, $like, $like, $like, $like]);
    $h = '';
    foreach ($rows as $r) {
        $h .= '<a class="list-group-item list-group-item-action d-flex gap-2 align-items-center" href="' . e(url('visitors', ['action' => 'view', 'id' => $r['id']])) . '">'
            . photo_tag($r['current_photo_id'] ? (int) $r['current_photo_id'] : null) . '<div><strong>' . e(person_name($r)) . '</strong><div class="small text-muted">' . e($r['organization']) . '</div></div>'
            . ($r['present_id'] && can('movements.view') ? '<span class="badge bg-success ms-auto">Présent</span>' : '') . '</a>';
    }
    $sections['Visiteurs'] = $h;
}
if (can('movements.view')) {
    $rows = all("SELECT m.id, b.number, COALESCE(v.last_name, w.last_name) last_name, COALESCE(v.first_name, w.first_name) first_name
                 FROM badges b JOIN badge_assignments ba ON ba.badge_id = b.id AND ba.returned_at IS NULL AND ba.return_state IS NULL
                 JOIN visitor_movements m ON m.id = ba.movement_id LEFT JOIN visitors v ON v.id = m.visitor_id LEFT JOIN contractor_workers w ON w.id = m.worker_id
                 WHERE b.number LIKE ?", [$like]);
    $h = '';
    foreach ($rows as $r) {
        $h .= '<a class="list-group-item list-group-item-action" href="' . e(url('movements', ['action' => 'view', 'id' => $r['id']])) . '"><i class="bi bi-person-badge"></i> Badge <strong>' . e($r['number']) . '</strong> porté par ' . e(person_name($r)) . '</a>';
    }
    $sections['Badges attribués'] = $h;
}
if (can('contractors.view')) {
    $rows = all("SELECT w.id, w.first_name, w.last_name, c.name, w.status, w.current_photo_id FROM contractor_workers w JOIN contractors c ON c.id = w.contractor_id
                 WHERE CONCAT(w.last_name,' ',w.first_name) LIKE ? OR CONCAT(w.first_name,' ',w.last_name) LIKE ? OR c.name LIKE ? OR w.id_number LIKE ? LIMIT 30", [$like, $like, $like, $like]);
    $h = '';
    foreach ($rows as $r) {
        $h .= '<a class="list-group-item list-group-item-action d-flex gap-2 align-items-center" href="' . e(url('contractors', ['action' => 'worker', 'id' => $r['id']])) . '">' . photo_tag($r['current_photo_id'] ? (int) $r['current_photo_id'] : null)
            . '<div><strong>' . e(person_name($r)) . '</strong><div class="small text-muted">' . e($r['name']) . '</div></div><span class="ms-auto">' . status_badge('worker_status', $r['status']) . '</span></a>';
    }
    $sections['Travailleurs externes'] = $h;
    $rows = all('SELECT a.id, a.reference, a.status, w.first_name, w.last_name FROM contractor_authorizations a JOIN contractor_workers w ON w.id = a.worker_id WHERE a.reference LIKE ? LIMIT 20', [$like]);
    $h = '';
    foreach ($rows as $r) {
        $h .= '<a class="list-group-item list-group-item-action" href="' . e(url('contractors', ['action' => 'authorization', 'id' => $r['id']])) . '">' . e($r['reference']) . ' – ' . e(person_name($r)) . ' ' . status_badge('authorization_status', $r['status']) . '</a>';
    }
    $sections['Autorisations'] = $h;
    $rows = all('SELECT id, name, contract_status FROM contractors WHERE name LIKE ? LIMIT 20', [$like]);
    $h = '';
    foreach ($rows as $r) {
        $h .= '<a class="list-group-item list-group-item-action" href="' . e(url('contractors', ['action' => 'view', 'id' => $r['id']])) . '"><i class="bi bi-building"></i> ' . e($r['name']) . ' ' . status_badge('contract_status', $r['contract_status']) . '</a>';
    }
    $sections['Entreprises'] = $h;
}
if (can('visits.view')) {
    $rows = all('SELECT id, reference, organization, status FROM visit_requests WHERE reference LIKE ? OR organization LIKE ? OR representative_name LIKE ? ORDER BY id DESC LIMIT 20', [$like, $like, $like]);
    $h = '';
    foreach ($rows as $r) {
        $h .= '<a class="list-group-item list-group-item-action" href="' . e(url('visits', ['action' => 'view', 'id' => $r['id']])) . '">' . e($r['reference']) . ' – ' . e($r['organization']) . ' ' . status_badge('visit_status', $r['status']) . '</a>';
    }
    $sections['Dossiers de visite'] = $h;
}
if (can('spontaneous.view')) {
    $rows = all("SELECT s.id, s.reference, s.status, s.arrival_at, v.first_name, v.last_name FROM spontaneous_visits s JOIN visitors v ON v.id = s.visitor_id
                 WHERE s.reference LIKE ? OR CONCAT(v.last_name,' ',v.first_name) LIKE ? OR CONCAT(v.first_name,' ',v.last_name) LIKE ? OR v.organization LIKE ? ORDER BY s.id DESC LIMIT 20", [$like, $like, $like, $like]);
    $h = '';
    foreach ($rows as $r) {
        $h .= '<a class="list-group-item list-group-item-action" href="' . e(url('spontaneous', ['action' => 'view', 'id' => $r['id']])) . '">' . e($r['reference']) . ' – ' . e(person_name($r)) . ' <span class="small text-muted">' . fmt_dt($r['arrival_at']) . '</span> ' . status_badge('spontaneous_status', $r['status']) . '</a>';
    }
    $sections['Visites spontanées'] = $h;
}
echo '<div class="row g-3">';
$any = false;
foreach ($sections as $title => $h) {
    if ($h === '') {
        continue;
    }
    $any = true;
    echo '<div class="col-lg-6">' . card(e($title), '<div class="list-group list-group-flush">' . $h . '</div>') . '</div>';
}
echo '</div>';
if (!$any) {
    echo empty_state('Aucun résultat.', 'search');
}
