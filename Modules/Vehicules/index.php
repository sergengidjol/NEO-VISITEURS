<?php
declare(strict_types=1);

/** MODULE 10 – Véhicules (15) */

$uid = user_id();
$id = input_int('id');

if (is_post()) {
    require_perm('vehicles.manage');
    switch ($action) {
        case 'entry':
            $vmId = tx(function () use ($uid) {
                $vmId = vehicle_entry([
                    'plate' => input('plate'), 'vehicle_type' => input('vehicle_type'), 'brand' => input('brand'), 'color' => input('color'),
                    'company' => input('company'), 'category' => input('category'), 'driver_name' => input('driver_name'), 'driver_phone' => input('driver_phone'),
                    'motif' => input('motif'), 'department_id' => input_int('department_id'), 'entry_point' => input('entry_point'), 'observations' => input('observations'),
                ], $uid);
                if ($f = store_upload('photo', 'vehicles', UPLOAD_TYPES_IMAGES, (int) config('max_photo_size'))) {
                    $vid = val('SELECT vehicle_id FROM vehicle_movements WHERE id = ?', [$vmId]);
                    update('vehicles', ['photo_path' => $f['path']], 'id = ?', [$vid]);
               }
                return $vmId;
            });
            flash('success', 'Entrée du véhicule enregistrée.');
            if (in_array(input('motif'), ['livraison', 'reception', 'expedition'], true) && can('deliveries.create')) {
                redirect('deliveries', ['action' => 'new', 'vehicle_movement_id' => $vmId]);
            }
            redirect('vehicles');
        case 'exit':
            vehicle_exit((int) $id, $uid, input('observations'));
            flash('success', 'Sortie du véhicule enregistrée.');
            redirect('vehicles');
    }
    abort(404);
}

if ($action === 'entry') {
    require_perm('vehicles.manage');
    $plate = input('plate');
    $known = $plate ? one('SELECT * FROM vehicles WHERE plate = ?', [normalize_plate($plate)]) : null;
    echo page_header('Entrée d\'un véhicule', btn_link(url('vehicles'), 'Véhicules présents', 'arrow-left', 'btn-light'));
    echo '<form class="card shadow-sm mb-3" method="get" action="index.php"><div class="card-body row g-2 align-items-end"><input type="hidden" name="page" value="vehicles"><input type="hidden" name="action" value="entry">'
        . '<div class="col-md-8"><label class="form-label">Immatriculation</label><input class="form-control form-control-lg text-uppercase" name="plate" value="' . e($plate) . '" autofocus placeholder="LT 123 AB"></div>'
        . '<div class="col-md-4"><button class="btn btn-outline-primary btn-lg w-100"><i class="bi bi-search"></i> Vérifier</button></div></div></form>';
    if ($plate) {
        if ($known && val('SELECT id FROM vehicle_movements WHERE vehicle_id = ? AND exit_at IS NULL', [$known['id']])) {
            echo '<div class="alert alert-danger">Ce véhicule est déjà enregistré comme présent sur le site.</div>';
            return;
        }
        echo $known ? '<div class="alert alert-info py-2">Véhicule connu : fiche pré-remplie.</div>' : '<div class="alert alert-light border py-2">Nouveau véhicule : la fiche sera créée.</div>';
        $k = $known ?? [];
        echo '<form method="post" enctype="multipart/form-data" class="card shadow-sm" action="' . e(url('vehicles', ['action' => 'entry'])) . '"><div class="card-body row g-3">' . csrf_field()
            . field('plate', 'Immatriculation', normalize_plate($plate), ['required' => true, 'col' => 'col-md-3', 'attrs' => ['readonly' => true]])
            . field('category', 'Catégorie', null, ['type' => 'select', 'col' => 'col-md-3', 'options' => label_options('vehicle_category', $k['category'] ?? 'leger', false)])
            . field('vehicle_type', 'Type', $k['vehicle_type'] ?? null, ['col' => 'col-md-2'])
            . field('brand', 'Marque', $k['brand'] ?? null, ['col' => 'col-md-2'])
            . field('color', 'Couleur', $k['color'] ?? null, ['col' => 'col-md-2'])
            . field('company', 'Entreprise', $k['company'] ?? null, ['col' => 'col-md-4'])
            . field('driver_name', 'Nom du conducteur', $k['driver_name'] ?? null, ['required' => true, 'col' => 'col-md-4'])
            . field('driver_phone', 'Téléphone', $k['driver_phone'] ?? null, ['col' => 'col-md-4'])
            . field('motif', 'Motif d\'accès', null, ['type' => 'select', 'required' => true, 'col' => 'col-md-4', 'options' => label_options('vehicle_motif')])
            . field('department_id', 'Service destinataire', null, ['type' => 'select', 'col' => 'col-md-4', 'options' => dept_options()])
            . field('entry_point', 'Point d\'entrée', null, ['type' => 'select', 'col' => 'col-md-4', 'options' => options(array_combine(entry_points(), entry_points()), null, false)])
            . field('observations', 'Observations', null, ['col' => 'col-md-8'])
            . '<div class="col-md-4"><label class="form-label">Photographie (facultative)</label><input class="form-control" type="file" name="photo" accept="image/*" capture="environment"></div>'
            . '</div><div class="card-footer text-end"><button class="btn btn-success btn-lg"><i class="bi bi-truck"></i> Enregistrer l\'entrée</button></div></form>';
    }
    return;
}

