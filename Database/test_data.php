<?php
declare(strict_types=1);

/**
 * Jeu de données de TEST (à ne pas utiliser en production).
 *
 *   php Database/test_data.php            ajoute les données de test à la base configurée dans .env
 *   php Database/test_data.php --force    les ajoute même si elles semblent déjà présentes
 *
 * Contenu :
 *  - 30 visiteurs avec photo, reçus dans les différents services (visites spontanées du jour
 *    et des 12 derniers jours : présents, en attente, refusés, dépôts de courrier, sortis) ;
 *  - 6 prestataires (POSEÏDON, REINE MULTI SERVICES, ECLYPSE, BULLER, TOUTHON, YOGA) avec
 *    travailleurs, formations QHSE, autorisations et entrées du jour ;
 *  - 5 groupes / délégations (visites programmées) à différents stades, dont un groupe sur site ;
 *  - 4 visiteurs pré-enregistrés (QR code) : 2 attendus aujourd'hui, 1 demain, 1 audit sur 3 jours.
 *
 * Tout passe par les services métier (références, avis, badges, notifications, journal d'audit) ;
 * les visites passées sont ensuite antidatées. L'ensemble est enregistré en une seule transaction :
 * en cas d'erreur, rien n'est ajouté.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require dirname(__DIR__) . '/Includes/bootstrap.php';

$force = in_array('--force', $argv, true);
if (!$force && val("SELECT id FROM contractors WHERE name = 'POSEÏDON' LIMIT 1")) {
    fwrite(STDERR, "Les données de test semblent déjà présentes (prestataire POSEÏDON trouvé).\nRelancez avec --force pour en ajouter une nouvelle série.\n");
    exit(1);
}

$admin = (int) val("SELECT id FROM users WHERE username = 'superadmin'");
$u = fn (string $username) => (int) (val('SELECT id FROM users WHERE username = ?', [$username]) ?: $admin);
$dept = fn (string $code) => (int) val('SELECT id FROM departments WHERE code = ?', [$code]);
$cat = fn (string $code) => (int) (val('SELECT id FROM visit_categories WHERE code = ?', [$code]) ?: val('SELECT MIN(id) FROM visit_categories'));
$zone = fn (string $code) => (int) val('SELECT id FROM zones WHERE code = ?', [$code]);
[$dg, $di, $chef, $agent, $qhse, $assist, $maint, $rh] = [$u('dg'), $u('di'), $u('chefsecu'), $u('agent1'), $u('qhse'), $u('assistante'), $u('maint'), $u('rh')];
$ep = entry_points()[0];
$in = fn (int $days) => date('Y-m-d', strtotime("$days days"));

/** Badge libre (catégories préférées d'abord) ; null si le stock est épuisé. */
$badge = function (array $cats = ['visiteur', 'temporaire', 'vip']): ?int {
    $list = "'" . implode("','", $cats) . "'";
    $id = val("SELECT id FROM badges WHERE status = 'disponible' ORDER BY category IN ($list) DESC, FIELD(category, $list), number LIMIT 1");
    return $id ? (int) $id : null;
};

/** Décideur d'une visite spontanée : un responsable du service, sinon la DG. */
$decider = function (int $deptId) use ($dg): int {
    foreach (all('SELECT id FROM users WHERE department_id = ? AND is_active = 1', [$deptId]) as $r) {
        if (user_can((int) $r['id'], 'spontaneous.decide')) {
            return (int) $r['id'];
        }
    }
    return $dg;
};

/** Photo d'identité fictive (silhouette + initiales), si l'extension GD est disponible. */
$photo = function (string $type, int $id, string $initials, int $seed) use ($agent): void {
    if (!function_exists('imagecreatetruecolor')) {
        return;
    }
    $palette = [[52, 101, 164], [78, 154, 6], [196, 160, 0], [117, 80, 123], [204, 0, 0], [6, 152, 154], [206, 92, 0], [85, 87, 83]];
    [$r, $g, $b] = $palette[$seed % count($palette)];
    $im = imagecreatetruecolor(240, 300);
    imagefill($im, 0, 0, imagecolorallocate($im, $r, $g, $b));
    $skin = imagecolorallocate($im, 235, 210, 185);
    imagefilledellipse($im, 120, 115, 110, 130, $skin);
    imagefilledellipse($im, 120, 300, 220, 170, imagecolorallocate($im, 40, 40, 40));
    imagestring($im, 5, 120 - strlen($initials) * 5, 108, $initials, imagecolorallocate($im, 60, 60, 60));
    ob_start();
    imagejpeg($im, null, 85);
    $bin = (string) ob_get_clean();
    identification_save_photo($type, $id, 'data:image/jpeg;base64,' . base64_encode($bin), $agent);
};

