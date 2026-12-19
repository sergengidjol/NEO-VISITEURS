<?php
declare(strict_types=1);

/**
 * Pré-enregistrement des visiteurs : la personne visitée inscrit son visiteur à l'avance ;
 * celui-ci reçoit un code d'accès et un QR code (SMS / WhatsApp). À l'accueil, l'agent scanne
 * le code : la fiche est pré-remplie et la visite est déjà acceptée par l'hôte.
 * Le contrôle de la pièce d'identité, la photo selon le protocole et le badge restent obligatoires.
 */

/**
 * Alphabet des codes : sans 0/O, 1/I (confusions de lecture) ni A, Q, W, Z, M (touches déplacées
 * sur un clavier AZERTY : une douchette configurée en QWERTY les transformerait).
 */
const INVITATION_CODE_ALPHABET = 'BCDEFGHJKLNPRSTUVXY23456789';

function invitation_code_new(): string
{
    $n = strlen(INVITATION_CODE_ALPHABET);
    do {
        $c = '';
        for ($i = 0; $i < 8; $i++) {
            $c .= INVITATION_CODE_ALPHABET[random_int(0, $n - 1)];
        }
    } while (val('SELECT 1 FROM invitations WHERE code = ?', [$c]));
    return $c;
}

/**
 * Code saisi ou lu par une douchette : majuscules, espaces ignorés ; les chiffres tapés par une
 * douchette QWERTY sur un poste AZERTY (&é"'(-è_çà) sont reconvertis. Le tiret étant à la fois le
 * séparateur affiché (XXXX-XXXX) et le « 6 » d'une douchette AZERTY, les deux lectures sont proposées.
 * @return string[] codes candidats de 8 caractères
 */
function invitation_code_candidates(string $raw): array
{
    $raw = trim($raw);
    if (preg_match('/[?&]code=([^&#\s]+)/', $raw, $m)) {
        $raw = rawurldecode($m[1]);
    }
    $raw = strtr($raw, ['&' => '1', 'é' => '2', 'É' => '2', '"' => '3', "'" => '4', '(' => '5', 'è' => '7', 'È' => '7', '_' => '8', 'ç' => '9', 'Ç' => '9', 'à' => '0', 'À' => '0']);
    $clean = fn (string $v) => (string) preg_replace('/[^' . INVITATION_CODE_ALPHABET . ']/', '', mb_strtoupper($v));
    return array_values(array_unique(array_filter([$clean(str_replace('-', '', $raw)), $clean(str_replace('-', '6', $raw))], fn ($c) => strlen($c) === 8)));
}

/** Code formaté pour la lecture (XXXX-XXXX). */
function invitation_code_display(string $code): string
{
    return substr($code, 0, 4) . '-' . substr($code, 4);
}

