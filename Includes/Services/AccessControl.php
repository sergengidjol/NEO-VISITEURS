<?php
declare(strict_types=1);

/**
 * Contrôle des accès : visiteurs, visites spontanées, entrées / sorties, badges,
 * zones, refus, régularisations et véhicules (modules 3, 7, 8, 9, 10 ; 34 à 37).
 *
 * Principe : aucune entrée n'est enregistrée sans autorisation valide ; en cas de doute
 * ou de défaillance, la personne est considérée comme NON autorisée.
 */

// ---------------------------------------------------------------------
// Visiteurs
// ---------------------------------------------------------------------

function visitor_get(int $id): array
{
    $v = one('SELECT v.*, vc.name AS category_name FROM visitors v LEFT JOIN visit_categories vc ON vc.id = v.category_id WHERE v.id = ?', [$id]);
    if (!$v) {
        throw new BusinessRuleException('Visiteur introuvable.');
    }
    return $v;
}

/**
 * Condition SQL limitant les visiteurs à ceux que le profil connecté peut consulter
 * (registre des visiteurs, recherche globale). Identification / contrôle d'accès : tous ;
 * accueil des visites spontanées ou programmées : les visiteurs liés à ces visites.
 */
function visitor_scope_sql(string $alias = 'v'): string
{
    if (can('identification.view') || can('identification.capture') || can('movements.view')) {
        return '1=1';
    }
    $c = [];
    if (can('spontaneous.view')) {
        $c[] = "EXISTS (SELECT 1 FROM spontaneous_visits sx WHERE sx.visitor_id = $alias.id)";
    }
    if (can('visits.view')) {
        $c[] = "EXISTS (SELECT 1 FROM visit_participants px WHERE px.visitor_id = $alias.id)";
    }
    return $c ? '(' . implode(' OR ', $c) . ')' : '1=0';
}

/** Crée ou met à jour un visiteur (recherche par pièce d'identité pour éviter les doublons). */
function visitor_save(array $d, int $userId, ?int $id = null): int
{
    if (empty($d['last_name']) || empty($d['first_name'])) {
        throw new BusinessRuleException('Le nom et le prénom du visiteur sont obligatoires.');
    }
    if (!empty($d['without_id']) && empty($d['without_id_justification'])) {
        throw new BusinessRuleException('Un visiteur sans pièce d\'identité nécessite une justification.');
    }
    $row = [
        'first_name' => mb_substr(trim($d['first_name']), 0, 100),
        'last_name' => mb_strtoupper(mb_substr(trim($d['last_name']), 0, 100)),
        'organization' => $d['organization'] ?? null,
        'phone' => $d['phone'] ?? null,
        'email' => $d['email'] ?? null,
        'id_type' => !empty($d['without_id']) ? null : ($d['id_type'] ?? null),
        'id_number' => !empty($d['without_id']) ? null : ($d['id_number'] ?? null),
        'without_id' => !empty($d['without_id']) ? 1 : 0,
        'without_id_justification' => !empty($d['without_id']) ? $d['without_id_justification'] : null,
    ];
    if (isset($d['category_id'])) {
        $row['category_id'] = $d['category_id'] ?: null;
    }
    if (!valid_email($row['email'])) {
        throw new BusinessRuleException('Adresse électronique invalide.');
    }
    if ($id === null && $row['id_number']) {
        $id = val('SELECT id FROM visitors WHERE id_number = ? AND (id_type <=> ?) LIMIT 1', [$row['id_number'], $row['id_type']]) ?: null;
    }
    if ($id) {
        $old = visitor_get((int) $id);
        // Toute modification de la situation « sans pièce » invalide la validation précédente.
        if ($old['without_id'] != $row['without_id'] || $old['without_id_justification'] !== $row['without_id_justification']) {
            $row['without_id_validated_by'] = null;
            $row['without_id_validated_at'] = null;
        }
        update('visitors', $row, 'id = ?', [$id]);
        audit('modification', 'Visiteurs', 'visitor', $id, array_intersect_key($old, $row), $row);
        return (int) $id;
    }
    $row['created_by'] = $userId;
    $id = insert('visitors', $row);
    audit('creation', 'Visiteurs', 'visitor', $id, null, $row);
    if ($row['without_id']) {
        notify(['permission' => 'movements.validate_noid'], 'validation', 'Visiteur sans pièce d\'identité à valider',
            person_name($row) . ' – ' . $row['without_id_justification'], url('movements', ['action' => 'noid']));
    }
    return $id;
}

/** 36 : validation exceptionnelle d'un visiteur sans pièce d'identité. */
function visitor_validate_without_id(int $visitorId, int $userId): void
{
    $v = visitor_get($visitorId);
    if (!$v['without_id']) {
        throw new BusinessRuleException('Ce visiteur dispose d\'une pièce d\'identité.');
    }
    update('visitors', ['without_id_validated_by' => $userId, 'without_id_validated_at' => now()], 'id = ?', [$visitorId]);
    audit('validation_sans_piece', 'Entrées et sorties', 'visitor', $visitorId, null, ['justification' => $v['without_id_justification']]);
}

// ---------------------------------------------------------------------
// Visites spontanées (module 3)
// ---------------------------------------------------------------------

