<?php
declare(strict_types=1);

/**
 * Tests de bout en bout par l'interface web : chaque parcours charge la vraie page,
 * remplit le vrai formulaire HTML (champs, jetons CSRF, valeurs par défaut) et le soumet
 * avec le compte de l'acteur concerné, puis vérifie le message affiché et l'état en base.
 *
 *   php tests/http_flows.php
 *
 * Base dédiée (DB_NAME + « _test ») recréée avec les données de démonstration.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
$root = dirname(__DIR__);
require_once $root . '/Config/environment.php';
$testDb = env('DB_NAME', 'neo_visiteurs') . '_test';
putenv("DB_NAME=$testDb");
// Messages SMS / WhatsApp : pilote « journal » (aucun envoi réel), lien des messages vers le serveur de test
putenv('MSG_SMS_DRIVER=log');
putenv('MSG_WHATSAPP_DRIVER=log');
putenv('APP_URL=http://127.0.0.1:8098');
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/Database/install.php") . ' --fresh --yes --demo > ' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'), $rc);
if ($rc !== 0) {
    exit("Échec de l'installation de la base de test.\n");
}
require $root . '/Includes/bootstrap.php';
q('UPDATE users SET must_change_password = 0');

$port = 8098;
$base = "http://127.0.0.1:$port/index.php";
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', $root, "$root/router.php"],
    [1 => ['file', config('storage_dir') . '/logs/test-server.log', 'a'], 2 => ['file', config('storage_dir') . '/logs/test-server.log', 'a']],
    $pipes, $root, array_merge(getenv(), ['DB_NAME' => $testDb, 'APP_DEBUG' => '1', 'MSG_SMS_DRIVER' => 'log', 'MSG_WHATSAPP_DRIVER' => 'log', 'APP_URL' => 'http://127.0.0.1:8098']));
usleep(700000);
register_shutdown_function(fn () => proc_terminate($proc));

// ---------------------------------------------------------------------
$pass = 0;
$fail = 0;
function ok(string $label, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    $cond ? $pass++ : $fail++;
    echo ($cond ? "\033[32m✔\033[0m " : "\033[31m✘\033[0m ") . $label . ($cond || $detail === '' ? '' : "\n      → " . $detail) . "\n";
}

function http(string $user, string $url, ?array $post = null, array $files = []): array
{
    global $base;
    static $jars = [];
    $jars[$user] ??= tempnam(sys_get_temp_dir(), 'jar');
    $ch = curl_init(str_starts_with($url, 'http') ? $url : $base . '?' . ltrim($url, '?'));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jars[$user], CURLOPT_COOKIEFILE => $jars[$user], CURLOPT_HEADER => true]);
    if ($post !== null) {
        if ($files) {
            $fields = [];
            foreach ($post as $k => $v) {
                if (is_array($v)) {
                    foreach (array_values($v) as $i => $vv) {
                        $fields[$k . '[' . $i . ']'] = $vv;
                    }
                } else {
                    $fields[$k] = $v;
                }
            }
            foreach ($files as $k => [$path, $mime]) {
                $fields[$k] = new CURLFile($path, $mime, basename($path));
            }
            curl_setopt($ch, CURLOPT_POSTFIELDS, $fields);
        } else {
            $parts = [];
            foreach ($post as $k => $v) {
                if (is_array($v)) {
                    foreach ($v as $kk => $vv) {
                        $parts[] = rawurlencode($k . (array_is_list($v) ? '[]' : '[' . $kk . ']')) . '=' . rawurlencode((string) $vv);
                    }
                } else {
                    $parts[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
                }
            }
            curl_setopt($ch, CURLOPT_POSTFIELDS, implode('&', $parts));
        }
    }
    $raw = (string) curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $headers = substr($raw, 0, $hs);
    preg_match('/^Location:\s*(\S+)/mi', $headers, $m);
    return ['code' => $code, 'headers' => $headers, 'body' => substr($raw, $hs), 'location' => $m[1] ?? null];
}

function login(string $user): void
{
    $r = http($user, 'page=login');
    preg_match('/name="_csrf" value="([^"]+)"/', $r['body'], $m);
    $r = http($user, 'page=login', ['_csrf' => $m[1] ?? '', 'username' => $user, 'password' => 'Neo@2026!']);
    ok("Connexion « $user »", str_contains((string) $r['location'], 'dashboard'));
}

/** Extrait un formulaire (action contenant $needle) et ses valeurs par défaut. */
function form_of(string $html, string $needle): ?array
{
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    foreach ($doc->getElementsByTagName('form') as $f) {
        $action = html_entity_decode($f->getAttribute('action'));
        if (str_starts_with($needle, '#') ? $f->getAttribute('id') !== substr($needle, 1) : !str_contains($action, $needle)) {
            continue;
        }
        $fields = [];
        $xp = new DOMXPath($doc);
        foreach ($xp->query('.//input|.//select|.//textarea', $f) as $el) {
            $name = $el->getAttribute('name');
            if ($name === '' || $el->hasAttribute('disabled')) {
                continue;
            }
            $multi = str_ends_with($name, '[]');
            $key = $multi ? substr($name, 0, -2) : $name;
            $tag = $el->nodeName;
            $type = strtolower($el->getAttribute('type'));
            if ($tag === 'input' && in_array($type, ['checkbox', 'radio'], true)) {
                if ($el->hasAttribute('checked')) {
                    $multi ? $fields[$key][] = $el->getAttribute('value') : $fields[$key] = $el->getAttribute('value');
                }
                continue;
            }
            if ($tag === 'input' && in_array($type, ['file', 'submit', 'button'], true)) {
                continue;
            }
            if ($tag === 'select') {
                $sel = [];
                foreach ($xp->query('.//option', $el) as $o) {
                    if ($o->hasAttribute('selected')) {
                        $sel[] = $o->getAttribute('value');
                    }
                }
                if (!$sel && !$el->hasAttribute('multiple')) {
                    $first = $xp->query('.//option', $el)->item(0);
                    $sel = $first ? [$first->getAttribute('value')] : [];
                }
                $el->hasAttribute('multiple') || $multi ? $fields[$key] = $sel : $fields[$key] = $sel[0] ?? '';
                continue;
            }
            $val = $tag === 'textarea' ? $el->textContent : $el->getAttribute('value');
            $multi ? $fields[$key][] = $val : $fields[$key] = $val;
        }
        return ['action' => $action, 'fields' => $fields];
    }
    return null;
}

