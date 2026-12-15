<?php
declare(strict_types=1);

/** MODULE 6 – Identification photographique (11) */

$uid = user_id();
$type = input('type') === 'worker' ? 'worker' : 'visitor';
$id = input_int('id');

if (is_post() && $action === 'save') {
    require_perm('identification.capture');
    $data = (string) input('photo_data', '');
    if ($data === '') {
        throw new BusinessRuleException('Aucune photographie capturée.');
    }
    identification_save_photo($type, (int) $id, $data, $uid);
    flash('success', 'Photographie enregistrée et associée à la fiche.');
    if (input('back') === 'entry') {
        redirect('movements', ['action' => 'entry', $type === 'worker' ? 'worker_id' : 'visitor_id' => $id, 'person_type' => $type === 'worker' ? 'travailleur' : 'visiteur']);
    }
    redirect('identification', ['action' => 'capture', 'type' => $type, 'id' => $id]);
}

if ($action === 'capture') {
    $person = $type === 'worker' ? worker_get((int) $id) : visitor_get((int) $id);
    $history = can('identification.view') ? all('SELECT p.*, u.full_name FROM visitor_photos p LEFT JOIN users u ON u.id = p.taken_by WHERE ' . ($type === 'worker' ? 'p.worker_id' : 'p.visitor_id') . ' = ? ORDER BY p.created_at DESC', [$id]) : [];
    $back = $type === 'worker' ? url('contractors', ['action' => 'worker', 'id' => $id]) : url('identification');
    echo page_header('Photographie – ' . person_name($person), btn_link($back, 'Retour', 'arrow-left', 'btn-light'), $type === 'worker' ? e($person['contractor_name']) : e($person['organization']));
    ?>
    <div class="row g-3">
      <div class="col-lg-7">
        <?php if (can('identification.capture')): ?>
        <form method="post" id="photo-form" action="<?= e(url('identification', ['action' => 'save', 'type' => $type, 'id' => $id, 'back' => input('back')])) ?>" class="card shadow-sm"><div class="card-body">
          <?= csrf_field() ?><input type="hidden" name="photo_data" id="photo_data">
          <?= camera_widget(true) ?>
          <div class="small text-muted mt-3"><i class="bi bi-shield-lock"></i> Photographie stockée dans un répertoire protégé sous un nom non prévisible, consultable uniquement par les utilisateurs habilités. Aucune reconnaissance faciale automatique.</div>
        </div></form>
        <?php endif; ?>
      </div>
      <div class="col-lg-5">
        <?php
        $h = '<div class="row g-2">';
        foreach ($history as $p) {
            $h .= '<div class="col-6"><img src="' . e(file_url('photo', (int) $p['id'])) . '" class="img-fluid rounded border' . ((int) $person['current_photo_id'] === (int) $p['id'] ? ' border-3 border-success' : '') . '" alt="Photo">'
                . '<div class="small text-muted">' . fmt_dt($p['created_at']) . ' – ' . e($p['full_name']) . '</div></div>';
        }
        echo card('Photographies historiques', $history ? $h . '</div>' : empty_state('Aucune photographie.', 'camera'));
        ?>
      </div>
    </div>
    <?php
    $pageScripts = ['Assets/js/camera.js'];
    return;
}

// Liste des fiches
$q = input('q');
$like = '%' . ($q ?? '') . '%';
$visitors = all("SELECT v.id, v.first_name, v.last_name, v.organization, v.current_photo_id, v.updated_at FROM visitors v
                 WHERE CONCAT(v.last_name,' ',v.first_name) LIKE ? OR v.organization LIKE ? ORDER BY v.current_photo_id IS NULL, v.id DESC LIMIT 300", [$like, $like]);
$workers = all("SELECT w.id, w.first_name, w.last_name, c.name org, w.current_photo_id FROM contractor_workers w JOIN contractors c ON c.id = w.contractor_id
                WHERE w.status = 'actif' AND (CONCAT(w.last_name,' ',w.first_name) LIKE ? OR c.name LIKE ?) ORDER BY w.current_photo_id IS NULL DESC, w.last_name LIMIT 300", [$like, $like]);
echo page_header('Identification photographique', '', 'Prestataires, travailleurs externes et visiteurs soumis au protocole d\'identification renforcée.');
echo filter_bar([ffield('q', 'Nom ou organisation', 'text', '', 'col-md-6')], 'identification');
$render = function (array $rows, string $t) {
    $h = '<div class="table-responsive"><table class="table table-sm align-middle datatable"><thead><tr><th></th><th>Nom</th><th>Organisation</th><th>Photo</th><th></th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $h .= '<tr><td>' . photo_tag($r['current_photo_id'] ? (int) $r['current_photo_id'] : null) . '</td><td>' . e(person_name($r)) . '</td><td>' . e($r['organization'] ?? $r['org']) . '</td><td>'
            . ($r['current_photo_id'] ? '<span class="badge bg-success">Oui</span>' : '<span class="badge bg-warning text-dark">Manquante</span>') . '</td><td class="text-end">'
            . '<a class="btn btn-sm btn-outline-primary" href="' . e(url('identification', ['action' => 'capture', 'type' => $t, 'id' => $r['id']])) . '"><i class="bi bi-camera"></i></a></td></tr>';
    }
    return $h . '</tbody></table></div>';
};
echo '<div class="row g-3"><div class="col-xl-6">' . card('Travailleurs externes actifs', $render($workers, 'worker')) . '</div><div class="col-xl-6">' . card('Visiteurs', $render($visitors, 'visitor')) . '</div></div>';