function spontaneous_create(int $visitorId, array $d, int $userId): int
{
    if (!isset(LABELS['spontaneous_motif'][$d['motif'] ?? ''])) {
        throw new BusinessRuleException('Motif de visite invalide.');
    }
    if (empty($d['department_id'])) {
        throw new BusinessRuleException('Le service sollicité est obligatoire.');
    }
    if (($d['motif'] === 'autre') && empty($d['motif_details'])) {
        throw new BusinessRuleException('Précisez le motif de la visite.');
    }
    if (($d['transport_mode'] ?? '') === 'vehicule' && empty($d['vehicle_plate'])) {
        throw new BusinessRuleException('L\'immatriculation du véhicule est obligatoire.');
    }
    return tx(function () use ($visitorId, $d, $userId) {
        $v = visitor_get($visitorId);
        $row = [
            'reference' => next_reference('VSP'),
            'visitor_id' => $visitorId,
            'motif' => $d['motif'],
            'motif_details' => $d['motif_details'] ?? null,
            'department_id' => (int) $d['department_id'],
            'person_sought' => $d['person_sought'] ?? null,
            'arrival_at' => $d['arrival_at'] ?? now(),
            'transport_mode' => $d['transport_mode'] ?? 'pieton',
            'vehicle_plate' => isset($d['vehicle_plate']) ? normalize_plate($d['vehicle_plate']) : null,
            'status' => 'en_attente',
            'registered_by' => $userId,
        ];
        // Visiteur pré-enregistré (invitation) : l'accord de l'hôte est donné d'avance
        $preHost = !empty($d['pre_accepted_by']) ? (int) $d['pre_accepted_by'] : null;
        if ($preHost) {
            $row = array_merge($row, ['status' => 'acceptee', 'host_decision_by' => $preHost, 'host_decision_at' => now(),
                'host_comment' => mb_substr('Visiteur pré-enregistré' . (!empty($d['invitation_ref']) ? ' (' . $d['invitation_ref'] . ')' : ''), 0, 255)]);
        }
        $id = insert('spontaneous_visits', $row);
        if (in_array($d['motif'], ['depot_courrier', 'suivi_courrier', 'depot_facture'], true) && !empty($d['mail'])) {
            $m = $d['mail'];
            if (empty($m['nature']) || empty($m['recipient'])) {
                throw new BusinessRuleException('Nature et destinataire du courrier obligatoires.');
            }
            insert('mail_deposits', [
                'spontaneous_visit_id' => $id, 'nature' => $m['nature'], 'recipient' => $m['recipient'],
                'mail_reference' => $m['mail_reference'] ?? null, 'subject' => $m['subject'] ?? null,
                'attachments_count' => max(0, (int) ($m['attachments_count'] ?? 0)),
                'deposit_confirmed' => !empty($m['deposit_confirmed']) ? 1 : 0,
                'received_by' => !empty($m['deposit_confirmed']) ? $userId : null,
                'received_at' => !empty($m['deposit_confirmed']) ? now() : null,
            ]);
        }
        audit('creation', 'Visites spontanées', 'spontaneous_visit', $id, null, $row);
        if ($preHost) {
            return $id; // l'hôte est prévenu de l'arrivée par le module de pré-enregistrement
        }
        notify(['department_id' => (int) $d['department_id']], 'validation',
            'Visiteur à l\'accueil : ' . person_name($v),
            label('spontaneous_motif', $d['motif']) . (!empty($d['person_sought']) ? ' – demande : ' . $d['person_sought'] : '') . '. Acceptez-vous de le recevoir ?',
            url('spontaneous', ['action' => 'view', 'id' => $id]));
        try {
            spontaneous_send_alerts($id);
        } catch (Throwable $e) {
            error_log('Alerte SMS / WhatsApp non préparée (visite ' . $id . ') : ' . $e->getMessage()); // ne bloque jamais l'accueil
        }
        return $id;
    });
}

