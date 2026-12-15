<?php
declare(strict_types=1);

/**
 * Alertes automatiques (partie V) : expirations, sorties, effectifs, badges.
 * Exécuté par cron.php (tâche planifiée) et, au plus toutes les 10 minutes, à l'affichage du tableau de bord.
 * Les notifications sont dédupliquées par jour et par objet.
 */

function alerts_refresh(bool $force = false): array
{
    $last = setting('alerts_last_run');
    if (!$force && $last && strtotime($last) > time() - 600) {
        return [];
    }
    q("INSERT INTO system_settings (setting_key, setting_value, description) VALUES ('alerts_last_run', ?, 'Dernier calcul des alertes')
       ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)", [now()]);

    $stats = ['expirations' => 0, 'notifications' => 0];
    $day = date('Ymd');
    $days = (int) setting('authorization_alert_days', '7');
    $limit = date('Y-m-d', strtotime("+$days days"));

    // B. Expirations : passage automatique au statut « expiré »
    foreach (all("SELECT a.id, a.reference, a.referent_user_id, a.end_date, w.first_name, w.last_name
                  FROM contractor_authorizations a JOIN contractor_workers w ON w.id = a.worker_id
                  WHERE a.status IN ('autorise','suspendu') AND a.end_date < CURDATE()") as $a) {
        update('contractor_authorizations', ['status' => 'expire', 'status_reason' => 'Échéance du ' . fmt_d($a['end_date'])], 'id = ?', [$a['id']]);
        audit('expiration_auto', 'Prestataires', 'contractor_authorization', $a['id'], null, ['status' => 'expire']);
        $stats['expirations']++;
        $stats['notifications'] += notify(['users' => [$a['referent_user_id']], 'permission' => 'contractors.authorize'], 'expiration',
            'Autorisation expirée : ' . $a['reference'], person_name($a) . ' – échue le ' . fmt_d($a['end_date']),
            url('contractors', ['action' => 'authorization', 'id' => $a['id']]), 'auth-exp-' . $a['id']);
    }
    foreach (all("SELECT a.id, a.reference, a.referent_user_id, a.end_date, w.first_name, w.last_name
                  FROM contractor_authorizations a JOIN contractor_workers w ON w.id = a.worker_id
                  WHERE a.status = 'autorise' AND a.end_date BETWEEN CURDATE() AND ?", [$limit]) as $a) {
        $stats['notifications'] += notify(['users' => [$a['referent_user_id']]], 'expiration',
            'Autorisation arrivant à expiration : ' . $a['reference'], person_name($a) . ' – fin le ' . fmt_d($a['end_date']) . '. Demandez la prolongation si nécessaire.',
            url('contractors', ['action' => 'authorization', 'id' => $a['id']]), 'auth-soon-' . $a['id'] . '-' . $a['end_date']);
    }
    foreach (all("SELECT id, name, referent_user_id, contract_end FROM contractors WHERE contract_status = 'actif' AND contract_end IS NOT NULL AND contract_end < CURDATE()") as $c) {
        update('contractors', ['contract_status' => 'expire'], 'id = ?', [$c['id']]);
        audit('expiration_auto', 'Prestataires', 'contractor', $c['id'], null, ['contract_status' => 'expire']);
        $stats['notifications'] += notify(['users' => [$c['referent_user_id']], 'permission' => 'contractors.authorize'], 'expiration',
            'Contrat expiré : ' . $c['name'], 'Fin le ' . fmt_d($c['contract_end']), url('contractors', ['action' => 'view', 'id' => $c['id']]), 'contract-exp-' . $c['id']);
    }
    foreach (all("SELECT id, name, referent_user_id, contract_end FROM contractors WHERE contract_status = 'actif' AND contract_end BETWEEN CURDATE() AND ?", [$limit]) as $c) {
        $stats['notifications'] += notify(['users' => [$c['referent_user_id']]], 'expiration', 'Contrat arrivant à échéance : ' . $c['name'],
            'Fin le ' . fmt_d($c['contract_end']), url('contractors', ['action' => 'view', 'id' => $c['id']]), 'contract-soon-' . $c['id'] . '-' . $c['contract_end']);
    }
    foreach (all("SELECT q.id, q.label, q.record_type, q.valid_until, w.first_name, w.last_name, w.referent_user_id, w.id AS worker_id
                  FROM qhse_records q JOIN contractor_workers w ON w.id = q.worker_id
                  WHERE q.status = 'valide' AND q.valid_until IS NOT NULL AND q.valid_until < CURDATE()") as $r) {
        update('qhse_records', ['status' => 'expire'], 'id = ?', [$r['id']]);
        $title = ($r['record_type'] === 'habilitation' ? 'Habilitation expirée : ' : 'Document QHSE expiré : ') . person_name($r);
        $stats['notifications'] += notify(['users' => [$r['referent_user_id']], 'permission' => 'qhse.manage'], 'expiration', $title,
            $r['label'] . ' – échu le ' . fmt_d($r['valid_until']), url('contractors', ['action' => 'worker', 'id' => $r['worker_id']]), 'qhse-exp-' . $r['id']);
    }
    foreach (all("SELECT q.id, q.label, q.valid_until, w.first_name, w.last_name, w.id AS worker_id, w.referent_user_id
                  FROM qhse_records q JOIN contractor_workers w ON w.id = q.worker_id
                  WHERE q.status = 'valide' AND q.valid_until BETWEEN CURDATE() AND ?", [$limit]) as $r) {
        $stats['notifications'] += notify(['users' => [$r['referent_user_id']], 'permission' => 'qhse.manage'], 'expiration',
            'Document QHSE arrivant à expiration : ' . person_name($r), $r['label'] . ' – fin le ' . fmt_d($r['valid_until']),
            url('contractors', ['action' => 'worker', 'id' => $r['worker_id']]), 'qhse-soon-' . $r['id'] . '-' . $r['valid_until']);
    }

    // C. Sorties
    $hour = setting('presence_alert_hour', '19:00');
    $lateSql = "SELECT m.id, m.entry_at, COALESCE(v.last_name, w.last_name) AS last_name, COALESCE(v.first_name, w.first_name) AS first_name
                FROM visitor_movements m LEFT JOIN visitors v ON v.id = m.visitor_id LEFT JOIN contractor_workers w ON w.id = m.worker_id
                WHERE m.exit_at IS NULL AND (DATE(m.entry_at) < CURDATE() OR CURTIME() >= ?)";
    foreach (all($lateSql, [$hour . ':00']) as $m) {
        $stats['notifications'] += notify(['permission' => 'movements.correct'], 'sortie', 'Présence sans sortie enregistrée : ' . person_name($m),
            'Entrée le ' . fmt_dt($m['entry_at']), url('movements', ['action' => 'view', 'id' => $m['id']]), 'late-' . $m['id'] . '-' . $day);
    }
    foreach (all("SELECT ba.id, b.number, ba.movement_id FROM badge_assignments ba JOIN badges b ON b.id = ba.badge_id
                  WHERE ba.return_state = 'non_restitue' AND b.status = 'suspendu'") as $b) {
        $stats['notifications'] += notify(['permission' => 'badges.manage'], 'sortie', 'Badge non restitué : ' . $b['number'],
            'Badge toujours non récupéré.', url('badges', ['action' => 'list', 'status' => 'suspendu']), 'badge-nr-' . $b['id'] . '-' . $day);
    }
    foreach (all("SELECT vm.id, v.plate, vm.entry_at FROM vehicle_movements vm JOIN vehicles v ON v.id = vm.vehicle_id
                  WHERE vm.exit_at IS NULL AND (DATE(vm.entry_at) < CURDATE() OR CURTIME() >= ?)", [$hour . ':00']) as $vm) {
        $stats['notifications'] += notify(['permission' => 'vehicles.manage'], 'sortie', 'Véhicule toujours présent : ' . $vm['plate'],
            'Entré le ' . fmt_dt($vm['entry_at']), url('vehicles'), 'veh-' . $vm['id'] . '-' . $day);
    }
    foreach (group_mismatches() as $g) {
        $stats['notifications'] += notify(['permission' => 'groups.manage'], 'sortie', 'Effectif non concordant : ' . $g['reference'],
            $g['message'], url('groups', ['action' => 'view', 'id' => $g['id']]), 'grp-' . $g['id'] . '-' . $day . '-' . md5($g['message']));
    }
    return $stats;
}

/** Groupes du jour dont les effectifs ne concordent pas (9.2). */
function group_counts(int $visitId): array
{
    $v = one('SELECT announced_count, authorized_count FROM visit_requests WHERE id = ?', [$visitId]);
    $participants = (int) val('SELECT COUNT(*) FROM visit_participants WHERE visit_request_id = ?', [$visitId]);
    $entered = (int) val('SELECT COUNT(DISTINCT visitor_id) FROM visitor_movements WHERE visit_request_id = ?', [$visitId]);
    $inside = (int) val('SELECT COUNT(*) FROM visitor_movements WHERE visit_request_id = ? AND exit_at IS NULL', [$visitId]);
    $exited = (int) val('SELECT COUNT(DISTINCT visitor_id) FROM visitor_movements m WHERE visit_request_id = ? AND exit_at IS NOT NULL
                         AND NOT EXISTS (SELECT 1 FROM visitor_movements m2 WHERE m2.visit_request_id = m.visit_request_id AND m2.visitor_id = m.visitor_id AND m2.exit_at IS NULL)', [$visitId]);
    $leader = one('SELECT p.*, (SELECT COUNT(*) FROM visitor_movements m WHERE m.visit_request_id = p.visit_request_id AND m.visitor_id = p.visitor_id AND m.exit_at IS NULL) AS inside
                   FROM visit_participants p WHERE p.visit_request_id = ? AND p.is_leader = 1 LIMIT 1', [$visitId]);
    return [
        'announced' => (int) ($v['announced_count'] ?? 0),
        'authorized' => (int) ($v['authorized_count'] ?? 0),
        'participants' => $participants,
        'entered' => $entered,
        'inside' => $inside,
        'exited' => $exited,
        'leader' => $leader,
    ];
}

function group_anomalies(int $visitId, bool $dayOver = false): array
{
    $c = group_counts($visitId);
    $msgs = [];
    if ($c['authorized'] && $c['announced'] !== $c['authorized']) {
        $msgs[] = sprintf('Effectif annoncé (%d) différent de l\'effectif autorisé (%d).', $c['announced'], $c['authorized']);
    }
    if ($c['authorized'] && $c['entered'] > $c['authorized']) {
        $msgs[] = sprintf('Effectif entré (%d) supérieur à l\'effectif autorisé (%d).', $c['entered'], $c['authorized']);
    }
    if ($c['participants'] && $c['authorized'] && $c['participants'] > $c['authorized']) {
        $msgs[] = sprintf('Liste nominative (%d) supérieure à l\'effectif autorisé (%d).', $c['participants'], $c['authorized']);
    }
    if ($c['entered'] > 0 && $c['inside'] === 0 && $c['exited'] !== $c['entered']) {
        $msgs[] = sprintf('Effectif sorti (%d) différent de l\'effectif entré (%d).', $c['exited'], $c['entered']);
    }
    if ($dayOver && $c['inside'] > 0) {
        $msgs[] = sprintf('%d participant(s) toujours présent(s) sans sortie enregistrée.', $c['inside']);
    }
    if ($c['entered'] > 0 && $c['leader'] && !$c['leader']['visitor_id']) {
        $msgs[] = 'Le responsable du groupe n\'a pas été enregistré à l\'entrée.';
    }
    return $msgs;
}

function group_mismatches(): array
{
    $out = [];
    $hour = setting('presence_alert_hour', '19:00');
    foreach (all("SELECT id, reference, COALESCE(postponed_to, desired_date) AS d FROM visit_requests
                  WHERE is_group = 1 AND status = 'autorisee' AND COALESCE(postponed_to, desired_date) BETWEEN CURDATE() - INTERVAL 1 DAY AND CURDATE()") as $g) {
        $dayOver = $g['d'] < today() || date('H:i') >= $hour;
        $msgs = group_anomalies((int) $g['id'], $dayOver);
        if ($msgs) {
            $out[] = ['id' => $g['id'], 'reference' => $g['reference'], 'message' => implode(' ', $msgs)];
        }
    }
    return $out;
}
