<?php
declare(strict_types=1);

/** MODULE 7 – Badges physiques (12) */

$uid = user_id();
$id = input_int('id');

if (is_post()) {
    require_perm('badges.manage');
    switch ($action) {
        case 'save':
            $number = strtoupper((string) input('number'));
            if (!preg_match('/^[A-Z0-9\-]{1,30}$/', $number)) {
                throw new BusinessRuleException('Numéro de badge invalide (lettres, chiffres, tirets).');
            }
            if (!isset(LABELS['badge_category'][input('category')])) {
                throw new BusinessRuleException('Catégorie invalide.');
            }
            if (val('SELECT id FROM badges WHERE number = ? AND id <> ?', [$number, $id ?? 0])) {
                throw new BusinessRuleException('Ce numéro de badge existe déjà.');
            }
            $row = ['number' => $number, 'category' => input('category'), 'location' => input('location'), 'notes' => input('notes')];
            if ($id) {
                $old = one('SELECT * FROM badges WHERE id = ?', [$id]);
                update('badges', $row, 'id = ?', [$id]);
                audit('modification', 'Badges', 'badge', $id, $old, $row);
            } else {
                $id = insert('badges', $row);
                audit('creation', 'Badges', 'badge', $id, null, $row);
            }
            flash('success', 'Badge enregistré.');
            redirect('badges');
        case 'status':
            badge_set_status((int) $id, (string) input('status'), $uid, input('notes'));
            flash('success', 'Statut du badge mis à jour.');
            redirect('badges', ['action' => 'view', 'id' => $id]);
    }
    abort(404);
}

