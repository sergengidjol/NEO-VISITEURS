<?php
declare(strict_types=1);

/** MODULE 1 – Tableau de bord (6) */

try {
    alerts_refresh();
} catch (Throwable $e) {
    error_log('Alertes : ' . $e->getMessage());
}

// ---- Filtres (6.3)
$from = input_date('date_from') ?? today();
$to = input_date('date_to') ?? $from;
$fCat = input_int('category_id');
$fContractor = input_int('contractor_id');
$fDept = input_int('department_id');
$fMotif = input('motif');
$fStatus = input('status');
$fAgent = input_int('agent_id');
$p0 = $from . ' 00:00:00';
$p1 = $to . ' 23:59:59';

// Mouvements filtrés (personnes)
$mvWhere = ['m.entry_at BETWEEN ? AND ?'];
$mvParams = [$p0, $p1];
if ($fCat) { $mvWhere[] = '(v.category_id = ? OR vr.category_id = ?)'; array_push($mvParams, $fCat, $fCat); }
if ($fContractor) { $mvWhere[] = 'w.contractor_id = ?'; $mvParams[] = $fContractor; }
if ($fDept) { $mvWhere[] = '(sv.department_id = ? OR vr.host_department_id = ?)'; array_push($mvParams, $fDept, $fDept); }
if ($fMotif) { $mvWhere[] = 'sv.motif = ?'; $mvParams[] = $fMotif; }
if ($fStatus && isset(LABELS['movement_status'][$fStatus])) { $mvWhere[] = 'm.status = ?'; $mvParams[] = $fStatus; }
if ($fAgent) { $mvWhere[] = '(m.entry_agent_id = ? OR m.exit_agent_id = ?)'; array_push($mvParams, $fAgent, $fAgent); }
$mvJoin = 'FROM visitor_movements m LEFT JOIN visitors v ON v.id = m.visitor_id LEFT JOIN contractor_workers w ON w.id = m.worker_id
           LEFT JOIN contractors c ON c.id = w.contractor_id LEFT JOIN visit_requests vr ON vr.id = m.visit_request_id
           LEFT JOIN spontaneous_visits sv ON sv.id = m.spontaneous_visit_id';

// ---- Indicateurs (6.1) – présence en temps réel
$k = [];
$k['visitors_present'] = (int) val("SELECT COUNT(*) FROM visitor_movements WHERE exit_at IS NULL AND person_type = 'visiteur'");
$k['contractors_present'] = (int) val("SELECT COUNT(DISTINCT w.contractor_id) FROM visitor_movements m JOIN contractor_workers w ON w.id = m.worker_id WHERE m.exit_at IS NULL");
$k['workers_present'] = (int) val("SELECT COUNT(*) FROM visitor_movements WHERE exit_at IS NULL AND person_type = 'travailleur'");
$k['vehicles_present'] = (int) val('SELECT COUNT(*) FROM vehicle_movements WHERE exit_at IS NULL');
$k['visits_period'] = (int) val("SELECT COUNT(DISTINCT COALESCE(CONCAT('P', m.visit_request_id), CONCAT('S', m.spontaneous_visit_id), CONCAT('M', m.id))) $mvJoin " . where_sql(array_merge($mvWhere, ["m.person_type = 'visiteur'"])), $mvParams);
$k['programmed'] = (int) val("SELECT COUNT(*) FROM visit_requests WHERE status = 'autorisee' AND COALESCE(postponed_to, desired_date) BETWEEN ? AND ?", [$from, $to]);
$k['spontaneous'] = (int) val('SELECT COUNT(*) FROM spontaneous_visits WHERE arrival_at BETWEEN ? AND ?' . ($fDept ? ' AND department_id = ' . (int) $fDept : '') . ($fMotif ? ' AND motif = ' . db()->quote($fMotif) : ''), [$p0, $p1]);
$k['pending'] = (int) val("SELECT COUNT(*) FROM visit_requests WHERE status IN ('soumise','en_instruction','en_attente_decision')")
    + (int) val("SELECT COUNT(*) FROM spontaneous_visits WHERE status = 'en_attente'")
    + (int) val("SELECT COUNT(*) FROM contractor_authorizations WHERE status = 'en_attente_validation'");