/** Responsables du service pouvant accepter / refuser un visiteur, joignables par SMS ou WhatsApp. */
function spontaneous_phone_deciders(int $departmentId): array
{
    $users = all("SELECT id, full_name, phone, notify_sms, notify_whatsapp FROM users
                  WHERE department_id = ? AND is_active = 1 AND is_suspended = 0 AND phone IS NOT NULL AND phone <> '' ORDER BY full_name", [$departmentId]);
    return array_values(array_filter($users, fn ($u) => user_can((int) $u['id'], 'spontaneous.decide')));
}

/**
 * Alerte SMS / WhatsApp au service sollicité : « Votre visiteur est à l'accueil », avec un lien
 * personnel et à usage unique pour accepter ou refuser depuis le téléphone. Retourne le nombre de messages.
 */
function spontaneous_send_alerts(int $id): int
{
    if (!messaging_ready() || setting('msg_alert_spontaneous', '1') !== '1' || (!msg_channel_enabled('sms') && !msg_channel_enabled('whatsapp'))) {
        return 0;
    }
    $s = spontaneous_get($id);
    $minutes = max(0, (int) setting('msg_decision_link_minutes', '120'));
    $who = person_name($s) . ($s['organization'] ? ' (' . $s['organization'] . ')' : '');
    $what = label('spontaneous_motif', $s['motif']) . ($s['motif_details'] ? ' : ' . $s['motif_details'] : '')
        . ($s['person_sought'] ? '. Demande : ' . $s['person_sought'] : '');
    $n = 0;
    foreach (spontaneous_phone_deciders((int) $s['department_id']) as $u) {
        $channels = array_filter(['sms' => $u['notify_sms'], 'whatsapp' => $u['notify_whatsapp']], fn ($on, $ch) => $on && msg_channel_enabled($ch), ARRAY_FILTER_USE_BOTH);
        if (!$channels) {
            continue;
        }
        $link = $minutes > 0 ? abs_url('respond', ['t' => action_token_create('spontaneous_decision', $id, (int) $u['id'], $minutes)]) : null;
        $body = 'NEO VISITEURS : ' . $who . ' est à l\'accueil pour le service ' . $s['department_name'] . ' – ' . $what . '.'
            . ($link ? "\nAccepter ou refuser : " . $link . ' (valable ' . ($minutes >= 60 && $minutes % 60 === 0 ? ($minutes / 60) . ' h' : $minutes . ' min') . ')' : "\nRépondez dans NEO VISITEURS.");
        foreach (array_keys($channels) as $ch) {
            if (msg_queue($ch, $u['phone'], $body, ['user_id' => $u['id'], 'related_type' => 'spontaneous_visit', 'related_id' => $id])) {
                $n++;
            }
        }
    }
    return $n;
}

function spontaneous_get(int $id): array
{
    $s = one('SELECT s.*, v.first_name, v.last_name, v.organization, v.phone, v.current_photo_id, v.without_id, v.without_id_validated_at,
                     d.name AS department_name, u.full_name AS registered_by_name, h.full_name AS host_name
              FROM spontaneous_visits s JOIN visitors v ON v.id = s.visitor_id
              JOIN departments d ON d.id = s.department_id
              JOIN users u ON u.id = s.registered_by
              LEFT JOIN users h ON h.id = s.host_decision_by WHERE s.id = ?', [$id]);
    if (!$s) {
        throw new BusinessRuleException('Visite spontanée introuvable.');
    }
    return $s;
}

/** 8.3 : le responsable sollicité accepte ou refuse de recevoir le visiteur. */
function spontaneous_decide(int $id, bool $accept, ?string $comment, int $userId): void
{
    tx(function () use ($id, $accept, $comment, $userId) {
        $s = spontaneous_get($id);
        if ($s['status'] !== 'en_attente') {
            throw new BusinessRuleException('Cette visite a déjà été traitée.');
        }
        $u = one('SELECT department_id FROM users WHERE id = ?', [$userId]);
        $isDeptMember = $u && (int) $u['department_id'] === (int) $s['department_id'] && user_can($userId, 'spontaneous.decide');
        $isAuthorized = user_can($userId, 'visits.decide', 'admin.users');
        if (!$isDeptMember && !$isAuthorized) {
            throw new BusinessRuleException('Seul un responsable du service sollicité peut répondre à cette demande.');
        }
        if (!$accept && !$comment) {
            throw new BusinessRuleException('Le motif du refus est obligatoire.');
        }
        $upd = ['status' => $accept ? 'acceptee' : 'refusee', 'host_decision_by' => $userId, 'host_decision_at' => now(), 'host_comment' => $comment];
        update('spontaneous_visits', $upd, 'id = ?', [$id]);
        if (!$accept) {
            insert('access_refusals', [
                'visitor_id' => $s['visitor_id'], 'full_name' => person_name($s), 'reason' => 'Refus du service ' . $s['department_name'] . ' : ' . $comment,
                'context' => 'Visite spontanée ' . $s['reference'], 'decided_by' => $userId, 'refused_at' => now(),
            ]);
        }
        audit($accept ? 'acceptation' : 'refus', 'Visites spontanées', 'spontaneous_visit', $id, ['status' => 'en_attente'], $upd);
        // 8.3 (4) : l'agent de sécurité est informé
        notify(['users' => [$s['registered_by']], 'permission' => 'movements.entry'], 'validation',
            ($accept ? 'Entrée ACCEPTÉE : ' : 'Entrée REFUSÉE : ') . person_name($s),
            $s['department_name'] . ($comment ? ' – ' . $comment : ''), url('spontaneous', ['action' => 'view', 'id' => $id]),
            'sv-decision-' . $id);
    });
}

/** Clôture d'une visite traitée à l'accueil sans accès aux bâtiments (ex. dépôt de courrier). */
function spontaneous_close_without_access(int $id, int $userId, ?string $comment = null): void
{
    $s = spontaneous_get($id);
    if (!in_array($s['status'], ['en_attente', 'acceptee', 'refusee'], true)) {
        throw new BusinessRuleException('Cette visite ne peut pas être clôturée sans accès.');
    }
    update('spontaneous_visits', ['status' => 'terminee_sans_acces', 'host_comment' => $s['host_comment'] ?? $comment], 'id = ?', [$id]);
    audit('cloture_sans_acces', 'Visites spontanées', 'spontaneous_visit', $id, ['status' => $s['status']], ['status' => 'terminee_sans_acces', 'commentaire' => $comment]);
}

// ---------------------------------------------------------------------
// Entrées
// ---------------------------------------------------------------------

/**
 * Vérifie qu'une personne peut entrer. Retourne [ok, motifs, contexte à enregistrer].
 */
function entry_eligibility(array $d): array
{
    $reasons = [];
    $ctx = ['contractor_authorization_id' => null, 'derogation_id' => null];
    if (($d['person_type'] ?? '') === 'travailleur') {
        if (empty($d['worker_id'])) {
            return [false, ['Travailleur non identifié.'], $ctx];
        }
        [$ok, $r, $auth] = worker_entry_check((int) $d['worker_id'], $d['at'] ?? null);
        $ctx['contractor_authorization_id'] = $auth['id'] ?? null;
        return [$ok, $r, $ctx];
    }
    if (empty($d['visitor_id'])) {
        return [false, ['Visiteur non identifié.'], $ctx];
    }
    $v = visitor_get((int) $d['visitor_id']);
    if ($v['without_id'] && !$v['without_id_validated_at']) {
        $reasons[] = 'Visiteur sans pièce d\'identité : validation exceptionnelle du Responsable Sécurité requise.';
    }
    if (!empty($d['visit_request_id'])) {
        [$ok, $r, $derog] = visit_entry_check((int) $d['visit_request_id'], (int) $d['visitor_id']);
        $reasons = array_merge($reasons, $r);
        $ctx['derogation_id'] = $derog;
    } elseif (!empty($d['spontaneous_visit_id'])) {
        $s = spontaneous_get((int) $d['spontaneous_visit_id']);
        if ((int) $s['visitor_id'] !== (int) $d['visitor_id']) {
            $reasons[] = 'La visite spontanée ne correspond pas à ce visiteur.';
        } elseif ($s['status'] !== 'acceptee') {
            $reasons[] = 'Le service sollicité n\'a pas accepté la visite (statut : ' . label('spontaneous_status', $s['status']) . ').';
        } elseif (substr($s['arrival_at'], 0, 10) !== today()) {
            $reasons[] = 'La visite spontanée n\'est pas du jour.';
        }
    } else {
        $reasons[] = 'Entrée sans autorisation : rattachez une visite programmée autorisée ou une visite spontanée acceptée.';
    }
    return [$reasons === [], $reasons, $ctx];
}

function person_is_present(string $type, int $id): ?array
{
    $col = $type === 'travailleur' ? 'worker_id' : 'visitor_id';
    return one("SELECT * FROM visitor_movements WHERE person_type = ? AND $col = ? AND exit_at IS NULL", [$type, $id]);
}

/**
 * Heure commune d'arrivée ou de départ d'un groupe (« HH:MM ») convertie en date-heure du jour.
 * Elle ne peut être ni dans le futur, ni remonter au-delà du délai paramétré
 * (group_time_max_delay, 120 min par défaut) : au-delà, la saisie différée ou la
 * régularisation, réservées à un responsable et justifiées, s'appliquent.
 * Retourne null si aucune heure n'est saisie (l'heure courante est alors utilisée).
 */
function common_time_to_datetime(?string $hhmm): ?string
{
    $hhmm = trim((string) $hhmm);
    if ($hhmm === '') {
        return null;
    }
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $hhmm)) {
        throw new BusinessRuleException('Heure commune invalide (format HH:MM).');
    }
    if ($hhmm === date('H:i')) {
        return now();                                   // minute en cours : heure exacte
    }
    $at = today() . ' ' . $hhmm . ':00';
    if (strtotime($at) > time() + 60) {
        throw new BusinessRuleException('L\'heure commune (' . $hhmm . ') ne peut pas être dans le futur.');
    }
    $max = max(1, (int) setting('group_time_max_delay', '120'));
    if (strtotime($at) < time() - $max * 60) {
        throw new BusinessRuleException('L\'heure commune (' . $hhmm . ') remonte à plus de ' . $max . ' minutes : utilisez la saisie différée ou la régularisation (responsable habilité, avec justification).');
    }
    return $at;
}

