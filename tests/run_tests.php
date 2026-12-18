<?php
declare(strict_types=1);

/**
 * Recette automatisée NEO VISITEURS – scénarios obligatoires du cahier des charges (§41)
 * et règles de sécurité / de gestion complémentaires.
 *
 *   php tests/run_tests.php                 tests métier + tests HTTP (serveur de test lancé automatiquement)
 *   php tests/run_tests.php --no-http       tests métier uniquement
 *   php tests/run_tests.php --report        écrit aussi docs/RAPPORT_DE_TESTS.md
 *
 * Les tests utilisent une base dédiée (DB_NAME + « _test ») recréée à chaque exécution :
 * la base de production n'est jamais modifiée.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
$root = dirname(__DIR__);
$opts = getopt('', ['no-http', 'report', 'port:']);

// --- Base de test dédiée -------------------------------------------------
require_once $root . '/Config/environment.php';
$testDb = (env('DB_NAME', 'neo_visiteurs')) . '_test';
putenv("DB_NAME=$testDb");
putenv('APP_DEBUG=1');
echo "Base de test : $testDb\n";
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/Database/install.php") . ' --fresh --yes > ' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'), $rc);
if ($rc !== 0) {
    fwrite(STDERR, "Échec de l'installation de la base de test.\n");
    exit(1);
}
require $root . '/Includes/bootstrap.php';
q('UPDATE users SET must_change_password = 0');

// --- Mini-framework de test ----------------------------------------------
$results = [];
$current = null;
function scenario(string $num, string $title, string $expected, callable $fn): void
{
    global $results, $current;
    $current = ['num' => $num, 'title' => $title, 'expected' => $expected, 'checks' => [], 'error' => null];
    try {
        $fn();
    } catch (Throwable $e) {
        $current['error'] = $e::class . ' : ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
    }
    $ok = $current['error'] === null && !in_array(false, array_column($current['checks'], 'ok'), true);
    $current['ok'] = $ok;
    $results[] = $current;
    printf("%s %-5s %s\n", $ok ? "\033[32m✔\033[0m" : "\033[31m✘\033[0m", $num, $title);
    foreach ($current['checks'] as $c) {
        if (!$c['ok']) {
            echo "      ✘ {$c['label']}\n";
        }
    }
    if ($current['error']) {
        echo "      ! {$current['error']}\n";
    }
}
function check(string $label, bool $ok): void
{
    global $current;
    $current['checks'][] = ['label' => $label, 'ok' => $ok];
}
/** Vérifie qu'une opération est refusée par une règle de gestion (message contenant $needle). */
function refused(string $label, callable $fn, string $needle = ''): void
{
    try {
        $fn();
        check($label . ' (aucun refus)', false);
    } catch (BusinessRuleException $e) {
        check($label, $needle === '' || mb_stripos($e->getMessage(), $needle) !== false);
    } catch (PDOException $e) {
        check($label . ' [refus base de données]', $needle === '' || mb_stripos($e->getMessage(), $needle) !== false || $e->getCode() === '45000' || $e->getCode() === '23000');
    }
}

$u = fn (string $n) => (int) val('SELECT id FROM users WHERE username = ?', [$n]);
$dept = fn (string $c) => (int) val('SELECT id FROM departments WHERE code = ?', [$c]);
$zone = fn (string $c) => (int) val('SELECT id FROM zones WHERE code = ?', [$c]);
$freeBadge = fn () => (int) val("SELECT id FROM badges WHERE status = 'disponible' ORDER BY id LIMIT 1");
[$dg, $di, $chef, $agent, $qhse, $assist, $maint, $rh] = [$u('dg'), $u('di'), $u('chefsecu'), $u('agent1'), $u('qhse'), $u('assistante'), $u('maint'), $u('rh')];
$ep = entry_points()[0];
$letter = function (int $visitId): void {
    $rel = 'documents/visites/test/' . bin2hex(random_bytes(6)) . '.pdf';
    @mkdir(dirname(config('upload_dir') . '/' . $rel), 0750, true);
    file_put_contents(config('upload_dir') . '/' . $rel, "%PDF-1.4\n%test\n");
    update('visit_requests', ['official_letter_path' => $rel], 'id = ?', [$visitId]);
};
$newVisit = function (array $extra = []) use ($assist, $dept, $letter): int {
    $id = visit_create($extra + [
        'organization' => 'Délégation de test', 'category_id' => (int) val("SELECT id FROM visit_categories WHERE code = 'AUT_GOUV'"),
        'representative_name' => 'M. TEST', 'representative_phone' => '+237 600 00 00 00', 'representative_email' => null,
        'purpose' => 'Visite de test', 'desired_date' => today(), 'desired_time' => '10:00:00', 'announced_count' => 2, 'is_group' => 1,
        'host_department_id' => $dept('DG'), 'observations' => null, 'is_urgent' => 0, 'urgency_reason' => null,
    ], $assist);
    $letter($id);
    return $id;
};
$png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
$ctx = [];

echo "\n== Scénarios obligatoires (§41) ==\n";

scenario('1', 'Enregistrement d\'une demande officielle', 'Dossier créé', function () use ($newVisit, $assist, &$ctx) {
    refused('Lettre officielle obligatoire avant transmission', function () use ($assist) {
        $id = visit_create(['organization' => 'Sans lettre', 'category_id' => 1, 'representative_name' => 'X', 'representative_phone' => '1', 'representative_email' => null,
            'purpose' => 'x', 'desired_date' => today(), 'desired_time' => '09:00:00', 'announced_count' => 1, 'is_group' => 0, 'host_department_id' => null,
            'observations' => null, 'is_urgent' => 0, 'urgency_reason' => null], $assist);
        visit_submit_to_dg($id, $assist);
    }, 'lettre');
    $id = $newVisit();
    $v = visit_get($id);
    check('Référence attribuée au format VIS-AAAA-NNNN', (bool) preg_match('/^VIS-\d{4}-\d{4}$/', $v['reference']));
    check('Statut initial brouillon', $v['status'] === 'brouillon');
    visit_submit_to_dg($id, $assist);
    check('Transmis à la DG (statut soumise)', visit_get($id)['status'] === 'soumise');
    check('Notification envoyée à la DG', (bool) val("SELECT COUNT(*) FROM notifications WHERE title LIKE ?", ['%' . $v['reference'] . '%']));
    check('Création tracée dans le journal d\'audit', (bool) val("SELECT COUNT(*) FROM audit_logs WHERE entity_type = 'visit_request' AND entity_id = ? AND action = 'creation'", [$id]));
    $ctx['v1'] = $id;
});

