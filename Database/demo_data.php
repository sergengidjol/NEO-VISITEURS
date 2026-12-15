<?php
declare(strict_types=1);

/**
 * Données de démonstration (php Database/install.php --demo).
 * Construites via les services métier afin de respecter toutes les règles de gestion.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$u = fn (string $username) => (int) val('SELECT id FROM users WHERE username = ?', [$username]);
$dept = fn (string $code) => (int) val('SELECT id FROM departments WHERE code = ?', [$code]);
$cat = fn (string $code) => (int) (val('SELECT id FROM visit_categories WHERE code = ?', [$code]) ?: val('SELECT MIN(id) FROM visit_categories'));
$zone = fn (string $code) => (int) val('SELECT id FROM zones WHERE code = ?', [$code]);
$badge = fn () => (int) val("SELECT id FROM badges WHERE status = 'disponible' ORDER BY id LIMIT 1");
$ep = entry_points()[0];
[$dg, $di, $chef, $agent, $qhse, $assist, $maint, $rh] = [$u('dg'), $u('di'), $u('chefsecu'), $u('agent1'), $u('qhse'), $u('assistante'), $u('maint'), $u('rh')];

/** Document PDF minimal servant de lettre officielle de démonstration. */
$demoPdf = function (string $title): string {
    $rel = 'documents/visites/demo/' . bin2hex(random_bytes(8)) . '.pdf';
    $abs = config('upload_dir') . '/' . $rel;
    @mkdir(dirname($abs), 0750, true);
    $text = str_replace(['(', ')', '\\'], '', $title);
    $stream = "BT /F1 14 Tf 60 760 Td ($text) Tj ET";
    $objs = ["<< /Type /Catalog /Pages 2 0 R >>", "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>",
        "<< /Length " . strlen($stream) . " >>\nstream\n$stream\nendstream", "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>"];
    $pdf = "%PDF-1.4\n";
    $off = [];
    foreach ($objs as $i => $o) {
        $off[] = strlen($pdf);
        $pdf .= ($i + 1) . " 0 obj\n$o\nendobj\n";
    }
    $x = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
    foreach ($off as $o) {
        $pdf .= sprintf("%010d 00000 n \n", $o);
    }
    $pdf .= "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n$x\n%%EOF";
    file_put_contents($abs, $pdf);
    return $rel;
};

$newVisit = function (array $d) use ($assist, $demoPdf): int {
    $id = visit_create($d + ['representative_email' => null, 'host_department_id' => null, 'observations' => null, 'is_urgent' => 0, 'urgency_reason' => null,
        'is_group' => ($d['announced_count'] ?? 1) > 1 ? 1 : 0], $assist);
    update('visit_requests', ['official_letter_path' => $demoPdf('Lettre officielle - ' . $d['organization'])], 'id = ?', [$id]);
    return $id;
};
$today = today();
$in = fn (int $days) => date('Y-m-d', strtotime("$days days"));

// ---------------------------------------------------------------------
// 1. Visites programmées à différents stades du circuit
// ---------------------------------------------------------------------
// a) Visite officielle autorisée aujourd'hui (délégation ministérielle, groupe)
$v1 = $newVisit(['organization' => 'Ministère de l\'Industrie', 'category_id' => $cat('AUT_GOUV'), 'representative_name' => 'M. Paul ESSOMBA',
    'representative_phone' => '+237 699 00 11 22', 'purpose' => 'Visite d\'inspection des lignes de production', 'desired_date' => $today,
    'desired_time' => '10:00:00', 'announced_count' => 5, 'host_department_id' => $dept('DG')]);
visit_submit_to_dg($v1, $assist);
visit_transmit_to_di($v1, $dg);
visit_give_opinion($v1, 'DI', 'favorable', 'Ateliers disponibles, ligne 2 à l\'arrêt pour maintenance.', $di);
visit_give_opinion($v1, 'SEC', 'favorable', '5 badges VIP préparés, escorte par le chef de poste.', $chef);
visit_give_opinion($v1, 'QHSE', 'favorable', 'Induction vidéo obligatoire avant accès aux ateliers.', $qhse, ['epi_required' => 'Casque, chaussures de sécurité, gilet haute visibilité', 'induction_instructions' => 'Vidéo d\'induction (8 min) en salle d\'accueil']);
visit_decide($v1, 'autorisation', ['authorized_count' => 5, 'prestations' => ['accueil_protocolaire', 'salle', 'rafraichissements', 'couverture_audiovisuelle', 'presentation'],
    'zones' => [$zone('ADM'), $zone('PROD')], 'special_instructions' => 'Accueil par le Directeur Général.', 'comment' => 'Visite autorisée.'], $dg);