if ($action === 'view') {
    $b = one('SELECT * FROM badges WHERE id = ?', [$id]) ?? throw new BusinessRuleException('Badge introuvable.');
    $hist = all("SELECT ba.*, m.person_type, COALESCE(v.last_name, w.last_name) last_name, COALESCE(v.first_name, w.first_name) first_name, u.full_name agent
                 FROM badge_assignments ba JOIN visitor_movements m ON m.id = ba.movement_id LEFT JOIN visitors v ON v.id = m.visitor_id
                 LEFT JOIN contractor_workers w ON w.id = m.worker_id JOIN users u ON u.id = ba.assigned_by WHERE ba.badge_id = ? ORDER BY ba.assigned_at DESC", [$id]);
    echo page_header('Badge ' . $b['number'], btn_link(url('badges'), 'Liste', 'arrow-left', 'btn-light'), status_badge('badge_status', $b['status']) . ' ' . status_badge('badge_category', $b['category']));
    echo '<div class="row g-3"><div class="col-lg-4">' . card('Fiche', kv(['Numéro' => e($b['number']), 'Catégorie' => e(label('badge_category', $b['category'])), 'Statut' => status_badge('badge_status', $b['status']), 'Emplacement' => e($b['location']), 'Notes' => e($b['notes'])]));
    if (can('badges.manage') && $b['status'] !== 'attribue') {
        echo card('Changer le statut', '<form method="post" action="' . e(url('badges', ['action' => 'status', 'id' => $id])) . '">' . csrf_field()
            . '<select class="form-select mb-2" name="status">' . options(array_diff_key(array_map(fn ($x) => $x[0], LABELS['badge_status']), ['attribue' => 1]), $b['status'], false) . '</select>'
            . '<input class="form-control mb-2" name="notes" placeholder="Motif / observations (ex. badge retrouvé)"><button class="btn btn-neo">Mettre à jour</button></form>'
            . '<div class="form-text">Un badge « suspendu » pour non-restitution redevient disponible une fois récupéré.</div>');
    }
    echo '</div><div class="col-lg-8">';
    $h = '<table class="table table-sm"><thead><tr><th>Porteur</th><th>Attribué</th><th>Restitué</th><th>État</th><th>Agent</th></tr></thead><tbody>';
    foreach ($hist as $r) {
        $h .= '<tr><td><a href="' . e(url('movements', ['action' => 'view', 'id' => $r['movement_id']])) . '">' . e(person_name($r)) . '</a></td><td>' . fmt_dt($r['assigned_at']) . '</td><td>' . fmt_dt($r['returned_at']) . '</td><td>'
            . ($r['return_state'] ? status_badge('badge_return', $r['return_state']) : '<span class="badge bg-primary">En cours</span>') . '</td><td>' . e($r['agent']) . '</td></tr>';
    }
    echo card('Historique d\'attribution', $hist ? $h . '</tbody></table>' : empty_state('Jamais attribué.')) . '</div></div>';
    return;
}

if ($action === 'new' || $action === 'edit') {
    require_perm('badges.manage');
    $b = $id ? one('SELECT * FROM badges WHERE id = ?', [$id]) : [];
    echo page_header($id ? 'Modifier le badge' : 'Nouveau badge', btn_link(url('badges'), 'Retour', 'arrow-left', 'btn-light'));
    echo '<form method="post" class="card shadow-sm" action="' . e(url('badges', ['action' => 'save', 'id' => $id])) . '"><div class="card-body row g-3">' . csrf_field()
        . field('number', 'Numéro unique', $b['number'] ?? null, ['required' => true, 'col' => 'col-md-3'])
        . field('category', 'Catégorie', null, ['type' => 'select', 'required' => true, 'col' => 'col-md-3', 'options' => label_options('badge_category', $b['category'] ?? null)])
        . field('location', 'Emplacement', $b['location'] ?? null, ['col' => 'col-md-6'])
        . field('notes', 'Notes', $b['notes'] ?? null, ['col' => 'col-12'])
        . '</div><div class="card-footer text-end"><button class="btn btn-neo">Enregistrer</button></div></form>';
    return;
}

$where = [];
$params = [];
if (($s = input('status')) && isset(LABELS['badge_status'][$s])) { $where[] = 'b.status = ?'; $params[] = $s; }
if (($c = input('category')) && isset(LABELS['badge_category'][$c])) { $where[] = 'b.category = ?'; $params[] = $c; }
$rows = all("SELECT b.*, ba.assigned_at, ba.movement_id, COALESCE(v.last_name, w.last_name) last_name, COALESCE(v.first_name, w.first_name) first_name
             FROM badges b LEFT JOIN badge_assignments ba ON ba.badge_id = b.id AND ba.returned_at IS NULL AND ba.return_state IS NULL
             LEFT JOIN visitor_movements m ON m.id = ba.movement_id LEFT JOIN visitors v ON v.id = m.visitor_id LEFT JOIN contractor_workers w ON w.id = m.worker_id"
    . where_sql($where) . ' ORDER BY b.number', $params);
$counts = array_column(all('SELECT status, COUNT(*) n FROM badges GROUP BY status'), 'n', 'status');
$overdue = all("SELECT b.number, ba.assigned_at, ba.movement_id FROM badge_assignments ba JOIN badges b ON b.id = ba.badge_id WHERE ba.returned_at IS NULL AND ba.return_state IS NULL AND DATE(ba.assigned_at) < CURDATE()");

echo page_header('Badges physiques', can('badges.manage') ? btn_link(url('badges', ['action' => 'new']), 'Nouveau badge', 'plus-lg') : '');
echo '<div class="row g-3 mb-3">';
foreach (['disponible' => ['check-circle', 'success'], 'attribue' => ['person-badge', 'primary'], 'suspendu' => ['hourglass', 'warning'], 'perdu' => ['question-octagon', 'danger'], 'endommage' => ['tools', 'warning']] as $st => [$ic, $col]) {
    echo '<div class="col-6 col-md"><a class="kpi-link" href="' . e(url('badges', ['status' => $st])) . '">' . kpi(label('badge_status', $st) . ($st === 'suspendu' ? ' / non restitué' : ''), (int) ($counts[$st] ?? 0), $ic, $col) . '</a></div>';
}
echo '</div>';
if ($overdue) {
    echo '<div class="alert alert-warning"><i class="bi bi-exclamation-triangle"></i> Badge(s) attribué(s) depuis plus d\'une journée sans restitution : ';
    foreach ($overdue as $o) {
        echo '<a class="badge bg-warning text-dark me-1" href="' . e(url('movements', ['action' => 'view', 'id' => $o['movement_id']])) . '">' . e($o['number']) . '</a>';
    }
    echo '</div>';
}
echo filter_bar([ffield('status', 'Statut', 'select', label_options('badge_status', input('status'))), ffield('category', 'Catégorie', 'select', label_options('badge_category', input('category')))], 'badges');
echo '<div class="card shadow-sm"><div class="card-body table-responsive"><table class="table table-hover datatable"><thead><tr><th>Numéro</th><th>Catégorie</th><th>Statut</th><th>Porteur actuel</th><th>Depuis</th><th>Emplacement</th><th></th></tr></thead><tbody>';
foreach ($rows as $r) {
    echo '<tr><td><a href="' . e(url('badges', ['action' => 'view', 'id' => $r['id']])) . '"><strong>' . e($r['number']) . '</strong></a></td><td>' . status_badge('badge_category', $r['category']) . '</td><td>' . status_badge('badge_status', $r['status']) . '</td>'
        . '<td>' . ($r['movement_id'] ? '<a href="' . e(url('movements', ['action' => 'view', 'id' => $r['movement_id']])) . '">' . e(person_name($r)) . '</a>' : '') . '</td><td>' . fmt_dt($r['assigned_at']) . '</td><td>' . e($r['location']) . '</td>'
        . '<td class="text-end">' . (can('badges.manage') ? '<a class="btn btn-sm btn-light" href="' . e(url('badges', ['action' => 'edit', 'id' => $r['id']])) . '"><i class="bi bi-pencil"></i></a>' : '') . '</td></tr>';
}
echo '</tbody></table></div></div>';
