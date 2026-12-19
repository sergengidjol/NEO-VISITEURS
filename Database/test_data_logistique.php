<?php
declare(strict_types=1);

/**
 * Jeu de données de TEST – véhicules, livraisons et réceptions (à ne pas utiliser en production).
 *
 *   php Database/test_data_logistique.php            ajoute les données à la base configurée dans .env
 *   php Database/test_data_logistique.php --force    les ajoute même si elles semblent déjà présentes
 *
 * Contenu :
 *  - 15 véhicules : 9 camions, 4 berlines, 2 motos, avec leurs passages (sur site maintenant,
 *    entrés puis sortis aujourd'hui, passages des jours précédents) ;
 *  - 10 livraisons (cacao, gaz, matériel, autres) et 4 réceptions, à différents stades :
 *    annoncée, en attente de vérification, reçue, partiellement reçue, refusée.
 *
 * Les entrées et sorties passent par les services métier ; les passages des jours précédents
 * sont ensuite antidatés. Le tout en une seule transaction : en cas d'erreur, rien n'est ajouté.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require dirname(__DIR__) . '/Includes/bootstrap.php';

if (!in_array('--force', $argv, true) && val("SELECT id FROM vehicles WHERE plate = 'LT101NE' LIMIT 1")) {
    fwrite(STDERR, "Les données logistiques de test semblent déjà présentes (camion LT 101 NE trouvé).\nRelancez avec --force pour ajouter une nouvelle série de livraisons.\n");
    exit(1);
}

$admin = (int) val("SELECT id FROM users WHERE username = 'superadmin'");
$agent = (int) (val("SELECT id FROM users WHERE username = 'agent1'") ?: $admin);
$dept = fn (string $code) => (int) val('SELECT id FROM departments WHERE code = ?', [$code]);
$points = entry_points();
$epMain = $points[0];
$epLog = $points[1] ?? $points[0];

/** Utilisateur du service destinataire qui confirme la réception (sinon l'administrateur). */
$receiver = function (int $deptId) use ($admin): array {
    $u = one('SELECT id, full_name FROM users WHERE department_id = ? AND is_active = 1 ORDER BY id LIMIT 1', [$deptId]);
    return $u ? [(int) $u['id'], $u['full_name']] : [$admin, 'Administrateur'];
};

$stats = ['véhicules' => 0, 'passages' => 0, 'sur site' => 0, 'livraisons' => 0, 'réceptions' => 0];