foreach ([['ESSOMBA Paul', 'Chef de délégation', 1], ['NGO BIYONG Marie', 'Inspectrice', 0], ['TCHOUA Jean', 'Ingénieur', 0], ['ABENA Claire', 'Chargée d\'études', 0], ['MBARGA Luc', 'Chauffeur', 0]] as [$n, $f, $l]) {
    insert('visit_participants', ['visit_request_id' => $v1, 'full_name' => $n, 'function_title' => $f, 'is_leader' => $l]);
}

// b) En instruction : avis DI rendu, attente Sécurité
$v2 = $newVisit(['organization' => 'Université de Douala – ENSPD', 'category_id' => $cat('UNIV'), 'representative_name' => 'Dr. Aline FOTSO',
    'representative_phone' => '+237 677 45 12 90', 'purpose' => 'Visite pédagogique des étudiants de 4e année', 'desired_date' => $in(6),
    'desired_time' => '09:00:00', 'announced_count' => 25, 'host_department_id' => $dept('RH')]);
visit_submit_to_dg($v2, $assist);
visit_transmit_to_di($v2, $dg);
visit_give_opinion($v2, 'DI', 'favorable', 'Circuit visiteurs possible le matin.', $di);

// c) Soumise à la DG (à transmettre)
$v3 = $newVisit(['organization' => 'Banque Atlantique', 'category_id' => $cat('PART_COMM'), 'representative_name' => 'Mme Sandrine KOUAM',
    'representative_phone' => '+237 655 78 90 12', 'purpose' => 'Réunion de partenariat financier', 'desired_date' => $in(3),
    'desired_time' => '14:30:00', 'announced_count' => 2, 'host_department_id' => $dept('FIN')]);
visit_submit_to_dg($v3, $assist);

// d) Brouillon
$newVisit(['organization' => 'Société Générale de Surveillance', 'category_id' => $cat('ORG'), 'representative_name' => 'M. Eric NANA',
    'representative_phone' => '+237 690 11 22 33', 'purpose' => 'Audit de certification ISO 9001', 'desired_date' => $in(14),
    'desired_time' => '08:30:00', 'announced_count' => 3, 'host_department_id' => $dept('QHSE')]);

// e) Refusée (avis sécurité défavorable puis refus DG)
$v5 = $newVisit(['organization' => 'Journal Le Quotidien', 'category_id' => $cat('ORDINAIRE'), 'representative_name' => 'M. Hervé ONANA',
    'representative_phone' => '+237 670 00 00 01', 'purpose' => 'Reportage sur le site de production', 'desired_date' => $in(2),
    'desired_time' => '11:00:00', 'announced_count' => 3, 'host_department_id' => $dept('COM')]);
visit_submit_to_dg($v5, $assist);
visit_transmit_to_di($v5, $dg);
visit_give_opinion($v5, 'DI', 'favorable', 'Pas d\'objection technique.', $di);
visit_give_opinion($v5, 'SEC', 'defavorable', 'Période d\'arrêt technique : prises de vues des installations sensibles impossibles.', $chef);
visit_give_opinion($v5, 'QHSE', 'favorable', 'RAS', $qhse);
visit_decide($v5, 'refus', ['comment' => 'Visite à reprogrammer après l\'arrêt technique.'], $dg);