if ($action === 'view') {
    $v = one('SELECT * FROM vehicles WHERE id = ?', [$id]) ?? throw new BusinessRuleException('Véhicule introuvable.');
    $mvs = all('SELECT vm.*, d.name dept, a.full_name agent_in, b.full_name agent_out FROM vehicle_movements vm LEFT JOIN departments d ON d.id = vm.department_id
                JOIN users a ON a.id = vm.entry_agent_id LEFT JOIN users b ON b.id = vm.exit_agent_id WHERE vm.vehicle_id = ? ORDER BY vm.entry_at DESC LIMIT 100', [$id]);
    echo page_header('Véhicule ' . $v['plate'], btn_link(url('vehicles', ['action' => 'history']), 'Historique', 'arrow-left', 'btn-light'));
    echo '<div class="row g-3"><div class="col-lg-4">' . card('Fiche véhicule', ($v['photo_path'] ? '<img src="' . e(file_url('vehicle', (int) $id)) . '" class="img-fluid rounded mb-2" alt="Véhicule">' : '')
        . kv(['Immatriculation' => '<strong>' . e($v['plate']) . '</strong>', 'Catégorie' => e(label('vehicle_category', $v['category'])), 'Type' => e($v['vehicle_type']), 'Marque' => e($v['brand']), 'Couleur' => e($v['color']),
            'Entreprise' => e($v['company']), 'Conducteur habituel' => e($v['driver_name']), 'Téléphone' => e($v['driver_phone'])])) . '</div><div class="col-lg-8">';
    $h = '<table class="table table-sm"><thead><tr><th>Entrée</th><th>Sortie</th><th>Conducteur</th><th>Motif</th><th>Service</th><th>Agents</th></tr></thead><tbody>';
    foreach ($mvs as $m) {
        $h .= '<tr><td>' . fmt_dt($m['entry_at']) . '</td><td>' . ($m['exit_at'] ? fmt_dt($m['exit_at']) : '<span class="badge bg-success">Présent</span>') . '</td><td>' . e($m['driver_name']) . '</td><td>' . e(label('vehicle_motif', $m['motif'])) . '</td><td>' . e($m['dept']) . '</td><td class="small">' . e($m['agent_in']) . ($m['agent_out'] ? ' / ' . e($m['agent_out']) : '') . '</td></tr>';
    }
    $present = array_values(array_filter($mvs, fn ($m) => $m['exit_at'] === null))[0] ?? null;
    $exitBtn = $present && can('vehicles.manage') ? post_button(url('vehicles', ['action' => 'exit', 'id' => $present['id']]), 'Enregistrer la sortie', [], 'btn-neo btn-sm', 'Enregistrer la sortie du véhicule ' . $v['plate'] . ' ?', 'box-arrow-right') : '';
    echo card('Passages', $h . '</tbody></table>', $exitBtn) . '</div></div>';
    return;
}

$history = $action === 'history';
$where = [];
$params = [];
if ($history) {
    period_filter('vm.entry_at', $where, $params, today(), today());
    if (($m = input('motif')) && isset(LABELS['vehicle_motif'][$m])) { $where[] = 'vm.motif = ?'; $params[] = $m; }
} else {
    $where[] = 'vm.exit_at IS NULL';
}
$rows = all('SELECT vm.*, v.plate, v.company, v.category, v.id vid, d.name dept, u.full_name agent,
             (SELECT COUNT(*) FROM visitor_movements m WHERE m.vehicle_movement_id = vm.id AND m.exit_at IS NULL) occupants
             FROM vehicle_movements vm JOIN vehicles v ON v.id = vm.vehicle_id LEFT JOIN departments d ON d.id = vm.department_id JOIN users u ON u.id = vm.entry_agent_id'
    . where_sql($where) . ' ORDER BY vm.entry_at DESC LIMIT 2000', $params);
echo page_header($history ? 'Historique des passages de véhicules' : 'Véhicules présents sur le site (' . count($rows) . ')',
    (can('vehicles.manage') ? btn_link(url('vehicles', ['action' => 'entry']), 'Entrée véhicule', 'truck', 'btn-success') : '')
    . btn_link(url('vehicles', ['action' => $history ? 'list' : 'history']), $history ? 'Véhicules présents' : 'Historique', $history ? 'truck-front' : 'clock-history', 'btn-light'));
if ($history) {
    echo filter_bar([ffield('date_from', 'Du', 'date'), ffield('date_to', 'Au', 'date'), ffield('motif', 'Motif', 'select', label_options('vehicle_motif', input('motif')))], 'vehicles', ['action' => 'history']);
}
echo '<div class="card shadow-sm"><div class="card-body table-responsive"><table class="table table-hover align-middle datatable" data-order=\'[[3,"desc"]]\'><thead><tr><th>Immatriculation</th><th>Conducteur</th><th>Motif</th><th>Entrée</th><th>Sortie</th><th>Service</th><th>Agent</th><th></th></tr></thead><tbody>';
foreach ($rows as $r) {
    echo '<tr><td><a href="' . e(url('vehicles', ['action' => 'view', 'id' => $r['vid']])) . '"><strong>' . e($r['plate']) . '</strong></a><div class="small text-muted">' . e($r['company']) . '</div></td><td>' . e($r['driver_name']) . '</td><td>' . e(label('vehicle_motif', $r['motif'])) . '</td>'
        . '<td data-order="' . e($r['entry_at']) . '">' . fmt_dt($r['entry_at']) . '</td><td>' . ($r['exit_at'] ? fmt_dt($r['exit_at']) : '<span class="text-success">' . duration_since($r['entry_at']) . '</span>') . '</td><td>' . e($r['dept']) . '</td><td class="small">' . e($r['agent']) . '</td><td class="text-end">';
    if (!$r['exit_at'] && can('vehicles.manage')) {
        echo '<form method="post" class="d-inline" action="' . e(url('vehicles', ['action' => 'exit', 'id' => $r['id']])) . '" data-confirm="' . e(($r['occupants'] ? $r['occupants'] . ' occupant(s) encore enregistré(s) comme présent(s). ' : '') . 'Enregistrer la sortie du véhicule ' . $r['plate'] . ' ?') . '">' . csrf_field()
            . '<button class="btn btn-sm btn-neo"><i class="bi bi-box-arrow-right"></i> Sortie</button></form>';
    }
    echo '</td></tr>';
}
echo '</tbody></table></div></div>';
