<?php
declare(strict_types=1);

/** MODULE 11 – Livraisons et réceptions (16) : passage du véhicule ≠ livraison annoncée ≠ réception effective */

$uid = user_id();
$id = input_int('id');

if (is_post()) {
    switch ($action) {
        case 'save':
            require_perm('deliveries.create');
            require_fields(['supplier' => 'Fournisseur', 'driver_name' => 'Conducteur', 'goods_nature' => 'Nature des marchandises', 'department_id' => 'Service destinataire']);
            if (!isset(LABELS['delivery_type'][input('delivery_type')])) {
                throw new BusinessRuleException('Type de livraison invalide.');
            }
            $vmId = input_int('vehicle_movement_id');
            $plate = input('vehicle_plate') ? normalize_plate((string) input('vehicle_plate')) : null;
            if (!$vmId && $plate) {
                $vmId = val('SELECT vm.id FROM vehicle_movements vm JOIN vehicles v ON v.id = vm.vehicle_id WHERE v.plate = ? AND vm.exit_at IS NULL', [$plate]) ?: null;
            }
            $row = ['reference' => next_reference('LIV'), 'supplier' => input('supplier'), 'driver_name' => input('driver_name'), 'vehicle_plate' => $plate,
                'vehicle_movement_id' => $vmId, 'delivery_type' => input('delivery_type'), 'goods_nature' => input('goods_nature'),
                'delivery_note_number' => input('delivery_note_number'), 'department_id' => input_int('department_id'), 'announced_at' => input_datetime('announced_at') ?? now(),
                'announced_quantity' => input('announced_quantity'), 'observations' => input('observations'), 'status' => 'annoncee', 'registered_by' => $uid];
            $did = insert('deliveries', $row);
            audit('creation', 'Livraisons', 'delivery', $did, null, $row);
            notify(['department_id' => $row['department_id']], 'info', 'Livraison à réceptionner : ' . $row['reference'], $row['supplier'] . ' – ' . $row['goods_nature'] . ($row['delivery_note_number'] ? ' (BL ' . $row['delivery_note_number'] . ')' : ''),
                url('deliveries', ['action' => 'view', 'id' => $did]));
            flash('success', 'Livraison enregistrée ; le service destinataire est notifié.');
            redirect('deliveries', ['action' => 'view', 'id' => $did]);

        case 'receive':
            require_perm('deliveries.receive');
            $d = one('SELECT * FROM deliveries WHERE id = ?', [$id]) ?? throw new BusinessRuleException('Livraison introuvable.');
            $result = (string) input('result');
            if (!in_array($result, ['recue', 'partiellement_recue', 'refusee', 'en_attente_verification'], true)) {
                throw new BusinessRuleException('Résultat de réception invalide.');
            }
            if (in_array($d['status'], ['recue', 'refusee'], true)) {
                throw new BusinessRuleException('Cette livraison est déjà clôturée.');
            }
            $myDept = current_user()['department_id'] ?? null;
            if ((int) $d['department_id'] !== (int) $myDept && !can('admin.users')) {
                throw new BusinessRuleException('Seul le service destinataire peut confirmer la réception.');
            }
            if (in_array($result, ['partiellement_recue', 'refusee'], true) && !input('observations')) {
                throw new BusinessRuleException('Précisez les observations (écarts, motif de refus).');
            }
            tx(function () use ($id, $result, $uid, $d) {
                $row = ['delivery_id' => $id, 'result' => $result, 'received_quantity' => input('received_quantity'), 'receiver_name' => input('receiver_name') ?? current_user()['full_name'],
                    'received_by' => $uid, 'received_at' => now(), 'observations' => input('observations')];
                insert('delivery_receipts', $row);
                update('deliveries', ['status' => $result], 'id = ?', [$id]);
                audit('reception', 'Livraisons', 'delivery', $id, ['status' => $d['status']], $row);
                notify(['users' => [$d['registered_by']]], 'info', 'Livraison ' . $d['reference'] . ' : ' . label('delivery_status', $result), $row['observations'], url('deliveries', ['action' => 'view', 'id' => $id]));
            });
            flash('success', 'Confirmation de réception enregistrée.');
            redirect('deliveries', ['action' => 'view', 'id' => $id]);
    }
    abort(404);
}