/** Lettre officielle PDF minimale (exigée avant transmission à la DG). */
$letter = function (string $title): string {
    $rel = 'documents/visites/test/' . bin2hex(random_bytes(8)) . '.pdf';
    $abs = config('upload_dir') . '/' . $rel;
    @mkdir(dirname($abs), 0750, true);
    $text = str_replace(['(', ')', '\\'], '', iconv('UTF-8', 'ASCII//TRANSLIT', $title) ?: $title);
    $stream = "BT /F1 14 Tf 60 760 Td ($text) Tj ET";
    $objs = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
        '<< /Length ' . strlen($stream) . " >>\nstream\n$stream\nendstream", '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>'];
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

/** Antidate un mouvement (entrée, sortie, badge) au jour $date. */
$backdateMovement = function (int $mid, string $date, string $entryTime, int $minutes): void {
    $entry = "$date $entryTime";
    $exit = date('Y-m-d H:i:s', strtotime($entry) + $minutes * 60);
    q('UPDATE visitor_movements SET entry_at = ?, exit_at = IF(exit_at IS NULL, NULL, ?) WHERE id = ?', [$entry, $exit, $mid]);
    q('UPDATE badge_assignments SET assigned_at = ?, returned_at = IF(returned_at IS NULL, NULL, ?) WHERE movement_id = ?', [$entry, $exit, $mid]);
};

/** Entrée via le service métier ; null si impossible (plus de badge, personne déjà présente…). */
$enter = function (array $d, array $cats = ['visiteur', 'temporaire', 'vip']) use ($agent, $ep, $badge): ?int {
    $b = $badge($cats);
    if (!$b) {
        return null;
    }
    try {
        return register_entry($d + ['entry_point' => $ep, 'badge_id' => $b], $agent);
    } catch (BusinessRuleException) {
        return null;
    }
};

$stats = ['visiteurs' => 0, 'visites spontanées' => 0, 'prestataires' => 0, 'travailleurs' => 0, 'groupes' => 0, 'participants' => 0, 'entrées' => 0];

