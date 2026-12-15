<?php
declare(strict_types=1);

/**
 * Prestataires, travailleurs externes, référents et autorisations d'intervention (module 5, 17.3).
 */

function contractor_get(int $id): array
{
    $c = one('SELECT c.*, u.full_name AS referent_name FROM contractors c JOIN users u ON u.id = c.referent_user_id WHERE c.id = ?', [$id]);
    if (!$c) {
        throw new BusinessRuleException('Entreprise prestataire introuvable.');
    }
    return $c;
}

function worker_get(int $id): array
{
    $w = one('SELECT w.*, c.name AS contractor_name, c.contract_status, c.contract_end, u.full_name AS referent_name
              FROM contractor_workers w JOIN contractors c ON c.id = w.contractor_id
              LEFT JOIN users u ON u.id = w.referent_user_id WHERE w.id = ?', [$id]);
    if (!$w) {
        throw new BusinessRuleException('Travailleur introuvable.');
    }
    return $w;
}

/** Changement de référent NEO avec historique (10.3). */
function contractor_set_referent(int $contractorId, int $userId, int $byUserId, ?string $reason = null): void
{
    tx(function () use ($contractorId, $userId, $byUserId, $reason) {
        $c = contractor_get($contractorId);
        if ((int) $c['referent_user_id'] === $userId && val('SELECT id FROM contractor_referents WHERE contractor_id = ? AND end_at IS NULL', [$contractorId])) {
            return;
        }
        q('UPDATE contractor_referents SET end_at = NOW() WHERE contractor_id = ? AND end_at IS NULL', [$contractorId]);
        insert('contractor_referents', ['contractor_id' => $contractorId, 'user_id' => $userId, 'start_at' => now(), 'assigned_by' => $byUserId, 'reason' => $reason]);
        update('contractors', ['referent_user_id' => $userId], 'id = ?', [$contractorId]);
        audit('changement_referent', 'Prestataires', 'contractor', $contractorId, ['referent_user_id' => $c['referent_user_id']], ['referent_user_id' => $userId, 'motif' => $reason]);
        notify(['users' => [$userId]], 'info', 'Vous êtes désigné référent NEO de ' . $c['name'], $reason, url('contractors', ['action' => 'view', 'id' => $contractorId]));
    });
}

/**
 * Conformité QHSE d'un travailleur : justificatifs obligatoires vérifiés et en cours de validité.
 * Retourne la liste des manquements.
 */
function worker_qhse_issues(int $workerId, ?string $atDate = null): array
{
    $atDate ??= today();
    $issues = [];
    $required = array_filter(array_map('trim', explode(',', (string) setting('required_qhse_types', 'formation_securite'))));
    foreach ($required as $type) {
        $ok = val("SELECT id FROM qhse_records WHERE worker_id = ? AND record_type = ? AND status = 'valide' AND (valid_until IS NULL OR valid_until >= ?) LIMIT 1", [$workerId, $type, $atDate]);
        if (!$ok) {
            $issues[] = label('qhse_type', $type) . ' manquante, non vérifiée ou expirée.';
        }
    }
    foreach (all("SELECT label, record_type, valid_until, status FROM qhse_records WHERE worker_id = ? AND is_mandatory = 1", [$workerId]) as $r) {
        if ($r['status'] !== 'valide' || ($r['valid_until'] && $r['valid_until'] < $atDate)) {
            $issues[] = $r['label'] . ' (' . label('qhse_type', $r['record_type']) . ') : ' . ($r['status'] !== 'valide' ? 'non vérifié' : 'expiré le ' . fmt_d($r['valid_until'])) . '.';
        }
    }
    return array_values(array_unique($issues));
}

function authorization_get(int $id): array
{
    $a = one('SELECT a.*, w.first_name, w.last_name, w.status AS worker_status, c.name AS contractor_name, u.full_name AS referent_name
              FROM contractor_authorizations a
              JOIN contractor_workers w ON w.id = a.worker_id
              JOIN contractors c ON c.id = a.contractor_id
              JOIN users u ON u.id = a.referent_user_id WHERE a.id = ?', [$id]);
    if (!$a) {
        throw new BusinessRuleException('Autorisation introuvable.');
    }
    return $a;
}

function authorization_create(array $d, int $userId): int
{
    $w = worker_get((int) $d['worker_id']);
    if ($d['end_date'] < $d['start_date']) {
        throw new BusinessRuleException('La date de fin doit être postérieure à la date de début.');
    }
    if ($w['contract_end'] && $d['end_date'] > $w['contract_end']) {
        throw new BusinessRuleException('La période dépasse la fin du contrat de l\'entreprise (' . fmt_d($w['contract_end']) . ').');
    }
    return tx(function () use ($d, $w, $userId) {
        $row = [
            'reference' => next_reference('AUT'),
            'worker_id' => (int) $w['id'],
            'contractor_id' => (int) $w['contractor_id'],
            'intervention_id' => $d['intervention_id'] ?? null,
            'activity' => $d['activity'],
            'start_date' => $d['start_date'],
            'end_date' => $d['end_date'],
            'start_time' => $d['start_time'] ?? null,
            'end_time' => $d['end_time'] ?? null,
            'referent_user_id' => (int) ($d['referent_user_id'] ?? $w['referent_user_id']),
            'qhse_conditions' => $d['qhse_conditions'] ?? null,
            'status' => 'en_preparation',
            'renewed_from_id' => $d['renewed_from_id'] ?? null,
            'created_by' => $userId,
        ];
        $id = insert('contractor_authorizations', $row);
        foreach ((array) ($d['zones'] ?? []) as $z) {
            insert('access_permissions', [
                'zone_id' => (int) $z, 'contractor_authorization_id' => $id,
                'valid_from' => $d['start_date'] . ' 00:00:00', 'valid_to' => $d['end_date'] . ' 23:59:59', 'granted_by' => $userId,
            ]);
        }
        audit('creation', 'Prestataires', 'contractor_authorization', $id, null, $row + ['zones' => $d['zones'] ?? []]);
        return $id;
    });
}

/** Transitions de statut d'une autorisation (10.4). */
function authorization_transition(int $id, string $to, int $userId, ?string $reason = null): void
{
    $allowed = [
        'en_preparation'        => ['en_attente_validation', 'cloture'],
        'en_attente_validation' => ['autorise', 'en_preparation', 'cloture'],
        'autorise'              => ['suspendu', 'cloture', 'expire'],
        'suspendu'              => ['autorise', 'cloture'],
        'expire'                => ['cloture'],
        'cloture'               => [],
    ];
    tx(function () use ($id, $to, $userId, $reason, $allowed) {
        $a = authorization_get($id);
        if (!in_array($to, $allowed[$a['status']] ?? [], true)) {
            throw new BusinessRuleException('Passage de « ' . label('authorization_status', $a['status']) . ' » à « ' . label('authorization_status', $to) . ' » non autorisé.');
        }
        if ($to === 'autorise') {
            if ($a['end_date'] < today()) {
                throw new BusinessRuleException('La période autorisée est déjà échue : un renouvellement est nécessaire.');
            }
            if ($a['worker_status'] !== 'actif') {
                throw new BusinessRuleException('Le travailleur n\'est pas actif.');
            }
            $c = contractor_get((int) $a['contractor_id']);
            if ($c['contract_status'] !== 'actif' || ($c['contract_end'] && $c['contract_end'] < today())) {
                throw new BusinessRuleException('Le contrat de l\'entreprise n\'est pas actif.');
            }
            $issues = worker_qhse_issues((int) $a['worker_id'], max(today(), $a['start_date']));
            if ($issues) {
                throw new BusinessRuleException("Justificatifs QHSE à régulariser avant autorisation :\n- " . implode("\n- ", $issues));
            }
        }
        if (in_array($to, ['suspendu', 'cloture'], true) && !$reason) {
            throw new BusinessRuleException('Le motif est obligatoire.');
        }
        $upd = ['status' => $to, 'status_reason' => $reason];
        if ($to === 'autorise') {
            $upd += ['validated_by' => $userId, 'validated_at' => now()];
        }
        update('contractor_authorizations', $upd, 'id = ?', [$id]);
        audit('autorisation_' . $to, 'Prestataires', 'contractor_authorization', $id, ['status' => $a['status']], $upd);
        $link = url('contractors', ['action' => 'authorization', 'id' => $id]);
        if ($to === 'en_attente_validation') {
            notify(['permission' => 'contractors.authorize'], 'validation', 'Autorisation prestataire à valider : ' . $a['reference'],
                person_name($a) . ' – ' . $a['contractor_name'], $link);
        } else {
            notify(['users' => [$a['referent_user_id']]], 'validation', 'Autorisation ' . $a['reference'] . ' : ' . label('authorization_status', $to),
                person_name($a) . ($reason ? ' – ' . $reason : ''), $link);
        }
    });
}

/** Renouvellement : crée une nouvelle autorisation liée à l'ancienne (qui est clôturée si expirée). */
function authorization_renew(int $id, string $newEnd, int $userId, ?string $newStart = null): int
{
    $a = authorization_get($id);
    $zones = array_column(all('SELECT zone_id FROM access_permissions WHERE contractor_authorization_id = ? AND revoked_at IS NULL', [$id]), 'zone_id');
    $start = $newStart ?: max(today(), date('Y-m-d', strtotime($a['end_date'] . ' +1 day')));
    $newId = authorization_create([
        'worker_id' => $a['worker_id'], 'intervention_id' => $a['intervention_id'], 'activity' => $a['activity'],
        'start_date' => $start, 'end_date' => $newEnd, 'start_time' => $a['start_time'], 'end_time' => $a['end_time'],
        'referent_user_id' => $a['referent_user_id'], 'qhse_conditions' => $a['qhse_conditions'], 'zones' => $zones,
        'renewed_from_id' => $id,
    ], $userId);
    if ($a['status'] === 'expire') {
        authorization_transition($id, 'cloture', $userId, 'Renouvelée par ' . val('SELECT reference FROM contractor_authorizations WHERE id = ?', [$newId]));
    }
    return $newId;
}

/** Contrôle d'entrée d'un travailleur externe. Retourne [ok, motifs, autorisation]. */
function worker_entry_check(int $workerId, ?string $at = null): array
{
    $at ??= now();
    $date = substr($at, 0, 10);
    $time = substr($at, 11, 8);
    $w = worker_get($workerId);
    $reasons = [];
    if ($w['status'] !== 'actif') {
        $reasons[] = 'Travailleur ' . mb_strtolower(label('worker_status', $w['status'])) . ($w['status_reason'] ? ' (' . $w['status_reason'] . ')' : '') . '.';
    }
    if ($w['contract_status'] !== 'actif' || ($w['contract_end'] && $w['contract_end'] < $date)) {
        $reasons[] = 'Contrat de l\'entreprise ' . $w['contractor_name'] . ' non actif ou expiré.';
    }
    $auth = one("SELECT * FROM contractor_authorizations WHERE worker_id = ? AND status = 'autorise' AND start_date <= ? AND end_date >= ?
                 ORDER BY end_date DESC LIMIT 1", [$workerId, $date, $date]);
    if (!$auth) {
        $last = one('SELECT status, end_date FROM contractor_authorizations WHERE worker_id = ? ORDER BY end_date DESC LIMIT 1', [$workerId]);
        if ($last && ($last['status'] === 'expire' || $last['end_date'] < $date)) {
            $reasons[] = 'Autorisation expirée le ' . fmt_d($last['end_date']) . ' : renouvellement ou dérogation formelle requis.';
        } elseif ($last) {
            $reasons[] = 'Aucune autorisation valide pour aujourd\'hui (dernière : ' . label('authorization_status', $last['status']) . ').';
        } else {
            $reasons[] = 'Aucune autorisation d\'intervention.';
        }
    } else {
        if ($auth['start_time'] && $auth['end_time'] && ($time < $auth['start_time'] || $time > $auth['end_time'])) {
            $reasons[] = sprintf('Hors horaires autorisés (%s – %s).', substr($auth['start_time'], 0, 5), substr($auth['end_time'], 0, 5));
        }
        foreach (worker_qhse_issues($workerId, $date) as $i) {
            $reasons[] = 'QHSE : ' . $i;
        }
    }
    return [$reasons === [], $reasons, $auth];
}

/** Équipe : retrait, suspension, réactivation, remplacement d'un travailleur (10.5). */
function worker_set_status(int $workerId, string $status, int $userId, ?string $reason = null): void
{
    if (!isset(LABELS['worker_status'][$status])) {
        throw new BusinessRuleException('Statut invalide.');
    }
    if ($status !== 'actif' && !$reason) {
        throw new BusinessRuleException('Le motif est obligatoire.');
    }
    tx(function () use ($workerId, $status, $userId, $reason) {
        $w = worker_get($workerId);
        update('contractor_workers', ['status' => $status, 'status_reason' => $reason], 'id = ?', [$workerId]);
        if (in_array($status, ['suspendu', 'retire', 'inactif'], true)) {
            $target = $status === 'suspendu' ? 'suspendu' : 'cloture';
            foreach (all("SELECT id, status FROM contractor_authorizations WHERE worker_id = ? AND status IN ('autorise','en_attente_validation','en_preparation')", [$workerId]) as $a) {
                $to = ($target === 'suspendu' && $a['status'] !== 'autorise') ? 'cloture' : $target;
                update('contractor_authorizations', ['status' => $to, 'status_reason' => 'Travailleur ' . label('worker_status', $status) . ' : ' . $reason], 'id = ?', [$a['id']]);
            }
        }
        audit('statut_travailleur', 'Prestataires', 'contractor_worker', $workerId, ['status' => $w['status']], ['status' => $status, 'motif' => $reason]);
        if ($w['referent_user_id']) {
            notify(['users' => [$w['referent_user_id']]], 'info', 'Équipe ' . $w['contractor_name'] . ' : ' . person_name($w) . ' ' . mb_strtolower(label('worker_status', $status)), $reason,
                url('contractors', ['action' => 'worker', 'id' => $workerId]));
        }
    });
}