if ($action === 'new') {
    require_perm('deliveries.create');
    $vm = ($vmId = input_int('vehicle_movement_id')) ? one('SELECT vm.*, v.plate, v.company FROM vehicle_movements vm JOIN vehicles v ON v.id = vm.vehicle_id WHERE vm.id = ?', [$vmId]) : null;
    $present = all('SELECT v.plate FROM vehicle_movements vm JOIN vehicles v ON v.id = vm.vehicle_id WHERE vm.exit_at IS NULL ORDER BY v.plate');
    echo page_header('Enregistrer une livraison / réception', btn_link(url('deliveries'), 'Retour', 'arrow-left', 'btn-light'));
    echo '<form method="post" class="card shadow-sm" action="' . e(url('deliveries', ['action' => 'save'])) . '"><div class="card-body row g-3">' . csrf_field()
        . '<input type="hidden" name="vehicle_movement_id" value="' . e($vmId) . '">'
        . field('delivery_type', 'Type', null, ['type' => 'select', 'required' => true, 'col' => 'col-md-3', 'options' => label_options('delivery_type', $vm ? ($vm['motif'] === 'expedition' ? 'expedition' : 'livraison') : 'livraison', false)])
        . field('supplier', 'Fournisseur / transporteur', $vm['company'] ?? null, ['required' => true, 'col' => 'col-md-5'])
        . field('department_id', 'Service destinataire', null, ['type' => 'select', 'required' => true, 'col' => 'col-md-4', 'options' => dept_options($vm['department_id'] ?? val("SELECT id FROM departments WHERE code = 'LOG'"))])
        . field('driver_name', 'Conducteur', $vm['driver_name'] ?? null, ['required' => true, 'col' => 'col-md-4'])
        . ($vm ? field('vehicle_plate', 'Immatriculation', $vm['plate'], ['col' => 'col-md-4', 'attrs' => ['readonly' => true]])
               : field('vehicle_plate', 'Véhicule présent', null, ['type' => 'select', 'col' => 'col-md-4', 'options' => options(array_combine(array_column($present, 'plate'), array_column($present, 'plate')), null, true, 'Aucun / non enregistré')]))
        . field('announced_at', 'Date et heure', date('Y-m-d\TH:i'), ['type' => 'datetime-local', 'col' => 'col-md-4'])
        . field('goods_nature', 'Nature des marchandises', null, ['required' => true, 'col' => 'col-md-6'])
        . field('delivery_note_number', 'N° du bon de livraison', null, ['col' => 'col-md-3'])
        . field('announced_quantity', 'Quantité annoncée', null, ['col' => 'col-md-3'])
        . field('observations', 'Observations', null, ['type' => 'textarea', 'rows' => 2, 'col' => 'col-12'])
        . '</div><div class="card-footer text-end"><button class="btn btn-neo">Enregistrer</button></div></form>';
    return;
}