tx(function () use (&$stats, $u, $dept, $cat, $zone, $dg, $di, $chef, $agent, $qhse, $assist, $maint, $rh, $ep, $in, $badge, $decider, $photo, $letter, $backdateMovement, $enter) {

    // =================================================================
    // 1. Trente visiteurs reçus dans les différents services
    // =================================================================
    $people = [
        ['WAKAM', 'Alfred', 'Nzip Industry'], ['NGOUABÉ', 'Océanne', 'Particulier'], ['FOTSO', 'Hervé', 'Cabinet Fotso & Associés'],
        ['MBALLA', 'Christelle', 'Orange Cameroun'], ['NJOYA', 'Abdou', 'Transports Njoya'], ['EKOTTO', 'Sandrine', 'Banque Atlantique'],
        ['TAMBA', 'Joël', 'Particulier'], ['ATANGANA', 'Brigitte', 'Mairie de Douala 5e'], ['KAMDEM', 'Rodrigue', 'Kamdem Informatique'],
        ['NDZANA', 'Pauline', 'Université de Douala'], ['BELINGA', 'Serge', 'Particulier'], ['MOUAFO', 'Estelle', 'Société Générale Cameroun'],
        ['NANA', 'Boris', 'Cimencam'], ['ONDOUA', 'Mireille', 'MTN Cameroon'], ['TCHAMBA', 'Yannick', 'Groupe Tchamba'],
        ['ESSOMBA', 'Linda', 'Particulier'], ['FOUDA', 'Arnaud', 'Fouda Logistique'], ['NGO MBOCK', 'Rachel', 'ONG Espoir Plus'],
        ['YOUMBI', 'Patrick', 'Délégation régionale du Commerce'], ['ABEGA', 'Nadège', 'Particulier'], ['TCHOUPO', 'Fabrice', 'Tchoupo Électricité'],
        ['MENGUE', 'Carine', 'Express Union'], ['DJOMO', 'Stéphane', 'Particulier'], ['EBOGO', 'Marlyse', 'Lycée de Bonabéri'],
        ['NKOA', 'Thierry', 'Total Énergies Marketing'], ['MBARGA', 'Josiane', 'Particulier'], ['KENFACK', 'Alain', 'Kenfack Imports'],
        ['BIYA', 'Ornella', 'Agence Com\'Plus'], ['NOAH', 'Guy', 'CNPS'], ['ZANGA', 'Félicité', 'Particulier'],
    ];
    $services = ['RH', 'FIN', 'COMPTA', 'ACH', 'LOG', 'PROD', 'MAINT', 'COMM', 'DG', 'AD', 'COM', 'QHSE', 'DI', 'SEC', 'DSI'];
    $motifs = [
        'RH' => ['demande_emploi', 'Responsable RH'], 'FIN' => ['rencontre_responsable', 'Directeur financier'], 'COMPTA' => ['depot_facture', 'Service comptabilité'],
        'ACH' => ['visite_commerciale', 'Responsable achats'], 'LOG' => ['rencontre_professionnelle', 'Chef magasin'], 'PROD' => ['intervention_technique', 'Chef de production'],
        'MAINT' => ['intervention_technique', 'Chef maintenance'], 'COMM' => ['visite_commerciale', 'Directeur commercial'], 'DG' => ['rencontre_responsable', 'Directeur Général'],
        'AD' => ['depot_courrier', 'Assistante de Direction'], 'COM' => ['demande_sponsoring', 'Chargé de communication'], 'QHSE' => ['rencontre_professionnelle', 'Responsable QHSE'],
        'DI' => ['rencontre_responsable', 'Directeur industriel'], 'SEC' => ['suivi_courrier', 'Chef sécurité'], 'DSI' => ['intervention_technique', 'Responsable informatique'],
    ];
    $times = ['08:10:00', '08:45:00', '09:20:00', '10:05:00', '10:40:00', '11:15:00', '13:30:00', '14:10:00', '14:55:00', '15:35:00'];

    foreach ($people as $i => [$ln, $fn, $org]) {
        $vid = visitor_save(['last_name' => $ln, 'first_name' => $fn, 'organization' => $org,
            'phone' => sprintf('+237 6%02d %02d %02d %02d', 50 + $i, ($i * 7) % 100, ($i * 13) % 100, ($i * 29) % 100),
            'email' => $org === 'Particulier' ? null : strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $fn)) . '.' . strtolower(preg_replace('/[^a-z]/i', '', iconv('UTF-8', 'ASCII//TRANSLIT', $ln))) . '@example.cm',
            'id_type' => $i % 7 === 3 ? 'PASSEPORT' : 'CNI', 'id_number' => $i % 7 === 3 ? sprintf('P%07d', 4500000 + $i) : sprintf('1%08d', 20260000 + $i * 37),
            'category_id' => $cat($org === 'Particulier' ? 'ORDINAIRE' : 'PART_COMM')], $agent);
        $photo('visitor', $vid, mb_substr($fn, 0, 1) . mb_substr($ln, 0, 1), $i);
        $stats['visiteurs']++;

        $code = $services[$i % count($services)];
        $deptId = $dept($code);
        [$motif, $sought] = $motifs[$code];
        $mail = in_array($motif, ['depot_courrier', 'suivi_courrier', 'depot_facture'], true)
            ? ['nature' => $motif === 'depot_facture' ? 'Facture' : 'Courrier officiel', 'recipient' => $sought, 'subject' => 'Dossier ' . $org, 'attachments_count' => 1, 'deposit_confirmed' => 1]
            : null;

        // Scénario selon le rang : 0-5 présents aujourd'hui, 6-9 en attente, 10-11 refusés, 12-13 courrier, 14-29 visites passées
        $sv = spontaneous_create($vid, ['motif' => $motif, 'department_id' => $deptId, 'person_sought' => $sought, 'mail' => $mail,
            'transport_mode' => $i % 5 === 0 ? 'transport_public' : 'pieton'], $agent);
        $stats['visites spontanées']++;
        $who = $decider($deptId);

        if ($i <= 5) {                                   // accepté et présent sur le site
            spontaneous_decide($sv, true, 'Je le reçois à mon bureau.', $who);
            if ($enter(['person_type' => 'visiteur', 'visitor_id' => $vid, 'spontaneous_visit_id' => $sv])) {
                $stats['entrées']++;
            }
            update('spontaneous_visits', ['arrival_at' => max(today() . ' 00:00:01', date('Y-m-d H:i:s', strtotime('-' . (40 + $i * 25) . ' minutes')))], 'id = ?', [$sv]);
        } elseif ($i <= 9) {                             // en attente de la réponse du service
            update('spontaneous_visits', ['arrival_at' => date('Y-m-d H:i:s', strtotime('-' . (10 + $i * 4) . ' minutes'))], 'id = ?', [$sv]);
        } elseif ($i <= 11) {                            // refusé par le service
            spontaneous_decide($sv, false, 'Pas de rendez-vous : merci de prendre contact par écrit.', $who);
        } elseif ($i <= 13) {                            // dépôt de courrier sans accès
            spontaneous_close_without_access($sv, $agent, 'Courrier remis à l\'accueil.');
        } else {                                         // visite d'un jour précédent : accepté, entré, sorti
            $daysAgo = 1 + ($i - 14) % 12;
            $date = $in(-$daysAgo);
            $time = $times[$i % count($times)];                                  // heure d'arrivée
            if ($i >= 27) {                              // quelques refus anciens
                spontaneous_decide($sv, false, 'Responsable absent ce jour-là.', $who);
                q('UPDATE access_refusals SET refused_at = ? WHERE context = ?', ["$date $time", 'Visite spontanée ' . val('SELECT reference FROM spontaneous_visits WHERE id = ?', [$sv])]);
            } else {
                spontaneous_decide($sv, true, 'Visite acceptée.', $who);
                if ($mid = $enter(['person_type' => 'visiteur', 'visitor_id' => $vid, 'spontaneous_visit_id' => $sv])) {
                    register_exit($mid, ['badge_return' => 'bon', 'exit_point' => $ep], $agent);
                    update('spontaneous_visits', ['status' => 'terminee'], 'id = ?', [$sv]);
                    $backdateMovement($mid, $date, date('H:i:s', strtotime($time) + 900), 45 + ($i * 17) % 150);
                    $stats['entrées']++;
                }
            }
            q('UPDATE spontaneous_visits SET arrival_at = ?, host_decision_at = ? WHERE id = ?', ["$date $time", date('Y-m-d H:i:s', strtotime("$date $time") + 600), $sv]);
            // Visiteurs réguliers : une deuxième visite plus ancienne, dans un autre service
            if ($i <= 17) {
                $code2 = $services[($i + 5) % count($services)];
                $sv2 = spontaneous_create($vid, ['motif' => 'rencontre_professionnelle', 'department_id' => $dept($code2), 'person_sought' => $motifs[$code2][1]], $agent);
                spontaneous_decide($sv2, true, 'Visite acceptée.', $decider($dept($code2)));
                $date2 = $in(-($daysAgo + 14));
                if ($mid2 = $enter(['person_type' => 'visiteur', 'visitor_id' => $vid, 'spontaneous_visit_id' => $sv2])) {
                    register_exit($mid2, ['badge_return' => 'bon', 'exit_point' => $ep], $agent);
                    update('spontaneous_visits', ['status' => 'terminee'], 'id = ?', [$sv2]);
                    $backdateMovement($mid2, $date2, '09:45:00', 90);
                    $stats['entrées']++;
                }
                q('UPDATE spontaneous_visits SET arrival_at = ?, host_decision_at = ? WHERE id = ?', ["$date2 09:30:00", "$date2 09:40:00", $sv2]);
                $stats['visites spontanées']++;
            }
        }
    }

    // =================================================================
    // 2. Prestataires
    // =================================================================
    $contractors = [
        ['POSEÏDON', 'Plomberie et traitement des eaux', $maint, $in(240), 'Akwa, Douala', [['EBANDA', 'Martin', 'Chef plombier'], ['MOUKOKO', 'Gaston', 'Plombier'], ['DIKOUME', 'Eric', 'Technicien traitement des eaux']]],
        ['REINE MULTI SERVICES', 'Nettoyage, entretien et espaces verts', $u('admin'), $in(150), 'Bonapriso, Douala', [['NGONO', 'Reine', 'Gérante – chef d\'équipe'], ['MBIDA', 'Claudine', 'Agent d\'entretien'], ['OWONA', 'Sylvie', 'Agent d\'entretien'], ['ESSAMA', 'Jules', 'Jardinier']]],
        ['ECLYPSE', 'Électricité industrielle et éclairage', $maint, $in(20), 'Bonabéri, Douala', [['TCHINDA', 'Gervais', 'Électricien'], ['KOUAM', 'Ludovic', 'Électricien'], ['NGANDO', 'Paul', 'Chef de chantier']]],
        ['BULLER', 'Manutention et levage', $u('admin'), $in(120), 'Zone portuaire, Douala', [['BEKOLO', 'Simon', 'Cariste'], ['ANDJONGO', 'Félix', 'Grutier'], ['ELOUNDOU', 'Victor', 'Manutentionnaire']]],
        ['TOUTHON', 'Bâtiment et génie civil', $maint, $in(200), 'Ndokoti, Douala', [['TOUTHON', 'Bernard', 'Conducteur de travaux'], ['MENDO', 'Cyrille', 'Maçon'], ['ABOUEM', 'Lucien', 'Ferrailleur'], ['NTEP', 'Daniel', 'Manœuvre']]],
        ['YOGA', 'Restauration et cantine du personnel', $rh, $in(300), 'Deïdo, Douala', [['YOGA', 'Henriette', 'Responsable cantine'], ['NDOUMBE', 'Esther', 'Cuisinière'], ['EWANE', 'Michel', 'Aide-cuisinier']]],
    ];
    $zonesFor = ['POSEÏDON' => ['PROD', 'TECH'], 'REINE MULTI SERVICES' => ['ADM', 'PROD'], 'ECLYPSE' => ['PROD', 'TECH'], 'BULLER' => ['LOGI', 'STOCK'], 'TOUTHON' => ['PROD'], 'YOGA' => ['ADM']];
    $onSite = [];
    foreach ($contractors as $i => [$name, $nature, $referent, $end, $address, $team]) {
        $cid = insert('contractors', ['name' => $name, 'services_nature' => $nature, 'address' => $address, 'phone' => '+237 233 42 ' . (20 + $i) . ' 00',
            'email' => 'contact@' . strtolower(preg_replace('/[^a-z]/i', '', iconv('UTF-8', 'ASCII//TRANSLIT', $name))) . '.cm',
            'manager_name' => $team[0][0] . ' ' . $team[0][1], 'referent_user_id' => $referent, 'contract_reference' => sprintf('CT-TEST-%03d', $i + 1),
            'contract_start' => $in(-180), 'contract_end' => $end, 'created_by' => $chef]);
        insert('contractor_referents', ['contractor_id' => $cid, 'user_id' => $referent, 'start_at' => now(), 'assigned_by' => $chef, 'reason' => 'Affectation initiale']);
        $iid = insert('contractor_interventions', ['reference' => next_reference('INT'), 'contractor_id' => $cid, 'title' => $nature . ' – contrat annuel',
            'referent_user_id' => $referent, 'start_date' => $in(-30), 'end_date' => min($end, $in(90)), 'status' => 'en_cours', 'created_by' => $chef]);
        $stats['prestataires']++;
        $zones = array_values(array_filter(array_map($zone, $zonesFor[$name])));
        foreach ($team as $j => [$ln, $fn, $fct]) {
            $wid = insert('contractor_workers', ['contractor_id' => $cid, 'last_name' => $ln, 'first_name' => $fn, 'function_title' => $fct, 'id_type' => 'CNI',
                'id_number' => sprintf('2%08d', 30260000 + $i * 100 + $j), 'phone' => sprintf('+237 69%d %02d %02d %02d', $i, $j * 11, 40 + $j, 10 + $i * 3),
                'referent_user_id' => $referent, 'intervention_start' => $in(-30), 'intervention_end' => min($end, $in(90)), 'created_by' => $chef]);
            $photo('worker', $wid, mb_substr($fn, 0, 1) . mb_substr($ln, 0, 1), $i * 4 + $j);
            $stats['travailleurs']++;
            // TOUTHON : le manœuvre a une formation sécurité expirée (doit être refusé à l'entrée)
            $expired = $name === 'TOUTHON' && $j === 3;
            insert('qhse_records', ['record_type' => 'formation_securite', 'worker_id' => $wid, 'label' => 'Formation sécurité site NEO', 'issued_on' => $in(-330),
                'valid_until' => $expired ? $in(-5) : $in(35 + $j * 60), 'is_mandatory' => 1, 'status' => $expired ? 'expire' : 'valide',
                'verified_by' => $qhse, 'verified_at' => now(), 'created_by' => $qhse]);
            if ($name === 'ECLYPSE') {
                insert('qhse_records', ['record_type' => 'habilitation', 'worker_id' => $wid, 'label' => 'Habilitation électrique B2V-BR', 'issued_on' => $in(-200),
                    'valid_until' => $in(160), 'is_mandatory' => 1, 'status' => 'valide', 'verified_by' => $qhse, 'verified_at' => now(), 'created_by' => $qhse]);
            }
            $aid = authorization_create(['worker_id' => $wid, 'intervention_id' => $iid, 'activity' => $nature, 'start_date' => $in(-10),
                'end_date' => min($end, $in(60)), 'start_time' => $name === 'YOGA' ? '06:00:00' : null, 'end_time' => $name === 'YOGA' ? '16:00:00' : null,
                'referent_user_id' => $referent, 'zones' => $zones, 'qhse_conditions' => 'Port des EPI obligatoire'], $referent);
            if ($expired) {
                continue;                                // reste en brouillon : non autorisé
            }
            if ($name === 'BULLER' && $j === 2) {
                authorization_transition($aid, 'en_attente_validation', $referent); // en attente de validation
                continue;
            }
            authorization_transition($aid, 'en_attente_validation', $referent);
            authorization_transition($aid, 'autorise', $di);
            if ($j === 0) {                              // le premier de chaque équipe est sur site aujourd'hui
                $onSite[] = $wid;
            }
        }
    }
    // Entrées du jour des prestataires ; un travailleur est déjà ressorti
    foreach ($onSite as $k => $wid) {
        if ($mid = $enter(['person_type' => 'travailleur', 'worker_id' => $wid], ['prestataire', 'temporaire'])) {
            $stats['entrées']++;
            if ($k === 0) {
                register_exit($mid, ['badge_return' => 'bon', 'exit_point' => $ep], $agent);
            }
        }
    }
    $nt = (int) val("SELECT w.id FROM contractor_workers w JOIN contractors c ON c.id = w.contractor_id WHERE c.name = 'TOUTHON' AND w.last_name = 'NTEP' ORDER BY w.id DESC LIMIT 1");
    record_refusal(['worker_id' => $nt, 'full_name' => 'NTEP Daniel', 'reason' => 'Formation sécurité expirée – renouvellement requis', 'context' => 'Contrôle à l\'entrée'], $agent);

    // =================================================================
    // 3. Groupes et délégations (visites programmées)
    // =================================================================
    $newVisit = function (array $d) use ($assist, $letter): int {
        $id = visit_create($d + ['representative_email' => null, 'observations' => null, 'is_urgent' => 0, 'urgency_reason' => null, 'is_group' => 1], $assist);
        update('visit_requests', ['official_letter_path' => $letter('Lettre officielle - ' . $d['organization'])], 'id = ?', [$id]);
        return $id;
    };
    $authorize = function (int $id, int $count, array $zones, string $epi) use ($dg, $di, $chef, $qhse, $assist): void {
        visit_submit_to_dg($id, $assist);
        visit_transmit_to_di($id, $dg);
        visit_give_opinion($id, 'DI', 'favorable', 'Circuit de visite disponible.', $di);
        visit_give_opinion($id, 'SEC', 'favorable', 'Badges et escorte prévus.', $chef);
        visit_give_opinion($id, 'QHSE', 'favorable', 'Induction sécurité avant la visite.', $qhse, ['epi_required' => $epi, 'induction_instructions' => 'Vidéo d\'induction en salle d\'accueil']);
        visit_decide($id, 'autorisation', ['authorized_count' => $count, 'prestations' => ['accueil_protocolaire', 'salle', 'rafraichissements'],
            'zones' => $zones, 'comment' => 'Visite de groupe autorisée.'], $dg);
    };
    $addParticipants = function (int $id, array $names) use (&$stats): array {
        $ids = [];
        foreach ($names as $k => [$n, $f]) {
            $ids[] = insert('visit_participants', ['visit_request_id' => $id, 'full_name' => $n, 'function_title' => $f,
                'phone' => sprintf('+237 67%d %02d %02d %02d', $k % 10, $id % 100, 10 + $k, 20 + $k), 'id_number' => sprintf('1%08d', 50000000 + $id * 100 + $k), 'is_leader' => $k === 0 ? 1 : 0]);
            $stats['participants']++;
        }
        return $ids;
    };
    $groupEntry = function (int $vrId, array $participantIds) use ($agent, $enter, &$stats): array {
        $mids = [];
        foreach ($participantIds as $pid) {
            $p = one('SELECT * FROM visit_participants WHERE id = ?', [$pid]);
            $parts = preg_split('/\s+/', trim($p['full_name']), 2);
            $vr = one('SELECT organization, category_id FROM visit_requests WHERE id = ?', [$vrId]);
            $vid = visitor_save(['last_name' => $parts[0], 'first_name' => $parts[1] ?? '-', 'phone' => $p['phone'], 'id_type' => 'CNI', 'id_number' => $p['id_number'],
                'organization' => $vr['organization'], 'category_id' => $vr['category_id']], $agent);
            update('visit_participants', ['visitor_id' => $vid], 'id = ?', [$pid]);
            if ($mid = $enter(['person_type' => 'visiteur', 'visitor_id' => $vid, 'visit_request_id' => $vrId, 'participant_id' => $pid, 'observations' => 'Entrée groupée'],
                ['visiteur', 'vip', 'temporaire'])) {
                $mids[] = $mid;
                $stats['entrées']++;
            }
        }
        return $mids;
    };

    // G1 – Groupe scolaire sur site aujourd'hui (5 entrés sur 9 inscrits, 8 autorisés → anomalie de liste)
    $g1 = $newVisit(['organization' => 'Lycée Technique de Bonabéri', 'category_id' => $cat('SCOLAIRE'), 'representative_name' => 'M. Jean-Pierre EBOGO',
        'representative_phone' => '+237 677 20 30 40', 'purpose' => 'Visite pédagogique de la chaîne de production (élèves de Terminale F3)',
        'desired_date' => today(), 'desired_time' => '09:00:00', 'announced_count' => 8, 'host_department_id' => $dept('PROD')]);
    $authorize($g1, 8, [$zone('ADM'), $zone('PROD')], 'Casque, chaussures de sécurité, gilet');
    $p1 = $addParticipants($g1, [['EBOGO Jean-Pierre', 'Professeur, responsable du groupe'], ['MANGA Kevin', 'Élève'], ['NGUE Prisca', 'Élève'], ['TABI Ronald', 'Élève'],
        ['EYENGA Sarah', 'Élève'], ['MOUSSA Ibrahim', 'Élève'], ['ELLA Diane', 'Élève'], ['BAYIHA Loïc', 'Élève'], ['NKENG Alice', 'Élève']]);
    $groupEntry($g1, array_slice($p1, 0, 5));
    $stats['groupes']++;

    // G2 – Délégation reçue il y a 5 jours (entrée et sortie de tous les membres)
    $g2 = $newVisit(['organization' => 'Chambre de Commerce (CCIMA)', 'category_id' => $cat('DELEG_PRO'), 'representative_name' => 'Mme Christiane NJANKOUO',
        'representative_phone' => '+237 699 55 66 77', 'purpose' => 'Visite d\'échanges avec la Direction commerciale',
        'desired_date' => today(), 'desired_time' => '10:00:00', 'announced_count' => 6, 'host_department_id' => $dept('COMM')]);
    $authorize($g2, 6, [$zone('ADM')], 'Aucun (zone administrative)');
    $p2 = $addParticipants($g2, [['NJANKOUO Christiane', 'Cheffe de délégation'], ['TALLA Roger', 'Conseiller'], ['MBAPPE Hélène', 'Chargée d\'études'],
        ['SIMO Patrice', 'Chef d\'entreprise'], ['ETEME Odile', 'Chef d\'entreprise'], ['KOM Bertrand', 'Chauffeur']]);
    $past = $in(-5);
    foreach ($p2 as $k => $pid) {                        // entrée puis sortie membre par membre : les badges sont aussitôt libérés
        foreach ($groupEntry($g2, [$pid]) as $mid) {
            register_exit($mid, ['badge_return' => 'bon', 'exit_point' => $ep, 'observations' => 'Sortie groupée – badges restitués'], $agent);
            $backdateMovement($mid, $past, sprintf('10:%02d:00', 5 + $k), 150);
        }
    }
    q("UPDATE visit_requests SET desired_date = ?, submitted_at = DATE_SUB(?, INTERVAL 10 DAY), decision_at = DATE_SUB(?, INTERVAL 3 DAY), status = 'cloturee' WHERE id = ?", [$past, $past, $past, $g2]);
    $stats['groupes']++;

    // G3 – Groupe universitaire autorisé dans 4 jours (liste nominative partielle)
    $g3 = $newVisit(['organization' => 'Université de Buea – Génie industriel', 'category_id' => $cat('UNIV'), 'representative_name' => 'Dr. Emmanuel NDIFOR',
        'representative_phone' => '+237 670 12 34 56', 'purpose' => 'Visite d\'étude : maintenance industrielle et QHSE',
        'desired_date' => $in(4), 'desired_time' => '08:30:00', 'announced_count' => 12, 'host_department_id' => $dept('MAINT')]);
    $authorize($g3, 12, [$zone('ADM'), $zone('PROD'), $zone('TECH')], 'Casque, chaussures de sécurité, lunettes');
    $addParticipants($g3, [['NDIFOR Emmanuel', 'Enseignant, responsable'], ['AKO Bessem', 'Étudiant'], ['FON Divine', 'Étudiante'], ['NJI Collins', 'Étudiant'],
        ['TANYI Grace', 'Étudiante'], ['ASHU Kelly', 'Étudiante'], ['EBOT Frank', 'Étudiant'], ['NKWETI Joy', 'Étudiante'], ['MBAH Elvis', 'Étudiant'], ['AYUK Brenda', 'Étudiante']]);
    $stats['groupes']++;

    // G4 – Association en cours d'instruction (avis DI rendu)
    $g4 = $newVisit(['organization' => 'Association des Femmes Entrepreneures du Littoral', 'category_id' => $cat('ASSOC'), 'representative_name' => 'Mme Pélagie NGO NLEND',
        'representative_phone' => '+237 655 44 33 22', 'purpose' => 'Découverte de l\'entreprise et échanges sur l\'entrepreneuriat féminin',
        'desired_date' => $in(9), 'desired_time' => '14:00:00', 'announced_count' => 15, 'host_department_id' => $dept('COM')]);
    visit_submit_to_dg($g4, $assist);
    visit_transmit_to_di($g4, $dg);
    visit_give_opinion($g4, 'DI', 'favorable', 'Visite possible l\'après-midi.', $di);
    $addParticipants($g4, [['NGO NLEND Pélagie', 'Présidente'], ['EPOH Danielle', 'Secrétaire générale'], ['KOTTO Marthe', 'Trésorière']]);
    $stats['groupes']++;

    // G5 – Délégation étrangère reçue par la DG, en attente de transmission
    $g5 = $newVisit(['organization' => 'Délégation JICA (coopération japonaise)', 'category_id' => $cat('PART_STRAT'), 'representative_name' => 'M. Kenji TANAKA',
        'representative_phone' => '+237 699 88 77 66', 'purpose' => 'Étude d\'un projet de partenariat technique',
        'desired_date' => $in(15), 'desired_time' => '10:30:00', 'announced_count' => 4, 'host_department_id' => $dept('DG')]);
    visit_submit_to_dg($g5, $assist);
    $addParticipants($g5, [['TANAKA Kenji', 'Chef de mission'], ['SATO Yuki', 'Ingénieure'], ['MBIDA Joseph', 'Interprète'], ['ITO Haruto', 'Expert']]);
    $stats['groupes']++;

    // Visiteurs pré-enregistrés (QR code) : envoi non demandé, les liens se copient depuis la fiche
    if (messaging_ready()) {
        $stats['invitations'] = 0;
        foreach ([
            [$rh, $rh, 'EBOA', 'Clarisse', 'Cabinet RH Plus', '+237 677 10 20 30', 'rencontre_professionnelle', null, 0, 0, '10:30:00', 'Entretien de recrutement – poste de comptable'],
            [$maint, $maint, 'NJOYA', 'Ibrahim', 'Schneider Electric Cameroun', '+237 699 40 50 60', 'intervention_technique', null, 0, 0, '14:00:00', 'Présentez-vous au poste de garde logistique.'],
            [$dg, $assist, 'BELINGA', 'Marc', 'Banque Atlantique', '+237 655 70 80 90', 'rencontre_responsable', null, 1, 1, '09:00:00', null],
            [$qhse, $qhse, 'FOUDA', 'Sandrine', 'Bureau Veritas', '+237 670 11 22 33', 'autre', 'Audit de certification ISO 22000', 2, 4, '08:30:00', 'Audit sur 3 jours : EPI fournis sur place.'],
        ] as [$host, $by, $ln, $fn, $org, $ph, $motif, $det, $from, $to, $time, $msg]) {
            invitation_create(['last_name' => $ln, 'first_name' => $fn, 'organization' => $org, 'phone' => $ph, 'host_user_id' => $host,
                'department_id' => null, 'motif' => $motif, 'motif_details' => $det, 'expected_date' => $in($from), 'expected_time' => $time,
                'valid_to' => $in($to), 'visitor_message' => $msg, 'channels' => []], $by);
            $stats['invitations']++;
        }
    }
});

alerts_refresh(true);

echo "✔ Données de test ajoutées :\n";
foreach ($stats as $k => $n) {
    echo sprintf("  - %-20s %d\n", $k, $n);
}
echo function_exists('imagecreatetruecolor') ? '' : "  (extension GD absente : visiteurs créés sans photo)\n";
echo "\nPour tout effacer plus tard : réinstallez la base (php Database/install.php --fresh) ou restaurez une sauvegarde faite avant.\n";