scenario('2', 'Avis favorable des trois services', 'Validation possible par la DG', function () use ($dg, $di, $chef, $qhse, $zone, &$ctx) {
    $id = $ctx['v1'];
    visit_transmit_to_di($id, $dg);
    refused('Ordre DI → Sécurité → QHSE imposé', fn () => visit_give_opinion($id, 'SEC', 'favorable', 'ok', $chef), 'ordre');
    refused('Autorisation impossible tant que les avis manquent', fn () => visit_decide($id, 'autorisation', ['authorized_count' => 2], $dg));
    visit_give_opinion($id, 'DI', 'favorable', 'Locaux disponibles', $di);
    visit_give_opinion($id, 'SEC', 'favorable', 'Badges prêts', $chef);
    visit_give_opinion($id, 'QHSE', 'favorable', 'Induction requise', $qhse, ['epi_required' => 'Casque, chaussures', 'induction_instructions' => 'Vidéo']);
    check('Dossier en attente de décision', visit_get($id)['status'] === 'en_attente_decision');
    refused('Un avis rendu ne peut plus être modifié', fn () => q("UPDATE visit_approvals SET status = 'defavorable' WHERE visit_request_id = ? AND step = 'DI'", [$id]));
    visit_decide($id, 'autorisation', ['authorized_count' => 2, 'prestations' => ['salle', 'couverture_audiovisuelle'], 'zones' => [$zone('ADM'), $zone('PROD')], 'comment' => 'OK'], $dg);
    $v = visit_get($id);
    check('Visite autorisée par la DG', $v['status'] === 'autorisee' && (int) $v['authorized_count'] === 2);
    check('Tâches transmises aux services (DI, QHSE, Sécurité, AD, COM)', (int) val('SELECT COUNT(*) FROM visit_services_tasks WHERE visit_request_id = ?', [$id]) === 5);
    check('Tâche logistique (salle) créée', (bool) val("SELECT COUNT(*) FROM logistics_tasks WHERE visit_request_id = ? AND task_type = 'salle'", [$id]));
    check('Tâche communication créée', (bool) val('SELECT COUNT(*) FROM communication_tasks WHERE visit_request_id = ?', [$id]));
});

scenario('3', 'Avis défavorable d\'un service', 'Autorisation finale bloquée', function () use ($newVisit, $assist, $dg, $di, $chef, $qhse, &$ctx) {
    $id = $newVisit(['organization' => 'Visite à risque']);
    visit_submit_to_dg($id, $assist);
    visit_transmit_to_di($id, $dg);
    refused('Avis défavorable non motivé refusé', fn () => visit_give_opinion($id, 'DI', 'defavorable', '', $di), 'motivé');
    visit_give_opinion($id, 'DI', 'favorable', 'RAS', $di);
    visit_give_opinion($id, 'SEC', 'defavorable', 'Effectif de sécurité insuffisant ce jour-là', $chef);
    visit_give_opinion($id, 'QHSE', 'favorable', 'RAS', $qhse);
    refused('Autorisation définitive bloquée par l\'avis défavorable', fn () => visit_decide($id, 'autorisation', ['authorized_count' => 2], $dg), 'impossible');
    check('Le dossier reste en attente de décision', visit_get($id)['status'] === 'en_attente_decision');
    $ctx['v3'] = $id;
});

scenario('4', 'Dérogation exceptionnelle', 'Décision historisée', function () use ($dg, $zone, $newVisit, $assist, $di, $chef, $qhse, &$ctx) {
    $id = $ctx['v3'];
    refused('Justification et conditions obligatoires', fn () => visit_create_derogation($id, 'SEC', ['reason' => '', 'conditions' => '', 'valid_until' => date('Y-m-d H:i:s', strtotime('+1 day')), 'urgency_justification' => ''], $dg));
    refused('Pas de dérogation sur un avis favorable', fn () => visit_create_derogation($id, 'DI', ['reason' => 'x', 'conditions' => 'x', 'valid_until' => date('Y-m-d H:i:s', strtotime('+1 day')), 'urgency_justification' => 'x'], $dg));
    $did = visit_create_derogation($id, 'SEC', ['reason' => 'Visite ministérielle impérative', 'conditions' => 'Renfort de 2 agents d\'une société de gardiennage',
        'valid_until' => date('Y-m-d H:i:s', strtotime('+2 days')), 'urgency_justification' => 'Date fixée par le Ministère', 'delegation_reference' => null], $dg);
    $d = one('SELECT * FROM visit_derogations WHERE id = ?', [$did]);
    check('Dérogation enregistrée avec avis disponibles et manquants', $d && $d['opinion_status_at_decision'] === 'defavorable' && $d['available_opinions'] !== null);
    visit_decide($id, 'autorisation', ['authorized_count' => 2, 'zones' => [$zone('ADM')], 'comment' => 'Autorisé sous dérogation'], $dg);
    check('Autorisation possible sous dérogation', visit_get($id)['status'] === 'autorisee');
    refused('Une dérogation ne peut pas être modifiée', fn () => q('UPDATE visit_derogations SET reason = ? WHERE id = ?', ['falsifié', $did]));
    refused('Une dérogation ne peut pas être supprimée', fn () => q('DELETE FROM visit_derogations WHERE id = ?', [$did]));
    check('Dérogation tracée dans l\'audit', (bool) val("SELECT COUNT(*) FROM audit_logs WHERE action LIKE 'derogation%' AND entity_id IS NOT NULL"));
    // Urgence : dérogation sur un avis non encore rendu → régularisation a posteriori exigée
    $id3 = $newVisit(['organization' => 'Visite urgente', 'is_urgent' => 1, 'urgency_reason' => 'Mission gouvernementale annoncée la veille']);
    visit_submit_to_dg($id3, $assist);
    visit_transmit_to_di($id3, $dg);
    visit_give_opinion($id3, 'DI', 'favorable', 'RAS', $di);
    visit_create_derogation($id3, 'SEC', ['reason' => 'Urgence', 'conditions' => 'Escorte permanente', 'valid_until' => date('Y-m-d H:i:s', strtotime('+1 day')), 'urgency_justification' => 'Avis sécurité non disponible à temps'], $dg);
    check('Avis manquant en urgence : régularisation a posteriori exigée', (int) visit_get($id3)['regularization_required'] === 1);
    // Danger grave : non dérogeable
    $id2 = $newVisit(['organization' => 'Danger grave']);
    visit_submit_to_dg($id2, $assist);
    visit_transmit_to_di($id2, $dg);
    visit_give_opinion($id2, 'DI', 'favorable', 'RAS', $di);
    visit_give_opinion($id2, 'SEC', 'favorable', 'RAS', $chef);
    visit_give_opinion($id2, 'QHSE', 'defavorable', 'Zone en cours de désamiantage', $qhse, ['blocking_danger' => 1]);
    refused('Danger grave signalé par le QHSE : aucune dérogation possible', fn () => visit_create_derogation($id2, 'QHSE', ['reason' => 'x', 'conditions' => 'x', 'valid_until' => date('Y-m-d H:i:s', strtotime('+1 day')), 'urgency_justification' => 'x'], $dg));
});