if ($action === 'view') {
    $d = one('SELECT d.*, dp.name dept, u.full_name registered FROM deliveries d JOIN departments dp ON dp.id = d.department_id JOIN users u ON u.id = d.registered_by WHERE d.id = ?', [$id]) ?? throw new BusinessRuleException('Livraison introuvable.');
    $receipts = all('SELECT r.*, u.full_name FROM delivery_receipts r JOIN users u ON u.id = r.received_by WHERE r.delivery_id = ? ORDER BY r.received_at', [$id]);
    $vm = $d['vehicle_movement_id'] ? one('SELECT entry_at, exit_at FROM vehicle_movements WHERE id = ?', [$d['vehicle_movement_id']]) : null;
    echo page_header('Livraison ' . $d['reference'], btn_link(url('deliveries'), 'Liste', 'arrow-left', 'btn-light'), status_badge('delivery_status', $d['status']));
    echo '<div class="row g-3"><div class="col-lg-6">' . card('1. Livraison annoncée', kv([
        'Type' => e(label('delivery_type', $d['delivery_type'])), 'Fournisseur' => e($d['supplier']), 'Conducteur' => e($d['driver_name']),
        'Marchandises' => e($d['goods_nature']), 'Bon de livraison' => e($d['delivery_note_number']), 'Quantité annoncée' => e($d['announced_quantity']),
        'Service destinataire' => e($d['dept']), 'Date' => fmt_dt($d['announced_at']), 'Enregistrée par' => e($d['registered']), 'Observations' => e($d['observations']),
    ])) . card('2. Passage du véhicule', $vm ? kv(['Immatriculation' => e($d['vehicle_plate']), 'Entrée' => fmt_dt($vm['entry_at']), 'Sortie' => $vm['exit_at'] ? fmt_dt($vm['exit_at']) : '<span class="text-success">Présent</span>'])
        : '<span class="text-muted">' . ($d['vehicle_plate'] ? 'Véhicule ' . e($d['vehicle_plate']) . ' non rattaché à un passage.' : 'Aucun passage de véhicule rattaché.') . '</span>') . '</div><div class="col-lg-6">';
    $h = '<ul class="timeline">';
    foreach ($receipts as $r) {
        $h .= '<li class="' . ($r['result'] === 'recue' ? 'ok' : ($r['result'] === 'refusee' ? 'ko' : 'wait')) . '">' . status_badge('delivery_status', $r['result']) . ' – ' . fmt_dt($r['received_at']) . '<br>Réceptionné par <strong>' . e($r['receiver_name']) . '</strong> (saisi par ' . e($r['full_name']) . ')'
            . ($r['received_quantity'] ? '<br>Quantité : ' . e($r['received_quantity']) : '') . ($r['observations'] ? '<div class="text-pre">' . e($r['observations']) . '</div>' : '') . '</li>';
    }
    $h = $receipts ? $h . '</ul>' : empty_state('Réception non encore confirmée.');
    $myDept = current_user()['department_id'] ?? null;
    if (can('deliveries.receive') && !in_array($d['status'], ['recue', 'refusee'], true) && ((int) $d['department_id'] === (int) $myDept || can('admin.users'))) {
        $h .= '<form method="post" class="border-top pt-3 row g-2" action="' . e(url('deliveries', ['action' => 'receive', 'id' => $id])) . '">' . csrf_field()
            . field('result', 'Résultat', null, ['type' => 'select', 'required' => true, 'options' => options(array_map(fn ($x) => $x[0], array_intersect_key(LABELS['delivery_status'], array_flip(['recue', 'partiellement_recue', 'refusee', 'en_attente_verification']))))])
            . field('received_quantity', 'Quantité reçue', null)
            . field('receiver_name', 'Responsable de la réception', current_user()['full_name'], ['required' => true, 'col' => 'col-12'])
            . field('observations', 'Observations (écarts, motif de refus)', null, ['type' => 'textarea', 'rows' => 2, 'col' => 'col-12'])
            . '<div class="col-12"><button class="btn btn-success">Confirmer</button></div></form>';
    }
    echo card('3. Réception effective', $h) . '</div></div>';
    return;
}

$where = [];
$params = [];
period_filter('d.announced_at', $where, $params, date('Y-m-d', strtotime('-7 days')));
if (($s = input('status')) && isset(LABELS['delivery_status'][$s])) { $where[] = 'd.status = ?'; $params[] = $s; }
if ($dep = input_int('department_id')) { $where[] = 'd.department_id = ?'; $params[] = $dep; }
if (input('mine')) { $where[] = 'd.department_id = ?'; $params[] = current_user()['department_id'] ?? 0; }
$rows = all('SELECT d.*, dp.name dept FROM deliveries d JOIN departments dp ON dp.id = d.department_id' . where_sql($where) . ' ORDER BY d.announced_at DESC LIMIT 2000', $params);
echo page_header('Livraisons et réceptions', (can('deliveries.create') ? btn_link(url('deliveries', ['action' => 'new']), 'Nouvelle livraison', 'plus-lg') : '') . (can('deliveries.receive') ? btn_link(url('deliveries', ['mine' => 1, 'status' => 'annoncee']), 'À réceptionner par mon service', 'inbox', 'btn-outline-primary') : ''));
echo filter_bar([ffield('date_from', 'Du', 'date'), ffield('date_to', 'Au', 'date'), ffield('status', 'Statut', 'select', label_options('delivery_status', input('status'))), ffield('department_id', 'Service', 'select', dept_options(input('department_id')))], 'deliveries');
echo '<div class="card shadow-sm"><div class="card-body table-responsive"><table class="table table-hover datatable" data-order=\'[[1,"desc"]]\'><thead><tr><th>Réf.</th><th>Date</th><th>Fournisseur</th><th>Marchandises</th><th>BL</th><th>Véhicule</th><th>Service</th><th>Statut</th></tr></thead><tbody>';
foreach ($rows as $r) {
    echo '<tr><td><a href="' . e(url('deliveries', ['action' => 'view', 'id' => $r['id']])) . '">' . e($r['reference']) . '</a></td><td data-order="' . e($r['announced_at']) . '">' . fmt_dt($r['announced_at']) . '</td><td>' . e($r['supplier']) . '</td><td>' . e($r['goods_nature']) . '</td><td>' . e($r['delivery_note_number']) . '</td><td>' . e($r['vehicle_plate']) . '</td><td>' . e($r['dept']) . '</td><td>' . status_badge('delivery_status', $r['status']) . '</td></tr>';
}
echo '</tbody></table></div></div>';