function invitation_get(int $id): array
{
    $i = one('SELECT i.*, v.first_name, v.last_name, v.organization, v.phone, v.email, v.id_type, v.id_number, v.without_id, v.without_id_justification, v.current_photo_id,
                     d.name AS department_name, h.full_name AS host_name, h.phone AS host_phone, h.job_title AS host_job, c.full_name AS created_by_name,
                     a.full_name AS checked_in_by_name, x.full_name AS cancelled_by_name
              FROM invitations i JOIN visitors v ON v.id = i.visitor_id JOIN departments d ON d.id = i.department_id
              JOIN users h ON h.id = i.host_user_id JOIN users c ON c.id = i.created_by
              LEFT JOIN users a ON a.id = i.checked_in_by LEFT JOIN users x ON x.id = i.cancelled_by WHERE i.id = ?', [$id]);
    if (!$i) {
        throw new BusinessRuleException('Invitation introuvable.');
    }
    return $i;
}

/** Invitations visibles : toutes pour l'accueil et la sécurité, sinon celles dont on est l'hôte ou l'auteur. */
function invitation_scope_sql(string $alias = 'i'): array
{
    if (can('invitations.view')) {
        return ['1=1', []];
    }
    return ["($alias.host_user_id = ? OR $alias.created_by = ?)", [user_id(), user_id()]];
}

function invitation_can_manage(array $inv): bool
{
    return (can('invitations.view') && can('spontaneous.create')) || (int) $inv['host_user_id'] === user_id() || (int) $inv['created_by'] === user_id() || can('admin.users');
}

/** Texte envoyé au visiteur (SMS / WhatsApp, ou copié dans un message manuel). */
function invitation_message(array $inv, bool $withLink = true): string
{
    $when = date('d/m/Y', strtotime($inv['expected_date'])) . ($inv['expected_time'] ? ' à ' . substr($inv['expected_time'], 0, 5) : '')
        . ($inv['valid_to'] !== $inv['expected_date'] ? ' (valable jusqu\'au ' . date('d/m/Y', strtotime($inv['valid_to'])) . ')' : '');
    return setting('company_name', 'NEO INDUSTRY SA') . ' : bonjour ' . $inv['first_name'] . ', ' . $inv['host_name'] . ' vous attend le ' . $when
        . ' (' . $inv['department_name'] . ').'
        . "\nCode d'accès à présenter à l'accueil : " . invitation_code_display($inv['code'])
        . ($withLink ? "\nVotre QR code : " . abs_url('invitation', ['t' => $inv['access_token']]) : '')
        . "\nMunissez-vous de votre pièce d'identité."
        . ($inv['visitor_message'] ? "\n" . $inv['visitor_message'] : '');
}

/**
 * Crée l'invitation (et la fiche visiteur) puis l'envoie par les canaux choisis.
 * $d : last_name, first_name, organization, phone, email, id_type, id_number, host_user_id, department_id,
 *      motif, motif_details, expected_date, expected_time, valid_to, visitor_message, channels[]
 */
function invitation_create(array $d, int $userId): int
{
    if (!isset(LABELS['spontaneous_motif'][$d['motif'] ?? ''])) {
        throw new BusinessRuleException('Motif de visite invalide.');
    }
    if (($d['motif'] === 'autre') && empty($d['motif_details'])) {
        throw new BusinessRuleException('Précisez le motif de la visite.');
    }
    $date = $d['expected_date'] ?? null;
    if (!$date) {
        throw new BusinessRuleException('La date de la visite est obligatoire.');
    }
    if ($date < date('Y-m-d')) {
        throw new BusinessRuleException('La date de la visite ne peut pas être passée.');
    }
    $to = $d['valid_to'] ?: $date;
    if ($to < $date) {
        throw new BusinessRuleException('La fin de validité ne peut pas précéder la date de la visite.');
    }
    $max = max(1, (int) setting('invitation_max_days', '30'));
    if ((strtotime($to) - strtotime($date)) / 86400 > $max) {
        throw new BusinessRuleException("Une invitation ne peut pas couvrir plus de $max jours.");
    }
    $host = one('SELECT id, department_id, is_active, is_suspended FROM users WHERE id = ?', [(int) ($d['host_user_id'] ?? 0)]);
    if (!$host || !$host['is_active'] || $host['is_suspended']) {
        throw new BusinessRuleException('La personne visitée doit être un utilisateur actif.');
    }
    $deptId = (int) ($d['department_id'] ?: $host['department_id']);
    if (!$deptId) {
        throw new BusinessRuleException('Le service visité est obligatoire.');
    }
    $channels = array_values(array_intersect((array) ($d['channels'] ?? []), array_keys(MSG_CHANNELS)));
    if ($channels && !phone_e164($d['phone'] ?? null)) {
        throw new BusinessRuleException('Un numéro de téléphone valide est nécessaire pour envoyer l\'invitation par SMS ou WhatsApp.');
    }
    return tx(function () use ($d, $userId, $host, $deptId, $date, $to, $channels) {
        $visitorId = visitor_save([
            'first_name' => $d['first_name'] ?? null, 'last_name' => $d['last_name'] ?? null, 'organization' => $d['organization'] ?? null,
            'phone' => $d['phone'] ?? null, 'email' => $d['email'] ?? null, 'id_type' => $d['id_type'] ?? null, 'id_number' => $d['id_number'] ?? null,
        ], $userId, !empty($d['visitor_id']) ? (int) $d['visitor_id'] : null);
        $row = [
            'reference' => next_reference('INV'), 'code' => invitation_code_new(), 'access_token' => bin2hex(random_bytes(32)),
            'visitor_id' => $visitorId, 'host_user_id' => (int) $host['id'], 'department_id' => $deptId,
            'motif' => $d['motif'], 'motif_details' => $d['motif_details'] ?? null,
            'expected_date' => $date, 'expected_time' => $d['expected_time'] ?? null, 'valid_to' => $to,
            'visitor_message' => isset($d['visitor_message']) ? mb_substr((string) $d['visitor_message'], 0, 255) : null,
            'created_by' => $userId,
        ];
        $id = insert('invitations', $row);
        audit('creation', 'Pré-enregistrement', 'invitation', $id, null, array_diff_key($row, ['access_token' => 1, 'code' => 1]));
        if ((int) $host['id'] !== $userId) {
            notify(['users' => [(int) $host['id']]], 'info', 'Visiteur pré-enregistré pour vous : ' . person_name($d),
                'Attendu le ' . date('d/m/Y', strtotime($date)) . ($row['expected_time'] ? ' à ' . substr((string) $row['expected_time'], 0, 5) : '') . '.',
                url('invitations', ['action' => 'view', 'id' => $id]));
        }
        if ($channels) {
            invitation_send($id, $channels);
        }
        return $id;
    });
}

/** Envoie (ou renvoie) l'invitation au visiteur. Retourne le nombre de messages mis en file. */
function invitation_send(int $id, array $channels): int
{
    $inv = invitation_get($id);
    if (!in_array($inv['status'], ['prevue', 'arrivee'], true)) {
        throw new BusinessRuleException('Cette invitation n\'est plus valable.');
    }
    $n = 0;
    $used = [];
    foreach (array_intersect($channels, array_keys(MSG_CHANNELS)) as $ch) {
        if (msg_queue($ch, $inv['phone'], invitation_message($inv), ['related_type' => 'invitation', 'related_id' => $id])) {
            $n++;
            $used[] = $ch;
        }
    }
    if ($n) {
        update('invitations', ['sent_at' => now(), 'sent_channels' => implode(',', $used)], 'id = ?', [$id]);
        audit('envoi_invitation', 'Pré-enregistrement', 'invitation', $id, null, ['canaux' => $used]);
    }
    return $n;
}

function invitation_cancel(int $id, string $reason, int $userId, bool $tellVisitor): void
{
    $inv = invitation_get($id);
    if ($inv['status'] !== 'prevue') {
        throw new BusinessRuleException('Seule une invitation en attente peut être annulée.');
    }
    if (trim($reason) === '') {
        throw new BusinessRuleException('Le motif de l\'annulation est obligatoire.');
    }
    tx(function () use ($inv, $id, $reason, $userId, $tellVisitor) {
        update('invitations', ['status' => 'annulee', 'cancelled_at' => now(), 'cancelled_by' => $userId, 'cancel_reason' => mb_substr($reason, 0, 255)], 'id = ?', [$id]);
        audit('annulation', 'Pré-enregistrement', 'invitation', $id, ['status' => 'prevue'], ['status' => 'annulee', 'motif' => $reason]);
        if ($tellVisitor && $inv['sent_channels']) {
            $txt = setting('company_name', 'NEO INDUSTRY SA') . ' : bonjour ' . $inv['first_name'] . ', votre visite du ' . date('d/m/Y', strtotime($inv['expected_date']))
                . ' auprès de ' . $inv['host_name'] . ' est annulée. Le code ' . invitation_code_display($inv['code']) . ' n\'est plus valable.';
            foreach (explode(',', $inv['sent_channels']) as $ch) {
                msg_queue($ch, $inv['phone'], $txt, ['related_type' => 'invitation', 'related_id' => $id]);
            }
        }
    });
}

/** Contrôles avant l'enregistrement de l'arrivée. @return array{0:bool,1:array<string>} */
function invitation_checkin_check(array $inv): array
{
    $r = [];
    $today = date('Y-m-d');
    if ($inv['status'] === 'annulee') {
        $r[] = 'Invitation annulée' . ($inv['cancel_reason'] ? ' : ' . $inv['cancel_reason'] : '') . '.';
    } elseif ($inv['status'] === 'expiree' || $inv['valid_to'] < $today) {
        $r[] = 'Invitation expirée (valable jusqu\'au ' . date('d/m/Y', strtotime($inv['valid_to'])) . ').';
    } elseif ($inv['expected_date'] > $today) {
        $r[] = 'Visite prévue le ' . date('d/m/Y', strtotime($inv['expected_date'])) . ' : le code n\'est pas encore valable.';
    } elseif ($inv['spontaneous_visit_id'] && val('SELECT DATE(arrival_at) = CURDATE() FROM spontaneous_visits WHERE id = ?', [$inv['spontaneous_visit_id']])) {
        $r[] = 'L\'arrivée de ce visiteur a déjà été enregistrée aujourd\'hui (' . fmt_dt($inv['arrived_at']) . ').';
    }
    $host = one('SELECT is_active, is_suspended FROM users WHERE id = ?', [$inv['host_user_id']]);
    if (!$host || !$host['is_active'] || $host['is_suspended']) {
        $r[] = 'La personne visitée n\'est plus active : faites une visite spontanée.';
    }
    return [!$r, $r];
}

/**
 * Arrivée du visiteur pré-enregistré : mise à jour de la fiche (pièce d'identité vérifiée), visite
 * créée déjà acceptée par l'hôte, hôte prévenu (application + SMS / WhatsApp). Retourne l'id de la visite.
 */
function invitation_checkin(int $id, array $visitor, array $visit, int $userId): int
{
    return tx(function () use ($id, $visitor, $visit, $userId) {
        q('SELECT id FROM invitations WHERE id = ? FOR UPDATE', [$id]); // deux postes ne peuvent pas enregistrer la même arrivée
        $inv = invitation_get($id);
        [$ok, $reasons] = invitation_checkin_check($inv);
        if (!$ok) {
            throw new BusinessRuleException(implode(' ', $reasons));
        }
        visitor_save($visitor + ['email' => $inv['email']], $userId, (int) $inv['visitor_id']);
        $svId = spontaneous_create((int) $inv['visitor_id'], [
            'motif' => $inv['motif'], 'motif_details' => $inv['motif_details'], 'department_id' => $inv['department_id'],
            'person_sought' => $inv['host_name'], 'transport_mode' => $visit['transport_mode'] ?? 'pieton', 'vehicle_plate' => $visit['vehicle_plate'] ?? null,
            'pre_accepted_by' => (int) $inv['host_user_id'], 'invitation_ref' => $inv['reference'],
        ], $userId);
        update('invitations', ['status' => 'arrivee', 'arrived_at' => $inv['arrived_at'] ?: now(), 'checked_in_by' => $userId,
            'spontaneous_visit_id' => $svId, 'checkin_count' => (int) $inv['checkin_count'] + 1], 'id = ?', [$id]);
        audit('arrivee', 'Pré-enregistrement', 'invitation', $id, ['status' => $inv['status']], ['status' => 'arrivee', 'visite' => $svId]);
        $who = person_name($visitor + $inv) . ($inv['organization'] ? ' (' . $inv['organization'] . ')' : '');
        notify(['users' => [(int) $inv['host_user_id']]], 'info', 'Votre visiteur est arrivé : ' . $who,
            'Arrivé à l\'accueil à ' . date('H:i') . ' – ' . $inv['reference'] . '.', url('spontaneous', ['action' => 'view', 'id' => $svId]), 'inv-arrivee-' . $svId);
        if (messaging_ready() && setting('msg_alert_spontaneous', '1') === '1') {
            $h = one('SELECT phone, notify_sms, notify_whatsapp FROM users WHERE id = ?', [$inv['host_user_id']]);
            if ($h && $h['phone']) {
                $txt = 'NEO VISITEURS : votre visiteur ' . $who . ' est arrivé à l\'accueil à ' . date('H:i') . ' (' . $inv['reference'] . ').';
                foreach (['sms' => $h['notify_sms'], 'whatsapp' => $h['notify_whatsapp']] as $ch => $on) {
                    if ($on) {
                        msg_queue($ch, $h['phone'], $txt, ['user_id' => $inv['host_user_id'], 'related_type' => 'invitation', 'related_id' => $id]);
                    }
                }
            }
        }
        return $svId;
    });
}

/** Tâche planifiée : invitations non utilisées dont la validité est dépassée. */
function invitations_expire(): int
{
    if (!db_table_exists('invitations')) {
        return 0;
    }
    return q("UPDATE invitations SET status = 'expiree' WHERE status = 'prevue' AND valid_to < CURDATE()")->rowCount();
}
