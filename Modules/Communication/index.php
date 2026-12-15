<?php
declare(strict_types=1);

/** MODULE 15 – Communication : couverture audiovisuelle autorisée par la DG (20) */

$uid = user_id();

if (is_post()) {
    require_perm('communication.manage');
    $tid = (int) input_int('task_id');
    $task = one('SELECT * FROM communication_tasks WHERE id = ?', [$tid]) ?? abort(404);
    if ($action === 'update') {
        visit_update_task('communication_tasks', $tid, [
            'status' => input('status'), 'observations' => input('observations'), 'equipment' => input('equipment'),
            'agents' => input('agents'), 'media_references' => input('media_references'),
        ], $uid);
        flash('success', 'Couverture mise à jour.');
        redirect('communication', ['visit' => $task['visit_request_id']]);
    }
    abort(404);
}

$visitId = input_int('visit');
if ($visitId) {
    $v = visit_get($visitId);
    $tasks = all('SELECT t.*, u.full_name upd FROM communication_tasks t LEFT JOIN users u ON u.id = t.updated_by WHERE t.visit_request_id = ? ORDER BY t.id', [$visitId]);
    echo page_header('Communication – ' . $v['reference'], btn_link(url('communication'), 'Communication', 'arrow-left', 'btn-light') . btn_link(url('visits', ['action' => 'view', 'id' => $visitId]), 'Dossier', 'folder2-open', 'btn-outline-secondary'),
        e($v['organization']) . ' – ' . fmt_d(visit_effective_date($v)) . ' à ' . e(substr((string) $v['desired_time'], 0, 5)));
    if (!in_array('couverture_audiovisuelle', visit_prestations($v), true)) {
        echo '<div class="alert alert-warning">La couverture audiovisuelle n\'a pas été autorisée par la Direction Générale pour cette visite.</div>';
    }
    if (!$tasks) {
        echo empty_state('Aucune tâche de communication.');
    }
    foreach ($tasks as $t) {
        $ro = !can('communication.manage');
        echo '<form method="post" class="card shadow-sm mb-3" action="' . e(url('communication', ['action' => 'update'])) . '">' . csrf_field()
            . '<input type="hidden" name="task_id" value="' . (int) $t['id'] . '"><div class="card-header d-flex justify-content-between"><strong>' . e($t['label']) . '</strong>' . status_badge('task_status', $t['status']) . '</div><div class="card-body row g-3">'
            . field('agents', 'Agents désignés', $t['agents'], ['col' => 'col-md-6'])
            . field('equipment', 'Matériel nécessaire', $t['equipment'], ['col' => 'col-md-6'])
            . field('status', 'Statut', null, ['type' => 'select', 'col' => 'col-md-4', 'options' => label_options('task_status', $t['status'], false)])
            . field('media_references', 'Références des photos / vidéos produites', $t['media_references'], ['col' => 'col-md-8', 'help' => 'Emplacement de stockage, numéros de fichiers…'])
            . field('observations', 'Observations', $t['observations'], ['type' => 'textarea', 'rows' => 2, 'col' => 'col-12'])
            . '<div class="col-12 small text-muted">' . ($t['done_at'] ? 'Couverture réalisée le ' . fmt_dt($t['done_at']) : '') . ($t['upd'] ? ' – mise à jour par ' . e($t['upd']) : '') . '</div>'
            . '</div>' . ($ro ? '' : '<div class="card-footer text-end"><button class="btn btn-neo">Enregistrer</button></div>') . '</form>';
    }
    return;
}

$rows = all("SELECT t.*, vr.reference, vr.organization, COALESCE(vr.postponed_to, vr.desired_date) d, vr.desired_time
             FROM communication_tasks t JOIN visit_requests vr ON vr.id = t.visit_request_id ORDER BY d DESC LIMIT 500");
echo page_header('Communication et couverture audiovisuelle');
$h = '<table class="table table-hover datatable align-middle"><thead><tr><th>Visite</th><th>Organisation</th><th>Date</th><th>Agents</th><th>Statut</th><th>Médias</th></tr></thead><tbody>';
foreach ($rows as $r) {
    $h .= '<tr><td><a href="' . e(url('communication', ['visit' => $r['visit_request_id']])) . '">' . e($r['reference']) . '</a></td><td>' . e($r['organization']) . '</td>'
        . '<td data-order="' . e($r['d']) . '">' . fmt_d($r['d']) . ' ' . e(substr((string) $r['desired_time'], 0, 5)) . '</td><td>' . e($r['agents']) . '</td><td>' . status_badge('task_status', $r['status']) . '</td><td class="small">' . e($r['media_references']) . '</td></tr>';
}
echo card('Couvertures autorisées', $rows ? $h . '</tbody></table>' : empty_state('Aucune couverture audiovisuelle programmée.'));
