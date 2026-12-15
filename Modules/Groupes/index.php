<?php
declare(strict_types=1);

/** MODULE 4 – Gestion des groupes et délégations (9) */

$uid = user_id();
$id = input_int('id');

if (is_post()) {
    require_perm('groups.manage');
    $v = visit_get((int) $id);
    switch ($action) {
        case 'add_participants':
            $lines = preg_split('/\R/', (string) input('participants', ''));
            $n = 0;
            foreach ($lines as $line) {
                $parts = array_map('trim', str_getcsv($line, str_contains($line, ';') ? ';' : ','));
                if (($parts[0] ?? '') === '') {
                    continue;
                }
                insert('visit_participants', ['visit_request_id' => $id, 'full_name' => mb_substr($parts[0], 0, 200), 'function_title' => $parts[1] ?? null,
                    'phone' => $parts[2] ?? null, 'id_number' => $parts[3] ?? null, 'is_leader' => 0]);
                $n++;
            }
            if (!val('SELECT id FROM visit_participants WHERE visit_request_id = ? AND is_leader = 1', [$id])) {
                $leader = val('SELECT id FROM visit_participants WHERE visit_request_id = ? AND full_name = ? LIMIT 1', [$id, $v['representative_name']]);
                if (!$leader) {
                    insert('visit_participants', ['visit_request_id' => $id, 'full_name' => $v['representative_name'], 'phone' => $v['representative_phone'], 'is_leader' => 1, 'function_title' => 'Responsable de la délégation']);
                    $n++;
                } else {
                    update('visit_participants', ['is_leader' => 1], 'id = ?', [$leader]);
                }
            }
            audit('ajout_participants', 'Groupes', 'visit_request', $id, null, ['nombre' => $n]);
            $c = group_counts($id);
            if ($c['authorized'] && $c['participants'] > $c['authorized']) {
                flash('warning', 'Attention : la liste nominative (' . $c['participants'] . ') dépasse l\'effectif autorisé (' . $c['authorized'] . ').');
            }
            flash('success', $n . ' participant(s) ajouté(s).');
            redirect('groups', ['action' => 'view', 'id' => $id]);

        case 'leader':
            q('UPDATE visit_participants SET is_leader = (id = ?) WHERE visit_request_id = ?', [input_int('participant_id'), $id]);
            audit('designation_responsable', 'Groupes', 'visit_request', $id, null, ['participant_id' => input_int('participant_id')]);
            flash('success', 'Responsable du groupe désigné.');
            redirect('groups', ['action' => 'view', 'id' => $id]);

        case 'remove':
            $p = one('SELECT * FROM visit_participants WHERE id = ? AND visit_request_id = ?', [input_int('participant_id'), $id]);
            if ($p && $p['visitor_id'] && val('SELECT id FROM visitor_movements WHERE visit_request_id = ? AND visitor_id = ? LIMIT 1', [$id, $p['visitor_id']])) {
                throw new BusinessRuleException('Ce participant a déjà des mouvements enregistrés : il ne peut pas être retiré de la liste.');
            }
            q('DELETE FROM visit_participants WHERE id = ? AND visit_request_id = ?', [input_int('participant_id'), $id]);
            audit('retrait_participant', 'Groupes', 'visit_request', $id, $p, null);
            redirect('groups', ['action' => 'view', 'id' => $id]);

        case 'group_entry':
            require_perm('movements.entry');
            $ids = array_map('intval', (array) ($_POST['participant_ids'] ?? []));
            if (!$ids) {
                throw new BusinessRuleException('Sélectionnez les participants qui entrent.');
            }
            $point = (string) input('entry_point');
            $done = [];
            tx(function () use ($ids, $id, $uid, $point, &$done) {
                foreach ($ids as $pid) {
                    $p = one('SELECT * FROM visit_participants WHERE id = ? AND visit_request_id = ?', [$pid, $id]);
                    if (!$p) {
                        continue;
                    }
                    $visitorId = $p['visitor_id'];
                    if (!$visitorId) {
                        $parts = preg_split('/\s+/', trim($p['full_name']), 2);
                        $visitorId = visitor_save(['last_name' => $parts[0], 'first_name' => $parts[1] ?? '-', 'phone' => $p['phone'],
                            'id_number' => $p['id_number'], 'id_type' => $p['id_number'] ? 'CNI' : null,
                            'organization' => val('SELECT organization FROM visit_requests WHERE id = ?', [$id]),
                            'category_id' => val('SELECT category_id FROM visit_requests WHERE id = ?', [$id])], $uid);
                        update('visit_participants', ['visitor_id' => $visitorId], 'id = ?', [$pid]);
                    }
                    $badge = null;
                    if (setting('badge_required', '1') === '1') {
                        $badge = val("SELECT id FROM badges WHERE status = 'disponible' AND category IN ('visiteur','vip','temporaire') ORDER BY category = 'vip' DESC, number LIMIT 1 FOR UPDATE");
                        if (!$badge) {
                            throw new BusinessRuleException('Plus aucun badge disponible pour le groupe (' . count($done) . ' entrée(s) possible(s)).');
                        }
                    }
                    register_entry(['person_type' => 'visiteur', 'visitor_id' => $visitorId, 'visit_request_id' => $id, 'participant_id' => $pid,
                        'entry_point' => $point, 'badge_id' => $badge, 'observations' => 'Entrée groupée'], $uid);
                    $done[] = $p['full_name'] . ($badge ? ' (badge ' . val('SELECT number FROM badges WHERE id = ?', [$badge]) . ')' : '');
                }
            });
            flash('success', count($done) . " entrée(s) enregistrée(s) :\n" . implode("\n", $done));
            redirect('groups', ['action' => 'view', 'id' => $id]);

        case 'group_exit':
            require_perm('movements.exit');
            $mids = array_map('intval', (array) ($_POST['movement_ids'] ?? []));
            foreach ($mids as $mid) {
                $m = one('SELECT id FROM visitor_movements WHERE id = ? AND visit_request_id = ? AND exit_at IS NULL', [$mid, $id]);
                if ($m) {
                    register_exit($mid, ['badge_return' => movement_active_badge($mid) ? 'bon' : null, 'exit_point' => input('exit_point'), 'observations' => 'Sortie groupée – badges restitués'], $uid);
                }
            }
            flash('success', count($mids) . ' sortie(s) enregistrée(s).');
            redirect('groups', ['action' => 'view', 'id' => $id]);
    }
    abort(404);
}

