<?php
declare(strict_types=1);

/** MODULE 14 – Logistique : salle, rafraîchissements, repas, accueil, documents (19) */

$uid = user_id();

if (is_post()) {
    require_perm('logistics.manage');
    $tid = (int) input_int('task_id');
    $task = one('SELECT * FROM logistics_tasks WHERE id = ?', [$tid]) ?? abort(404);
    switch ($action) {
        case 'update':
            visit_update_task('logistics_tasks', $tid, [
                'status' => input('status'), 'observations' => input('observations'),
                'responsible_name' => input('responsible_name'), 'details' => input('details'),
                'scheduled_at' => input_datetime('scheduled_at') ?? $task['scheduled_at'],
            ], $uid);
            flash('success', 'Tâche logistique mise à jour.');
            redirect('logistics', ['visit' => $task['visit_request_id']]);
    }
    abort(404);
}

$visitId = input_int('visit');
if ($visitId) {
    $v = visit_get($visitId);
    $tasks = all('SELECT t.*, u.full_name upd FROM logistics_tasks t LEFT JOIN users u ON u.id = t.updated_by WHERE t.visit_request_id = ? ORDER BY t.scheduled_at, t.id', [$visitId]);
    echo page_header('Logistique – ' . $v['reference'], btn_link(url('logistics'), 'Logistique', 'arrow-left', 'btn-light') . btn_link(url('visits', ['action' => 'view', 'id' => $visitId]), 'Dossier', 'folder2-open', 'btn-outline-secondary'),
        e($v['organization']) . ' – ' . fmt_d(visit_effective_date($v)) . ' à ' . e(substr((string) $v['desired_time'], 0, 5)) . ' – ' . (int) ($v['authorized_count'] ?? $v['announced_count']) . ' personne(s)');
    $prest = array_map(fn ($p) => PRESTATIONS[$p] ?? $p, visit_prestations($v));
    echo '<div class="alert alert-light border small"><strong>Prestations autorisées par la DG :</strong> ' . ($prest ? e(implode(', ', $prest)) : 'aucune') . '</div>';
    if (!$tasks) {
        echo empty_state('Aucune tâche logistique pour cette visite.');
    }
    echo '<div class="row g-3">';
    foreach ($tasks as $t) {
        $ro = !can('logistics.manage') || $v['status'] === 'cloturee';
        echo '<div class="col-lg-6"><form method="post" class="card shadow-sm h-100" action="' . e(url('logistics', ['action' => 'update'])) . '">' . csrf_field()
            . '<input type="hidden" name="task_id" value="' . (int) $t['id'] . '"><div class="card-header d-flex justify-content-between"><strong>' . e($t['label']) . '</strong>' . status_badge('task_status', $t['status']) . '</div><div class="card-body row g-2">'
            . '<div class="col-12 small text-muted">' . e(label('logistics_type', $t['task_type'])) . ($t['done_at'] ? ' – réalisé le ' . fmt_dt($t['done_at']) : '') . ($t['upd'] ? ' – mis à jour par ' . e($t['upd']) : '') . '</div>'
            . field('responsible_name', 'Responsable', $t['responsible_name'], ['col' => 'col-md-6'])
            . field('scheduled_at', 'Date / heure prévue', $t['scheduled_at'] ? date('Y-m-d\TH:i', strtotime($t['scheduled_at'])) : null, ['type' => 'datetime-local', 'col' => 'col-md-6'])
            . field('details', 'Détails (salle, menu, documents…)', $t['details'], ['type' => 'textarea', 'rows' => 2, 'col' => 'col-12'])
            . field('status', 'Statut', null, ['type' => 'select', 'col' => 'col-md-5', 'options' => label_options('task_status', $t['status'], false)])
            . field('observations', 'Observations', $t['observations'], ['col' => 'col-md-7'])
            . '</div>' . ($ro ? '' : '<div class="card-footer text-end"><button class="btn btn-sm btn-neo">Enregistrer</button></div>') . '</form></div>';
    }
    echo '</div>';
    return;
}

$scope = input('scope', 'a_venir');
$cond = $scope === 'tout' ? '1=1' : "COALESCE(vr.postponed_to, vr.desired_date) >= CURDATE()";
$rows = all("SELECT vr.id, vr.reference, vr.organization, vr.status, COALESCE(vr.postponed_to, vr.desired_date) d, vr.desired_time,
             COUNT(t.id) total, SUM(t.status IN ('realise','non_applicable')) done, SUM(t.status = 'non_realise') ko
             FROM logistics_tasks t JOIN visit_requests vr ON vr.id = t.visit_request_id WHERE $cond
             GROUP BY vr.id ORDER BY d " . ($scope === 'tout' ? 'DESC' : 'ASC') . ' LIMIT 500');
echo page_header('Logistique des visites');
echo '<ul class="nav nav-pills mb-3"><li class="nav-item"><a class="nav-link ' . ($scope !== 'tout' ? 'active' : '') . '" href="' . e(url('logistics')) . '">À venir</a></li><li class="nav-item"><a class="nav-link ' . ($scope === 'tout' ? 'active' : '') . '" href="' . e(url('logistics', ['scope' => 'tout'])) . '">Historique</a></li></ul>';
$h = '<table class="table table-hover datatable align-middle"><thead><tr><th>Visite</th><th>Organisation</th><th>Date</th><th>Avancement</th><th>Statut visite</th></tr></thead><tbody>';
foreach ($rows as $r) {
    $pct = $r['total'] ? (int) round(100 * $r['done'] / $r['total']) : 0;
    $h .= '<tr><td><a href="' . e(url('logistics', ['visit' => $r['id']])) . '">' . e($r['reference']) . '</a></td><td>' . e($r['organization']) . '</td><td data-order="' . e($r['d']) . '">' . fmt_d($r['d']) . ' ' . e(substr((string) $r['desired_time'], 0, 5)) . '</td>'
        . '<td><div class="progress" style="height:18px"><div class="progress-bar ' . ($r['ko'] ? 'bg-danger' : 'bg-success') . '" style="width:' . $pct . '%">' . (int) $r['done'] . '/' . (int) $r['total'] . '</div></div></td><td>' . status_badge('visit_status', $r['status']) . '</td></tr>';
}
echo card('Visites avec prestations logistiques', $rows ? $h . '</tbody></table>' : empty_state('Aucune prestation logistique.'));