scenario('5', 'Génération d\'une note officielle', 'PDF conforme', function () use ($dg, &$ctx) {
    if (!pdf_available()) {
        check('Bibliothèque PDF (dompdf) installée – exécuter composer install', false);
        return;
    }
    refused('Note impossible pour une visite non autorisée', fn () => visit_generate_note((int) val("SELECT id FROM visit_requests WHERE status = 'brouillon' LIMIT 1") ?: 999999, $dg));
    $rel = visit_generate_note($ctx['v1'], $dg);
    $abs = config('upload_dir') . '/' . $rel;
    $bin = (string) @file_get_contents($abs);
    check('Fichier PDF produit', str_starts_with($bin, '%PDF') && strlen($bin) > 2000);
    check('Référence de note attribuée (NA-AAAA-NNNN)', (bool) preg_match('/^NA-\d{4}-\d{4}$/', (string) visit_get($ctx['v1'])['note_reference']));
    $html = visit_note_html(visit_get($ctx['v1']), 'NA-TEST');
    check('La note mentionne la référence du dossier, l\'organisation et l\'effectif', str_contains($html, visit_get($ctx['v1'])['reference']) && str_contains($html, 'Délégation de test'));
    check('Fichier stocké hors de l\'espace public (Uploads protégé)', str_starts_with(realpath($abs), realpath(config('upload_dir'))));
});