/** Charge $page, remplit le formulaire $needle avec $values et le soumet. Retourne [réponse, message affiché]. */
function submit(string $user, string $page, string $needle, array $values = [], array $files = [], ?string $postTo = null): array
{
    $r = http($user, $page);
    $f = form_of($r['body'], $needle);
    if (!$f) {
        return [['code' => $r['code'], 'location' => null], "Formulaire « $needle » introuvable sur $page (HTTP {$r['code']})"];
    }
    $target = $postTo ? 'index.php?' . $postTo : $f['action'];
    $res = http($user, 'http://127.0.0.1:' . $GLOBALS['port'] . '/' . ltrim($target, '/'), array_merge($f['fields'], $values), $files);
    $msg = '';
    if ($res['location']) {
        $next = http($user, 'http://127.0.0.1:' . $GLOBALS['port'] . '/' . ltrim($res['location'], '/'));
        preg_match_all('/<div class="alert alert-(\w+)[^"]*"[^>]*>(.*?)<\/div>/s', $next['body'], $m, PREG_SET_ORDER);
        $msg = implode(' | ', array_map(fn ($x) => $x[1] . ': ' . trim(strip_tags($x[2])), $m));
    } else {
        $msg = 'HTTP ' . $res['code'] . ' ' . mb_substr(trim(strip_tags($res['body'])), 0, 300);
    }
    return [$res, $msg];
}
function success(array $s): bool
{
    return str_contains($s[1], 'success:') || str_contains($s[1], 'warning:');
}