if ($action === 'view') {
    $v = visit_get((int) $id);
    $participants = all("SELECT p.*, (SELECT m.id FROM visitor_movements m WHERE m.visit_request_id = p.visit_request_id AND m.visitor_id = p.visitor_id AND m.exit_at IS NULL LIMIT 1) inside_id,
                         (SELECT MIN(m.entry_at) FROM visitor_movements m WHERE m.visit_request_id = p.visit_request_id AND m.visitor_id = p.visitor_id) first_entry,
                         (SELECT MAX(m.exit_at) FROM visitor_movements m WHERE m.visit_request_id = p.visit_request_id AND m.visitor_id = p.visitor_id) last_exit
                         FROM visit_participants p WHERE p.visit_request_id = ? ORDER BY p.is_leader DESC, p.full_name", [$id]);
    $c = group_counts((int) $id);
    $isToday = visit_effective_date($v) === today();
    $dayOver = visit_effective_date($v) < today() || date('H:i') >= setting('presence_alert_hour', '19:00');
    $anomalies = group_anomalies((int) $id, $dayOver);
    echo page_header('Groupe – ' . $v['organization'], btn_link(url('groups'), 'Groupes', 'arrow-left', 'btn-light') . btn_link(url('visits', ['action' => 'view', 'id' => $id]), 'Dossier ' . $v['reference'], 'folder2-open', 'btn-outline-secondary'),
        status_badge('visit_status', $v['status']) . ' ' . fmt_d(visit_effective_date($v)) . ' à ' . e(substr($v['desired_time'], 0, 5)));
    echo '<div class="row g-3 mb-3">'
        . '<div class="col-6 col-md">' . kpi('Effectif autorisé', $c['authorized'] ?: '—', 'shield-check', 'primary') . '</div>'
        . '<div class="col-6 col-md">' . kpi('Effectif annoncé', $c['announced'], 'megaphone', 'secondary') . '</div>'
        . '<div class="col-6 col-md">' . kpi('Liste nominative', $c['participants'], 'list-ul', 'info') . '</div>'
        . '<div class="col-6 col-md">' . kpi('Effectif entré', $c['entered'], 'box-arrow-in-right', 'success') . '</div>'
        . '<div class="col-6 col-md">' . kpi('Encore présents', $c['inside'], 'geo-alt', $c['inside'] && $dayOver ? 'danger' : 'warning') . '</div>'
        . '<div class="col-6 col-md">' . kpi('Effectif sorti', $c['exited'], 'box-arrow-right', 'secondary') . '</div></div>';
    if ($anomalies) {
        echo '<div class="alert alert-danger"><i class="bi bi-exclamation-triangle"></i> <strong>Effectifs non concordants :</strong><ul class="mb-0">' . implode('', array_map(fn ($a) => '<li>' . e($a) . '</li>', $anomalies)) . '</ul></div>';
    } elseif ($c['entered']) {
        echo '<div class="alert alert-success py-2"><i class="bi bi-check2-all"></i> Effectifs concordants.</div>';
    }
    $leader = $c['leader'];
    echo '<div class="row g-3"><div class="col-lg-8">';
    $canEnter = $isToday && $v['status'] === 'autorisee' && can('movements.entry');
    $h = '<form method="post" id="grpForm">' . csrf_field() . '<div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th><input type="checkbox" class="form-check-input" onclick="document.querySelectorAll(\'.pchk\').forEach(c=>c.checked=this.checked)"></th><th>Participant</th><th>Fonction</th><th>Pièce</th><th>Entrée</th><th>Sortie</th><th></th></tr></thead><tbody>';
    foreach ($participants as $p) {
        $state = $p['inside_id'] ? '<span class="badge bg-success">Présent</span>' : ($p['first_entry'] ? '<span class="badge bg-secondary">Sorti</span>' : '');
        $chk = $p['inside_id'] ? '<input type="checkbox" class="form-check-input pchk" name="movement_ids[]" value="' . $p['inside_id'] . '">' : (!$p['first_entry'] ? '<input type="checkbox" class="form-check-input pchk" name="participant_ids[]" value="' . $p['id'] . '">' : '');
        $h .= '<tr><td>' . $chk . '</td><td>' . ($p['is_leader'] ? '<i class="bi bi-star-fill text-warning" title="Responsable du groupe"></i> ' : '') . e($p['full_name']) . ' ' . $state . '</td><td>' . e($p['function_title']) . '</td><td>' . e($p['id_number']) . '</td><td>' . fmt_dt($p['first_entry'], 'H:i') . '</td><td>' . ($p['inside_id'] ? '' : fmt_dt($p['last_exit'], 'H:i')) . '</td><td class="text-end">';
        if (can('groups.manage')) {
            if (!$p['is_leader']) {
                $h .= '<button class="btn btn-sm btn-link" formaction="' . e(url('groups', ['action' => 'leader', 'id' => $id, 'participant_id' => $p['id']])) . '" title="Désigner responsable"><i class="bi bi-star"></i></button>';
            }
            if (!$p['first_entry']) {
                $h .= '<button class="btn btn-sm btn-link text-danger" formaction="' . e(url('groups', ['action' => 'remove', 'id' => $id, 'participant_id' => $p['id']])) . '" title="Retirer"><i class="bi bi-x-lg"></i></button>';
            }
        }
        $h .= '</td></tr>';
    }
    $h .= '</tbody></table></div>';
    if ($participants && ($canEnter || can('movements.exit'))) {
        $pts = options(array_combine(entry_points(), entry_points()), null, false);
        $h .= '<div class="d-flex flex-wrap gap-2 align-items-center border-top pt-2"><select class="form-select form-select-sm w-auto" name="entry_point">' . $pts . '</select><input type="hidden" name="exit_point" value="' . e(entry_points()[0] ?? '') . '">'
            . ($canEnter ? '<button class="btn btn-success btn-sm" formaction="' . e(url('groups', ['action' => 'group_entry', 'id' => $id])) . '"><i class="bi bi-box-arrow-in-right"></i> Entrée des participants cochés</button>' : '')
            . (can('movements.exit') ? '<button class="btn btn-neo btn-sm" formaction="' . e(url('groups', ['action' => 'group_exit', 'id' => $id])) . '" onclick="return confirm(\'Confirmer la sortie et la restitution des badges des participants présents cochés ?\')"><i class="bi bi-box-arrow-right"></i> Sortie des présents cochés</button>' : '')
            . '<span class="small text-muted">Les badges disponibles sont attribués automatiquement.</span></div>';
    }
    if (!$isToday && $v['status'] === 'autorisee') {
        $h .= '<div class="small text-muted mt-2">Les entrées seront possibles le jour de la visite (' . fmt_d(visit_effective_date($v)) . ').</div>';
    }
    echo card('Liste nominative', $participants ? $h . '</form>' : empty_state('Aucun participant saisi.'));
    echo '</div><div class="col-lg-4">';
    echo card('Responsable du groupe', $leader ? '<strong>' . e($leader['full_name']) . '</strong><div class="small">' . e($leader['phone']) . '</div><div class="mt-1">' . ($leader['inside'] ? '<span class="badge bg-success">Présent sur site</span>' : ($leader['visitor_id'] ? '<span class="badge bg-secondary">Sorti</span>' : '<span class="badge bg-light text-dark">Non entré</span>')) . '</div>' : '<span class="text-muted">' . e($v['representative_name']) . ' (à confirmer dans la liste)</span>');
    if (can('groups.manage')) {
        echo card('Ajouter des participants', '<form method="post" action="' . e(url('groups', ['action' => 'add_participants', 'id' => $id])) . '">' . csrf_field()
            . '<textarea class="form-control mb-2" name="participants" rows="7" placeholder="Une personne par ligne :&#10;NOM Prénom ; Fonction ; Téléphone ; N° pièce"></textarea>'
            . '<button class="btn btn-outline-primary w-100">Ajouter</button></form>'
            . ($v['participants_list_path'] ? '<div class="small mt-2"><a href="' . e(file_url('visit_list', (int) $id)) . '" target="_blank"><i class="bi bi-paperclip"></i> Liste nominative jointe au dossier</a></div>' : ''));
    }
    echo '</div></div>';
    return;
}

$where = ['vr.is_group = 1'];
$params = [];
period_filter('COALESCE(vr.postponed_to, vr.desired_date)', $where, $params, date('Y-m-d', strtotime('-7 days')));
if (($s = input('status')) && isset(LABELS['visit_status'][$s])) { $where[] = 'vr.status = ?'; $params[] = $s; }
$rows = all('SELECT vr.*, vc.name cat FROM visit_requests vr JOIN visit_categories vc ON vc.id = vr.category_id' . where_sql($where) . ' ORDER BY COALESCE(vr.postponed_to, vr.desired_date) DESC', $params);
echo page_header('Groupes et délégations');
echo filter_bar([ffield('date_from', 'Visite du', 'date'), ffield('date_to', 'au', 'date'), ffield('status', 'Statut', 'select', label_options('visit_status', input('status')))], 'groups');
echo '<div class="card shadow-sm"><div class="card-body table-responsive"><table class="table table-hover datatable" data-order=\'[[1,"desc"]]\'><thead><tr><th>Délégation</th><th>Date</th><th>Responsable</th><th>Autorisé</th><th>Liste</th><th>Entrés</th><th>Présents</th><th>Contrôle</th><th>Statut</th></tr></thead><tbody>';
foreach ($rows as $r) {
    $c = group_counts((int) $r['id']);
    $anom = $r['status'] === 'autorisee' ? group_anomalies((int) $r['id'], (($r['postponed_to'] ?: $r['desired_date']) < today())) : [];
    echo '<tr><td><a href="' . e(url('groups', ['action' => 'view', 'id' => $r['id']])) . '"><strong>' . e($r['organization']) . '</strong></a><div class="small text-muted">' . e($r['reference']) . ' · ' . e($r['cat']) . '</div></td>'
        . '<td data-order="' . e($r['postponed_to'] ?: $r['desired_date']) . '">' . fmt_d($r['postponed_to'] ?: $r['desired_date']) . '</td><td>' . e($r['representative_name']) . '</td><td>' . ($c['authorized'] ?: '—') . '</td><td>' . $c['participants'] . '</td><td>' . $c['entered'] . '</td><td>' . $c['inside'] . '</td>'
        . '<td>' . ($anom ? '<span class="badge bg-danger" title="' . e(implode(' ', $anom)) . '">Écart</span>' : ($c['entered'] ? '<span class="badge bg-success">OK</span>' : '')) . '</td><td>' . status_badge('visit_status', $r['status']) . '</td></tr>';
}
echo '</tbody></table></div></div>';