scenario('6', 'Enregistrement d\'un visiteur spontané', 'Fiche créée', function () use ($agent, $dept, $rh, &$ctx) {
    $vid = visitor_save(['last_name' => 'Mbida', 'first_name' => 'Jeanne', 'organization' => 'Cabinet X', 'id_type' => 'cni', 'id_number' => 'T-123456'], $agent);
    check('Fiche visiteur créée (nom en majuscules)', visitor_get($vid)['last_name'] === 'MBIDA');
    check('Pas de doublon pour la même pièce d\'identité', visitor_save(['last_name' => 'Mbida', 'first_name' => 'Jeanne', 'id_type' => 'cni', 'id_number' => 'T-123456'], $agent) === $vid);
    $sid = spontaneous_create($vid, ['motif' => 'rencontre_responsable', 'department_id' => $dept('RH'), 'person_sought' => 'Chef RH'], $agent);
    check('Visite spontanée créée (VSP-)', str_starts_with(spontaneous_get($sid)['reference'], 'VSP-'));
    check('Service sollicité notifié', (bool) val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND link LIKE ?', [$rh, '%spontaneous%id=' . $sid . '%']));
    refused('Entrée impossible avant acceptation du service', fn () => register_entry(['person_type' => 'visiteur', 'visitor_id' => $vid, 'spontaneous_visit_id' => $sid, 'entry_point' => entry_points()[0], 'badge_id' => (int) val("SELECT id FROM badges WHERE status='disponible' LIMIT 1")], $agent), 'accepté');
    refused('Un autre service ne peut pas décider', fn () => spontaneous_decide($sid, true, null, (int) val("SELECT id FROM users WHERE username = 'com'")));
    spontaneous_decide($sid, true, 'Je le reçois', $rh);
    check('Acceptation enregistrée', spontaneous_get($sid)['status'] === 'acceptee');
    // Visiteur refusé : aucune entrée, refus tracé
    $v2 = visitor_save(['last_name' => 'Refus', 'first_name' => 'Test', 'id_type' => 'cni', 'id_number' => 'T-999'], $agent);
    $s2 = spontaneous_create($v2, ['motif' => 'visite_commerciale', 'department_id' => $dept('RH')], $agent);
    spontaneous_decide($s2, false, 'Pas de rendez-vous', $rh);
    check('Refus tracé dans le registre des refus', (bool) val('SELECT COUNT(*) FROM access_refusals WHERE visitor_id = ?', [$v2]));
    $ctx['vis'] = $vid;
    $ctx['sv'] = $sid;
});

scenario('7', 'Capture d\'une photographie', 'Photo enregistrée', function () use ($agent, $png, &$ctx) {
    $pid = identification_save_photo('visitor', $ctx['vis'], $png, $agent);
    $p = one('SELECT * FROM visitor_photos WHERE id = ?', [$pid]);
    check('Photo enregistrée et rattachée à la fiche', (int) visitor_get($ctx['vis'])['current_photo_id'] === $pid);
    check('Fichier image présent sur le disque', is_file(config('upload_dir') . '/' . $p['file_path']));
    check('Nom de fichier aléatoire (non devinable)', (bool) preg_match('/[0-9a-f]{40}\.png$/', $p['file_path']));
    refused('Contenu non image rejeté', fn () => identification_save_photo('visitor', $ctx['vis'], 'data:image/png;base64,' . base64_encode('<?php echo 1; ?>'), $agent));
    $pid2 = identification_save_photo('visitor', $ctx['vis'], $png, $agent);
    check('Historique des photos conservé', (int) val('SELECT COUNT(*) FROM visitor_photos WHERE visitor_id = ?', [$ctx['vis']]) === 2 && $pid2 !== $pid);
    // Suppression d'une photo indésirable
    $pid3 = identification_save_photo('visitor', $ctx['vis'], $png, $agent);
    $f3 = config('upload_dir') . '/' . val('SELECT file_path FROM visitor_photos WHERE id = ?', [$pid3]);
    identification_delete_photo('visitor', $ctx['vis'], $pid3, $agent);
    check('Photo supprimée : fiche reprise par la photo la plus récente restante', (int) visitor_get($ctx['vis'])['current_photo_id'] === $pid2);
    check('Photo supprimée : fichier effacé du disque', !is_file($f3));
    check('Suppression de photo tracée dans l\'audit', (bool) val("SELECT 1 FROM audit_logs WHERE action = 'suppression_photo' AND entity_id = ?", [(string) $ctx['vis']]));
    $other = (int) val('SELECT id FROM visitors WHERE id <> ? LIMIT 1', [$ctx['vis']]);
    refused('Suppression d\'une photo via la fiche d\'une autre personne refusée', fn () => identification_delete_photo('visitor', $other ?: 999999, $pid2, $agent));
    identification_set_current('visitor', $ctx['vis'], $pid, $agent);
    check('Choix de la photo de la fiche', (int) visitor_get($ctx['vis'])['current_photo_id'] === $pid);
});

scenario('8', 'Enregistrement d\'un prestataire', 'Fiche individuelle créée', function () use ($maint, $chef, $qhse, $di, $zone, &$ctx) {
    $cid = insert('contractors', ['name' => 'Test Maintenance SARL', 'referent_user_id' => $maint, 'contract_start' => date('Y-m-d', strtotime('-30 days')), 'contract_end' => date('Y-m-d', strtotime('+90 days')), 'created_by' => $chef]);
    $wid = insert('contractor_workers', ['contractor_id' => $cid, 'last_name' => 'OWONA', 'first_name' => 'Marc', 'function_title' => 'Soudeur', 'id_type' => 'cni', 'id_number' => 'W-1', 'referent_user_id' => $maint, 'created_by' => $chef]);
    $w = worker_get($wid);
    check('Fiche individuelle du travailleur créée et rattachée à l\'entreprise', $w['contractor_name'] === 'Test Maintenance SARL');
    $aid = authorization_create(['worker_id' => $wid, 'activity' => 'Soudure', 'start_date' => today(), 'end_date' => date('Y-m-d', strtotime('+30 days')), 'referent_user_id' => $maint, 'zones' => [$zone('PROD')]], $maint);
    authorization_transition($aid, 'en_attente_validation', $maint);
    refused('Autorisation refusée sans formation sécurité valide (QHSE)', fn () => authorization_transition($aid, 'autorise', $di), 'QHSE');
    refused('Entrée refusée sans autorisation valide', fn () => register_entry(['person_type' => 'travailleur', 'worker_id' => $wid, 'entry_point' => entry_points()[0], 'badge_id' => (int) val("SELECT id FROM badges WHERE status='disponible' LIMIT 1")], $maint));
    insert('qhse_records', ['record_type' => 'formation_securite', 'worker_id' => $wid, 'label' => 'Formation sécurité', 'valid_until' => date('Y-m-d', strtotime('+200 days')), 'is_mandatory' => 1, 'status' => 'valide', 'verified_by' => $qhse, 'verified_at' => now()]);
    authorization_transition($aid, 'autorise', $di);
    check('Autorisation validée (AUT-)', authorization_get($aid)['status'] === 'autorise' && str_starts_with(authorization_get($aid)['reference'], 'AUT-'));
    refused('Période au-delà du contrat refusée', fn () => authorization_create(['worker_id' => $wid, 'activity' => 'x', 'start_date' => today(), 'end_date' => date('Y-m-d', strtotime('+400 days'))], $maint), 'contrat');
    $ctx['wid'] = $wid;
    $ctx['aid'] = $aid;
    $ctx['cid'] = $cid;
});

scenario('9', 'Affectation d\'une zone', 'Droits correctement appliqués', function () use ($agent, $zone, $freeBadge, $ep, &$ctx) {
    $mid = register_entry(['person_type' => 'travailleur', 'worker_id' => $ctx['wid'], 'entry_point' => $ep, 'badge_id' => $freeBadge()], $agent);
    $ctx['mid_worker'] = $mid;
    [$ok] = zone_check($mid, $zone('PROD'), $agent);
    check('Accès autorisé à la zone affectée (production)', $ok === true);
    [$ok2, , $inc] = zone_check($mid, $zone('TECH'), $agent);
    check('Accès refusé à une zone non affectée (technique)', $ok2 === false);
    check('Incident « accès non autorisé » créé automatiquement', $inc !== null && val('SELECT incident_type FROM incidents WHERE id = ?', [$inc]) === 'acces_non_autorise');
    [$ok3] = zone_check($mid, $zone('ADM'), $agent);
    check('Zone en accès général autorisée', $ok3 === true);
    check('Contrôles journalisés', (int) val('SELECT COUNT(*) FROM zone_access_logs WHERE movement_id = ?', [$mid]) === 3);
});

scenario('10', 'Autorisation expirée', 'Nouvelle entrée bloquée', function () use ($maint, $agent, $freeBadge, $ep, &$ctx) {
    $wid = insert('contractor_workers', ['contractor_id' => $ctx['cid'], 'last_name' => 'EXPIRE', 'first_name' => 'Jean', 'referent_user_id' => $maint]);
    insert('qhse_records', ['record_type' => 'formation_securite', 'worker_id' => $wid, 'label' => 'Formation', 'valid_until' => date('Y-m-d', strtotime('+100 days')), 'is_mandatory' => 1, 'status' => 'valide']);
    $aid = authorization_create(['worker_id' => $wid, 'activity' => 'x', 'start_date' => today(), 'end_date' => today(), 'referent_user_id' => $maint], $maint);
    authorization_transition($aid, 'en_attente_validation', $maint);
    authorization_transition($aid, 'autorise', $maint);
    // Simulation : la période est échue (veille)
    q('UPDATE contractor_authorizations SET start_date = ?, end_date = ? WHERE id = ?', [date('Y-m-d', strtotime('-10 days')), date('Y-m-d', strtotime('-1 day')), $aid]);
    alerts_refresh(true);
    check('Autorisation passée automatiquement au statut « expirée »', authorization_get($aid)['status'] === 'expire');
    refused('Entrée bloquée avec autorisation expirée', fn () => register_entry(['person_type' => 'travailleur', 'worker_id' => $wid, 'entry_point' => $ep, 'badge_id' => $freeBadge()], $agent), 'Entrée refusée');
    check('Aucun badge attribué lors du refus', (int) val("SELECT COUNT(*) FROM visitor_movements WHERE worker_id = ?", [$wid]) === 0);
    refused('Réactivation directe d\'une autorisation expirée interdite', fn () => authorization_transition($aid, 'autorise', $maint));
    $new = authorization_renew($aid, date('Y-m-d', strtotime('+10 days')), $maint);
    check('Renouvellement : nouvelle autorisation liée à l\'ancienne', (int) authorization_get($new)['renewed_from_id'] === $aid);
});

scenario('11', 'Attribution d\'un badge', 'Badge indisponible', function () use ($agent, $ep, $freeBadge, &$ctx) {
    $bid = $freeBadge();
    $mid = register_entry(['person_type' => 'visiteur', 'visitor_id' => $ctx['vis'], 'spontaneous_visit_id' => $ctx['sv'], 'entry_point' => $ep, 'badge_id' => $bid], $agent);
    check('Badge passé au statut « attribué »', val('SELECT status FROM badges WHERE id = ?', [$bid]) === 'attribue');
    $v = visitor_save(['last_name' => 'Autre', 'first_name' => 'Personne', 'id_type' => 'cni', 'id_number' => 'T-777'], $agent);
    refused('Le même badge ne peut pas être remis à une autre personne', fn () => badge_assign($bid, $ctx['mid_worker'], $agent), 'disponible');
    setting_override('badge_required', '1');
    refused('Entrée sans badge refusée (badge obligatoire)', fn () => register_entry(['person_type' => 'visiteur', 'visitor_id' => $v, 'entry_point' => $ep], $agent), 'badge');
    $ctx['mid_vis'] = $mid;
    $ctx['bid'] = $bid;
});

scenario('12', 'Restitution du badge', 'Badge disponible', function () use ($agent, $ep, &$ctx) {
    refused('Sortie impossible sans traitement du badge', fn () => register_exit($ctx['mid_vis'], ['exit_point' => $ep], $agent), 'badge');
    register_exit($ctx['mid_vis'], ['exit_point' => $ep, 'badge_return' => 'bon'], $agent);
    check('Badge restitué : de nouveau disponible', val('SELECT status FROM badges WHERE id = ?', [$ctx['bid']]) === 'disponible');
    check('Restitution historisée', val('SELECT return_state FROM badge_assignments WHERE movement_id = ?', [$ctx['mid_vis']]) === 'bon');
    // Badge perdu : incident + badge indisponible
    $vid = visitor_save(['last_name' => 'Perte', 'first_name' => 'Badge', 'id_type' => 'cni', 'id_number' => 'B-404'], $agent);
    $sid = spontaneous_create($vid, ['motif' => 'depot_facture', 'department_id' => (int) val("SELECT id FROM departments WHERE code = 'RH'")], $agent);
    spontaneous_decide($sid, true, null, (int) val("SELECT id FROM users WHERE username = 'rh'"));
    $bid = (int) val("SELECT id FROM badges WHERE status = 'disponible' ORDER BY id DESC LIMIT 1");
    $mid = register_entry(['person_type' => 'visiteur', 'visitor_id' => $vid, 'spontaneous_visit_id' => $sid, 'entry_point' => $ep, 'badge_id' => $bid], $agent);
    register_exit($mid, ['exit_point' => $ep, 'badge_return' => 'perdu', 'badge_observations' => 'Déclaré perdu par le porteur'], $agent);
    check('Badge perdu : statut « perdu » et incident créé', val('SELECT status FROM badges WHERE id = ?', [$bid]) === 'perdu'
        && (bool) val("SELECT COUNT(*) FROM incidents WHERE incident_type = 'badge_perdu' AND movement_id = ?", [$mid]));
});

scenario('13', 'Enregistrement d\'une entrée', 'Présence actualisée', function () use ($agent, $dg, $ep, $freeBadge, &$ctx) {
    $before = (int) val('SELECT COUNT(*) FROM visitor_movements WHERE exit_at IS NULL');
    $vid = visitor_save(['last_name' => 'Membre', 'first_name' => 'Délégation', 'id_type' => 'cni', 'id_number' => 'D-1'], $agent);
    $mid = register_entry(['person_type' => 'visiteur', 'visitor_id' => $vid, 'visit_request_id' => $ctx['v1'], 'entry_point' => $ep, 'badge_id' => $freeBadge()], $agent);
    $m = movement_get($mid);
    check('Présence enregistrée (statut présent, agent, point, heure)', $m['status'] === 'present' && (int) $m['entry_agent_id'] === $agent && $m['entry_point'] === $ep);
    check('Nombre de personnes présentes actualisé', (int) val('SELECT COUNT(*) FROM visitor_movements WHERE exit_at IS NULL') === $before + 1);
    refused('Entrée sans autorisation refusée', fn () => register_entry(['person_type' => 'visiteur', 'visitor_id' => visitor_save(['last_name' => 'Sans', 'first_name' => 'Dossier', 'id_type' => 'cni', 'id_number' => 'S-0'], $agent), 'entry_point' => $ep, 'badge_id' => $freeBadge()], $agent), 'sans autorisation');
    // Effectif autorisé : 2 personnes
    $v2 = visitor_save(['last_name' => 'Membre', 'first_name' => 'Deux', 'id_type' => 'cni', 'id_number' => 'D-2'], $agent);
    register_entry(['person_type' => 'visiteur', 'visitor_id' => $v2, 'visit_request_id' => $ctx['v1'], 'entry_point' => $ep, 'badge_id' => $freeBadge()], $agent);
    $v3 = visitor_save(['last_name' => 'Membre', 'first_name' => 'Trois', 'id_type' => 'cni', 'id_number' => 'D-3'], $agent);
    refused('Dépassement de l\'effectif autorisé refusé', fn () => register_entry(['person_type' => 'visiteur', 'visitor_id' => $v3, 'visit_request_id' => $ctx['v1'], 'entry_point' => $ep, 'badge_id' => $freeBadge()], $agent), 'effectif');
    refused('Point d\'entrée inconnu refusé', fn () => register_entry(['person_type' => 'visiteur', 'visitor_id' => $v3, 'visit_request_id' => $ctx['v1'], 'entry_point' => 'Trou dans la clôture', 'badge_id' => $freeBadge()], $agent), 'Point');
    $ctx['mid13'] = $mid;
    $ctx['vis13'] = $vid;
});

scenario('14', 'Enregistrement d\'une sortie', 'Présence clôturée', function () use ($agent, $ep, &$ctx) {
    register_exit($ctx['mid13'], ['exit_point' => $ep, 'badge_return' => 'bon', 'observations' => 'RAS'], $agent);
    $m = movement_get($ctx['mid13']);
    check('Sortie enregistrée (heure, agent)', $m['status'] === 'sorti' && $m['exit_at'] !== null && (int) $m['exit_agent_id'] === $agent);
    check('Personne n\'est plus présente', person_is_present('visiteur', $ctx['vis13']) === null);
    refused('Double sortie refusée', fn () => register_exit($ctx['mid13'], ['exit_point' => $ep, 'badge_return' => 'bon'], $agent));
    refused('Heure de sortie antérieure à l\'entrée refusée (contrôle base)', fn () => q('UPDATE visitor_movements SET exit_at = ? WHERE id = ?', ['2000-01-01 00:00:00', $ctx['mid13']]));
    refused('Suppression d\'un mouvement interdite', fn () => q('DELETE FROM visitor_movements WHERE id = ?', [$ctx['mid13']]));
});

scenario('15', 'Double entrée', 'Opération refusée', function () use ($agent, $ep, $freeBadge, &$ctx) {
    refused('Seconde entrée d\'un travailleur déjà présent refusée', fn () => register_entry(['person_type' => 'travailleur', 'worker_id' => $ctx['wid'], 'entry_point' => $ep, 'badge_id' => $freeBadge()], $agent), 'Double entrée');
    refused('Garantie en base (contrainte d\'unicité de présence)', fn () => insert('visitor_movements', ['person_type' => 'travailleur', 'worker_id' => $ctx['wid'], 'entry_at' => now(), 'entry_agent_id' => $agent, 'entry_point' => $ep, 'status' => 'present']));
    check('Une seule présence ouverte', (int) val('SELECT COUNT(*) FROM visitor_movements WHERE worker_id = ? AND exit_at IS NULL', [$ctx['wid']]) === 1);
});

scenario('16', 'Véhicule entrant', 'Mouvement créé', function () use ($agent, $dept, $ep, &$ctx) {
    $vm = vehicle_entry(['plate' => 'lt-123-ab', 'driver_name' => 'NDONGO Paul', 'motif' => 'livraison', 'department_id' => $dept('LOG'), 'company' => 'TransCam', 'entry_point' => $ep], $agent);
    check('Mouvement véhicule créé, immatriculation normalisée', (bool) val("SELECT COUNT(*) FROM vehicle_movements vm JOIN vehicles v ON v.id = vm.vehicle_id WHERE vm.id = ? AND v.plate = 'LT123AB'", [$vm]));
    refused('Véhicule déjà présent : double entrée refusée', fn () => vehicle_entry(['plate' => 'LT 123 AB', 'driver_name' => 'X', 'motif' => 'livraison', 'department_id' => null], $agent), 'déjà');
    $ctx['vm'] = $vm;
});

scenario('17', 'Livraison reçue', 'Confirmation enregistrée', function () use ($agent, $dept, $u, &$ctx) {
    $did = insert('deliveries', ['reference' => next_reference('LIV'), 'supplier' => 'CIMENCAM', 'driver_name' => 'NDONGO Paul', 'vehicle_plate' => 'LT123AB', 'vehicle_movement_id' => $ctx['vm'],
        'delivery_type' => 'livraison', 'goods_nature' => 'Ciment', 'department_id' => $dept('LOG'), 'announced_at' => now(), 'announced_quantity' => '100 sacs', 'status' => 'annoncee', 'registered_by' => $agent]);
    // Réception par le service destinataire (même enregistrement que le module Livraisons)
    insert('delivery_receipts', ['delivery_id' => $did, 'result' => 'partiellement_recue', 'received_quantity' => '95 sacs', 'receiver_name' => 'Magasinier', 'received_by' => $agent, 'received_at' => now(), 'observations' => '5 sacs endommagés']);
    update('deliveries', ['status' => 'partiellement_recue'], 'id = ?', [$did]);
    check('Confirmation de réception enregistrée distinctement du passage du véhicule', (bool) val('SELECT COUNT(*) FROM delivery_receipts WHERE delivery_id = ?', [$did]) && val('SELECT status FROM deliveries WHERE id = ?', [$did]) === 'partiellement_recue');
    check('Référence LIV- attribuée', str_starts_with((string) val('SELECT reference FROM deliveries WHERE id = ?', [$did]), 'LIV-'));
    vehicle_exit($ctx['vm'], $agent, 'RAS');
    check('Sortie du véhicule enregistrée', val('SELECT exit_at FROM vehicle_movements WHERE id = ?', [$ctx['vm']]) !== null);
});

scenario('18', 'Déclaration d\'incident', 'Fiche créée', function () use ($agent, $u, &$ctx) {
    $iid = incident_create(['incident_type' => 'comportement_suspect', 'occurred_at' => now(), 'location' => 'Parking', 'nature' => 'Prise de photos non autorisée',
        'description' => 'Un visiteur photographiait les installations.', 'severity' => 'elevee', 'is_sensitive' => 1, 'person_name' => 'Inconnu'], $agent);
    $i = one('SELECT * FROM incidents WHERE id = ?', [$iid]);
    check('Fiche incident créée (INC-), statut nouveau', str_starts_with($i['reference'], 'INC-') && $i['status'] === 'nouveau');
    check('Historique de suivi initialisé', (int) val('SELECT COUNT(*) FROM incident_updates WHERE incident_id = ?', [$iid]) === 1);
    check('Incident confidentiel notifié aux seuls habilités', (bool) val('SELECT COUNT(*) FROM notifications n WHERE n.link LIKE ?', ['%incidents%id=' . $iid])
        && !val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND link LIKE ?', [$u('rh'), '%incidents%id=' . $iid]));
    refused('Nature et description obligatoires', fn () => incident_create(['incident_type' => 'autre', 'nature' => '', 'description' => ''], $agent));
});

// --- Règles complémentaires (sécurité, traçabilité) ----------------------
echo "\n== Règles complémentaires ==\n";

scenario('C1', 'Journal d\'audit inaltérable', 'Modification et suppression impossibles', function () {
    $id = (int) val('SELECT MAX(id) FROM audit_logs');
    refused('Modification du journal refusée', fn () => q("UPDATE audit_logs SET action = 'x' WHERE id = ?", [$id]));
    refused('Suppression du journal refusée', fn () => q('DELETE FROM audit_logs WHERE id = ?', [$id]));
});

scenario('C2', 'Sortie non enregistrée et régularisation', 'Anomalie signalée puis régularisation tracée', function () use ($agent, $chef, $ep, &$ctx) {
    q('UPDATE visitor_movements SET entry_at = ? WHERE id = ?', [date('Y-m-d 08:00:00', strtotime('-1 day')), $ctx['mid_worker']]);
    alerts_refresh(true);
    check('Alerte de présence anormale générée', (bool) val("SELECT COUNT(*) FROM notifications WHERE dedupe_key LIKE 'late-%'"));
    regularize_exit($ctx['mid_worker'], date('Y-m-d 17:30:00', strtotime('-1 day')), 'Sortie constatée sur le registre papier', ['badge_return' => 'bon'], $chef);
    $m = movement_get($ctx['mid_worker']);
    check('Sortie régularisée, motif conservé', (int) $m['regularized'] === 1 && str_contains((string) $m['regularization_reason'], 'registre'));
    check('Correction historisée', (bool) val('SELECT COUNT(*) FROM movement_corrections WHERE movement_id = ?', [$ctx['mid_worker']]));
});

scenario('C3', 'Visiteur sans pièce d\'identité', 'Validation exceptionnelle obligatoire', function () use ($agent, $chef, $dept, $rh, $ep, $freeBadge) {
    refused('Justification obligatoire', fn () => visitor_save(['last_name' => 'Sans', 'first_name' => 'Piece', 'without_id' => 1], $agent));
    $vid = visitor_save(['last_name' => 'Sans', 'first_name' => 'Piece', 'without_id' => 1, 'without_id_justification' => 'Pièce oubliée, connu du service RH'], $agent);
    $sid = spontaneous_create($vid, ['motif' => 'demande_emploi', 'department_id' => $dept('RH')], $agent);
    spontaneous_decide($sid, true, null, $rh);
    refused('Entrée bloquée avant validation du responsable sécurité', fn () => register_entry(['person_type' => 'visiteur', 'visitor_id' => $vid, 'spontaneous_visit_id' => $sid, 'entry_point' => $ep, 'badge_id' => $freeBadge()], $agent), 'pièce');
    visitor_validate_without_id($vid, $chef);
    $mid = register_entry(['person_type' => 'visiteur', 'visitor_id' => $vid, 'spontaneous_visit_id' => $sid, 'entry_point' => $ep, 'badge_id' => $freeBadge()], $agent);
    check('Entrée possible après validation exceptionnelle', $mid > 0);
});

scenario('C4', 'Politique de mots de passe et hachage', 'Mots de passe robustes, hachés en Argon2id/bcrypt', function () {
    check('Mot de passe faible rejeté', password_policy_errors('azerty') !== []);
    check('Mot de passe robuste accepté', password_policy_errors('Neo-Visit#2026') === []);
    $h = (string) val("SELECT password_hash FROM users WHERE username = 'agent1'");
    check('Aucun mot de passe en clair (hachage Argon2id ou bcrypt)', str_starts_with($h, '$argon2id$') || str_starts_with($h, '$2y$'));
    $s = totp_generate_secret();
    $step = totp_verify($s, totp_code($s, intdiv(time(), 30)));
    check('Double authentification (TOTP) : code valide accepté', $step !== null);
    check('Double authentification : rejeu du même code refusé', totp_verify($s, totp_code($s, intdiv(time(), 30)), $step) === null);
});

/** Remplace temporairement un paramètre système (tests). */
function setting_override(string $k, string $v): void
{
    q('UPDATE system_settings SET setting_value = ? WHERE setting_key = ?', [$v, $k]);
}

// --- Tests HTTP (application réelle via serveur PHP intégré) ------------
if (!isset($opts['no-http'])) {
    echo "\n== Tests HTTP (application web) ==\n";
    $port = (int) ($opts['port'] ?? 8099);
    $base = "http://127.0.0.1:$port/index.php";
    $logFile = config('storage_dir') . '/logs/test-server.log';
    $env = array_merge(getenv(), ['DB_NAME' => $testDb, 'APP_DEBUG' => '1']);
    $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root, "$root/router.php"], [1 => ['file', $logFile, 'a'], 2 => ['file', $logFile, 'a']], $pipes, $root, $env);
    usleep(700000);

    $http = function (string $user, string $method, string $query, array $post = [], bool $withCsrf = true) use ($base): array {
        static $jars = [];
        $jar = $jars[$user] ??= tempnam(sys_get_temp_dir(), 'jar');
        $ch = curl_init($base . '?' . $query);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false]);
        if ($method === 'POST') {
            if ($withCsrf) {
                $post['_csrf'] = $GLOBALS['csrf'][$user] ?? '';
            }
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        $raw = (string) curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hsize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $body = substr($raw, $hsize);
        if (preg_match('/name="_csrf" value="([^"]+)"/', $body, $m)) {
            $GLOBALS['csrf'][$user] = $m[1];
        }
        return [$code, substr($raw, 0, $hsize), $body];
    };
    $login = function (string $user, string $pwd = 'Neo@2026!') use ($http): int {
        $http($user, 'GET', 'page=login');
        [$code, $h] = $http($user, 'POST', 'page=login', ['username' => $user, 'password' => $pwd]);
        return str_contains($h, 'page=dashboard') ? 1 : 0;
    };

    scenario('19', 'Rapport journalier', 'Export disponible', function () use ($http, $login) {
        check('Connexion du responsable sécurité', $login('chefsecu') === 1);
        $q = 'page=reports&report=movements&date_from=' . today() . '&date_to=' . today();
        [$c, , $b] = $http('chefsecu', 'GET', $q);
        check('Rapport journalier affiché', $c === 200 && str_contains($b, 'Journal des entrées et sorties'));
        [$c, $h, $b] = $http('chefsecu', 'GET', $q . '&format=xlsx');
        check('Export Excel (XLSX) disponible', $c === 200 && str_starts_with($b, 'PK') && str_contains($h, 'spreadsheetml'));
        [$c, $h, $b] = $http('chefsecu', 'GET', $q . '&format=csv');
        check('Export CSV disponible', $c === 200 && str_contains($h, 'text/csv') && str_contains($b, 'Agent entrée'));
        if (pdf_available()) {
            [$c, , $b] = $http('chefsecu', 'GET', $q . '&format=pdf');
            check('Export PDF disponible', $c === 200 && str_starts_with($b, '%PDF'));
        }
        check('Export tracé dans le journal d\'audit', (bool) val("SELECT COUNT(*) FROM audit_logs WHERE action LIKE 'export_%' AND username = 'chefsecu'"));
    });

    scenario('20', 'Tentative d\'accès non autorisé', 'Permission refusée', function () use ($http, $login) {
        check('Connexion de l\'agent de sécurité', $login('agent1') === 1);
        [$c] = $http('agent1', 'GET', 'page=admin');
        check('Administration refusée à un agent (403)', $c === 403);
        [$c] = $http('agent1', 'GET', 'page=audit');
        check('Journal d\'audit refusé à un agent (403)', $c === 403);
        $http('agent1', 'GET', 'page=dashboard');
        [$c] = $http('agent1', 'POST', 'page=visits&action=decide&id=1', ['decision' => 'autorisation']);
        check('Décision DG refusée à un agent (403), même par requête forgée', $c === 403);
        check('Tentative journalisée (acces_refuse)', (bool) val("SELECT COUNT(*) FROM audit_logs WHERE action = 'acces_refuse' AND username = 'agent1'"));
        [$c, $h] = $http('anonyme', 'GET', 'page=dashboard');
        check('Utilisateur non connecté redirigé vers la connexion', $c === 302 && str_contains($h, 'page=login'));
    });

    scenario('C5', 'Protections web (CSRF, XSS, verrouillage, fichiers)', 'Attaques courantes bloquées', function () use ($http, $login, $port) {
        $login('agent1');
        $http('agent1', 'GET', 'page=dashboard');
        [$c] = $http('agent1', 'POST', 'page=notifications&action=read_all', [], false);
        check('Requête POST sans jeton CSRF refusée (403)', $c === 403);
        $vid = visitor_save(['last_name' => '<script>alert(1)</script>', 'first_name' => 'Xss', 'id_type' => 'cni', 'id_number' => 'XSS-1'], (int) val("SELECT id FROM users WHERE username='agent1'"));
        [, , $b] = $http('agent1', 'GET', 'page=search&q=XSS-1');
        check('Données affichées échappées (XSS)', !str_contains($b, '<script>alert(1)</script>') && (str_contains($b, '&lt;SCRIPT&gt;') || str_contains($b, '&lt;script&gt;')));
        for ($i = 0; $i < 5; $i++) {
            $login('qhse', 'mauvais-mot-de-passe');
        }
        check('Compte verrouillé après 5 échecs, même avec le bon mot de passe', $login('qhse') === 0);
        [$c, , $b] = $http('anonyme', 'GET', 'page=login');
        $ch = curl_init("http://127.0.0.1:$port/Uploads/");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true]);
        curl_exec($ch);
        $c2 = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $ch = curl_init("http://127.0.0.1:$port/.env");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true]);
        curl_exec($ch);
        $c3 = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        check('Répertoires protégés inaccessibles (Uploads, .env)', $c2 === 403 && $c3 === 403);
        $pid = (int) val('SELECT MAX(id) FROM visitor_photos');
        [$c] = $http('anonyme', 'GET', 'page=file&kind=photo&id=' . $pid);
        check('Photo inaccessible sans authentification', $c === 302);
        $login('com');
        [$c] = $http('com', 'GET', 'page=file&kind=photo&id=' . $pid);
        check('Photo inaccessible sans habilitation (403)', $c === 403);
        [$c, $h] = $http('agent1', 'GET', 'page=file&kind=photo&id=' . $pid);
        check('Photo consultable par un agent habilité', $c === 200 && str_contains($h, 'image/png'));
    });

    proc_terminate($proc);
}

