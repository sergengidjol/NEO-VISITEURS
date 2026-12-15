<?php
declare(strict_types=1);

/**
 * Circuit de validation des visites programmées (7.2 à 7.7, 33).
 *
 * brouillon -> soumise (reçue DG) -> en_instruction (DI -> SEC -> QHSE)
 *           -> en_attente_decision -> autorisee | refusee | complement_demande | reportee
 */

function visit_get(int $id): array
{
    $v = one('SELECT vr.*, vc.name AS category_name, vc.protocol_level, d.name AS host_department
              FROM visit_requests vr
              JOIN visit_categories vc ON vc.id = vr.category_id
              LEFT JOIN departments d ON d.id = vr.host_department_id
              WHERE vr.id = ?', [$id]);
    if (!$v) {
        throw new BusinessRuleException('Demande de visite introuvable.');
    }
    return $v;
}

function visit_effective_date(array $v): string
{
    return $v['postponed_to'] ?: $v['desired_date'];
}

function visit_prestations(array $v): array
{
    $p = json_decode((string) ($v['prestations'] ?? '[]'), true);
    return is_array($p) ? $p : [];
}

/** Données de formulaire d'une demande (création / complément). */
function visit_validate_input(): array
{
    require_fields([
        'organization' => 'Organisation', 'category_id' => 'Catégorie', 'representative_name' => 'Représentant',
        'representative_phone' => 'Téléphone', 'purpose' => 'Objet', 'desired_date' => 'Date souhaitée',
        'desired_time' => 'Heure souhaitée', 'announced_count' => 'Effectif annoncé',
    ]);
    $date = input_date('desired_date');
    $time = input_time('desired_time');
    if (!$date || !$time) {
        throw new BusinessRuleException('Date ou heure souhaitée invalide.');
    }
    $count = input_int('announced_count');
    if ($count === null || $count < 1 || $count > 2000) {
        throw new BusinessRuleException('Effectif annoncé invalide.');
    }
    if (!valid_email(input('representative_email'))) {
        throw new BusinessRuleException('Adresse électronique invalide.');
    }
    if (!val('SELECT id FROM visit_categories WHERE id = ? AND is_active = 1', [input_int('category_id')])) {
        throw new BusinessRuleException('Catégorie inconnue.');
    }
    return [
        'organization'         => mb_substr((string) input('organization'), 0, 200),
        'category_id'          => input_int('category_id'),
        'representative_name'  => mb_substr((string) input('representative_name'), 0, 150),
        'representative_phone' => mb_substr((string) input('representative_phone'), 0, 40),
        'representative_email' => input('representative_email'),
        'purpose'              => (string) input('purpose'),
        'desired_date'         => $date,
        'desired_time'         => $time,
        'announced_count'      => $count,
        'is_group'             => ($count > 1 || input('is_group')) ? 1 : 0,
        'host_department_id'   => input_int('host_department_id'),
        'observations'         => input('observations'),
        'is_urgent'            => input('is_urgent') ? 1 : 0,
        'urgency_reason'       => input('is_urgent') ? input('urgency_reason') : null,
    ];
}

function visit_create(array $data, int $userId): int
{
    if ($data['is_urgent'] && empty($data['urgency_reason'])) {
        throw new BusinessRuleException('Le motif de l\'urgence est obligatoire pour une visite urgente.');
    }
    return tx(function () use ($data, $userId) {
        $data['reference'] = next_reference('VIS');
        $data['status'] = 'brouillon';
        $data['created_by'] = $userId;
        $id = insert('visit_requests', $data);
        audit('creation', 'Visites programmées', 'visit_request', $id, null, $data);
        return $id;
    });
}

/** Transmission du dossier à la Direction Générale. */
function visit_submit_to_dg(int $id, int $userId): void
{
    tx(function () use ($id, $userId) {
        $v = visit_get($id);
        if (!in_array($v['status'], ['brouillon', 'complement_demande'], true)) {
            throw new BusinessRuleException('Seule une demande en brouillon ou en complément peut être transmise à la DG.');
        }
        if (!$v['official_letter_path']) {
            throw new BusinessRuleException('La lettre officielle numérisée doit être jointe avant transmission.');
        }
        // Après un complément, le dossier reprend là où il en était.
        $approvals = all('SELECT status FROM visit_approvals WHERE visit_request_id = ?', [$id]);
        $new = 'soumise';
        if ($approvals) {
            $new = in_array('en_attente', array_column($approvals, 'status'), true) ? 'en_instruction' : 'en_attente_decision';
        }
        update('visit_requests', ['status' => $new, 'submitted_at' => now()], 'id = ?', [$id]);
        audit('transmission_dg', 'Visites programmées', 'visit_request', $id, ['status' => $v['status']], ['status' => $new]);
        notify(['permission' => 'visits.transmit'], 'validation', 'Nouvelle demande de visite : ' . $v['reference'],
            $v['organization'] . ' – ' . fmt_d($v['desired_date']) . ($v['is_urgent'] ? ' (URGENTE)' : ''),
            url('visits', ['action' => 'view', 'id' => $id]));
    });
}

/** Étape 1 : la DG transmet la demande à la Direction Industrielle (ouvre le circuit d'avis). */
function visit_transmit_to_di(int $id, int $userId): void
{
    tx(function () use ($id, $userId) {
        $v = visit_get($id);
        if ($v['status'] !== 'soumise') {
            throw new BusinessRuleException('La demande doit être au statut « Reçue par la DG » pour être transmise.');
        }
        foreach (APPROVAL_STEPS as $step => $order) {
            q('INSERT IGNORE INTO visit_approvals (visit_request_id, step, step_order, status) VALUES (?, ?, ?, \'en_attente\')', [$id, $step, $order]);
        }
        update('visit_requests', ['status' => 'en_instruction', 'transmitted_at' => now(), 'transmitted_by' => $userId], 'id = ?', [$id]);
        audit('transmission_di', 'Visites programmées', 'visit_request', $id, ['status' => 'soumise'], ['status' => 'en_instruction', 'transmitted_at' => now()]);
        notify(['permission' => 'visits.opinion.di'], 'validation', 'Avis requis (Direction Industrielle) : ' . $v['reference'],
            $v['organization'] . ' – ' . fmt_d($v['desired_date']), url('visits', ['action' => 'view', 'id' => $id]));
    });
}

/** Étape dont c'est le tour (ordre DI -> SEC -> QHSE), ou null. */
function visit_current_step(int $id): ?array
{
    return one("SELECT * FROM visit_approvals WHERE visit_request_id = ? AND status = 'en_attente' ORDER BY step_order LIMIT 1", [$id]);
}

/** Étapes 2 à 4 : avis d'un service. Un avis rendu n'est jamais modifié. */
function visit_give_opinion(int $id, string $step, string $status, ?string $comment, int $userId, array $extra = []): void
{
    if (!isset(APPROVAL_STEPS[$step])) {
        throw new BusinessRuleException('Étape inconnue.');
    }
    if (!in_array($status, ['favorable', 'defavorable'], true)) {
        throw new BusinessRuleException('Avis invalide.');
    }
    if ($status === 'defavorable' && !$comment) {
        throw new BusinessRuleException('Un avis défavorable doit être motivé.');
    }
    tx(function () use ($id, $step, $status, $comment, $userId, $extra) {
        $v = visit_get($id);
        if ($v['status'] !== 'en_instruction') {
            throw new BusinessRuleException('La demande n\'est pas en cours d\'instruction.');
        }
        $current = one("SELECT * FROM visit_approvals WHERE visit_request_id = ? AND status = 'en_attente' ORDER BY step_order LIMIT 1 FOR UPDATE", [$id]);
        if (!$current || $current['step'] !== $step) {
            throw new BusinessRuleException('Ce n\'est pas le tour de ce service : l\'ordre DI → Sécurité → QHSE doit être respecté.');
        }
        $data = [
            'status' => $status, 'comment' => $comment, 'decided_by' => $userId, 'decided_at' => now(),
            'blocking_danger' => ($status === 'defavorable' && !empty($extra['blocking_danger'])) ? 1 : 0,
        ];
        if ($step === 'QHSE') {
            $data['epi_required'] = $extra['epi_required'] ?? null;
            $data['induction_instructions'] = $extra['induction_instructions'] ?? null;
        }
        update('visit_approvals', $data, 'id = ?', [$current['id']]);
        audit('avis_' . strtolower($step), 'Visites programmées', 'visit_approval', $current['id'], ['status' => 'en_attente'], $data);

        $link = url('visits', ['action' => 'view', 'id' => $id]);
        if ($status === 'defavorable') {
            notify(['permission' => 'visits.decide'], 'validation', 'Avis DÉFAVORABLE (' . label('approval_step', $step) . ') : ' . $v['reference'], $comment, $link);
        }
        $next = visit_current_step($id);
        if ($next) {
            $perm = 'visits.opinion.' . strtolower($next['step']);
            notify(['permission' => $perm], 'validation', 'Avis requis (' . label('approval_step', $next['step']) . ') : ' . $v['reference'],
                $v['organization'] . ' – ' . fmt_d($v['desired_date']), $link);
        } else {
            update('visit_requests', ['status' => 'en_attente_decision'], 'id = ?', [$id]);
            notify(['permission' => 'visits.decide'], 'validation', 'Décision finale attendue : ' . $v['reference'],
                'Tous les avis ont été rendus.', $link);
        }
    });
}

/** Dérogation valide (non expirée) couvrant l'étape. */
function visit_valid_derogation(int $id, string $step): ?array
{
    return one('SELECT * FROM visit_derogations WHERE visit_request_id = ? AND approval_step = ? AND valid_until >= NOW() ORDER BY decided_at DESC LIMIT 1', [$id, $step]);
}

/**
 * Liste des obstacles à une autorisation définitive.
 * Chaque avis obligatoire doit être favorable, ou couvert par une dérogation valide
 * (sauf danger grave / exigence non dérogeable).
 */
function visit_authorization_blockers(int $id): array
{
    $blockers = [];
    $approvals = all('SELECT * FROM visit_approvals WHERE visit_request_id = ?', [$id]);
    $byStep = array_column($approvals, null, 'step');
    foreach (array_keys(APPROVAL_STEPS) as $step) {
        $a = $byStep[$step] ?? null;
        if ($a && $a['status'] === 'favorable') {
            continue;
        }
        if ($a && $a['blocking_danger']) {
            $blockers[] = label('approval_step', $step) . ' : danger grave / exigence non dérogeable signalé – l\'accès reste bloqué jusqu\'à sa maîtrise.';
            continue;
        }
        if (visit_valid_derogation($id, $step)) {
            continue;
        }
        $state = $a ? label('approval_status', $a['status']) : 'absent';
        $blockers[] = label('approval_step', $step) . ' : avis ' . mb_strtolower($state) . ' sans dérogation valide.';
    }
    return $blockers;
}

/** Procédure exceptionnelle de dérogation (7.3, 33). L'avis initial est conservé tel quel. */
function visit_create_derogation(int $id, string $step, array $d, int $userId): int
{
    foreach (['reason' => 'Motif', 'conditions' => 'Conditions particulières', 'valid_until' => 'Durée de validité', 'urgency_justification' => 'Justification de l\'urgence ou de l\'exception'] as $k => $lbl) {
        if (empty($d[$k])) {
            throw new BusinessRuleException('Champ obligatoire pour une dérogation : ' . $lbl . '.');
        }
    }
    if (strtotime($d['valid_until']) <= time()) {
        throw new BusinessRuleException('La date de fin de validité de la dérogation doit être future.');
    }
    return tx(function () use ($id, $step, $d, $userId) {
        $v = visit_get($id);
        if (!in_array($v['status'], ['en_instruction', 'en_attente_decision', 'reportee', 'autorisee'], true)) {
            throw new BusinessRuleException('La dérogation n\'est possible qu\'après transmission du dossier à la Direction Industrielle.');
        }
        $a = one('SELECT * FROM visit_approvals WHERE visit_request_id = ? AND step = ?', [$id, $step]);
        if ($a && $a['status'] === 'favorable') {
            throw new BusinessRuleException('L\'avis de ce service est favorable : aucune dérogation n\'est nécessaire.');
        }
        if ($a && $a['blocking_danger']) {
            throw new BusinessRuleException('Dérogation impossible : un danger grave ou une exigence réglementaire non dérogeable a été signalé.');
        }
        $available = [];
        $missing = [];
        foreach (all('SELECT step, status FROM visit_approvals WHERE visit_request_id = ? ORDER BY step_order', [$id]) as $r) {
            if ($r['status'] === 'en_attente') {
                $missing[] = label('approval_step', $r['step']);
            } else {
                $available[] = label('approval_step', $r['step']) . ' : ' . label('approval_status', $r['status']);
            }
        }
        $row = [
            'visit_request_id' => $id,
            'approval_id' => $a['id'] ?? null,
            'approval_step' => $step,
            'opinion_status_at_decision' => $a['status'] ?? 'absent',
            'reason' => $d['reason'],
            'conditions' => $d['conditions'],
            'valid_until' => $d['valid_until'],
            'urgency_justification' => $d['urgency_justification'],
            'delegation_reference' => $d['delegation_reference'] ?? null,
            'available_opinions' => implode("\n", $available) ?: 'Aucun',
            'missing_opinions' => implode("\n", $missing) ?: 'Aucun',
            'decided_by' => $userId,
            'decided_at' => now(),
        ];
        $did = insert('visit_derogations', $row);
        if ($v['is_urgent'] || ($a['status'] ?? 'en_attente') === 'en_attente') {
            update('visit_requests', ['regularization_required' => 1], 'id = ?', [$id]);
        }
        audit('derogation', 'Visites programmées', 'visit_derogation', $did, null, $row);
        notify(['permission' => 'visits.view', 'users' => [$a['decided_by'] ?? 0]], 'validation',
            'Dérogation enregistrée : ' . $v['reference'], label('approval_step', $step) . ' – ' . $d['reason'],
            url('visits', ['action' => 'view', 'id' => $id]));
        return $did;
    });
}

/** Étape 5 : décision finale de la Direction Générale. */
function visit_decide(int $id, string $decision, array $d, int $userId): void
{
    if (!isset(LABELS['decision'][$decision])) {
        throw new BusinessRuleException('Décision invalide.');
    }
    tx(function () use ($id, $decision, $d, $userId) {
        $v = visit_get($id);
        $allowed = ['soumise', 'en_instruction', 'en_attente_decision', 'reportee'];
        if (!in_array($v['status'], $allowed, true)) {
            throw new BusinessRuleException('Aucune décision ne peut être prise sur une demande au statut « ' . label('visit_status', $v['status']) . ' ».');
        }
        $old = ['status' => $v['status'], 'decision' => $v['decision']];
        $upd = ['decision' => $decision, 'decision_comment' => $d['comment'] ?? null, 'decision_by' => $userId, 'decision_at' => now()];

        switch ($decision) {
            case 'autorisation':
                $blockers = visit_authorization_blockers($id);
                if ($blockers) {
                    throw new BusinessRuleException("Autorisation définitive impossible :\n- " . implode("\n- ", $blockers));
                }
                $count = (int) ($d['authorized_count'] ?? $v['announced_count']);
                if ($count < 1) {
                    throw new BusinessRuleException('Effectif autorisé invalide.');
                }
                $prest = array_values(array_intersect(array_keys(PRESTATIONS), (array) ($d['prestations'] ?? [])));
                $upd += [
                    'status' => 'autorisee',
                    'authorized_count' => $count,
                    'prestations' => json_encode($prest),
                    'special_instructions' => $d['special_instructions'] ?? null,
                ];
                if (!empty($d['category_id'])) {
                    $upd['category_id'] = (int) $d['category_id'];
                }
                break;
            case 'refus':
                if (empty($d['comment'])) {
                    throw new BusinessRuleException('Le motif du refus est obligatoire.');
                }
                $upd['status'] = 'refusee';
                break;
            case 'complement':
                if (empty($d['comment'])) {
                    throw new BusinessRuleException('Précisez les informations complémentaires attendues.');
                }
                $upd['status'] = 'complement_demande';
                break;
            case 'report':
                if (empty($d['postponed_to']) || $d['postponed_to'] < today()) {
                    throw new BusinessRuleException('Indiquez une nouvelle date de visite (future).');
                }
                $upd['status'] = 'reportee';
                $upd['postponed_to'] = $d['postponed_to'];
                break;
        }
        update('visit_requests', $upd, 'id = ?', [$id]);
        audit('decision_' . $decision, 'Visites programmées', 'visit_request', $id, $old, $upd);

        $link = url('visits', ['action' => 'view', 'id' => $id]);
        $title = match ($decision) {
            'autorisation' => 'Visite AUTORISÉE : ',
            'refus' => 'Visite refusée : ',
            'complement' => 'Complément demandé : ',
            'report' => 'Visite reportée : ',
        } . $v['reference'];
        notify(['users' => [$v['created_by']], 'permission' => 'visits.opinion.sec'], 'validation', $title, $v['organization'], $link);

        if ($decision === 'autorisation') {
            if (!empty($d['zones'])) {
                visit_grant_zones($id, array_map('intval', (array) $d['zones']), $userId);
            }
            visit_create_service_tasks($id);
        }
    });
}

/** Zones autorisées pour la délégation (journée de la visite). */
function visit_grant_zones(int $id, array $zoneIds, int $userId): void
{
    $v = visit_get($id);
    $date = visit_effective_date($v);
    foreach ($zoneIds as $z) {
        if (!val('SELECT id FROM zones WHERE id = ? AND is_active = 1', [$z])) {
            continue;
        }
        if (val('SELECT id FROM access_permissions WHERE visit_request_id = ? AND zone_id = ? AND revoked_at IS NULL', [$id, $z])) {
            continue;
        }
        insert('access_permissions', [
            'zone_id' => $z, 'visit_request_id' => $id, 'valid_from' => $date . ' 00:00:00',
            'valid_to' => $date . ' 23:59:59', 'granted_by' => $userId, 'conditions' => 'Visite ' . $v['reference'],
        ]);
    }
    audit('zones_visite', 'Zones', 'visit_request', $id, null, ['zones' => $zoneIds]);
}

/** 7.7 : création automatique des tâches des services concernés. */
function visit_create_service_tasks(int $id): void
{
    $v = visit_get($id);
    if (val('SELECT COUNT(*) FROM visit_services_tasks WHERE visit_request_id = ?', [$id]) > 0) {
        return;
    }
    $prest = visit_prestations($v);
    $dept = fn (string $code) => (int) val('SELECT id FROM departments WHERE code = ?', [$code]);
    $tasks = [
        'DI'   => 'Disponibilité des locaux et installations',
        'QHSE' => 'EPI, vidéo d\'induction et guide',
        'SEC'  => 'Badges, contrôle et encadrement',
    ];
    $logi = array_intersect($prest, ['accueil_protocolaire', 'accueil_responsable', 'salle', 'rafraichissements', 'repas', 'remise_documents', 'presentation']);
    if ($logi) {
        $tasks['AD'] = 'Salle, rafraîchissements et repas autorisés';
    }
    if (in_array('couverture_audiovisuelle', $prest, true)) {
        $tasks['COM'] = 'Couverture audiovisuelle';
    }
    $link = url('visits', ['action' => 'view', 'id' => $id]);
    foreach ($tasks as $code => $labelTxt) {
        $did = $dept($code);
        if (!$did) {
            continue;
        }
        insert('visit_services_tasks', ['visit_request_id' => $id, 'department_id' => $did, 'task_label' => $labelTxt]);
        notify(['department' => $code], 'validation', 'Tâche à exécuter – visite ' . $v['reference'],
            $labelTxt . ' (' . fmt_d(visit_effective_date($v)) . ' à ' . substr($v['desired_time'], 0, 5) . ')', $link,
            'task-' . $id . '-' . $code);
    }
    $map = [
        'salle' => ['salle', 'Réservation de salle'],
        'rafraichissements' => ['rafraichissements', 'Préparation des rafraîchissements'],
        'repas' => ['repas', 'Préparation des repas autorisés'],
        'accueil_protocolaire' => ['accueil', 'Accueil protocolaire – désignation du responsable d\'accueil'],
        'accueil_responsable' => ['accueil', 'Accueil par un responsable – désignation'],
        'remise_documents' => ['documents', 'Remise de documents'],
        'presentation' => ['presentation', 'Présentation institutionnelle'],
    ];
    $when = visit_effective_date($v) . ' ' . $v['desired_time'];
    foreach ($prest as $p) {
        if (isset($map[$p])) {
            insert('logistics_tasks', ['visit_request_id' => $id, 'task_type' => $map[$p][0], 'label' => $map[$p][1], 'scheduled_at' => $when]);
        }
    }
    if (in_array('couverture_audiovisuelle', $prest, true)) {
        insert('communication_tasks', ['visit_request_id' => $id, 'label' => 'Couverture audiovisuelle de la visite']);
    }
    if (!val("SELECT id FROM qhse_records WHERE visit_request_id = ? AND record_type = 'preparation_visite'", [$id])) {
        $qa = one("SELECT epi_required, induction_instructions FROM visit_approvals WHERE visit_request_id = ? AND step = 'QHSE'", [$id]);
        insert('qhse_records', [
            'record_type' => 'preparation_visite', 'visit_request_id' => $id, 'label' => 'Préparation QHSE – ' . $v['reference'],
            'epi_required' => $qa['epi_required'] ?? null, 'details' => $qa['induction_instructions'] ?? null, 'status' => 'en_attente',
        ]);
    }
}

/** Mise à jour d'une tâche de service (statuts 7.7). */
function visit_update_task(string $table, int $taskId, array $d, int $userId): void
{
    if (!in_array($table, ['visit_services_tasks', 'logistics_tasks', 'communication_tasks'], true)) {
        throw new BusinessRuleException('Type de tâche invalide.');
    }
    if (!isset(LABELS['task_status'][$d['status'] ?? ''])) {
        throw new BusinessRuleException('Statut de tâche invalide.');
    }
    $old = one("SELECT * FROM `$table` WHERE id = ?", [$taskId]);
    if (!$old) {
        throw new BusinessRuleException('Tâche introuvable.');
    }
    $upd = ['status' => $d['status'], 'observations' => $d['observations'] ?? $old['observations'], 'updated_by' => $userId];
    $upd['done_at'] = $d['status'] === 'realise' ? ($old['done_at'] ?? now()) : null;
    foreach (['responsible_name', 'equipment', 'agents', 'media_references', 'details', 'scheduled_at'] as $k) {
        if (array_key_exists($k, $d) && array_key_exists($k, $old)) {
            $upd[$k] = $d[$k];
        }
    }
    if ($table === 'visit_services_tasks' && array_key_exists('responsible_user_id', $d)) {
        $upd['responsible_user_id'] = $d['responsible_user_id'];
    }
    update($table, $upd, 'id = ?', [$taskId]);
    audit('maj_tache', 'Logistique', $table, $taskId, ['status' => $old['status']], $upd);
}

/** Taux de préparation d'une visite (vue DG). */
function visit_preparation_state(int $id): array
{
    $rows = all("SELECT status FROM visit_services_tasks WHERE visit_request_id = ?
                 UNION ALL SELECT status FROM logistics_tasks WHERE visit_request_id = ?
                 UNION ALL SELECT status FROM communication_tasks WHERE visit_request_id = ?", [$id, $id, $id]);
    $total = count($rows);
    $done = count(array_filter($rows, fn ($r) => in_array($r['status'], ['realise', 'non_applicable'], true)));
    $failed = count(array_filter($rows, fn ($r) => $r['status'] === 'non_realise'));
    return ['total' => $total, 'done' => $done, 'failed' => $failed, 'percent' => $total ? (int) round($done * 100 / $total) : 0];
}

/**
 * Contrôle d'éligibilité à l'entrée pour une visite programmée.
 * Retourne [ok, motifs, derogation_id].
 */
function visit_entry_check(int $id, ?int $visitorId = null): array
{
    $v = visit_get($id);
    $reasons = [];
    if ($v['status'] !== 'autorisee') {
        $reasons[] = 'Visite non autorisée (statut : ' . label('visit_status', $v['status']) . ').';
    }
    if (visit_effective_date($v) !== today()) {
        $reasons[] = 'La visite est prévue le ' . fmt_d(visit_effective_date($v)) . ', pas aujourd\'hui.';
    }
    $derogId = null;
    if ($v['status'] === 'autorisee') {
        // Les avis non favorables doivent toujours être couverts par une dérogation en cours de validité.
        foreach (all("SELECT step, status, blocking_danger FROM visit_approvals WHERE visit_request_id = ? AND status <> 'favorable'", [$id]) as $a) {
            if ($a['blocking_danger']) {
                $reasons[] = 'Danger grave signalé par ' . label('approval_step', $a['step']) . '.';
                continue;
            }
            $dg = visit_valid_derogation($id, $a['step']);
            if (!$dg) {
                $reasons[] = 'La dérogation couvrant l\'avis ' . label('approval_step', $a['step']) . ' a expiré.';
            } else {
                $derogId = (int) $dg['id'];
            }
        }
        $entered = (int) val("SELECT COUNT(DISTINCT visitor_id) FROM visitor_movements WHERE visit_request_id = ?", [$id]);
        $alreadyCounted = $visitorId !== null
            && val('SELECT id FROM visitor_movements WHERE visit_request_id = ? AND visitor_id = ? LIMIT 1', [$id, $visitorId]);
        if (!$alreadyCounted && $entered >= (int) $v['authorized_count']) {
            $reasons[] = 'Effectif autorisé atteint (' . (int) $v['authorized_count'] . ' personne(s)).';
        }
    }
    return [$reasons === [], $reasons, $derogId];
}