/** Enregistrement d'une entrée (14.1). */
function register_entry(array $d, int $agentId): int
{
    $type = $d['person_type'] ?? '';
    if (!in_array($type, ['visiteur', 'travailleur'], true)) {
        throw new BusinessRuleException('Type de personne invalide.');
    }
    $personId = (int) ($type === 'travailleur' ? ($d['worker_id'] ?? 0) : ($d['visitor_id'] ?? 0));
    $entryPoint = $d['entry_point'] ?? '';
    if (!in_array($entryPoint, entry_points(), true)) {
        throw new BusinessRuleException('Point d\'entrée invalide.');
    }
    $entryAt = now();
    $offline = false;
    if (!empty($d['offline_entry_at'])) {
        // 37 : saisie a posteriori d'une entrée notée sur le registre papier de secours
        if (!user_can($agentId, 'movements.correct')) {
            throw new BusinessRuleException('Seul un responsable habilité peut saisir une entrée différée.');
        }
        if (empty($d['offline_reason'])) {
            throw new BusinessRuleException('La justification de la saisie différée est obligatoire.');
        }
        if (strtotime($d['offline_entry_at']) > time()) {
            throw new BusinessRuleException('L\'heure d\'entrée ne peut pas être dans le futur.');
        }
        $entryAt = $d['offline_entry_at'];
        $offline = true;
    } elseif (!empty($d['common_entry_at'])) {
        // Heure commune d'un groupe (déjà contrôlée par common_time_to_datetime)
        $entryAt = $d['common_entry_at'];
    }
    $badgeRequired = setting('badge_required', '1') === '1';
    if ($badgeRequired && empty($d['badge_id'])) {
        throw new BusinessRuleException('Un badge doit être attribué pour toute entrée.');
    }

    return tx(function () use ($d, $type, $personId, $entryPoint, $entryAt, $offline, $agentId) {
        if (person_is_present($type, $personId)) {
            throw new BusinessRuleException('Double entrée refusée : cette personne est déjà enregistrée comme présente sur le site.');
        }
        [$ok, $reasons, $ctx] = entry_eligibility($d + ['at' => $entryAt]);
        if (!$ok) {
            audit('entree_bloquee', 'Entrées et sorties', $type, $personId, null, ['motifs' => $reasons]);
            throw new BusinessRuleException("Entrée refusée :\n- " . implode("\n- ", $reasons));
        }
        $vehicleMovementId = null;
        if (!empty($d['vehicle_plate'])) {
            $vehicleMovementId = val('SELECT vm.id FROM vehicle_movements vm JOIN vehicles v ON v.id = vm.vehicle_id WHERE v.plate = ? AND vm.exit_at IS NULL',
                [normalize_plate($d['vehicle_plate'])]) ?: null;
            if (!$vehicleMovementId) {
                throw new BusinessRuleException('Aucun véhicule présent avec cette immatriculation : enregistrez d\'abord l\'entrée du véhicule.');
            }
        }
        $row = [
            'person_type' => $type,
            'visitor_id' => $type === 'visiteur' ? $personId : null,
            'worker_id' => $type === 'travailleur' ? $personId : null,
            'visit_request_id' => $type === 'visiteur' ? ($d['visit_request_id'] ?? null) : null,
            'spontaneous_visit_id' => $type === 'visiteur' ? ($d['spontaneous_visit_id'] ?? null) : null,
            'contractor_authorization_id' => $ctx['contractor_authorization_id'],
            'derogation_id' => $ctx['derogation_id'],
            'entry_at' => $entryAt,
            'entry_agent_id' => $agentId,
            'entry_point' => $entryPoint,
            'vehicle_movement_id' => $vehicleMovementId,
            'status' => 'present',
            'entry_observations' => $d['observations'] ?? ($offline ? null : null),
            'is_offline_entry' => $offline ? 1 : 0,
            'regularization_reason' => $offline ? $d['offline_reason'] : null,
        ];
        try {
            $mid = insert('visitor_movements', $row);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                throw new BusinessRuleException('Double entrée refusée : cette personne est déjà présente sur le site.');
            }
            throw $e;
        }
        if (!empty($d['badge_id'])) {
            badge_assign((int) $d['badge_id'], $mid, $agentId, $entryAt);
        }
        if (!empty($row['spontaneous_visit_id'])) {
            update('spontaneous_visits', ['status' => 'entree'], 'id = ?', [$row['spontaneous_visit_id']]);
        }
        if (!empty($row['visit_request_id']) && !empty($d['participant_id'])) {
            update('visit_participants', ['visitor_id' => $personId], 'id = ? AND visit_request_id = ?', [$d['participant_id'], $row['visit_request_id']]);
        }
        audit('entree', 'Entrées et sorties', 'movement', $mid, null, $row + ['badge_id' => $d['badge_id'] ?? null]);
        return $mid;
    });
}

