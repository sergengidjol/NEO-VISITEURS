<?php
declare(strict_types=1);

/** MODULE 13 – Incidents de sécurité (18) */

$uid = user_id();
$id = input_int('id');
$seeSensitive = can('incidents.sensitive');

/** Charge un incident en respectant la confidentialité. */
function incident_load(int $id, bool $seeSensitive): array
{
    $i = one('SELECT i.*, u.full_name reporter, z.name zone_name, c.name contractor_name, v.plate
              FROM incidents i JOIN users u ON u.id = i.reported_by LEFT JOIN zones z ON z.id = i.zone_id
              LEFT JOIN contractors c ON c.id = i.contractor_id LEFT JOIN vehicles v ON v.id = i.vehicle_id WHERE i.id = ?', [$id]);
    if (!$i) {
        abort(404, 'Incident introuvable.');
    }
    if ($i['is_sensitive'] && !$seeSensitive && (int) $i['reported_by'] !== user_id()) {
        audit('acces_refuse', 'Incidents', 'incident', $id);
        abort(403, 'Incident confidentiel : accès réservé.');
    }
    return $i;
}

if (is_post()) {
    switch ($action) {
        case 'save':
            require_perm('incidents.create');
            require_fields(['incident_type' => 'Type', 'occurred_at' => 'Date et heure', 'nature' => 'Nature', 'description' => 'Description']);
            $d = [
                'incident_type' => input('incident_type'), 'occurred_at' => input_datetime('occurred_at'), 'location' => input('location'),
                'zone_id' => input_int('zone_id'), 'person_name' => input('person_name'), 'company' => input('company'),
                'worker_id' => input_int('worker_id'), 'contractor_id' => input_int('contractor_id'), 'visitor_id' => input_int('visitor_id'),
                'movement_id' => input_int('movement_id'), 'vehicle_id' => input_int('vehicle_id'),
                'nature' => input('nature'), 'description' => input('description'), 'severity' => input('severity'),
                'is_sensitive' => input('is_sensitive') ? 1 : 0, 'responsible_informed' => input('responsible_informed'), 'measures_taken' => input('measures_taken'),
            ];
            if ($d['occurred_at'] && $d['occurred_at'] > now()) {
                throw new BusinessRuleException('La date de l\'incident ne peut pas être dans le futur.');
            }
            $iid = incident_create($d, $uid);
            if (!empty($_FILES['attachments']['name'][0])) {
                incident_store_attachments($iid, $uid);
            }
            flash('success', 'Incident déclaré.');
            redirect('incidents', ['action' => 'view', 'id' => $iid]);

        case 'status':
            require_perm('incidents.manage');
            $i = incident_load((int) $id, $seeSensitive);
            $to = (string) input('status');
            if (!isset(LABELS['incident_status'][$to])) {
                throw new BusinessRuleException('Statut invalide.');
            }
            if ($i['status'] === 'cloture') {
                throw new BusinessRuleException('Incident clôturé : il ne peut plus être modifié.');
            }
            $comment = trim((string) input('comment'));
            if ($comment === '' && in_array($to, ['resolu', 'cloture', 'en_attente'], true)) {
                throw new BusinessRuleException('Un commentaire est obligatoire pour ce changement de statut.');
            }
            tx(function () use ($i, $to, $comment, $uid) {
                $upd = ['status' => $to, 'closed_at' => $to === 'cloture' ? now() : null];
                if (input('measures_taken') !== null && input('measures_taken') !== '') {
                    $upd['measures_taken'] = trim(($i['measures_taken'] ? $i['measures_taken'] . "\n" : '') . input('measures_taken'));
                }
                update('incidents', $upd, 'id = ?', [$i['id']]);
                insert('incident_updates', ['incident_id' => $i['id'], 'old_status' => $i['status'], 'new_status' => $to, 'comment' => $comment ?: null, 'updated_by' => $uid]);
                audit('statut_incident', 'Incidents', 'incident', $i['id'], ['status' => $i['status']], $upd + ['comment' => $comment]);
            });
            flash('success', 'Suivi de l\'incident mis à jour.');
            redirect('incidents', ['action' => 'view', 'id' => $id]);

        case 'attach':
            require_perm('incidents.create', 'incidents.manage');
            $i = incident_load((int) $id, $seeSensitive);
            if ($i['status'] === 'cloture') {
                throw new BusinessRuleException('Incident clôturé.');
            }
            $n = incident_store_attachments((int) $id, $uid);
            flash($n ? 'success' : 'warning', $n ? $n . ' pièce(s) jointe(s) ajoutée(s).' : 'Aucun fichier transmis.');
            redirect('incidents', ['action' => 'view', 'id' => $id]);
    }
    abort(404);
}

/** Enregistre les pièces jointes multiples (champ attachments[]). */
function incident_store_attachments(int $incidentId, int $uid): int
{
    $files = $_FILES['attachments'] ?? null;
    if (!$files || !is_array($files['name'])) {
        return 0;
    }
    $n = 0;
    $types = UPLOAD_TYPES_DOCS + UPLOAD_TYPES_IMAGES;
    foreach (array_keys($files['name']) as $k) {
        if ($files['error'][$k] === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $_FILES['__one'] = ['name' => $files['name'][$k], 'type' => $files['type'][$k], 'tmp_name' => $files['tmp_name'][$k], 'error' => $files['error'][$k], 'size' => $files['size'][$k]];
        $f = store_upload('__one', 'incidents', $types);
        if ($f) {
            $aid = insert('incident_attachments', ['incident_id' => $incidentId, 'file_path' => $f['path'], 'original_name' => $f['name'], 'mime_type' => $f['mime'], 'file_size' => $f['size'], 'uploaded_by' => $uid]);
            audit('piece_jointe', 'Incidents', 'incident', $incidentId, null, ['attachment' => $aid, 'name' => $f['name']]);
            $n++;
        }
    }
    unset($_FILES['__one']);
    return $n;
}

if ($action === 'new') {
    require_perm('incidents.create');
    $pref = ['incident_type' => input('type'), 'movement_id' => input_int('movement_id'), 'worker_id' => input_int('worker_id'), 'vehicle_id' => input_int('vehicle_id')];
    $ctx = '';
    if ($pref['movement_id'] && ($m = one('SELECT id FROM visitor_movements WHERE id = ?', [$pref['movement_id']]))) {
        $mv = movement_get((int) $m['id']);
        $pref['person_name'] = movement_person_name($mv);
        $pref['company'] = $mv['contractor_name'] ?? $mv['organization'] ?? null;
        $pref['visitor_id'] = $mv['visitor_id'] ?? null;
        $pref['worker_id'] = $mv['worker_id'] ?? null;
        $ctx = 'Passage n° ' . (int) $m['id'] . ' – ' . e($pref['person_name']);
    } elseif ($pref['worker_id'] && ($w = one('SELECT w.*, c.name cn FROM contractor_workers w JOIN contractors c ON c.id = w.contractor_id WHERE w.id = ?', [$pref['worker_id']]))) {
        $pref['person_name'] = person_name($w);
        $pref['company'] = $w['cn'];
        $ctx = 'Travailleur : ' . e(person_name($w));
    }
    echo page_header('Déclarer un incident', btn_link(url('incidents'), 'Incidents', 'arrow-left', 'btn-light'), $ctx ?: null);
    $zones = all('SELECT id, name FROM zones WHERE is_active = 1 ORDER BY name');
    echo '<form method="post" enctype="multipart/form-data" class="card shadow-sm" action="' . e(url('incidents', ['action' => 'save'])) . '"><div class="card-body row g-3">' . csrf_field();
    foreach (['movement_id', 'worker_id', 'vehicle_id', 'visitor_id'] as $h) {
        if (!empty($pref[$h])) {
            echo '<input type="hidden" name="' . $h . '" value="' . (int) $pref[$h] . '">';
        }
    }
    echo field('incident_type', 'Type d\'incident', null, ['type' => 'select', 'required' => true, 'options' => label_options('incident_type', old('incident_type', $pref['incident_type']))])
        . field('occurred_at', 'Date et heure', old('occurred_at', date('Y-m-d\TH:i')), ['type' => 'datetime-local', 'required' => true, 'attrs' => ['max' => date('Y-m-d\TH:i')]])
        . field('severity', 'Gravité', null, ['type' => 'select', 'options' => label_options('severity', old('severity', 'moyenne'), false)])
        . field('location', 'Lieu', old('location'))
        . field('zone_id', 'Zone', null, ['type' => 'select', 'options' => options(array_column($zones, 'name', 'id'), old('zone_id'))])
        . field('person_name', 'Personne concernée', old('person_name', $pref['person_name'] ?? ''))
        . field('company', 'Entreprise / organisation', old('company', $pref['company'] ?? ''))
        . field('nature', 'Nature de l\'incident', old('nature'), ['required' => true, 'col' => 'col-md-8'])
        . field('description', 'Description détaillée', old('description'), ['type' => 'textarea', 'required' => true, 'rows' => 4, 'col' => 'col-12'])
        . field('responsible_informed', 'Responsable informé', old('responsible_informed'))
        . field('measures_taken', 'Mesures prises', old('measures_taken'), ['type' => 'textarea', 'rows' => 2, 'col' => 'col-md-8'])
        . '<div class="col-md-8"><label class="form-label">Pièces jointes (photos, documents)</label><input class="form-control" type="file" name="attachments[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx"></div>'
        . field('is_sensitive', 'Incident confidentiel (accès restreint)', old('is_sensitive'), ['type' => 'checkbox', 'col' => 'col-md-4'])
        . '</div><div class="card-footer text-end"><button class="btn btn-danger"><i class="bi bi-exclamation-octagon"></i> Déclarer l\'incident</button></div></form>';
    return;
}

if ($action === 'view') {
    $i = incident_load((int) $id, $seeSensitive);
    $ups = all('SELECT u2.*, u.full_name FROM incident_updates u2 JOIN users u ON u.id = u2.updated_by WHERE u2.incident_id = ? ORDER BY u2.created_at, u2.id', [$id]);
    $atts = all('SELECT a.*, u.full_name FROM incident_attachments a JOIN users u ON u.id = a.uploaded_by WHERE a.incident_id = ? ORDER BY a.created_at', [$id]);
    echo page_header('Incident ' . $i['reference'], btn_link(url('incidents'), 'Incidents', 'arrow-left', 'btn-light'),
        status_badge('incident_status', $i['status']) . ' ' . status_badge('severity', $i['severity']) . ($i['is_sensitive'] ? ' <span class="badge bg-dark"><i class="bi bi-lock"></i> Confidentiel</span>' : ''));
    echo '<div class="row g-3"><div class="col-lg-7">';
    echo card('Déclaration', kv([
        'Type' => e(label('incident_type', $i['incident_type'])),
        'Date et heure' => fmt_dt($i['occurred_at']),
        'Lieu / zone' => e(trim(($i['location'] ?? '') . ($i['zone_name'] ? ' – ' . $i['zone_name'] : ''), ' –')) ?: '—',
        'Personne concernée' => e($i['person_name'] ?: '—') . ($i['worker_id'] ? ' <a href="' . e(url('contractors', ['action' => 'worker', 'id' => $i['worker_id']])) . '"><i class="bi bi-box-arrow-up-right"></i></a>' : ''),
        'Entreprise' => e($i['contractor_name'] ?: $i['company'] ?: '—'),
        'Véhicule' => e($i['plate'] ?: '—'),
        'Passage lié' => $i['movement_id'] ? '<a href="' . e(url('movements', ['action' => 'view', 'id' => $i['movement_id']])) . '">n° ' . (int) $i['movement_id'] . '</a>' : '—',
        'Nature' => e($i['nature']),
        'Description' => nl2br(e($i['description'])),
        'Agent déclarant' => e($i['reporter']) . ' – ' . fmt_dt($i['created_at']),
        'Responsable informé' => e($i['responsible_informed'] ?: '—'),
        'Mesures prises' => nl2br(e($i['measures_taken'] ?: '—')),
        'Clôture' => fmt_dt($i['closed_at']) ?: '—',
    ]));
    $h = '';
    foreach ($atts as $a) {
        $h .= '<li class="list-group-item d-flex justify-content-between"><a href="' . e(file_url('incident', (int) $a['id'])) . '" target="_blank"><i class="bi bi-paperclip"></i> ' . e($a['original_name']) . '</a><small class="text-muted">' . e($a['full_name']) . ' – ' . fmt_dt($a['created_at']) . '</small></li>';
    }
    $h = $h ? '<ul class="list-group list-group-flush">' . $h . '</ul>' : empty_state('Aucune pièce jointe.', 'paperclip');
    if ($i['status'] !== 'cloture' && (can('incidents.create') || can('incidents.manage'))) {
        $h .= '<form method="post" enctype="multipart/form-data" class="d-flex gap-2 mt-3" action="' . e(url('incidents', ['action' => 'attach', 'id' => $id])) . '">' . csrf_field()
            . '<input class="form-control form-control-sm" type="file" name="attachments[]" multiple required><button class="btn btn-sm btn-outline-secondary">Ajouter</button></form>';
    }
    echo card('Pièces jointes', $h) . '</div><div class="col-lg-5">';
    $h = '<ul class="timeline">';
    foreach ($ups as $u) {
        $h .= '<li class="' . ($u['new_status'] === 'cloture' || $u['new_status'] === 'resolu' ? 'ok' : '') . '"><strong>' . e(label('incident_status', $u['new_status'])) . '</strong> – ' . fmt_dt($u['created_at']) . '<br><small>' . e($u['full_name']) . '</small>' . ($u['comment'] ? '<div class="small text-muted">' . nl2br(e($u['comment'])) . '</div>' : '') . '</li>';
    }
    echo card('Suivi', $h . '</ul>');
    if ($i['status'] !== 'cloture' && can('incidents.manage')) {
        $st = LABELS['incident_status'];
        unset($st[$i['status']], $st['nouveau']);
        echo '<form method="post" class="card shadow-sm" action="' . e(url('incidents', ['action' => 'status', 'id' => $id])) . '"><div class="card-header"><strong>Mettre à jour</strong></div><div class="card-body row g-2">' . csrf_field()
            . field('status', 'Nouveau statut', null, ['type' => 'select', 'required' => true, 'col' => 'col-12', 'options' => options(array_map(fn ($x) => $x[0], $st), null)])
            . field('comment', 'Commentaire / décision', null, ['type' => 'textarea', 'rows' => 2, 'col' => 'col-12'])
            . field('measures_taken', 'Mesures complémentaires', null, ['type' => 'textarea', 'rows' => 2, 'col' => 'col-12'])
            . '</div><div class="card-footer text-end"><button class="btn btn-neo">Enregistrer</button></div></form>';
    }
    echo '</div></div>';
    return;
}

// Liste
$where = [];
$params = [];
period_filter('i.occurred_at', $where, $params, date('Y-m-d', strtotime('-90 days')));
foreach (['status' => 'i.status', 'incident_type' => 'i.incident_type', 'severity' => 'i.severity'] as $k => $col) {
    if ($v = input($k)) {
        $where[] = "$col = ?";
        $params[] = $v;
    }
}
if (!$seeSensitive) {
    $where[] = '(i.is_sensitive = 0 OR i.reported_by = ?)';
    $params[] = $uid;
}
if ($s = input('q')) {
    $where[] = '(i.reference LIKE ? OR i.person_name LIKE ? OR i.nature LIKE ? OR i.company LIKE ?)';
    array_push($params, "%$s%", "%$s%", "%$s%", "%$s%");
}
$rows = all('SELECT i.*, u.full_name reporter FROM incidents i JOIN users u ON u.id = i.reported_by' . where_sql($where) . ' ORDER BY i.occurred_at DESC LIMIT 1000', $params);
$open = (int) val("SELECT COUNT(*) FROM incidents WHERE status IN ('nouveau','en_cours','en_attente')" . ($seeSensitive ? '' : ' AND is_sensitive = 0'));
$crit = (int) val("SELECT COUNT(*) FROM incidents WHERE status IN ('nouveau','en_cours','en_attente') AND severity IN ('elevee','critique')" . ($seeSensitive ? '' : ' AND is_sensitive = 0'));
echo page_header('Incidents de sécurité', can('incidents.create') ? btn_link(url('incidents', ['action' => 'new']), 'Déclarer un incident', 'plus-lg', 'btn-danger') : '');
echo '<div class="row g-3 mb-3"><div class="col-md-4">' . kpi('Incidents ouverts', $open, 'exclamation-octagon', 'danger') . '</div><div class="col-md-4">' . kpi('Gravité élevée / critique', $crit, 'fire', 'warning') . '</div><div class="col-md-4">' . kpi('Sur la période', count($rows), 'list-ul', 'secondary') . '</div></div>';
echo filter_bar([
    ffield('q', 'Recherche'),
    ffield('status', 'Statut', 'select', label_options('incident_status', input('status'))),
    ffield('incident_type', 'Type', 'select', label_options('incident_type', input('incident_type'))),
    ffield('severity', 'Gravité', 'select', label_options('severity', input('severity'))),
    ffield('date_from', 'Du', 'date'), ffield('date_to', 'Au', 'date'),
], 'incidents');
$h = '<table class="table table-hover datatable align-middle"><thead><tr><th>Référence</th><th>Date</th><th>Type</th><th>Personne</th><th>Nature</th><th>Gravité</th><th>Statut</th><th>Déclarant</th></tr></thead><tbody>';
foreach ($rows as $r) {
    $h .= '<tr><td><a href="' . e(url('incidents', ['action' => 'view', 'id' => $r['id']])) . '">' . e($r['reference']) . '</a>' . ($r['is_sensitive'] ? ' <i class="bi bi-lock text-muted" title="Confidentiel"></i>' : '') . '</td>'
        . '<td data-order="' . e($r['occurred_at']) . '">' . fmt_dt($r['occurred_at']) . '</td><td>' . e(label('incident_type', $r['incident_type'])) . '</td>'
        . '<td>' . e($r['person_name']) . '<div class="small text-muted">' . e($r['company']) . '</div></td><td>' . e($r['nature']) . '</td>'
        . '<td>' . status_badge('severity', $r['severity']) . '</td><td>' . status_badge('incident_status', $r['status']) . '</td><td>' . e($r['reporter']) . '</td></tr>';
}
echo card('Registre des incidents', $h . '</tbody></table>');