tx(function () use (&$stats, $agent, $dept, $epMain, $epLog, $receiver) {
    $todayStart = strtotime(today() . ' 00:00:01');

    /**
     * Passage d'un véhicule. $daysAgo = 0 : aujourd'hui, arrivé il y a $minutes minutes.
     * $duration = null : toujours sur site ; sinon sorti après $duration minutes.
     * Retourne [id du passage, heure d'entrée, heure de sortie].
     */
    $passage = function (array $v, string $motif, string $deptCode, int $daysAgo, int $minutes, ?int $duration, string $ep, ?string $obs = null)
        use (&$stats, $agent, $dept, $todayStart): array {
        // Série supplémentaire (--force) : un véhicule déjà sur site garde son passage en cours
        $open = one('SELECT vm.id, vm.entry_at FROM vehicle_movements vm JOIN vehicles v ON v.id = vm.vehicle_id WHERE v.plate = ? AND vm.exit_at IS NULL', [normalize_plate($v['plate'])]);
        if ($open) {
            $t = strtotime($open['entry_at']);
            return $duration === null && $daysAgo === 0 ? [(int) $open['id'], $t, null] : [null, $t, null];
        }
        $vm = vehicle_entry($v + ['motif' => $motif, 'department_id' => $dept($deptCode), 'entry_point' => $ep, 'observations' => $obs], $agent);
        $stats['passages']++;
        if ($daysAgo > 0) {
            $entry = strtotime(date('Y-m-d', strtotime("-$daysAgo days")) . ' 07:00:00') + $minutes * 60;
        } else {
            $entry = max($todayStart, time() - $minutes * 60);
        }
        $exit = null;
        if ($duration !== null) {
            vehicle_exit($vm, $agent, 'RAS');
            $exit = $daysAgo > 0 ? $entry + $duration * 60 : min(time(), $entry + $duration * 60);
        } else {
            $stats['sur site']++;
        }
        q('UPDATE vehicle_movements SET entry_at = ?, exit_at = ? WHERE id = ?', [date('Y-m-d H:i:s', $entry), $exit ? date('Y-m-d H:i:s', $exit) : null, $vm]);
        return [$vm, $entry, $exit];
    };

    /** Livraison / réception, comme le module Livraisons (référence, notification, audit, réception). */
    $delivery = function (array $d, ?array $pass, string $status, ?array $receipt = null) use (&$stats, $agent, $dept, $receiver): void {
        $deptId = $dept($d['dept']);
        $announced = $pass ? $pass[1] + 5 * 60 : ($d['announced_at'] ?? time());
        $row = ['reference' => next_reference('LIV'), 'supplier' => $d['supplier'], 'driver_name' => $d['driver'], 'vehicle_plate' => isset($d['plate']) ? normalize_plate($d['plate']) : null,
            'vehicle_movement_id' => $pass[0] ?? null, 'delivery_type' => $d['type'], 'goods_nature' => $d['goods'], 'delivery_note_number' => $d['bl'] ?? null,
            'department_id' => $deptId, 'announced_at' => date('Y-m-d H:i:s', $announced), 'announced_quantity' => $d['qty'],
            'observations' => $d['obs'] ?? null, 'status' => 'annoncee', 'registered_by' => $agent];
        $id = insert('deliveries', $row);
        audit('creation', 'Livraisons', 'delivery', $id, null, $row);
        if ($status === 'annoncee') {
            notify(['department_id' => $deptId], 'info', ($d['type'] === 'reception' ? 'Réception à confirmer : ' : 'Livraison à réceptionner : ') . $row['reference'],
                $row['supplier'] . ' – ' . $row['goods_nature'] . ($row['delivery_note_number'] ? ' (BL ' . $row['delivery_note_number'] . ')' : ''), url('deliveries', ['action' => 'view', 'id' => $id]));
        } else {
            [$uid, $name] = $receiver($deptId);
            $at = $announced + 25 * 60;
            if ($pass && $pass[2]) {
                $at = min($at, $pass[2]);
            }
            $r = ['delivery_id' => $id, 'result' => $status, 'received_quantity' => $receipt['qty'] ?? null, 'receiver_name' => $receipt['by'] ?? $name,
                'received_by' => $uid, 'received_at' => date('Y-m-d H:i:s', min(time(), $at)), 'observations' => $receipt['obs'] ?? null];
            insert('delivery_receipts', $r);
            update('deliveries', ['status' => $status], 'id = ?', [$id]);
            audit('reception', 'Livraisons', 'delivery', $id, ['status' => 'annoncee'], $r);
        }
        $stats[$d['type'] === 'reception' ? 'réceptions' : 'livraisons']++;
    };

    // =================================================================
    // Véhicules : 9 camions, 4 berlines, 2 motos
    // =================================================================
    $trucks = [
        ['plate' => 'LT 101 NE', 'brand' => 'Mercedes Actros', 'color' => 'Blanc', 'company' => 'Coopérative Agricole du Moungo (CAM)', 'driver_name' => 'EKWALLA Jacques', 'driver_phone' => '+237 699 10 11 12'],
        ['plate' => 'CE 218 GZ', 'brand' => 'Renault Kerax', 'color' => 'Vert', 'company' => 'Tradex Gaz', 'driver_name' => 'MBOUA Narcisse', 'driver_phone' => '+237 677 21 22 23'],
        ['plate' => 'LT 334 MT', 'brand' => 'MAN TGS', 'color' => 'Bleu', 'company' => 'Cameroun Équipements SARL', 'driver_name' => 'TAKAM Hilaire', 'driver_phone' => '+237 690 31 32 33'],
        ['plate' => 'OU 457 CC', 'brand' => 'Volvo FH', 'color' => 'Rouge', 'company' => 'Société Cacaoyère de l\'Ouest', 'driver_name' => 'FOKOU Samuel', 'driver_phone' => '+237 655 41 42 43'],
        ['plate' => 'LT 562 CM', 'brand' => 'Iveco Trakker', 'color' => 'Blanc', 'company' => 'CIMENCAM', 'driver_name' => 'NDOUMBE Alain', 'driver_phone' => '+237 670 51 52 53'],
        ['plate' => 'LT 678 OX', 'brand' => 'DAF XF', 'color' => 'Blanc', 'company' => 'Air Liquide Cameroun', 'driver_name' => 'ESSOMBA Gilbert', 'driver_phone' => '+237 699 61 62 63'],
        ['plate' => 'CE 789 TR', 'brand' => 'Scania R450', 'color' => 'Jaune', 'company' => 'Tradex SA (carburants)', 'driver_name' => 'ABENA Roland', 'driver_phone' => '+237 677 71 72 73'],
        ['plate' => 'LT 845 JT', 'brand' => 'Sinotruk Howo', 'color' => 'Gris', 'company' => 'Emballages du Littoral', 'driver_name' => 'MOUSSA Hamadou', 'driver_phone' => '+237 696 81 82 83'],
        ['plate' => 'SW 912 KB', 'brand' => 'Mercedes Axor', 'color' => 'Blanc', 'company' => 'Coopérative des Producteurs de Kumba', 'driver_name' => 'NJI Collins', 'driver_phone' => '+237 652 91 92 93'],
    ];
    foreach ($trucks as &$t) {
        $t += ['vehicle_type' => 'Camion', 'category' => 'poids_lourd'];
    }
    unset($t);
    $cars = [
        ['plate' => 'LT 201 DG', 'brand' => 'Toyota Camry', 'color' => 'Noir', 'company' => 'Ministère du Commerce', 'driver_name' => 'NANA Thomas', 'driver_phone' => '+237 699 20 21 22'],
        ['plate' => 'LT 302 AA', 'brand' => 'Hyundai Elantra', 'color' => 'Gris', 'company' => 'Kamdem Informatique', 'driver_name' => 'KAMDEM Rodrigue', 'driver_phone' => '+237 677 30 31 32'],
        ['plate' => 'CE 403 BB', 'brand' => 'Toyota Corolla', 'color' => 'Blanc', 'company' => 'Tchoupo Électricité', 'driver_name' => 'TCHOUPO Fabrice', 'driver_phone' => '+237 690 40 41 42'],
        ['plate' => 'LT 504 NE', 'brand' => 'Mercedes Classe C', 'color' => 'Bleu nuit', 'company' => 'NEO INDUSTRY SA (véhicule de direction)', 'driver_name' => 'BELLA Paul', 'driver_phone' => '+237 655 50 51 52'],
    ];
    foreach ($cars as &$c) {
        $c += ['vehicle_type' => 'Berline', 'category' => 'leger'];
    }
    unset($c);
    $motos = [
        ['plate' => 'LT 6061 M', 'brand' => 'Yamaha Crypton', 'color' => 'Rouge', 'company' => 'Express Pièces Auto', 'driver_name' => 'TAMBA Joël', 'driver_phone' => '+237 670 60 61 62'],
        ['plate' => 'LT 7072 M', 'brand' => 'Honda CG 125', 'color' => 'Noir', 'company' => 'DHL Express Cameroun', 'driver_name' => 'ONANA Cyrille', 'driver_phone' => '+237 699 70 71 72'],
    ];
    foreach ($motos as &$m) {
        $m += ['vehicle_type' => 'Moto', 'category' => 'deux_roues'];
    }
    unset($m);
    $stats['véhicules'] = count($trucks) + count($cars) + count($motos);

    // =================================================================
    // Livraisons (10)
    // =================================================================
    // Le camion de la coopérative est déjà venu la semaine précédente (passage historique)
    $passage($trucks[0], 'livraison', 'LOG', 6, 45, 160, $epLog, 'Livraison de cacao précédente');

    // 1. Cacao – camion sur site, déchargement en cours (en attente de vérification)
    $p = $passage($trucks[0], 'livraison', 'LOG', 0, 70, null, $epLog);
    $delivery(['type' => 'livraison', 'supplier' => 'Coopérative Agricole du Moungo (CAM)', 'driver' => 'EKWALLA Jacques', 'plate' => 'LT 101 NE', 'dept' => 'LOG',
        'goods' => 'Fèves de cacao marchand (grade I), sacs de jute de 65 kg', 'qty' => '320 sacs (20,8 t)', 'bl' => 'BL-CAM-2041', 'obs' => 'Contrôle humidité à faire par la qualité'],
        $p, 'en_attente_verification', ['qty' => 'Pesée en cours', 'obs' => 'Déchargement en cours au magasin 2, contrôle d\'humidité demandé.']);

    // 2. Gaz butane – camion arrivé, livraison annoncée au service Maintenance
    $p = $passage($trucks[1], 'livraison', 'MAINT', 0, 20, null, $epLog);
    $delivery(['type' => 'livraison', 'supplier' => 'Tradex Gaz', 'driver' => 'MBOUA Narcisse', 'plate' => 'CE 218 GZ', 'dept' => 'MAINT',
        'goods' => 'Gaz butane – bouteilles de 35 kg (cantine et ateliers)', 'qty' => '40 bouteilles', 'bl' => 'BL-TG-77812',
        'obs' => 'Matière dangereuse : stationnement sur l\'aire gaz, extincteur à proximité'], $p, 'annoncee');

    // 3. Matériel électrique – entré et sorti aujourd'hui, reçu
    $p = $passage($trucks[2], 'livraison', 'MAINT', 0, 200, 75, $epLog);
    $delivery(['type' => 'livraison', 'supplier' => 'Cameroun Équipements SARL', 'driver' => 'TAKAM Hilaire', 'plate' => 'LT 334 MT', 'dept' => 'MAINT',
        'goods' => 'Matériel électrique : câbles 3G2,5, disjoncteurs, armoire de commande', 'qty' => '12 colis', 'bl' => 'BL-CE-5531'],
        $p, 'recue', ['qty' => '12 colis', 'obs' => 'Conforme au bon de commande.']);

    // 4. Cacao – hier, reçu
    $p = $passage($trucks[3], 'livraison', 'LOG', 1, 60, 140, $epLog);
    $delivery(['type' => 'livraison', 'supplier' => 'Société Cacaoyère de l\'Ouest', 'driver' => 'FOKOU Samuel', 'plate' => 'OU 457 CC', 'dept' => 'LOG',
        'goods' => 'Fèves de cacao séchées, sacs de 65 kg', 'qty' => '280 sacs (18,2 t)', 'bl' => 'BL-SCO-0912'],
        $p, 'recue', ['qty' => '280 sacs – 18,15 t pesées', 'obs' => 'Humidité 7,2 % : conforme.']);

    // 5. Ciment – il y a 2 jours, partiellement reçu
    $p = $passage($trucks[4], 'livraison', 'LOG', 2, 90, 95, $epLog);
    $delivery(['type' => 'livraison', 'supplier' => 'CIMENCAM', 'driver' => 'NDOUMBE Alain', 'plate' => 'LT 562 CM', 'dept' => 'LOG',
        'goods' => 'Ciment CPJ 42.5 (travaux de génie civil)', 'qty' => '200 sacs', 'bl' => 'BL-88412'],
        $p, 'partiellement_recue', ['qty' => '186 sacs', 'obs' => '14 sacs déchirés refusés ; avoir demandé au fournisseur.']);

    // 6. Gaz industriel (oxygène / acétylène) – il y a 3 jours, reçu
    $p = $passage($trucks[5], 'livraison', 'MAINT', 3, 30, 60, $epLog);
    $delivery(['type' => 'livraison', 'supplier' => 'Air Liquide Cameroun', 'driver' => 'ESSOMBA Gilbert', 'plate' => 'LT 678 OX', 'dept' => 'MAINT',
        'goods' => 'Gaz industriels : oxygène et acétylène pour la soudure', 'qty' => '10 bouteilles O2 + 6 bouteilles C2H2', 'bl' => 'BL-ALC-3307'],
        $p, 'recue', ['qty' => '16 bouteilles', 'obs' => 'Bouteilles vides restituées au transporteur.']);

    // 7. Gasoil – il y a 4 jours, refusé
    $p = $passage($trucks[6], 'livraison', 'LOG', 4, 120, 50, $epLog);
    $delivery(['type' => 'livraison', 'supplier' => 'Tradex SA (carburants)', 'driver' => 'ABENA Roland', 'plate' => 'CE 789 TR', 'dept' => 'LOG',
        'goods' => 'Gasoil pour groupes électrogènes', 'qty' => '10 000 L', 'bl' => 'BL-TRX-4410'],
        $p, 'refusee', ['qty' => '0 L', 'obs' => 'Plombs de la citerne rompus : livraison refusée, fournisseur informé.']);

    // 8. Pièces détachées – moto, aujourd'hui, reçu
    $p = $passage($motos[0], 'livraison', 'MAINT', 0, 150, 20, $epMain);
    $delivery(['type' => 'livraison', 'supplier' => 'Express Pièces Auto', 'driver' => 'TAMBA Joël', 'plate' => 'LT 6061 M', 'dept' => 'MAINT',
        'goods' => 'Pièces détachées : roulements et courroies pour convoyeur', 'qty' => '1 carton', 'bl' => 'BL-EPA-118'],
        $p, 'recue', ['qty' => '1 carton', 'obs' => 'RAS']);

    // 9. EPI – annoncée pour cet après-midi, véhicule pas encore arrivé
    $delivery(['type' => 'livraison', 'supplier' => 'Sécurité Pro Cameroun', 'driver' => 'À confirmer', 'dept' => 'QHSE',
        'goods' => 'Équipements de protection : casques, gants, chaussures de sécurité', 'qty' => '150 kits', 'bl' => 'BL-SPC-0021',
        'announced_at' => max(time(), strtotime(today() . ' 14:00:00'))], null, 'annoncee');

    // 10. Fournitures de bureau – annoncée, sans véhicule
    $delivery(['type' => 'livraison', 'supplier' => 'Papeterie Moderne de Douala', 'driver' => 'Livreur PMD', 'dept' => 'AD',
        'goods' => 'Fournitures de bureau et ramettes de papier', 'qty' => '25 cartons', 'bl' => 'BL-PMD-7765',
        'announced_at' => max(time(), strtotime(today() . ' 15:30:00'))], null, 'annoncee');

    // =================================================================
    // Réceptions (4)
    // =================================================================
    // 1. Cacao de coopérative – camion sur site, réception à confirmer
    $p = $passage($trucks[8], 'reception', 'PROD', 0, 35, null, $epLog);
    $delivery(['type' => 'reception', 'supplier' => 'Coopérative des Producteurs de Kumba', 'driver' => 'NJI Collins', 'plate' => 'SW 912 KB', 'dept' => 'PROD',
        'goods' => 'Cacao en fèves (campagne principale) – lot n° K-2026-14', 'qty' => '250 sacs', 'bl' => 'BR-CPK-0014'], $p, 'annoncee');

    // 2. Sacs de jute et emballages – hier, reçus
    $p = $passage($trucks[7], 'reception', 'LOG', 1, 210, 80, $epLog);
    $delivery(['type' => 'reception', 'supplier' => 'Emballages du Littoral', 'driver' => 'MOUSSA Hamadou', 'plate' => 'LT 845 JT', 'dept' => 'LOG',
        'goods' => 'Sacs de jute neufs et palettes bois', 'qty' => '2 000 sacs + 60 palettes', 'bl' => 'BR-EDL-552'],
        $p, 'recue', ['qty' => '2 000 sacs + 60 palettes', 'obs' => 'Rangés au magasin 1.']);

    // 3. Matériel informatique – berline, aujourd'hui, reçu
    $p = $passage($cars[1], 'reception', 'DSI', 0, 120, 45, $epMain);
    $delivery(['type' => 'reception', 'supplier' => 'Kamdem Informatique', 'driver' => 'KAMDEM Rodrigue', 'plate' => 'LT 302 AA', 'dept' => 'DSI',
        'goods' => 'Matériel informatique : 4 ordinateurs portables et 1 imprimante', 'qty' => '5 cartons', 'bl' => 'BR-KI-2026-88'],
        $p, 'recue', ['qty' => '5 cartons', 'obs' => 'Numéros de série relevés, matériel en test.']);

    // 4. Échantillons laboratoire – moto, il y a 5 jours, reçus
    $p = $passage($motos[1], 'reception', 'QHSE', 5, 150, 15, $epMain);
    $delivery(['type' => 'reception', 'supplier' => 'DHL Express Cameroun', 'driver' => 'ONANA Cyrille', 'plate' => 'LT 7072 M', 'dept' => 'QHSE',
        'goods' => 'Résultats d\'analyses et échantillons de laboratoire (qualité du cacao)', 'qty' => '1 colis', 'bl' => 'DHL-5512378'],
        $p, 'recue', ['qty' => '1 colis', 'obs' => 'Remis au Responsable QHSE.']);

    // =================================================================
    // Autres passages de berlines (sans livraison)
    // =================================================================
    $passage($cars[0], 'visite_officielle', 'DG', 0, 50, null, $epMain, 'Véhicule officiel – délégation du Ministère du Commerce');
    $passage($cars[2], 'intervention_technique', 'MAINT', 1, 120, 240, $epMain, 'Technicien électricien');
    $passage($cars[3], 'transport', 'DG', 2, 30, 600, $epMain, 'Véhicule de direction');
    $passage($cars[3], 'transport', 'DG', 0, 180, null, $epMain, 'Véhicule de direction');
});

alerts_refresh(true);

echo "✔ Données logistiques de test ajoutées :\n";
foreach ($stats as $k => $n) {
    echo sprintf("  - %-12s %d\n", $k, $n);
}
echo "\nVéhicules → onglet « Historique » : choisir la période pour voir les passages des jours précédents.\n";