// ---------------------------------------------------------------------
// Badges (module 7)
// ---------------------------------------------------------------------

function badge_assign(int $badgeId, int $movementId, int $agentId, ?string $at = null): int
{
    $b = one('SELECT * FROM badges WHERE id = ? FOR UPDATE', [$badgeId]);
    if (!$b) {
        throw new BusinessRuleException('Badge introuvable.');
    }
    if ($b['status'] !== 'disponible') {
        throw new BusinessRuleException('Le badge ' . $b['number'] . ' n\'est pas disponible (' . label('badge_status', $b['status']) . ').');
    }
    try {
        $id = insert('badge_assignments', ['badge_id' => $badgeId, 'movement_id' => $movementId, 'assigned_at' => $at ?? now(), 'assigned_by' => $agentId]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            throw new BusinessRuleException('Le badge ' . $b['number'] . ' est déjà attribué à une autre personne.');
        }
        throw $e;
    }
    q("UPDATE badges SET status = 'attribue' WHERE id = ?", [$badgeId]);
    return $id;
}

/** Traitement du badge à la sortie : restitution (bon / endommagé) ou anomalie (perdu / non restitué). */
function badge_process_return(array $assignment, string $state, int $agentId, ?string $obs, array $mv): ?int
{
    if (!isset(LABELS['badge_return'][$state])) {
        throw new BusinessRuleException('Indiquez l\'état de restitution du badge.');
    }
    $returned = in_array($state, ['bon', 'endommage'], true);
    update('badge_assignments', [
        'returned_at' => $returned ? now() : null, 'returned_by' => $returned ? $agentId : null,
        'return_state' => $state, 'observations' => $obs,
    ], 'id = ?', [$assignment['id']]);
    $badgeStatus = match ($state) { 'bon' => 'disponible', 'endommage' => 'endommage', 'perdu' => 'perdu', 'non_restitue' => 'suspendu' };
    update('badges', ['status' => $badgeStatus, 'notes' => $returned ? null : label('badge_return', $state) . ' le ' . date('d/m/Y H:i')], 'id = ?', [$assignment['badge_id']]);
    if ($returned) {
        return null;
    }
    $number = val('SELECT number FROM badges WHERE id = ?', [$assignment['badge_id']]);
    return incident_create([
        'incident_type' => $state === 'perdu' ? 'badge_perdu' : 'badge_non_restitue',
        'occurred_at' => now(), 'location' => 'Sortie', 'movement_id' => $mv['id'],
        'visitor_id' => $mv['visitor_id'], 'worker_id' => $mv['worker_id'], 'person_name' => movement_person_name($mv),
        'nature' => 'Badge ' . $number . ' : ' . label('badge_return', $state),
        'description' => 'Constaté à la sortie. ' . ($obs ?? ''), 'severity' => 'moyenne',
    ], $agentId);
}

/** Récupération d'un badge déclaré perdu / non restitué, remise en service d'un badge. */
function badge_set_status(int $badgeId, string $status, int $userId, ?string $notes = null): void
{
    if (!isset(LABELS['badge_status'][$status]) || $status === 'attribue') {
        throw new BusinessRuleException('Statut de badge invalide.');
    }
    $b = one('SELECT * FROM badges WHERE id = ?', [$badgeId]);
    if (!$b) {
        throw new BusinessRuleException('Badge introuvable.');
    }
    if ($b['status'] === 'attribue') {
        throw new BusinessRuleException('Ce badge est attribué : enregistrez d\'abord la sortie de son porteur.');
    }
    update('badges', ['status' => $status, 'notes' => $notes], 'id = ?', [$badgeId]);
    audit('statut_badge', 'Badges', 'badge', $badgeId, ['status' => $b['status']], ['status' => $status, 'notes' => $notes]);
}

// ---------------------------------------------------------------------
// Sorties (14.2) et régularisations (35)
// ---------------------------------------------------------------------