$k['refused'] = (int) val("SELECT COUNT(*) FROM visit_requests WHERE status = 'refusee' AND decision_at BETWEEN ? AND ?", [$p0, $p1])
    + (int) val('SELECT COUNT(*) FROM access_refusals WHERE refused_at BETWEEN ? AND ?', [$p0, $p1]);
$k['expired'] = (int) val("SELECT COUNT(*) FROM contractor_authorizations WHERE status = 'expire'");
$k['incidents'] = can('incidents.view') ? (int) val('SELECT COUNT(*) FROM incidents WHERE occurred_at BETWEEN ? AND ?' . (can('incidents.sensitive') ? '' : ' AND is_sensitive = 0'), [$p0, $p1]) : 0;
$k['badges_out'] = (int) val("SELECT COUNT(*) FROM badges WHERE status IN ('suspendu','perdu')")
    + (int) val("SELECT COUNT(*) FROM badge_assignments ba JOIN visitor_movements m ON m.id = ba.movement_id WHERE ba.returned_at IS NULL AND ba.return_state IS NULL AND DATE(ba.assigned_at) < CURDATE()");

// ---- Informations opérationnelles (6.2)
$lastEntries = all("SELECT m.id, m.entry_at, m.person_type, COALESCE(v.last_name, w.last_name) last_name, COALESCE(v.first_name, w.first_name) first_name,
                    COALESCE(c.name, v.organization) org $mvJoin " . where_sql($mvWhere) . ' ORDER BY m.entry_at DESC LIMIT 8', $mvParams);
$lastExits = all("SELECT m.id, m.exit_at, m.status, m.person_type, COALESCE(v.last_name, w.last_name) last_name, COALESCE(v.first_name, w.first_name) first_name,
                  COALESCE(c.name, v.organization) org $mvJoin " . where_sql(array_merge($mvWhere, ['m.exit_at IS NOT NULL'])) . ' ORDER BY m.exit_at DESC LIMIT 8', $mvParams);
$present = all("SELECT m.id, m.entry_at, m.person_type, COALESCE(v.last_name, w.last_name) last_name, COALESCE(v.first_name, w.first_name) first_name,
                COALESCE(c.name, v.organization) org, b.number badge
                FROM visitor_movements m LEFT JOIN visitors v ON v.id = m.visitor_id LEFT JOIN contractor_workers w ON w.id = m.worker_id
                LEFT JOIN contractors c ON c.id = w.contractor_id
                LEFT JOIN badge_assignments ba ON ba.movement_id = m.id AND ba.returned_at IS NULL AND ba.return_state IS NULL
                LEFT JOIN badges b ON b.id = ba.badge_id
                WHERE m.exit_at IS NULL ORDER BY m.entry_at DESC LIMIT 50");
$activeContractors = all("SELECT c.id, c.name, COUNT(m.id) present FROM contractors c
                          JOIN contractor_workers w ON w.contractor_id = c.id
                          JOIN visitor_movements m ON m.worker_id = w.id AND m.exit_at IS NULL GROUP BY c.id, c.name ORDER BY present DESC");
$vehiclesPresent = all('SELECT vm.id, v.plate, vm.driver_name, vm.motif, vm.entry_at FROM vehicle_movements vm JOIN vehicles v ON v.id = vm.vehicle_id WHERE vm.exit_at IS NULL ORDER BY vm.entry_at DESC LIMIT 10');
$upcoming = all("SELECT vr.id, vr.reference, vr.organization, COALESCE(vr.postponed_to, vr.desired_date) d, vr.desired_time, vr.authorized_count, vc.name cat
                 FROM visit_requests vr JOIN visit_categories vc ON vc.id = vr.category_id
                 WHERE vr.status = 'autorisee' AND COALESCE(vr.postponed_to, vr.desired_date) >= CURDATE() ORDER BY d, vr.desired_time LIMIT 8");

// Demandes nécessitant une validation PAR l'utilisateur connecté
$toValidate = [];
if (can('visits.transmit')) {
    foreach (all("SELECT id, reference, organization FROM visit_requests WHERE status = 'soumise' ORDER BY is_urgent DESC, submitted_at") as $r) {
        $toValidate[] = ['Transmettre à la DI', $r['reference'] . ' – ' . $r['organization'], url('visits', ['action' => 'view', 'id' => $r['id']])];
    }
}
if (can('visits.decide')) {
    foreach (all("SELECT id, reference, organization FROM visit_requests WHERE status = 'en_attente_decision' ORDER BY is_urgent DESC") as $r) {
        $toValidate[] = ['Décision finale', $r['reference'] . ' – ' . $r['organization'], url('visits', ['action' => 'view', 'id' => $r['id']])];
    }
}
foreach (['DI', 'SEC', 'QHSE'] as $step) {
    if (can('visits.opinion.' . strtolower($step))) {
        foreach (all("SELECT vr.id, vr.reference, vr.organization FROM visit_requests vr WHERE vr.status = 'en_instruction'
                      AND (SELECT a.step FROM visit_approvals a WHERE a.visit_request_id = vr.id AND a.status = 'en_attente' ORDER BY a.step_order LIMIT 1) = ?", [$step]) as $r) {
            $toValidate[] = ['Avis ' . label('approval_step', $step), $r['reference'] . ' – ' . $r['organization'], url('visits', ['action' => 'view', 'id' => $r['id']])];
        }
    }
}
if (can('spontaneous.decide')) {
    foreach (all("SELECT s.id, s.reference, v.first_name, v.last_name FROM spontaneous_visits s JOIN visitors v ON v.id = s.visitor_id
                  WHERE s.status = 'en_attente' AND s.department_id = ? ORDER BY s.arrival_at", [current_user()['department_id'] ?? 0]) as $r) {
        $toValidate[] = ['Recevoir le visiteur ?', person_name($r) . ' (' . $r['reference'] . ')', url('spontaneous', ['action' => 'view', 'id' => $r['id']])];
    }
}
if (can('contractors.authorize')) {
    foreach (all("SELECT a.id, a.reference, w.first_name, w.last_name FROM contractor_authorizations a JOIN contractor_workers w ON w.id = a.worker_id WHERE a.status = 'en_attente_validation'") as $r) {
        $toValidate[] = ['Autorisation prestataire', $r['reference'] . ' – ' . person_name($r), url('contractors', ['action' => 'authorization', 'id' => $r['id']])];
    }
}
if (can('movements.validate_noid')) {
    foreach (all('SELECT id, first_name, last_name FROM visitors WHERE without_id = 1 AND without_id_validated_at IS NULL') as $r) {
        $toValidate[] = ['Visiteur sans pièce', person_name($r), url('movements', ['action' => 'noid'])];
    }
}
$securityAlerts = all("SELECT title, message, link, created_at, category FROM notifications WHERE user_id = ? AND is_read = 0 AND category IN ('incident','sortie','expiration') ORDER BY created_at DESC LIMIT 8", [user_id()]);

// Graphique : entrées par heure sur la période
$hourly = array_fill(0, 24, 0);
foreach (all("SELECT HOUR(m.entry_at) h, COUNT(*) n $mvJoin " . where_sql($mvWhere) . ' GROUP BY HOUR(m.entry_at)', $mvParams) as $r) {
    $hourly[(int) $r['h']] = (int) $r['n'];
}
$byType = all("SELECT m.person_type t, COUNT(*) n $mvJoin " . where_sql($mvWhere) . ' GROUP BY m.person_type', $mvParams);

$isAgent = can('movements.entry') && !can('visits.decide');
$periodLabel = $from === $to ? fmt_d($from) : 'du ' . fmt_d($from) . ' au ' . fmt_d($to);

echo page_header('Tableau de bord', '', 'Situation des accès – ' . e($periodLabel) . ' – actualisée à ' . date('H:i'));
?>
<div data-autorefresh="300"></div>

<?php if (can('movements.entry')): ?>
<div class="card shadow-sm mb-3"><div class="card-body">
  <div class="d-flex align-items-center mb-2"><strong><i class="bi bi-lightning-charge text-warning"></i> Accès rapide – poste de garde</strong></div>
  <div class="quick-actions">
    <?php if (can('spontaneous.create')): ?><a class="quick-action accent" href="<?= e(url('spontaneous', ['action' => 'new'])) ?>"><i class="bi bi-person-plus"></i>Nouvelle visite</a><?php endif; ?>
    <a class="quick-action" href="<?= e(url('movements', ['action' => 'entry'])) ?>"><i class="bi bi-person-check"></i>Visiteur déjà enregistré</a>
    <a class="quick-action" href="<?= e(url('movements', ['action' => 'entry'])) ?>"><i class="bi bi-box-arrow-in-right"></i>Nouvelle entrée</a>
    <a class="quick-action" href="<?= e(url('movements', ['action' => 'present'])) ?>"><i class="bi bi-box-arrow-right"></i>Enregistrer une sortie</a>
    <a class="quick-action" href="<?= e(url('contractors', ['action' => 'workers'])) ?>"><i class="bi bi-person-gear"></i>Rechercher un prestataire</a>
    <?php if (can('vehicles.manage')): ?><a class="quick-action" href="<?= e(url('vehicles', ['action' => 'entry'])) ?>"><i class="bi bi-truck"></i>Enregistrer un véhicule</a><?php endif; ?>
    <?php if (can('deliveries.create')): ?><a class="quick-action" href="<?= e(url('deliveries', ['action' => 'new'])) ?>"><i class="bi bi-box-seam"></i>Enregistrer une livraison</a><?php endif; ?>
    <?php if (can('incidents.create')): ?><a class="quick-action accent" href="<?= e(url('incidents', ['action' => 'new'])) ?>"><i class="bi bi-exclamation-triangle"></i>Déclarer un incident</a><?php endif; ?>
    <a class="quick-action" href="<?= e(url('movements', ['action' => 'present'])) ?>"><i class="bi bi-people"></i>Personnes présentes</a>
  </div>
</div></div>
<?php endif; ?>

<?= filter_bar([
    ffield('date_from', 'Du', 'date'), ffield('date_to', 'Au', 'date'),
    ffield('category_id', 'Catégorie', 'select', options(array_column(all('SELECT id, name FROM visit_categories ORDER BY name'), 'name', 'id'), $fCat, true, 'Toutes')),
    ffield('contractor_id', 'Entreprise prestataire', 'select', options(array_column(all('SELECT id, name FROM contractors ORDER BY name'), 'name', 'id'), $fContractor, true, 'Toutes')),
    ffield('department_id', 'Service destinataire', 'select', dept_options($fDept)),
    ffield('motif', 'Motif', 'select', label_options('spontaneous_motif', $fMotif)),
    ffield('status', 'Statut', 'select', options(array_intersect_key(array_map(fn ($v) => $v[0], LABELS['movement_status']), array_flip(['present', 'sorti', 'anomalie_sortie'])), $fStatus, true, 'Tous')),
    ffield('agent_id', 'Agent', 'select', user_options($fAgent, 'movements.entry')),
], 'dashboard') ?>

<div class="row g-3 mb-3">
  <div class="col-6 col-md-4 col-xl-2"><?= kpi('Visiteurs présents', $k['visitors_present'], 'people-fill', 'success', url('movements', ['action' => 'present'])) ?></div>
  <div class="col-6 col-md-4 col-xl-2"><?= kpi('Prestataires présents', $k['contractors_present'], 'building', 'primary', url('movements', ['action' => 'present', 'type' => 'travailleur'])) ?></div>
  <div class="col-6 col-md-4 col-xl-2"><?= kpi('Travailleurs externes', $k['workers_present'], 'person-gear', 'primary', url('movements', ['action' => 'present', 'type' => 'travailleur'])) ?></div>
  <div class="col-6 col-md-4 col-xl-2"><?= kpi('Véhicules présents', $k['vehicles_present'], 'truck', 'info', url('vehicles')) ?></div>
  <div class="col-6 col-md-4 col-xl-2"><?= kpi('Visites sur la période', $k['visits_period'], 'door-open', 'secondary', url('movements', ['date_from' => $from, 'date_to' => $to])) ?></div>
  <div class="col-6 col-md-4 col-xl-2"><?= kpi('Visites programmées', $k['programmed'], 'calendar-check', 'primary', url('visits', ['status' => 'autorisee'])) ?></div>
  <div class="col-6 col-md-4 col-xl-2"><?= kpi('Visites spontanées', $k['spontaneous'], 'person-walking', 'secondary', url('spontaneous', ['date_from' => $from, 'date_to' => $to])) ?></div>
  <div class="col-6 col-md-4 col-xl-2"><?= kpi('Demandes en attente', $k['pending'], 'hourglass-split', 'warning', url('visits', ['status' => 'pending'])) ?></div>
  <div class="col-6 col-md-4 col-xl-2"><?= kpi('Demandes / accès refusés', $k['refused'], 'slash-circle', 'danger', url('reports', ['report' => 'refusals', 'date_from' => $from, 'date_to' => $to])) ?></div>
  <div class="col-6 col-md-4 col-xl-2"><?= kpi('Autorisations expirées', $k['expired'], 'calendar-x', 'danger', url('contractors', ['action' => 'authorizations', 'status' => 'expire'])) ?></div>
  <div class="col-6 col-md-4 col-xl-2"><?= kpi('Incidents', $k['incidents'], 'exclamation-octagon', 'danger', url('incidents')) ?></div>
  <div class="col-6 col-md-4 col-xl-2"><?= kpi('Badges non restitués', $k['badges_out'], 'person-badge', 'warning', url('badges', ['status' => 'suspendu'])) ?></div>
</div>

<div class="row g-3">
  <div class="col-xl-8">
    <?php
    $rows = '';
    foreach ($present as $r) {
        $rows .= '<tr><td>' . status_badge('person_type', $r['person_type']) . '</td><td><a href="' . e(url('movements', ['action' => 'view', 'id' => $r['id']])) . '">' . e(person_name($r)) . '</a></td><td>' . e($r['org']) . '</td><td>' . e($r['badge'] ?? '—') . '</td><td>' . fmt_dt($r['entry_at'], 'd/m H:i') . '</td><td>' . duration_since($r['entry_at']) . '</td></tr>';
    }
    echo card('<i class="bi bi-people-fill text-success"></i> Personnes actuellement présentes (' . count($present) . ')',
        $present ? '<div class="table-responsive"><table class="table table-sm table-hover mb-0"><thead><tr><th>Type</th><th>Nom</th><th>Organisation</th><th>Badge</th><th>Entrée</th><th>Durée</th></tr></thead><tbody>' . $rows . '</tbody></table></div>' : empty_state('Aucune personne présente sur le site.'),
        btn_link(url('movements', ['action' => 'present']), 'Tout voir', '', 'btn-sm btn-light'));
    ?>
    <div class="row g-3">
      <div class="col-md-6">
        <?php
        $h = '';
        foreach ($lastEntries as $r) {
            $h .= '<li class="list-group-item d-flex justify-content-between"><span><i class="bi bi-box-arrow-in-right text-success"></i> ' . e(person_name($r)) . ' <small class="text-muted">' . e($r['org']) . '</small></span><small>' . fmt_dt($r['entry_at'], 'd/m H:i') . '</small></li>';
        }
        echo card('Dernières entrées', $h ? '<ul class="list-group list-group-flush">' . $h . '</ul>' : empty_state('Aucune entrée'), '', 'h-100');
        ?>
      </div>
      <div class="col-md-6">
        <?php
        $h = '';
        foreach ($lastExits as $r) {
            $h .= '<li class="list-group-item d-flex justify-content-between"><span><i class="bi bi-box-arrow-right text-secondary"></i> ' . e(person_name($r)) . ($r['status'] === 'anomalie_sortie' ? ' ' . status_badge('movement_status', 'anomalie_sortie') : '') . '</span><small>' . fmt_dt($r['exit_at'], 'd/m H:i') . '</small></li>';
        }
        echo card('Dernières sorties', $h ? '<ul class="list-group list-group-flush">' . $h . '</ul>' : empty_state('Aucune sortie'), '', 'h-100');
        ?>
      </div>
    </div>
    <div class="row g-3 mt-0">
      <div class="col-md-8"><?= card('Entrées par heure', '<canvas height="130" data-chart="' . e(json_encode([
          'type' => 'bar',
          'data' => ['labels' => array_map(fn ($h) => sprintf('%02dh', $h), range(0, 23)), 'datasets' => [['label' => 'Entrées', 'data' => $hourly, 'backgroundColor' => '#8a3815', 'borderRadius' => 3]]],
          'options' => ['plugins' => ['legend' => ['display' => false]], 'scales' => ['y' => ['beginAtZero' => true, 'ticks' => ['precision' => 0]]]],
      ])) . '"></canvas>') ?></div>
      <div class="col-md-4"><?= card('Répartition', $byType ? '<canvas height="200" data-chart="' . e(json_encode([
          'type' => 'doughnut',
          'data' => ['labels' => array_map(fn ($r) => label('person_type', $r['t']), $byType), 'datasets' => [['data' => array_map('intval', array_column($byType, 'n')), 'backgroundColor' => ['#8a3815', '#c68a2e']]]],
          'options' => ['plugins' => ['legend' => ['position' => 'bottom']]],
      ])) . '"></canvas>' : empty_state('Pas de données')) ?></div>
    </div>
  </div>

  <div class="col-xl-4">
    <?php
    $h = '';
    foreach ($toValidate as [$what, $txt, $link]) {
        $h .= '<a class="list-group-item list-group-item-action" href="' . e($link) . '"><span class="badge bg-warning text-dark me-1">' . e($what) . '</span> ' . e($txt) . '</a>';
    }
    echo card('<i class="bi bi-check2-square text-warning"></i> À valider (' . count($toValidate) . ')', $h ? '<div class="list-group list-group-flush">' . $h . '</div>' : empty_state('Rien à valider', 'check2-circle'));

    $h = '';
    foreach ($securityAlerts as $a) {
        $h .= '<a class="list-group-item list-group-item-action" href="' . e($a['link'] ?: url('notifications')) . '">' . status_badge('notif_category', $a['category']) . ' <strong>' . e($a['title']) . '</strong><div class="small text-muted">' . e($a['message']) . '</div></a>';
    }
    echo card('<i class="bi bi-shield-exclamation text-danger"></i> Alertes de sécurité', $h ? '<div class="list-group list-group-flush">' . $h . '</div>' : empty_state('Aucune alerte', 'shield-check'), btn_link(url('notifications'), 'Toutes', '', 'btn-sm btn-light'));

    $h = '';
    foreach ($upcoming as $u) {
        $h .= '<a class="list-group-item list-group-item-action" href="' . e(url('visits', ['action' => 'view', 'id' => $u['id']])) . '"><div class="d-flex justify-content-between"><strong>' . e($u['organization']) . '</strong><small>' . fmt_d($u['d']) . ' ' . e(substr($u['desired_time'], 0, 5)) . '</small></div><small class="text-muted">' . e($u['reference']) . ' · ' . e($u['cat']) . ' · ' . (int) $u['authorized_count'] . ' pers.</small></a>';
    }
    echo card('<i class="bi bi-calendar-event"></i> Prochaines visites programmées', $h ? '<div class="list-group list-group-flush">' . $h . '</div>' : empty_state('Aucune visite programmée'));

    $h = '';
    foreach ($activeContractors as $c) {
        $h .= '<li class="list-group-item d-flex justify-content-between"><a href="' . e(url('contractors', ['action' => 'view', 'id' => $c['id']])) . '">' . e($c['name']) . '</a><span class="badge bg-primary">' . (int) $c['present'] . ' présent(s)</span></li>';
    }
    echo card('<i class="bi bi-building-gear"></i> Prestataires actifs sur site', $h ? '<ul class="list-group list-group-flush">' . $h . '</ul>' : empty_state('Aucun prestataire présent'));

    $h = '';
    foreach ($vehiclesPresent as $vp) {
        $h .= '<li class="list-group-item d-flex justify-content-between"><span><strong>' . e($vp['plate']) . '</strong> <small class="text-muted">' . e($vp['driver_name']) . ' · ' . e(label('vehicle_motif', $vp['motif'])) . '</small></span><small>' . duration_since($vp['entry_at']) . '</small></li>';
    }
    echo card('<i class="bi bi-truck"></i> Véhicules présents', $h ? '<ul class="list-group list-group-flush">' . $h . '</ul>' : empty_state('Aucun véhicule présent'));
    ?>
  </div>
</div>