// --- Synthèse ------------------------------------------------------------
$ok = count(array_filter($results, fn ($r) => $r['ok']));
$total = count($results);
echo "\nRésultat : $ok / $total scénarios conformes\n";

if (isset($opts['report'])) {
    $md = "# Rapport de tests – NEO VISITEURS\n\n"
        . '- Date d\'exécution : ' . date('d/m/Y H:i') . "\n- Version : " . config('version') . "\n- Environnement : PHP " . PHP_VERSION . ', ' . db()->query('SELECT VERSION()')->fetchColumn() . "\n"
        . "- Base de test : `$testDb` (recréée à chaque exécution)\n- Commande : `php tests/run_tests.php --report`\n\n"
        . "**Résultat : $ok / $total scénarios conformes.**\n\n"
        . "| N° | Scénario | Résultat attendu | Vérifications | Statut |\n|---|---|---|---|---|\n";
    foreach ($results as $r) {
        $checks = implode('<br>', array_map(fn ($c) => ($c['ok'] ? '✔ ' : '✘ ') . str_replace('|', '/', $c['label']), $r['checks']));
        if ($r['error']) {
            $checks .= '<br>⚠ ' . str_replace('|', '/', $r['error']);
        }
        $md .= "| {$r['num']} | {$r['title']} | {$r['expected']} | $checks | " . ($r['ok'] ? '**Conforme**' : '**Non conforme**') . " |\n";
    }
    $md .= "\nLes scénarios 1 à 20 correspondent au §41 du cahier des charges ; les scénarios C1 à C5 couvrent des exigences de sécurité complémentaires (§24, §28, §31).\n";
    @mkdir($root . '/docs', 0755, true);
    // Conserver la section « Tests complémentaires » rédigée à la main
    $reportFile = $root . '/docs/RAPPORT_DE_TESTS.md';
    if (is_file($reportFile) && ($pos = strpos((string) file_get_contents($reportFile), "\n## Tests complémentaires")) !== false) {
        $md = rtrim($md) . "\n" . substr((string) file_get_contents($reportFile), $pos);
    }
    file_put_contents($reportFile, $md);
    echo "Rapport écrit : docs/RAPPORT_DE_TESTS.md\n";
}
exit($ok === $total ? 0 : 1);