function movement_get(int $id): array
{
    $m = one('SELECT m.*, COALESCE(v.last_name, w.last_name) AS last_name, COALESCE(v.first_name, w.first_name) AS first_name,
                     COALESCE(v.current_photo_id, w.current_photo_id) AS photo_id, c.name AS contractor_name, v.organization,
                     vr.reference AS visit_reference, sv.reference AS spontaneous_reference, ca.reference AS authorization_reference
              FROM visitor_movements m
              LEFT JOIN visitors v ON v.id = m.visitor_id
              LEFT JOIN contractor_workers w ON w.id = m.worker_id
              LEFT JOIN contractors c ON c.id = w.contractor_id
              LEFT JOIN visit_requests vr ON vr.id = m.visit_request_id
              LEFT JOIN spontaneous_visits sv ON sv.id = m.spontaneous_visit_id
              LEFT JOIN contractor_authorizations ca ON ca.id = m.contractor_authorization_id
              WHERE m.id = ?', [$id]);
    if (!$m) {
        throw new BusinessRuleException('Mouvement introuvable.');
    }
    return $m;
}

function movement_person_name(array $m): string
{
    if (isset($m['last_name'])) {
        return person_name($m);
    }
    $r = $m['person_type'] === 'travailleur'
        ? one('SELECT first_name, last_name FROM contractor_workers WHERE id = ?', [$m['worker_id']])
        : one('SELECT first_name, last_name FROM visitors WHERE id = ?', [$m['visitor_id']]);
    return $r ? person_name($r) : '?';
}

function movement_active_badge(int $movementId): ?array
{
    return one('SELECT ba.*, b.number FROM badge_assignments ba JOIN badges b ON b.id = ba.badge_id
                WHERE ba.movement_id = ? AND ba.returned_at IS NULL AND ba.return_state IS NULL', [$movementId]);
}

function register_exit(int $movementId, array $d, int $agentId, ?string $exitAt = null, bool $regularization = false): void
{
    tx(function () use ($movementId, $d, $agentId, $exitAt, $regularization) {
        $mv = one('SELECT * FROM visitor_movements WHERE id = ? FOR UPDATE', [$movementId]);
        if (!$mv) {
            throw new BusinessRuleException('Mouvement introuvable.');
        }
        if ($mv['exit_at'] !== null) {
            throw new BusinessRuleException('La sortie de cette personne est déjà enregistrée.');
        }
        $exitAt ??= now();
        if (strtotime($exitAt) < strtotime($mv['entry_at'])) {
            throw new BusinessRuleException('L\'heure de sortie ne peut pas être antérieure à l\'heure d\'entrée (' . fmt_dt($mv['entry_at']) . ').');
        }
        if (strtotime($exitAt) > time() + 60) {
            throw new BusinessRuleException('L\'heure de sortie ne peut pas être dans le futur.');
        }
        $exitPoint = $d['exit_point'] ?? null;
        if ($exitPoint !== null && !in_array($exitPoint, entry_points(), true)) {
            throw new BusinessRuleException('Point de sortie invalide.');
        }
        $status = 'sorti';
        $incidentId = null;
        $assignment = movement_active_badge($movementId);
        if ($assignment) {
            if (empty($d['badge_return'])) {
                throw new BusinessRuleException('La sortie ne peut être clôturée sans traitement de la restitution du badge ' . $assignment['number'] . ' ou déclaration d\'anomalie.');
            }
            $incidentId = badge_process_return($assignment, $d['badge_return'], $agentId, $d['badge_observations'] ?? null, $mv);
            if ($incidentId) {
                $status = 'anomalie_sortie';
            }
        }
        $upd = [
            'exit_at' => $exitAt, 'exit_agent_id' => $agentId, 'exit_point' => $exitPoint,
            'exit_observations' => $d['observations'] ?? null, 'status' => $status,
        ];
        if ($regularization) {
            $upd['regularized'] = 1;
            $upd['regularization_reason'] = $d['reason'];
        }
        update('visitor_movements', $upd, 'id = ?', [$movementId]);
        if ($mv['spontaneous_visit_id']) {
            update('spontaneous_visits', ['status' => 'terminee'], 'id = ?', [$mv['spontaneous_visit_id']]);
        }
        if ($regularization) {
            insert('movement_corrections', ['movement_id' => $movementId, 'field_name' => 'exit_at', 'old_value' => null,
                'new_value' => $exitAt, 'reason' => $d['reason'], 'corrected_by' => $agentId]);
        }
        audit($regularization ? 'regularisation_sortie' : 'sortie', 'Entrées et sorties', 'movement', $movementId,
            ['status' => $mv['status']], $upd + ['badge_return' => $d['badge_return'] ?? null, 'incident_id' => $incidentId]);
    });
}

/** 35 : régularisation d'une sortie non enregistrée (justifiée, sans effacer l'historique initial). */
function regularize_exit(int $movementId, string $exitAt, string $reason, array $d, int $userId): void
{
    if (trim($reason) === '') {
        throw new BusinessRuleException('La justification de la régularisation est obligatoire.');
    }
    register_exit($movementId, $d + ['reason' => $reason], $userId, $exitAt, true);
    $mv = movement_get($movementId);
    if (!empty($d['create_incident'])) {
        incident_create([
            'incident_type' => 'sortie_non_enregistree', 'occurred_at' => $exitAt, 'movement_id' => $movementId,
            'visitor_id' => $mv['visitor_id'], 'worker_id' => $mv['worker_id'], 'person_name' => movement_person_name($mv),
            'nature' => 'Sortie non enregistrée régularisée', 'description' => $reason, 'severity' => 'faible',
        ], $userId);
    }
}

/** Correction historisée d'un mouvement (14.4). */
function correct_movement(int $movementId, string $field, ?string $newValue, string $reason, int $userId): void
{
    $allowedFields = ['entry_at', 'exit_at', 'entry_point', 'exit_point', 'entry_observations', 'exit_observations'];
    if (!in_array($field, $allowedFields, true)) {
        throw new BusinessRuleException('Champ non modifiable.');
    }
    if (trim($reason) === '') {
        throw new BusinessRuleException('Toute correction doit être justifiée.');
    }
    tx(function () use ($movementId, $field, $newValue, $reason, $userId) {
        $mv = one('SELECT * FROM visitor_movements WHERE id = ? FOR UPDATE', [$movementId]);
        if (!$mv) {
            throw new BusinessRuleException('Mouvement introuvable.');
        }
        if ($field === 'exit_at' && $mv['exit_at'] === null) {
            throw new BusinessRuleException('Utilisez la régularisation de sortie pour une personne encore présente.');
        }
        if (in_array($field, ['entry_at', 'exit_at'], true)) {
            if (!$newValue || strtotime($newValue) === false) {
                throw new BusinessRuleException('Date et heure invalides.');
            }
            $entry = $field === 'entry_at' ? $newValue : $mv['entry_at'];
            $exit = $field === 'exit_at' ? $newValue : $mv['exit_at'];
            if ($exit !== null && strtotime($exit) < strtotime($entry)) {
                throw new BusinessRuleException('La sortie ne peut pas être antérieure à l\'entrée.');
            }
            if (strtotime($newValue) > time()) {
                throw new BusinessRuleException('Une heure future ne peut pas être enregistrée.');
            }
        }
        if (in_array($field, ['entry_point', 'exit_point'], true) && !in_array($newValue, entry_points(), true)) {
            throw new BusinessRuleException('Point d\'accès invalide.');
        }
        insert('movement_corrections', ['movement_id' => $movementId, 'field_name' => $field, 'old_value' => $mv[$field],
            'new_value' => $newValue, 'reason' => $reason, 'corrected_by' => $userId]);
        update('visitor_movements', [$field => $newValue, 'regularized' => 1], 'id = ?', [$movementId]);
        audit('correction', 'Entrées et sorties', 'movement', $movementId, [$field => $mv[$field]], [$field => $newValue, 'motif' => $reason]);
    });
}

/** 34 : enregistrement d'un refus d'accès. */
function record_refusal(array $d, int $userId): int
{
    if (empty($d['full_name']) || empty($d['reason'])) {
        throw new BusinessRuleException('Identité et motif du refus obligatoires.');
    }
    $row = [
        'visitor_id' => $d['visitor_id'] ?? null, 'worker_id' => $d['worker_id'] ?? null,
        'full_name' => mb_substr($d['full_name'], 0, 200), 'reason' => $d['reason'], 'context' => $d['context'] ?? null,
        'decided_by' => $userId, 'refused_at' => now(), 'observations' => $d['observations'] ?? null,
    ];
    $id = insert('access_refusals', $row);
    audit('refus_acces', 'Entrées et sorties', 'access_refusal', $id, null, $row);
    if (!empty($d['spontaneous_visit_id'])) {
        q("UPDATE spontaneous_visits SET status = 'terminee_sans_acces' WHERE id = ? AND status IN ('en_attente','acceptee','refusee')", [$d['spontaneous_visit_id']]);
    }
    return $id;
}

// ---------------------------------------------------------------------
// Zones (module 8)
// ---------------------------------------------------------------------

/** Vérifie les droits d'accès d'un mouvement (personne présente) à une zone. Retourne [bool, motif]. */
function zone_access_allowed(array $mv, int $zoneId, ?string $at = null): array
{
    $at ??= now();
    $zone = one('SELECT * FROM zones WHERE id = ?', [$zoneId]);
    if (!$zone || !$zone['is_active']) {
        return [false, 'Zone inconnue ou inactive.'];
    }
    if ($mv['exit_at'] !== null) {
        return [false, 'La personne n\'est pas enregistrée comme présente sur le site.'];
    }
    if ($zone['access_level'] === 'general') {
        return [true, 'Zone en accès général.'];
    }
    $perm = one('SELECT * FROM access_permissions WHERE zone_id = ? AND revoked_at IS NULL AND valid_from <= ? AND valid_to >= ?
                 AND ((visitor_id IS NOT NULL AND visitor_id = ?) OR (visit_request_id IS NOT NULL AND visit_request_id = ?)
                   OR (spontaneous_visit_id IS NOT NULL AND spontaneous_visit_id = ?)
                   OR (contractor_authorization_id IS NOT NULL AND contractor_authorization_id = ?)) LIMIT 1',
        [$zoneId, $at, $at, $mv['visitor_id'] ?? 0, $mv['visit_request_id'] ?? 0, $mv['spontaneous_visit_id'] ?? 0, $mv['contractor_authorization_id'] ?? 0]);
    if (!$perm) {
        return [false, 'Aucune autorisation valide pour la zone « ' . $zone['name'] . ' ».'];
    }
    return [true, trim('Autorisé. ' . ($perm['conditions'] ?? '') . ' ' . ($zone['conditions'] ?? ''))];
}

/** 13.4 : contrôle enregistré ; toute tentative non autorisée génère une anomalie. */
function zone_check(int $movementId, int $zoneId, int $agentId): array
{
    return tx(function () use ($movementId, $zoneId, $agentId) {
        $mv = movement_get($movementId);
        [$ok, $reason] = zone_access_allowed($mv, $zoneId);
        $incidentId = null;
        if (!$ok) {
            $zone = one('SELECT name FROM zones WHERE id = ?', [$zoneId]);
            $incidentId = incident_create([
                'incident_type' => 'acces_non_autorise', 'occurred_at' => now(), 'location' => $zone['name'] ?? null, 'zone_id' => $zoneId,
                'movement_id' => $movementId, 'visitor_id' => $mv['visitor_id'], 'worker_id' => $mv['worker_id'],
                'person_name' => person_name($mv), 'company' => $mv['contractor_name'] ?? $mv['organization'],
                'nature' => 'Tentative d\'accès à une zone non autorisée', 'description' => $reason, 'severity' => 'elevee',
            ], $agentId);
        }
        insert('zone_access_logs', ['zone_id' => $zoneId, 'movement_id' => $movementId, 'result' => $ok ? 'autorise' : 'refuse',
            'reason' => mb_substr($reason, 0, 255), 'agent_id' => $agentId, 'incident_id' => $incidentId]);
        audit('controle_zone', 'Zones', 'movement', $movementId, null, ['zone_id' => $zoneId, 'resultat' => $ok ? 'autorise' : 'refuse']);
        return [$ok, $reason, $incidentId];
    });
}

/** Zones autorisées / interdites pour un mouvement (affichage 13.3). */
function zones_status_for_movement(array $mv): array
{
    $out = [];
    foreach (all('SELECT * FROM zones WHERE is_active = 1 ORDER BY name') as $z) {
        [$ok, $reason] = zone_access_allowed($mv, (int) $z['id']);
        $out[] = ['zone' => $z, 'allowed' => $ok, 'reason' => $reason];
    }
    return $out;
}

// ---------------------------------------------------------------------
// Véhicules (module 10)
// ---------------------------------------------------------------------

function normalize_plate(string $plate): string
{
    return mb_strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $plate));
}

