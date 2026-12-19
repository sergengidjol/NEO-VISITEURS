<?php
declare(strict_types=1);

/**
 * Registre des visiteurs : liste de toutes les personnes enregistrées (toutes dates confondues)
 * et fiche visiteur (identité, photographie, visites spontanées, dossiers de visite,
 * entrées / sorties, refus). Chaque section n'est affichée qu'aux profils habilités.
 */

$seeSpont = can('spontaneous.view');
$seeVisits = can('visits.view');
$seeMoves = can('movements.view');
$scope = fn (): string => visitor_scope_sql('v');

if ($action === 'view') {
    $id = (int) input_int('id');
    $v = visitor_get($id);
    if (!val('SELECT COUNT(*) FROM visitors v WHERE v.id = ? AND ' . $scope(), [$id])) {
        throw new BusinessRuleException('Vous n\'êtes pas habilité à consulter cette fiche visiteur.');
    }
    $present = $seeMoves ? one('SELECT id FROM visitor_movements WHERE visitor_id = ? AND exit_at IS NULL LIMIT 1', [$id]) : null;

    $actions = btn_link(url('visitors'), 'Retour', 'arrow-left', 'btn-light');
    if (can('spontaneous.create')) {
        $actions .= ' ' . btn_link(url('spontaneous', ['action' => 'new', 'visitor_id' => $id]), 'Nouvelle visite spontanée', 'person-plus');
    }
    if (can('identification.capture') || can('identification.view')) {
        $actions .= ' ' . btn_link(url('identification', ['action' => 'capture', 'type' => 'visitor', 'id' => $id]), 'Photographies', 'camera', 'btn-outline-primary');
    }
    if ($present) {
        $actions .= ' ' . btn_link(url('movements', ['action' => 'view', 'id' => $present['id']]), 'Présent sur site', 'geo-alt', 'btn-success');
    } elseif (can('movements.entry')) {
        $actions .= ' ' . btn_link(url('movements', ['action' => 'entry', 'visitor_id' => $id, 'person_type' => 'visiteur']), 'Enregistrer une entrée', 'box-arrow-in-right', 'btn-outline-success');
    }
    echo page_header('Fiche visiteur – ' . person_name($v), $actions, e($v['organization'] ?? ''));

    $idLabel = $v['without_id'] ? '<span class="badge bg-warning text-dark">Sans pièce</span> ' . e($v['without_id_justification'])
        : e(trim((ID_TYPES[$v['id_type']] ?? (string) $v['id_type']) . ' ' . $v['id_number']));
    $photo = $v['current_photo_id'] && can_view_photo((int) $v['current_photo_id'])
        ? '<img src="' . e(file_url('photo', (int) $v['current_photo_id'])) . '" class="img-fluid rounded border mb-3" style="max-height:260px" alt="Photo">'
        : '<div class="empty-state"><i class="bi bi-person-bounding-box"></i><p>' . ($v['current_photo_id'] ? 'Photographie non consultable avec votre profil.' : 'Aucune photographie.') . '</p></div>';
    $ident = $photo . kv([
        'Nom' => e($v['last_name']), 'Prénom' => e($v['first_name']), 'Organisation' => e($v['organization']),
        'Téléphone' => e($v['phone']), 'Courriel' => e($v['email']), 'Pièce d\'identité' => $idLabel,
        'Catégorie' => e($v['category_name']), 'Enregistré le' => fmt_dt($v['created_at']),
    ]);

    $sections = [];
    if ($seeSpont) {
        $rows = all('SELECT s.id, s.reference, s.arrival_at, s.motif, s.status, d.name dept FROM spontaneous_visits s JOIN departments d ON d.id = s.department_id
                     WHERE s.visitor_id = ? ORDER BY s.arrival_at DESC', [$id]);
        $h = '';
        foreach ($rows as $r) {
            $h .= '<tr><td><a href="' . e(url('spontaneous', ['action' => 'view', 'id' => $r['id']])) . '">' . e($r['reference']) . '</a></td><td>' . fmt_dt($r['arrival_at'])
                . '</td><td>' . e(label('spontaneous_motif', $r['motif'])) . '</td><td>' . e($r['dept']) . '</td><td>' . status_badge('spontaneous_status', $r['status']) . '</td></tr>';
        }
        $sections[] = card('Visites spontanées (' . count($rows) . ')', $h ? '<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Réf.</th><th>Arrivée</th><th>Motif</th><th>Service</th><th>Statut</th></tr></thead><tbody>' . $h . '</tbody></table></div>' : empty_state('Aucune visite spontanée.'));
    }
    if ($seeVisits) {
        $rows = all('SELECT vr.id, vr.reference, vr.desired_date, vr.organization, vr.status FROM visit_participants p JOIN visit_requests vr ON vr.id = p.visit_request_id
                     WHERE p.visitor_id = ? ORDER BY vr.desired_date DESC', [$id]);
        $h = '';
        foreach ($rows as $r) {
            $h .= '<tr><td><a href="' . e(url('visits', ['action' => 'view', 'id' => $r['id']])) . '">' . e($r['reference']) . '</a></td><td>' . fmt_dt($r['desired_date'], 'd/m/Y')
                . '</td><td>' . e($r['organization']) . '</td><td>' . status_badge('visit_status', $r['status']) . '</td></tr>';
        }
        $sections[] = card('Visites programmées (' . count($rows) . ')', $h ? '<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Dossier</th><th>Date</th><th>Organisation</th><th>Statut</th></tr></thead><tbody>' . $h . '</tbody></table></div>' : empty_state('Aucun dossier de visite.'));
    }
    if ($seeMoves) {
        $rows = all('SELECT id, entry_at, exit_at, entry_point, status FROM visitor_movements WHERE visitor_id = ? ORDER BY entry_at DESC LIMIT 200', [$id]);
        $h = '';
        foreach ($rows as $r) {
            $h .= '<tr><td><a href="' . e(url('movements', ['action' => 'view', 'id' => $r['id']])) . '">' . fmt_dt($r['entry_at']) . '</a></td><td>' . fmt_dt($r['exit_at'])
                . '</td><td>' . e($r['entry_point']) . '</td><td>' . status_badge('movement_status', $r['status']) . '</td></tr>';
        }
        $sections[] = card('Entrées et sorties (' . count($rows) . ')', $h ? '<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Entrée</th><th>Sortie</th><th>Point d\'accès</th><th>Statut</th></tr></thead><tbody>' . $h . '</tbody></table></div>' : empty_state('Aucun passage enregistré.'));
        $rows = all('SELECT refused_at, reason, context FROM access_refusals WHERE visitor_id = ? ORDER BY refused_at DESC', [$id]);
        if ($rows) {
            $h = '';
            foreach ($rows as $r) {
                $h .= '<li class="list-group-item"><strong>' . fmt_dt($r['refused_at']) . '</strong> – ' . e($r['reason']) . ($r['context'] ? ' <span class="text-muted small">(' . e($r['context']) . ')</span>' : '') . '</li>';
            }
            $sections[] = card('Refus d\'accès (' . count($rows) . ')', '<ul class="list-group list-group-flush">' . $h . '</ul>');
        }
    }
    echo '<div class="row g-3"><div class="col-lg-4">' . card('Identité', $ident) . '</div><div class="col-lg-8">' . implode('', $sections) . '</div></div>';
    return;
}

// Registre (toutes dates confondues)
$where = [$scope()];
$params = [];
if (($q = trim((string) input('q', ''))) !== '') {
    $like = "%$q%";
    $where[] = "(CONCAT(v.last_name,' ',v.first_name) LIKE ? OR CONCAT(v.first_name,' ',v.last_name) LIKE ? OR v.organization LIKE ? OR v.id_number LIKE ? OR v.phone LIKE ?)";
    array_push($params, $like, $like, $like, $like, $like);
}
$rows = all("SELECT v.id, v.first_name, v.last_name, v.organization, v.phone, v.current_photo_id, v.created_at,
             (SELECT COUNT(*) FROM spontaneous_visits s WHERE s.visitor_id = v.id) nb_spont,
             (SELECT COUNT(*) FROM visit_participants p WHERE p.visitor_id = v.id) nb_visits,
             (SELECT MAX(s.arrival_at) FROM spontaneous_visits s WHERE s.visitor_id = v.id) last_spont,
             (SELECT MAX(m.entry_at) FROM visitor_movements m WHERE m.visitor_id = v.id) last_entry,
             EXISTS (SELECT 1 FROM visitor_movements m WHERE m.visitor_id = v.id AND m.exit_at IS NULL) is_present
             FROM visitors v" . where_sql($where) . ' ORDER BY v.id DESC LIMIT 1000', $params);
echo page_header('Registre des visiteurs', can('spontaneous.create') ? btn_link(url('spontaneous', ['action' => 'new']), 'Nouvelle visite spontanée', 'person-plus') : '',
    'Toutes les personnes enregistrées, quelle que soit la date de leur visite.');
echo filter_bar([ffield('q', 'Nom, organisation, téléphone ou n° de pièce', 'text', '', 'col-md-6')], 'visitors');
?>
<div class="card shadow-sm"><div class="card-body table-responsive">
<table class="table table-hover align-middle datatable" data-order='[[5,"desc"]]'>
<thead><tr><th></th><th>Nom</th><th>Organisation</th><th>Téléphone</th><th>Visites</th><th>Dernier passage</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $r):
    $last = max((string) $r['last_spont'], (string) $r['last_entry']) ?: $r['created_at']; ?>
<tr><td><?= photo_tag($r['current_photo_id'] ? (int) $r['current_photo_id'] : null) ?></td>
<td><a href="<?= e(url('visitors', ['action' => 'view', 'id' => $r['id']])) ?>"><strong><?= e(person_name($r)) ?></strong></a><?= $r['is_present'] && $seeMoves ? ' <span class="badge bg-success">Présent</span>' : '' ?></td>
<td><?= e($r['organization']) ?></td><td><?= e($r['phone']) ?></td>
<td><span class="badge bg-light text-dark border" title="Visites spontanées"><?= (int) $r['nb_spont'] ?> spont.</span> <span class="badge bg-light text-dark border" title="Visites programmées"><?= (int) $r['nb_visits'] ?> prog.</span></td>
<td data-order="<?= e($last) ?>"><?= fmt_dt($last) ?></td>
<td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= e(url('visitors', ['action' => 'view', 'id' => $r['id']])) ?>" title="Ouvrir la fiche"><i class="bi bi-person-vcard"></i></a></td></tr>
<?php endforeach; ?>
<?php if (!$rows): ?><tr><td colspan="7"><?= empty_state($q !== '' ? 'Aucun visiteur ne correspond à cette recherche.' : 'Aucun visiteur enregistré.') ?></td></tr><?php endif; ?>
</tbody></table></div></div>