// ---------------------------------------------------------------------
// 2. Prestataires, travailleurs, justificatifs QHSE et autorisations
// ---------------------------------------------------------------------
$contractors = [
    ['SOGEMI Maintenance', 'Maintenance électrique et mécanique', $in(180), [['KAMGA', 'Bertrand', 'Électricien'], ['NJOYA', 'Ibrahim', 'Mécanicien'], ['ETOA', 'Samuel', 'Chef d\'équipe']]],
    ['CleanPro Services', 'Nettoyage industriel', $in(90), [['MVONDO', 'Agnès', 'Agent d\'entretien'], ['BELLA', 'Rose', 'Agent d\'entretien']]],
    ['Securis BTP', 'Travaux de génie civil', $in(25), [['FOUDA', 'Didier', 'Maçon'], ['NKOULOU', 'Patrice', 'Conducteur d\'engins']]],
];
$workers = [];
foreach ($contractors as $i => [$name, $nature, $end, $team]) {
    $cid = insert('contractors', ['name' => $name, 'services_nature' => $nature, 'phone' => '+237 233 40 ' . (10 + $i) . ' 00', 'manager_name' => $team[2][0] ?? $team[0][0],
        'referent_user_id' => $maint, 'contract_reference' => 'CT-2026-0' . ($i + 1), 'contract_start' => $in(-200), 'contract_end' => $end, 'created_by' => $chef]);
    insert('contractor_referents', ['contractor_id' => $cid, 'user_id' => $maint, 'start_at' => now(), 'assigned_by' => $chef, 'reason' => 'Affectation initiale']);
    $iid = insert('contractor_interventions', ['reference' => next_reference('INT'), 'contractor_id' => $cid, 'title' => $nature . ' – campagne 2026',
        'referent_user_id' => $maint, 'start_date' => $in(-30), 'end_date' => min($end, $in(60)), 'status' => 'en_cours', 'created_by' => $chef]);
    foreach ($team as $j => [$ln, $fn, $fct]) {
        $wid = insert('contractor_workers', ['contractor_id' => $cid, 'last_name' => $ln, 'first_name' => $fn, 'function_title' => $fct, 'id_type' => 'cni',
            'id_number' => sprintf('1%08d', ($i + 1) * 1000 + $j), 'phone' => '+237 6' . random_int(50000000, 99999999), 'referent_user_id' => $maint,
            'intervention_start' => $in(-30), 'intervention_end' => min($end, $in(60)), 'created_by' => $chef]);
        // Formation sécurité : la dernière personne de Securis BTP a une formation expirée (scénario d'expiration)
        $expired = $i === 2 && $j === 1;
        insert('qhse_records', ['record_type' => 'formation_securite', 'worker_id' => $wid, 'label' => 'Formation sécurité site NEO', 'issued_on' => $in(-300),
            'valid_until' => $expired ? $in(-3) : $in(200), 'is_mandatory' => 1, 'status' => $expired ? 'expire' : 'valide', 'verified_by' => $qhse, 'verified_at' => now(), 'created_by' => $qhse]);
        $aid = authorization_create(['worker_id' => $wid, 'intervention_id' => $iid, 'activity' => $nature, 'start_date' => $in(-10),
            'end_date' => min($end, $i === 1 && $j === 0 ? $in(4) : $in(45)), 'start_time' => $i === 1 ? '07:00:00' : null, 'end_time' => $i === 1 ? '18:00:00' : null, 'referent_user_id' => $maint,
            'zones' => $i === 0 ? [$zone('PROD'), $zone('TECH')] : [$zone('PROD')], 'qhse_conditions' => 'Port des EPI obligatoire'], $maint);
        if (!$expired) {
            authorization_transition($aid, 'en_attente_validation', $maint);
            authorization_transition($aid, 'autorise', $di);
        }
        $workers[] = $wid;
    }
}

// ---------------------------------------------------------------------
// 3. Mouvements du jour : entrées de prestataires, véhicules, visiteurs
// ---------------------------------------------------------------------
foreach ([$workers[0], $workers[1], $workers[2], $workers[5]] as $k => $wid) {
    $mid = register_entry(['person_type' => 'travailleur', 'worker_id' => $wid, 'entry_point' => $ep, 'badge_id' => $badge()], $agent);
    if ($k === 3) {
        register_exit($mid, ['badge_return' => 'bon', 'exit_point' => $ep], $agent);
    }
}
// Véhicule de livraison + livraison annoncée
$vm = vehicle_entry(['plate' => 'LT 452 AB', 'vehicle_type' => 'Camion', 'category' => 'poids_lourd', 'company' => 'TransCam SARL',
    'driver_name' => 'ATANGANA Joseph', 'driver_phone' => '+237 699 87 65 43', 'motif' => 'livraison', 'department_id' => $dept('LOG'), 'entry_point' => entry_points()[1] ?? $ep], $agent);