function vehicle_upsert(array $d, int $userId): int
{
    $plate = normalize_plate((string) ($d['plate'] ?? ''));
    if ($plate === '') {
        throw new BusinessRuleException('L\'immatriculation est obligatoire.');
    }
    $row = array_filter([
        'vehicle_type' => $d['vehicle_type'] ?? null, 'brand' => $d['brand'] ?? null, 'color' => $d['color'] ?? null,
        'company' => $d['company'] ?? null, 'driver_name' => $d['driver_name'] ?? null, 'driver_phone' => $d['driver_phone'] ?? null,
        'category' => isset(LABELS['vehicle_category'][$d['category'] ?? '']) ? $d['category'] : null,
    ], fn ($v) => $v !== null && $v !== '');
    $id = val('SELECT id FROM vehicles WHERE plate = ?', [$plate]);
    if ($id) {
        if ($row) {
            update('vehicles', $row, 'id = ?', [$id]);
        }
        return (int) $id;
    }
    $id = insert('vehicles', ['plate' => $plate, 'created_by' => $userId] + $row);
    audit('creation', 'Véhicules', 'vehicle', $id, null, ['plate' => $plate] + $row);
    return $id;
}

function vehicle_entry(array $d, int $agentId): int
{
    if (empty($d['driver_name'])) {
        throw new BusinessRuleException('Le nom du conducteur est obligatoire.');
    }
    if (!isset(LABELS['vehicle_motif'][$d['motif'] ?? ''])) {
        throw new BusinessRuleException('Motif d\'accès invalide.');
    }
    return tx(function () use ($d, $agentId) {
        $vid = vehicle_upsert($d, $agentId);
        if (val('SELECT id FROM vehicle_movements WHERE vehicle_id = ? AND exit_at IS NULL', [$vid])) {
            throw new BusinessRuleException('Ce véhicule est déjà enregistré comme présent sur le site.');
        }
        $row = [
            'vehicle_id' => $vid, 'driver_name' => $d['driver_name'], 'driver_phone' => $d['driver_phone'] ?? null,
            'motif' => $d['motif'], 'department_id' => $d['department_id'] ?: null, 'entry_at' => now(),
            'entry_agent_id' => $agentId, 'entry_point' => $d['entry_point'] ?? null, 'observations' => $d['observations'] ?? null,
        ];
        try {
            $id = insert('vehicle_movements', $row);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                throw new BusinessRuleException('Ce véhicule est déjà présent sur le site.');
            }
            throw $e;
        }
        audit('entree_vehicule', 'Véhicules', 'vehicle_movement', $id, null, $row);
        return $id;
    });
}