$letter = sys_get_temp_dir() . '/lettre-test.pdf';
file_put_contents($letter, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
$png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
$dept = fn (string $c) => (string) val('SELECT id FROM departments WHERE code = ?', [$c]);
$zone = fn (string $c) => (string) val('SELECT id FROM zones WHERE code = ?', [$c]);

foreach (['assistante', 'dg', 'di', 'chefsecu', 'qhse', 'agent1', 'rh', 'superadmin', 'maint', 'com'] as $u) {
    login($u);
}

echo "\n— Visite programmée : circuit complet par l'interface —\n";
$s = submit('assistante', 'page=visits&action=new', 'action=save', [
    'organization' => 'Ambassade de test', 'category_id' => (string) val("SELECT id FROM visit_categories WHERE code='AUT_GOUV'"),
    'representative_name' => 'S.E. Test', 'representative_phone' => '+237 600 000 000', 'purpose' => 'Visite de courtoisie',
    'desired_date' => today(), 'desired_time' => '11:00', 'announced_count' => '3', 'host_department_id' => $dept('DG'),
], ['official_letter' => [$letter, 'application/pdf']]);
ok('Création de la demande avec lettre officielle', success($s), $s[1]);
$vid = (int) val('SELECT MAX(id) FROM visit_requests');
ok('Lettre officielle stockée', (bool) val('SELECT official_letter_path FROM visit_requests WHERE id = ?', [$vid]));
$s = submit('assistante', "page=visits&action=view&id=$vid", 'action=submit');
ok('Transmission à la DG', success($s) && val('SELECT status FROM visit_requests WHERE id = ?', [$vid]) === 'soumise', $s[1]);
$s = submit('dg', "page=visits&action=view&id=$vid", 'action=transmit');
ok('DG → Direction Industrielle', success($s), $s[1]);
$s = submit('chefsecu', "page=visits&action=view&id=$vid", 'action=opinion', ['opinion' => 'favorable', 'comment' => 'x']);
ok('Sécurité ne peut pas donner son avis avant la DI', !success($s), $s[1]);
foreach ([['di', 'Locaux prêts'], ['chefsecu', 'Badges prêts'], ['qhse', 'Induction prévue']] as [$who, $c]) {
    $s = submit($who, "page=visits&action=view&id=$vid", 'action=opinion', ['opinion' => 'favorable', 'comment' => $c, 'epi_required' => 'Casque']);
    ok("Avis favorable « $who »", success($s), $s[1]);
}
$s = submit('dg', "page=visits&action=view&id=$vid", 'action=decide', ['decision' => 'autorisation', 'authorized_count' => '3',
    'prestations' => ['salle', 'rafraichissements', 'couverture_audiovisuelle'], 'zones' => [$zone('ADM')], 'comment' => 'Accordé']);
ok('Autorisation de la DG', success($s) && val('SELECT status FROM visit_requests WHERE id = ?', [$vid]) === 'autorisee', $s[1]);
$s = submit('dg', "page=visits&action=view&id=$vid", 'action=note');
ok('Génération de la note officielle', success($s) && val('SELECT note_reference FROM visit_requests WHERE id = ?', [$vid]), $s[1]);
$r = http('dg', 'page=file&kind=note&id=' . $vid);
ok('Note PDF téléchargeable', $r['code'] === 200 && str_starts_with($r['body'], '%PDF'));
$tid = (int) val("SELECT t.id FROM visit_services_tasks t JOIN departments d ON d.id = t.department_id WHERE t.visit_request_id = ? AND d.code = 'SEC'", [$vid]);
$s = submit('chefsecu', "page=visits&action=view&id=$vid", 'action=task', ['task_id' => (string) $tid, 'status' => 'realise', 'observations' => 'Badges prêts']);
ok('Mise à jour d\'une tâche par le service', success($s), $s[1]);
$lt = (int) val('SELECT id FROM logistics_tasks WHERE visit_request_id = ? LIMIT 1', [$vid]);
login('assistante');
$s = submit('assistante', "page=logistics&visit=$vid", 'action=update', ['task_id' => (string) $lt, 'status' => 'realise', 'responsible_name' => 'Mme Assistante']);
ok('Logistique : tâche réalisée', $lt && success($s), $s[1]);
$s = submit('com', "page=communication&visit=$vid", 'action=update', ['status' => 'en_cours', 'agents' => 'Équipe COM', 'equipment' => 'Caméra']);
ok('Communication : couverture planifiée', success($s), $s[1]);
$s = submit('qhse', "page=qhse&action=visit&id=$vid", 'action=save_prep', ['epi_available' => '3', 'ready' => '1', 'epi_required' => 'Casque']);
ok('QHSE : préparation enregistrée', success($s), $s[1]);
$s = submit('qhse', "page=qhse&action=visit&id=$vid", 'action=save_induction', ['participants_count' => '3']);
ok('QHSE : induction confirmée', success($s), $s[1]);

echo "\n— Groupe et entrées —\n";
$s = submit('chefsecu', "page=groups&action=view&id=$vid", 'action=add', ['participants' => "MBALLA Pierre ; Conseiller ; 699000001 ; CNI-1\nNANA Sophie ; Attachée ; 699000002 ; CNI-2"]);
ok('Ajout de participants au groupe', success($s), $s[1]);
$pids = array_map('strval', array_column(all('SELECT id FROM visit_participants WHERE visit_request_id = ?', [$vid]), 'id'));
$s = submit('chefsecu', "page=groups&action=view&id=$vid", '#grpForm', ['participant_ids' => $pids, 'entry_point' => entry_points()[0]], [], "page=groups&action=group_entry&id=$vid");
ok('Entrée groupée avec badges', success($s) && (int) val('SELECT COUNT(*) FROM visitor_movements WHERE visit_request_id = ? AND exit_at IS NULL', [$vid]) >= 2, $s[1]);

$s = submit('chefsecu', "page=groups&action=view&id=$vid", '#grpForm', ['scope' => 'all', 'common_time' => '23:59', 'entry_point' => entry_points()[0]], [], "page=groups&action=group_exit&id=$vid");
ok('Groupe : heure commune dans le futur refusée', str_contains($s[1], 'danger:') && (int) val('SELECT COUNT(*) FROM visitor_movements WHERE visit_request_id = ? AND exit_at IS NOT NULL', [$vid]) === 0, $s[1]);
$t = date('H:i');
$s = submit('chefsecu', "page=groups&action=view&id=$vid", '#grpForm', ['scope' => 'all', 'common_time' => $t, 'entry_point' => entry_points()[0]], [], "page=groups&action=group_exit&id=$vid");
$ex = all('SELECT DISTINCT exit_at FROM visitor_movements WHERE visit_request_id = ?', [$vid]);
ok('Groupe : départ de tout le groupe à la même heure', success($s) && count($ex) === 1 && substr((string) $ex[0]['exit_at'], 11, 5) === $t
    && !val("SELECT COUNT(*) FROM badge_assignments ba JOIN visitor_movements m ON m.id = ba.movement_id WHERE m.visit_request_id = ? AND ba.returned_at IS NULL", [$vid]), $s[1]);

echo "\n— Visite spontanée —\n";
$s = submit('agent1', 'page=spontaneous&action=new', 'action=save', ['last_name' => 'Ekane', 'first_name' => 'Grace', 'organization' => 'Particulier',
    'id_type' => 'cni', 'id_number' => 'SP-555', 'motif' => 'demande_emploi', 'department_id' => $dept('RH'), 'transport_mode' => 'pieton', 'photo_data' => $png]);
ok('Enregistrement à l\'accueil (avec photo)', success($s), $s[1]);
$sid = (int) val('SELECT MAX(id) FROM spontaneous_visits');
ok('Photo rattachée au visiteur', (bool) val('SELECT v.current_photo_id FROM spontaneous_visits s JOIN visitors v ON v.id = s.visitor_id WHERE s.id = ?', [$sid]));
$s = submit('com', "page=spontaneous&action=view&id=$sid", 'action=decide', ['decision' => 'accept']);
ok('Un autre service ne peut pas répondre', !success($s), $s[1]);
$s = submit('rh', "page=spontaneous&action=view&id=$sid", 'action=decide', ['decision' => 'accept', 'comment' => 'Je la reçois']);
ok('Le service sollicité accepte', success($s) && val('SELECT status FROM spontaneous_visits WHERE id = ?', [$sid]) === 'acceptee', $s[1]);
$visitorId = (int) val('SELECT visitor_id FROM spontaneous_visits WHERE id = ?', [$sid]);
$badge = (string) val("SELECT id FROM badges WHERE status = 'disponible' ORDER BY id LIMIT 1");
$s = submit('agent1', "page=movements&action=entry&visitor_id=$visitorId&spontaneous_visit_id=$sid", 'action=entry', ['person_type' => 'visiteur',
    'visitor_id' => (string) $visitorId, 'spontaneous_visit_id' => (string) $sid, 'badge_id' => $badge, 'entry_point' => entry_points()[0]]);
ok('Entrée enregistrée au poste de garde', success($s) && val('SELECT COUNT(*) FROM visitor_movements WHERE visitor_id = ? AND exit_at IS NULL', [$visitorId]), $s[1]);
$mid = (int) val('SELECT id FROM visitor_movements WHERE visitor_id = ? AND exit_at IS NULL', [$visitorId]);
$s = submit('agent1', "page=movements&action=view&id=$mid", 'action=zone_check', ['zone_id' => $zone('PROD')]);
ok('Contrôle de zone non autorisée → refus + incident', str_contains($s[1], 'danger') || str_contains($s[1], 'warning'), $s[1]);
$s = submit('agent1', "page=movements&action=exit&id=$mid", 'action=exit', ['badge_return' => 'bon', 'exit_point' => entry_points()[0]]);
ok('Sortie enregistrée, badge restitué', success($s) && val('SELECT status FROM badges WHERE id = ?', [$badge]) === 'disponible', $s[1]);

echo "\n— Registre des visiteurs —\n";
/* Cas réel : visite enregistrée un jour précédent → absente de la liste « du jour », mais retrouvable partout */
q('UPDATE spontaneous_visits SET arrival_at = DATE_SUB(NOW(), INTERVAL 3 DAY) WHERE id = ?', [$sid]);
$ref = (string) val('SELECT reference FROM spontaneous_visits WHERE id = ?', [$sid]);
$h = http('rh', 'page=spontaneous')['body'];
ok('Liste des visites spontanées : période du jour annoncée', str_contains($h, 'Période affichée') && !str_contains($h, $ref));
$h = http('rh', 'page=spontaneous&q=Ekane')['body'];
ok('Recherche par nom dans les visites spontanées (toutes dates)', str_contains($h, $ref));
$h = http('rh', 'page=visitors')['body'];
ok('Registre des visiteurs (RH) : visiteur listé', str_contains($h, 'EKANE'));
$h = http('rh', "page=visitors&action=view&id=$visitorId")['body'];
ok('Fiche visiteur : visites rattachées', str_contains($h, 'Fiche visiteur') && str_contains($h, $ref));
$h = http('agent1', 'page=search&q=Grace')['body'];
ok('Recherche globale → fiche visiteur', str_contains($h, "page=visitors&amp;action=view&amp;id=$visitorId"));

echo "\n— Alerte SMS / WhatsApp au service visité —\n";
$msgLog = config('storage_dir') . '/logs/messages.log';
$logFrom = is_file($msgLog) ? filesize($msgLog) : 0;
$newLog = function () use ($msgLog, &$logFrom): string {
    for ($i = 0; $i < 20; $i++) {
        clearstatcache();
        $c = is_file($msgLog) ? (string) file_get_contents($msgLog, false, null, $logFrom) : '';
        if ($c !== '') {
            $logFrom += strlen($c);
            return $c;
        }
        usleep(150000);
    }
    return '';
};
q("UPDATE users SET phone = '6 99 11 22 33', notify_sms = 1, notify_whatsapp = 1 WHERE username = 'rh'");
$rhId = (int) val("SELECT id FROM users WHERE username = 'rh'");
$s = submit('agent1', 'page=spontaneous&action=new', 'action=save', ['last_name' => 'Tchoua', 'first_name' => 'Line', 'organization' => 'Cabinet LT',
    'id_type' => 'cni', 'id_number' => 'SMS-1', 'motif' => 'rencontre_responsable', 'department_id' => $dept('RH'), 'transport_mode' => 'pieton']);
$sid2 = (int) val('SELECT MAX(id) FROM spontaneous_visits');
ok('Visite spontanée : service prévenu par SMS et WhatsApp', str_contains($s[1], '2 message(s)'), $s[1]);
$log = $newLog();
ok('Message journalisé vers le numéro du responsable (+237)', substr_count($log, '+237699112233') === 2 && str_contains($log, 'TCHOUA Line'), $log);
preg_match_all('/page=respond&t=([a-f0-9]{48})/', $log, $tm);
$tokens = $tm[1];
ok('Lien personnel « Accepter / Refuser » dans chaque message (un lien par responsable)', count($tokens) === 2 && count(array_unique($tokens)) === 1);
ok('Jeton masqué dans l\'historique après envoi', !val("SELECT COUNT(*) FROM message_outbox WHERE body LIKE ?", ['%' . ($tokens[0] ?? 'x') . '%'])
    && (int) val("SELECT COUNT(*) FROM message_outbox WHERE related_type = 'spontaneous_visit' AND related_id = ? AND status = 'envoye'", [$sid2]) === 2);
$h = http('telephone', 'page=respond&t=' . str_repeat('a', 48));
ok('Lien inconnu refusé', $h['code'] === 404 && str_contains($h['body'], 'Lien invalide'));
$h = http('telephone', 'page=respond&t=' . ($tokens[0] ?? ''));
ok('Page de réponse sur le téléphone (sans connexion)', $h['code'] === 200 && str_contains($h['body'], 'Un visiteur vous attend') && str_contains($h['body'], 'TCHOUA Line'));
$f = form_of($h['body'], 'page=respond');
$r = http('telephone', 'page=respond&t=' . ($tokens[0] ?? ''), ['_csrf' => $f['fields']['_csrf'] ?? '', 'decision' => 'refuse', 'comment' => '']);
ok('Refus sans motif rejeté (lien toujours utilisable)', str_contains($r['body'], 'Réponse non enregistrée') && val('SELECT status FROM spontaneous_visits WHERE id = ?', [$sid2]) === 'en_attente'
    && !val('SELECT used_at FROM action_tokens WHERE token_hash = ?', [hash('sha256', $tokens[0] ?? '')]));
$r = http('telephone', 'page=respond&t=' . ($tokens[0] ?? ''), ['_csrf' => $f['fields']['_csrf'] ?? '', 'decision' => 'accept', 'comment' => '']);
ok('Acceptation depuis le téléphone', str_contains($r['body'], 'Visite acceptée') && val('SELECT status FROM spontaneous_visits WHERE id = ?', [$sid2]) === 'acceptee'
    && (int) val('SELECT host_decision_by FROM spontaneous_visits WHERE id = ?', [$sid2]) === $rhId);
ok('Décision journalisée au nom du responsable (lien SMS)', (bool) val("SELECT COUNT(*) FROM audit_logs WHERE action = 'decision_par_lien' AND entity_id = ? AND user_id = ? AND username LIKE '%lien SMS%'", [$sid2, $rhId]));
ok('Agent de sécurité informé de la décision', (bool) val("SELECT COUNT(*) FROM notifications n JOIN users u ON u.id = n.user_id WHERE u.username = 'agent1' AND n.title LIKE 'Entrée ACCEPTÉE : TCHOUA%'"));
$r = http('telephone', 'page=respond&t=' . ($tokens[1] ?? ''), ['_csrf' => $f['fields']['_csrf'] ?? '', 'decision' => 'refuse', 'comment' => 'Trop tard']);
ok('Lien réutilisé : demande déjà traitée, aucune modification', str_contains($r['body'], 'Visite déjà acceptée') && val('SELECT status FROM spontaneous_visits WHERE id = ?', [$sid2]) === 'acceptee');
$h = http('agent1', "page=spontaneous&action=view&id=$sid2")['body'];
ok('Fiche de visite : messages envoyés visibles par l\'agent', str_contains($h, 'Service prévenu sur téléphone') && str_contains($h, 'Envoyé'));
submit('agent1', 'page=spontaneous&action=new', 'action=save', ['last_name' => 'Kemajou', 'first_name' => 'Rita', 'motif' => 'demande_emploi',
    'department_id' => $dept('RH'), 'transport_mode' => 'pieton', 'without_id' => '1', 'without_id_justification' => 'Oubli']);
$sid3 = (int) val('SELECT MAX(id) FROM spontaneous_visits');
preg_match('/page=respond&t=([a-f0-9]{48})/', $newLog(), $tm);
q("UPDATE action_tokens SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE purpose = 'spontaneous_decision' AND entity_id = ?", [$sid3]);
$h = http('telephone', 'page=respond&t=' . ($tm[1] ?? ''))['body'];
ok('Lien expiré : plus de bouton « Accepter »', str_contains($h, 'Ce lien a expiré') && !str_contains($h, 'name="decision"'), mb_substr(strip_tags($h), 0, 400) . ' / ' . ($tm[1] ?? 'pas de jeton'));
q("UPDATE users SET notify_sms = 0, notify_whatsapp = 0 WHERE username = 'rh'");
$s = submit('agent1', 'page=spontaneous&action=new', 'action=save', ['last_name' => 'Ngo', 'first_name' => 'Anne', 'motif' => 'demande_stage',
    'department_id' => $dept('RH'), 'transport_mode' => 'pieton', 'without_id' => '1', 'without_id_justification' => 'Oubli']);
ok('Alertes désactivées dans le profil : aucun message', str_ends_with($s[1], 'notifié.') || !str_contains($s[1], 'message(s)'), $s[1]);
q("UPDATE users SET notify_sms = 1 WHERE username = 'rh'");

echo "\n— Pré-enregistrement avec QR code —\n";
$s = submit('rh', 'page=invitations&action=new', 'action=save', ['last_name' => 'Fotso', 'first_name' => 'Paul', 'organization' => 'Audit Conseil',
    'phone' => '677 00 11 22', 'host_user_id' => (string) $rhId, 'motif' => 'rencontre_professionnelle', 'expected_date' => today(), 'expected_time' => '10:00', 'channels' => ['sms']]);
$inv = one('SELECT * FROM invitations ORDER BY id DESC LIMIT 1');
ok('Visiteur pré-enregistré par la personne visitée', success($s) && $inv && str_contains($s[1], invitation_code_display($inv['code'])), $s[1]);
ok('Code d\'accès sans caractères ambigus', (bool) preg_match('/^[' . INVITATION_CODE_ALPHABET . ']{8}$/', (string) ($inv['code'] ?? '')));
$log = $newLog();
ok('Invitation envoyée par SMS au visiteur (code + lien du QR code)', str_contains($log, '+237677001122') && str_contains($log, invitation_code_display($inv['code'])) && str_contains($log, 'page=invitation&t=' . $inv['access_token']), $log);
$h = http('visiteur', 'page=invitation&t=' . $inv['access_token']);
ok('Page du visiteur : QR code et code d\'accès', $h['code'] === 200 && str_contains($h['body'], 'data-qr="' . $inv['code'] . '"') && str_contains($h['body'], 'qrcode.js'));
ok('Page du visiteur : lien inconnu refusé', http('visiteur', 'page=invitation&t=' . str_repeat('0', 64))['code'] === 404);
$h = http('rh', 'page=invitations')['body'];
ok('Liste « Attendus aujourd\'hui »', str_contains($h, 'FOTSO Paul'));
ok('Invitation invisible pour un autre service', http('com', 'page=invitations&action=view&id=' . $inv['id'])['code'] === 404);
$h = http('agent1', 'page=invitations&action=scan')['body'];
ok('Accueil : page de scan (douchette / caméra)', str_contains($h, 'scan-code') && str_contains($h, 'jsQR.js') && str_contains($h, 'FOTSO Paul'));
$r = http('agent1', 'page=invitations&action=checkin&code=ZZZZ-ZZZZ');
ok('Code inconnu refusé', str_contains((string) $r['location'], 'action=scan'));
$azerty = strtolower(strtr($inv['code'], ['1' => '&', '2' => 'é', '3' => '"', '4' => "'", '5' => '(', '6' => '-', '7' => 'è', '8' => '_', '9' => 'ç']));
$h = http('agent1', 'page=invitations&action=checkin&code=' . rawurlencode($azerty))['body'];
ok('Code lu par une douchette sur clavier AZERTY reconnu', str_contains($h, 'INVITATION VALABLE'), $azerty);
$s = submit('agent1', 'page=invitations&action=checkin&id=' . $inv['id'], 'action=checkin', ['id_type' => 'cni', 'id_number' => 'INV-CNI-1', 'photo_data' => $png]);
$sv = one('SELECT * FROM spontaneous_visits ORDER BY id DESC LIMIT 1');
ok('Arrivée : visite créée déjà acceptée par l\'hôte', success($s) && $sv['status'] === 'acceptee' && (int) $sv['host_decision_by'] === $rhId
    && str_contains((string) $s[0]['location'], 'action=entry') && str_contains((string) $s[0]['location'], 'spontaneous_visit_id=' . $sv['id']), $s[1]);
ok('Invitation marquée « arrivé », pièce enregistrée', val('SELECT status FROM invitations WHERE id = ?', [$inv['id']]) === 'arrivee'
    && val('SELECT id_number FROM visitors WHERE id = ?', [$inv['visitor_id']]) === 'INV-CNI-1');
ok('Hôte prévenu de l\'arrivée (application + SMS)', (bool) val("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND title LIKE 'Votre visiteur est arrivé : FOTSO%'", [$rhId])
    && str_contains($newLog(), 'votre visiteur FOTSO Paul'));
ok('Aucune demande d\'accord envoyée au service (déjà accepté)', !val("SELECT COUNT(*) FROM message_outbox WHERE related_type = 'spontaneous_visit' AND related_id = ?", [$sv['id']]));
$h = http('agent1', 'page=invitations&action=checkin&id=' . $inv['id'])['body'];
ok('Second passage le même jour refusé', str_contains($h, 'INVITATION NON VALABLE') && str_contains($h, 'déjà été enregistrée'));
$badge = (string) val("SELECT id FROM badges WHERE status = 'disponible' ORDER BY id LIMIT 1");
$s = submit('agent1', "page=movements&action=entry&visitor_id={$inv['visitor_id']}&person_type=visiteur&spontaneous_visit_id={$sv['id']}", 'action=entry', ['badge_id' => $badge, 'entry_point' => entry_points()[0]]);
ok('Entrée et badge enregistrés ensuite au poste de garde', success($s) && val('SELECT COUNT(*) FROM visitor_movements WHERE spontaneous_visit_id = ? AND exit_at IS NULL', [$sv['id']]), $s[1]);
$s = submit('rh', 'page=invitations&action=new', 'action=save', ['last_name' => 'Abena', 'first_name' => 'Cyr', 'phone' => '+237 655 44 33 22',
    'host_user_id' => (string) $rhId, 'motif' => 'autre', 'motif_details' => 'Audit', 'expected_date' => date('Y-m-d', strtotime('+1 day')), 'valid_to' => date('Y-m-d', strtotime('+3 days')), 'channels' => ['sms', 'whatsapp']]);
$inv2 = one('SELECT * FROM invitations ORDER BY id DESC LIMIT 1');
ok('Invitation sur plusieurs jours, envoyée par SMS et WhatsApp', success($s) && $inv2['sent_channels'] === 'sms,whatsapp' && $inv2['valid_to'] > $inv2['expected_date'], $s[1]);
$h = http('agent1', 'page=invitations&action=checkin&code=' . $inv2['code'])['body'];
ok('Code pas encore valable la veille', str_contains($h, 'pas encore valable'));
$newLog();
$s = submit('rh', 'page=invitations&action=view&id=' . $inv2['id'], 'action=cancel', ['reason' => 'Audit reporté', 'tell_visitor' => '1']);
ok('Annulation : visiteur prévenu, code désactivé', success($s) && val('SELECT status FROM invitations WHERE id = ?', [$inv2['id']]) === 'annulee' && str_contains($newLog(), 'est annulée'), $s[1]);
ok('Page du visiteur : invitation annulée', str_contains(http('visiteur', 'page=invitation&t=' . $inv2['access_token'])['body'], 'annulée'));
$s = submit('rh', 'page=invitations&action=new', 'action=save', ['last_name' => 'Hier', 'first_name' => 'Test', 'host_user_id' => (string) $rhId,
    'motif' => 'rencontre_professionnelle', 'expected_date' => date('Y-m-d', strtotime('-1 day'))]);
ok('Date passée refusée', str_contains($s[1], 'danger:'), $s[1]);

echo "\n— Administration des messages —\n";
$h = http('superadmin', 'page=admin&action=messages')['body'];
ok('Historique des messages, jetons masqués', str_contains($h, 'Messages des 7 derniers jours') && !str_contains($h, $inv['access_token']) && !str_contains($h, $tokens[0] ?? 'zz'));
$s = submit('superadmin', 'page=admin&action=messages', 'action=msg_test', ['phone' => '699000099', 'channel' => 'sms']);
ok('Message d\'essai', success($s) && str_contains($s[1], 'journal'), $s[1]);
$h = http('superadmin', 'page=admin&action=diagnostic')['body'];
ok('Diagnostic : base à jour, état des messages', !str_contains($h, 'Mise à jour de la base de données disponible') && str_contains($h, 'Journal (aucun envoi)'));
$s = submit('rh', 'page=profile', 'action=contact', ['phone' => '6 99 11 22 33', 'notify_whatsapp' => '1']);
ok('Profil : préférences d\'alerte enregistrées', success($s) && (int) val('SELECT notify_whatsapp FROM users WHERE id = ?', [$rhId]) === 1, $s[1]);
$s = submit('rh', 'page=profile', 'action=contact', ['phone' => 'abc']);
ok('Profil : numéro invalide refusé', str_contains($s[1], 'danger:'), $s[1]);

echo "\n— Prestataires —\n";
$cid = (int) val("SELECT id FROM contractors WHERE name LIKE 'SOGEMI%'");
$s = submit('chefsecu', "page=contractors&action=new_worker&contractor_id=$cid", 'action=save_worker', ['last_name' => 'Abega', 'first_name' => 'Thomas',
    'id_type' => 'cni', 'id_number' => 'W-HTTP-1', 'function_title' => 'Électricien', 'photo_data' => $png]);
ok('Création d\'un travailleur', success($s), $s[1]);
$wid = (int) val("SELECT id FROM contractor_workers WHERE id_number = 'W-HTTP-1'");
$s = submit('qhse', "page=qhse&action=new_record&worker_id=$wid", 'action=save_record', ['record_type' => 'formation_securite', 'label' => 'Formation sécurité NEO',
    'valid_until' => date('Y-m-d', strtotime('+1 year')), 'status' => 'valide', 'is_mandatory' => '1']);
ok('QHSE : formation sécurité vérifiée', success($s), $s[1]);
$s = submit('maint', "page=contractors&action=new_authorization&worker_id=$wid", 'action=save_authorization', ['activity' => 'Câblage', 'start_date' => today(),
    'end_date' => date('Y-m-d', strtotime('+20 days')), 'zones' => [$zone('PROD')]]);
ok('Demande d\'autorisation par le référent', success($s), $s[1]);
$aid = (int) val('SELECT MAX(id) FROM contractor_authorizations WHERE worker_id = ?', [$wid]);
if (val('SELECT status FROM contractor_authorizations WHERE id = ?', [$aid]) === 'en_preparation') {
    $s = submit('maint', "page=contractors&action=authorization&id=$aid", 'action=auth_transition', ['to' => 'en_attente_validation']);
}
ok('Soumission à validation', val('SELECT status FROM contractor_authorizations WHERE id = ?', [$aid]) === 'en_attente_validation');
$s = submit('di', "page=contractors&action=authorization&id=$aid", 'action=auth_transition', ['to' => 'autorise']);
ok('Validation de l\'autorisation', success($s) && val('SELECT status FROM contractor_authorizations WHERE id = ?', [$aid]) === 'autorise', $s[1]);

echo "\n— Véhicules, livraisons, incidents —\n";
$s = submit('agent1', 'page=vehicles&action=entry&plate=CE777XY', 'action=entry', ['plate' => 'CE 777 XY', 'driver_name' => 'MOUSSA Ali', 'motif' => 'maintenance',
    'department_id' => $dept('MAINT'), 'category' => 'utilitaire', 'entry_point' => entry_points()[0]]);
ok('Entrée de véhicule', success($s) || str_contains((string) ($s[0]['location'] ?? ''), 'vehicles'), $s[1]);
$vmid = (int) val("SELECT vm.id FROM vehicle_movements vm JOIN vehicles v ON v.id = vm.vehicle_id WHERE v.plate = 'CE777XY' AND vm.exit_at IS NULL");
ok('Mouvement de véhicule créé', $vmid > 0);
$s = submit('agent1', 'page=vehicles&action=view&id=' . val('SELECT vehicle_id FROM vehicle_movements WHERE id = ?', [$vmid]), 'action=exit');
ok('Sortie de véhicule', success($s), $s[1]);
$did = (int) val('SELECT MAX(id) FROM deliveries');
$s = submit('superadmin', "page=deliveries&action=view&id=$did", 'action=receive', ['result' => 'recue', 'received_quantity' => '200 sacs', 'receiver_name' => 'Magasinier']);
ok('Réception de livraison confirmée', success($s) && val('SELECT status FROM deliveries WHERE id = ?', [$did]) === 'recue', $s[1]);
$s = submit('agent1', 'page=incidents&action=new', 'action=save', ['incident_type' => 'dommage', 'nature' => 'Barrière endommagée',
    'description' => 'Un camion a heurté la barrière du portail 2.', 'severity' => 'faible', 'location' => 'Portail 2']);
ok('Déclaration d\'incident', success($s), $s[1]);
$iid = (int) val('SELECT MAX(id) FROM incidents');
$s = submit('chefsecu', "page=incidents&action=view&id=$iid", 'action=status', ['status' => 'cloture', 'comment' => 'Barrière réparée']);
ok('Clôture d\'incident par le responsable', success($s) && val('SELECT status FROM incidents WHERE id = ?', [$iid]) === 'cloture', $s[1]);

echo "\n— Badges, zones —\n";
$s = submit('chefsecu', 'page=badges&action=new', 'action=save', ['number' => 'V-900', 'category' => 'visiteur']);
ok('Création de badge', success($s), $s[1]);

echo "\n— Administration et compte —\n";
$s = submit('superadmin', 'page=admin&action=new_user', 'action=save_user', ['username' => 'agent2', 'full_name' => 'Agent Deux',
    'department_id' => $dept('SEC'), 'roles' => [(string) val("SELECT id FROM roles WHERE code = 'SEC_AGENT'")], 'password' => 'Agent2#Securite']);
ok('Création d\'un utilisateur multi-rôle', success($s), $s[1]);
$newId = (int) val("SELECT id FROM users WHERE username = 'agent2'");
$s = submit('superadmin', "page=admin&action=user&id=$newId", 'action=user_perms', ['perm[' . val("SELECT id FROM permissions WHERE code='movements.correct'") . ']' => 'grant']);
ok('Permission individuelle accordée', success($s) && user_can($newId, 'movements.correct'), $s[1]);
$s = submit('superadmin', "page=admin&action=user&id=$newId", 'action=user_status', ['op' => 'suspend', 'reason' => 'Test']);
ok('Suspension d\'un compte', success($s) && (int) val('SELECT is_suspended FROM users WHERE id = ?', [$newId]) === 1, $s[1]);
$s = submit('superadmin', 'page=admin&action=settings', 'action=save_settings', ['s[presence_alert_hour]' => '20:00']);
ok('Modification d\'un paramètre', success($s) && val("SELECT setting_value FROM system_settings WHERE setting_key = 'presence_alert_hour'") === '20:00', $s[1]);
$s = submit('superadmin', 'page=admin&action=backups', 'action=backup');
ok('Sauvegarde depuis l\'interface', success($s), $s[1]);
$s = submit('com', 'page=profile', 'action=password', ['current_password' => 'Neo@2026!', 'new_password' => 'Media#Nouveau2026', 'confirm_password' => 'Media#Nouveau2026']);
ok('Changement de mot de passe', success($s) && password_verify('Media#Nouveau2026', (string) val("SELECT password_hash FROM users WHERE username='com'")), $s[1]);

$log = (string) @file_get_contents(config('storage_dir') . '/logs/php-errors.log');
echo "\nRésultat : $pass réussis, $fail échecs\n";
exit($fail ? 1 : 0);