insert('deliveries', ['reference' => next_reference('LIV'), 'supplier' => 'CIMENCAM', 'driver_name' => 'ATANGANA Joseph', 'vehicle_plate' => 'LT452AB',
    'vehicle_movement_id' => $vm, 'delivery_type' => 'livraison', 'goods_nature' => 'Ciment CPJ 42.5 – 200 sacs', 'delivery_note_number' => 'BL-88412',
    'department_id' => $dept('LOG'), 'announced_at' => now(), 'announced_quantity' => '200 sacs', 'status' => 'en_attente_verification', 'registered_by' => $agent]);

// Visite spontanée acceptée puis entrée
$vis = visitor_save(['last_name' => 'Nguema', 'first_name' => 'Alice', 'organization' => 'Cabinet Conseil RH', 'phone' => '+237 677 11 22 33',
    'id_type' => 'cni', 'id_number' => '112233445'], $agent);
$sv = spontaneous_create($vis, ['motif' => 'rencontre_responsable', 'department_id' => $dept('RH'), 'person_sought' => 'Responsable RH'], $agent);
spontaneous_decide($sv, true, 'Je la reçois dans mon bureau.', $rh);
register_entry(['person_type' => 'visiteur', 'visitor_id' => $vis, 'spontaneous_visit_id' => $sv, 'entry_point' => $ep, 'badge_id' => $badge()], $agent);

// Visite spontanée en attente (dépôt de courrier)
$vis2 = visitor_save(['last_name' => 'Tabi', 'first_name' => 'Roger', 'organization' => 'Mairie de Douala 3e', 'id_type' => 'cni', 'id_number' => '998877665'], $agent);
spontaneous_create($vis2, ['motif' => 'depot_courrier', 'department_id' => $dept('AD'),
    'mail' => ['nature' => 'Courrier officiel', 'recipient' => 'Direction Générale', 'subject' => 'Invitation cérémonie', 'attachments_count' => 1, 'deposit_confirmed' => 1]], $agent);

// Visite spontanée refusée
$vis3 = visitor_save(['last_name' => 'Kemadjou', 'first_name' => 'Franck', 'organization' => 'Indépendant', 'id_type' => 'passeport', 'id_number' => 'P0456789'], $agent);
$sv3 = spontaneous_create($vis3, ['motif' => 'visite_commerciale', 'department_id' => $dept('ACH')], $agent);
spontaneous_decide($sv3, false, 'Pas de rendez-vous : merci de prendre contact par écrit.', $u('admin'));

// Membre de la délégation officielle entré
$lead = visitor_save(['last_name' => 'Essomba', 'first_name' => 'Paul', 'organization' => 'Ministère de l\'Industrie', 'id_type' => 'cni', 'id_number' => '100200300'], $agent);
$pid = (int) val('SELECT id FROM visit_participants WHERE visit_request_id = ? AND is_leader = 1', [$v1]);
register_entry(['person_type' => 'visiteur', 'visitor_id' => $lead, 'visit_request_id' => $v1, 'participant_id' => $pid, 'entry_point' => $ep, 'badge_id' => $badge()], $agent);

// ---------------------------------------------------------------------
// 4. Incident et refus d'accès
// ---------------------------------------------------------------------
$fouda = (int) val("SELECT id FROM contractor_workers WHERE last_name = 'NKOULOU'");
record_refusal(['worker_id' => $fouda, 'full_name' => 'NKOULOU Patrice', 'reason' => 'Formation sécurité expirée – renouvellement requis', 'context' => 'Contrôle à l\'entrée'], $agent);
incident_create(['incident_type' => 'acces_non_autorise', 'occurred_at' => date('Y-m-d H:i:s', strtotime('-2 hours')), 'location' => 'Portail logistique',
    'worker_id' => $fouda, 'person_name' => 'NKOULOU Patrice', 'nature' => 'Tentative d\'entrée avec autorisation non valide',
    'description' => 'Le travailleur s\'est présenté au portail logistique alors que sa formation sécurité est expirée. Accès refusé, référent informé.',
    'severity' => 'moyenne', 'responsible_informed' => 'Responsable maintenance', 'measures_taken' => 'Accès refusé, référent prévenu.'], $agent);

alerts_refresh(true);