function vehicle_exit(int $movementId, int $agentId, ?string $obs = null): void
{
    tx(function () use ($movementId, $agentId, $obs) {
        $vm = one('SELECT * FROM vehicle_movements WHERE id = ? FOR UPDATE', [$movementId]);
        if (!$vm || $vm['exit_at'] !== null) {
            throw new BusinessRuleException('Véhicule introuvable ou déjà sorti.');
        }
        $occupants = (int) val('SELECT COUNT(*) FROM visitor_movements WHERE vehicle_movement_id = ? AND exit_at IS NULL', [$movementId]);
        update('vehicle_movements', ['exit_at' => now(), 'exit_agent_id' => $agentId, 'exit_observations' => $obs], 'id = ?', [$movementId]);
        audit('sortie_vehicule', 'Véhicules', 'vehicle_movement', $movementId, null, ['exit_at' => now(), 'occupants_encore_presents' => $occupants]);
    });
}

// ---------------------------------------------------------------------
// Incidents (module 13)
// ---------------------------------------------------------------------

function incident_create(array $d, int $userId): int
{
    if (!isset(LABELS['incident_type'][$d['incident_type'] ?? ''])) {
        throw new BusinessRuleException('Type d\'incident invalide.');
    }
    if (empty($d['nature']) || empty($d['description'])) {
        throw new BusinessRuleException('Nature et description de l\'incident obligatoires.');
    }
    return tx(function () use ($d, $userId) {
        $row = [
            'reference' => next_reference('INC'),
            'incident_type' => $d['incident_type'],
            'occurred_at' => $d['occurred_at'] ?? now(),
            'location' => $d['location'] ?? null,
            'zone_id' => $d['zone_id'] ?? null,
            'visitor_id' => $d['visitor_id'] ?? null,
            'worker_id' => $d['worker_id'] ?? null,
            'contractor_id' => $d['contractor_id'] ?? null,
            'vehicle_id' => $d['vehicle_id'] ?? null,
            'movement_id' => $d['movement_id'] ?? null,
            'person_name' => $d['person_name'] ?? null,
            'company' => $d['company'] ?? null,
            'nature' => mb_substr($d['nature'], 0, 255),
            'description' => $d['description'],
            'severity' => isset(LABELS['severity'][$d['severity'] ?? '']) ? $d['severity'] : 'moyenne',
            'is_sensitive' => !empty($d['is_sensitive']) ? 1 : 0,
            'reported_by' => $userId,
            'responsible_informed' => $d['responsible_informed'] ?? null,
            'measures_taken' => $d['measures_taken'] ?? null,
            'status' => 'nouveau',
        ];
        if ($row['worker_id'] && !$row['contractor_id']) {
            $row['contractor_id'] = val('SELECT contractor_id FROM contractor_workers WHERE id = ?', [$row['worker_id']]);
        }
        $id = insert('incidents', $row);
        insert('incident_updates', ['incident_id' => $id, 'old_status' => null, 'new_status' => 'nouveau', 'comment' => 'Déclaration', 'updated_by' => $userId]);
        audit('declaration', 'Incidents', 'incident', $id, null, $row);
        notify(['permission' => $row['is_sensitive'] ? 'incidents.sensitive' : 'incidents.manage'], 'incident',
            'Incident ' . $row['reference'] . ' : ' . label('incident_type', $row['incident_type']),
            $row['nature'] . ($row['person_name'] ? ' – ' . $row['person_name'] : ''), url('incidents', ['action' => 'view', 'id' => $id]));
        return $id;
    });
}
