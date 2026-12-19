<?php
declare(strict_types=1);

/**
 * Messages SMS / WhatsApp (alertes au service visité, invitations des visiteurs).
 *
 * Principe : les messages sont d'abord inscrits dans la file `message_outbox` (dans la même
 * transaction que l'opération métier), puis envoyés à la fin de la requête ; les échecs sont
 * réessayés par la tâche planifiée (cron.php). Une panne du fournisseur ne bloque donc jamais
 * l'accueil : la notification dans l'application reste toujours créée.
 *
 * Le fournisseur se choisit dans .env (aucun identifiant n'est stocké en base) :
 *   MSG_SMS_DRIVER       = log | http | orange | twilio | none      (défaut : log)
 *   MSG_WHATSAPP_DRIVER  = log | whatsapp_cloud | twilio | none     (défaut : none)
 * Le pilote « log » n'envoie rien : il écrit les messages dans storage/logs/messages.log
 * (essais, formation, ou en attendant l'ouverture d'un compte chez un fournisseur).
 */

const MSG_CHANNELS = ['sms' => 'SMS', 'whatsapp' => 'WhatsApp'];
const MSG_DRIVERS = [
    'sms' => ['log' => 'Journal (aucun envoi)', 'http' => 'Passerelle HTTP générique', 'orange' => 'Orange SMS API', 'twilio' => 'Twilio', 'none' => 'Désactivé'],
    'whatsapp' => ['log' => 'Journal (aucun envoi)', 'whatsapp_cloud' => 'WhatsApp Business (Meta Cloud API)', 'twilio' => 'Twilio WhatsApp', 'none' => 'Désactivé'],
];
const MSG_MAX_ATTEMPTS = 4;
const MSG_MAX_AGE_HOURS = 6;

function msg_driver(string $channel): string
{
    $d = strtolower(trim((string) env($channel === 'sms' ? 'MSG_SMS_DRIVER' : 'MSG_WHATSAPP_DRIVER', $channel === 'sms' ? 'log' : 'none')));
    return isset(MSG_DRIVERS[$channel][$d]) ? $d : 'none';
}

/** Tables des messages présentes (base mise à jour par Database/migrate.php). */
function messaging_ready(): bool
{
    static $ready = null;
    return $ready ??= db_table_exists('message_outbox') && db_table_exists('action_tokens') && db_column_exists('users', 'notify_whatsapp');
}

function msg_channel_enabled(string $channel): bool
{
    return isset(MSG_CHANNELS[$channel]) && msg_driver($channel) !== 'none';
}

/** Numéro au format international E.164 (+2376XXXXXXXX), ou null s'il est inexploitable. */
function phone_e164(?string $raw): ?string
{
    $raw = trim((string) $raw);
    if ($raw === '') {
        return null;
    }
    $plus = str_starts_with($raw, '+');
    $digits = preg_replace('/\D/', '', $raw);
    if (!$plus && str_starts_with($digits, '00')) {
        $digits = substr($digits, 2);
        $plus = true;
    }
    $cc = preg_replace('/\D/', '', (string) setting('msg_country_code', '237')) ?: '237';
    if (!$plus) {
        // Numéro national (ex. 6 99 00 00 00 au Cameroun) ou déjà préfixé de l'indicatif sans « + »
        if (!(str_starts_with($digits, $cc) && strlen($digits) > 10)) {
            $digits = $cc . ltrim($digits, '0');
        }
    }
    return (strlen($digits) >= 8 && strlen($digits) <= 15) ? '+' . $digits : null;
}

/** Adresse absolue d'une page (liens envoyés par SMS / WhatsApp). */
function abs_url(string $page, array $params = []): string
{
    $base = config('url');
    if ($base === '' && isset($_SERVER['HTTP_HOST'])) {
        $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
        $base = (is_https() ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . $dir;
    }
    return rtrim($base, '/') . '/' . url($page, $params);
}

/** Lien « cliquer pour discuter » WhatsApp (envoi manuel depuis le poste, sans fournisseur). */
function whatsapp_link(?string $phone, string $text = ''): ?string
{
    $p = phone_e164($phone);
    return $p ? 'https://wa.me/' . substr($p, 1) . ($text !== '' ? '?text=' . rawurlencode($text) : '') : null;
}

/** Masque les jetons des liens (affichage de l'historique, conservation après envoi). */
function msg_redact(string $body): string
{
    return (string) preg_replace('/([?&]t=)[A-Za-z0-9]{6}[A-Za-z0-9]+/', '$1••••••', $body);
}

/**
 * Inscrit un message dans la file d'envoi. Retourne son identifiant, ou null si le canal est désactivé.
 * $meta : user_id, related_type, related_id.
 */
function msg_queue(string $channel, ?string $phone, string $body, array $meta = []): ?int
{
    if (!msg_channel_enabled($channel) || !messaging_ready()) {
        return null;
    }
    $to = phone_e164($phone);
    $id = insert('message_outbox', [
        'channel' => $channel,
        'recipient' => $to ?? mb_substr((string) $phone, 0, 30),
        'user_id' => $meta['user_id'] ?? null,
        'body' => $body,
        'status' => $to ? 'en_attente' : 'ignore',
        'last_error' => $to ? null : 'Numéro de téléphone invalide',
        'related_type' => $meta['related_type'] ?? null,
        'related_id' => $meta['related_id'] ?? null,
        'created_by' => user_id() ?: null,
    ]);
    if ($to) {
        msg_flush_at_shutdown();
    }
    return $id;
}

/** Envoi en fin de requête, après la validation de la transaction et l'envoi de la page. */
function msg_flush_at_shutdown(): void
{
    static $registered = false;
    if ($registered) {
        return;
    }
    $registered = true;
    register_shutdown_function(function (): void {
        if (PHP_SAPI !== 'cli' && function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        try {
            if (!db()->inTransaction()) {
                msg_send_pending(15);
            }
        } catch (Throwable $e) {
            error_log('Envoi des messages : ' . $e->getMessage());
        }
    });
}

/** Envoie les messages en attente (fin de requête, cron). Retourne [envoyés, échecs]. */
function msg_send_pending(int $limit = 50): array
{
    // Envois interrompus (coupure pendant l'appel au fournisseur)
    q("UPDATE message_outbox SET status = 'en_attente' WHERE status = 'en_cours' AND created_at < NOW() - INTERVAL 10 MINUTE AND attempts < ?", [MSG_MAX_ATTEMPTS]);
    // Une alerte trop ancienne n'a plus de sens (le visiteur est reparti)
    q("UPDATE message_outbox SET status = 'echec', last_error = 'Message trop ancien : non envoyé' WHERE status IN ('en_attente','en_cours') AND created_at < NOW() - INTERVAL ? HOUR", [MSG_MAX_AGE_HOURS]);
    $rows = all("SELECT * FROM message_outbox WHERE status = 'en_attente' AND (next_attempt_at IS NULL OR next_attempt_at <= NOW()) ORDER BY id LIMIT " . max(1, $limit));
    $sent = $failed = 0;
    foreach ($rows as $m) {
        if (q("UPDATE message_outbox SET status = 'en_cours', attempts = attempts + 1 WHERE id = ? AND status = 'en_attente'", [$m['id']])->rowCount() !== 1) {
            continue; // déjà pris par un autre processus
        }
        $m['attempts']++;
        try {
            [$ok, $info] = msg_dispatch($m);
        } catch (Throwable $e) {
            [$ok, $info] = [false, $e->getMessage()];
        }
        if ($ok) {
            update('message_outbox', ['status' => 'envoye', 'sent_at' => now(), 'provider_id' => mb_substr((string) $info, 0, 120), 'last_error' => null,
                'body' => msg_redact($m['body'])], 'id = ?', [$m['id']]);
            $sent++;
        } else {
            $final = $m['attempts'] >= MSG_MAX_ATTEMPTS;
            $delay = [1 => 2, 2 => 10, 3 => 30][$m['attempts']] ?? 60;
            update('message_outbox', [
                'status' => $final ? 'echec' : 'en_attente',
                'last_error' => mb_substr((string) $info, 0, 255),
                'next_attempt_at' => $final ? null : date('Y-m-d H:i:s', time() + $delay * 60),
            ], 'id = ?', [$m['id']]);
            $failed++;
            if ($final) {
                error_log("Message {$m['id']} ({$m['channel']} {$m['recipient']}) non envoyé : $info");
            }
        }
    }
    return [$sent, $failed];
}

/** Relance manuelle d'un message en échec (Administration → Messages). */
function msg_retry(int $id): void
{
    $m = one('SELECT * FROM message_outbox WHERE id = ?', [$id]);
    if (!$m || $m['status'] !== 'echec') {
        throw new BusinessRuleException('Seul un message en échec peut être renvoyé.');
    }
    // Le lien d'origine a été masqué ou a expiré : on renvoie le texte tel quel
    insert('message_outbox', ['channel' => $m['channel'], 'recipient' => $m['recipient'], 'user_id' => $m['user_id'], 'body' => $m['body'],
        'related_type' => $m['related_type'], 'related_id' => $m['related_id'], 'created_by' => user_id() ?: null]);
    update('message_outbox', ['status' => 'ignore', 'last_error' => 'Renvoyé (nouveau message)'], 'id = ?', [$id]);
    audit('renvoi_message', 'Administration', 'message', $id);
    msg_flush_at_shutdown();
}

/** @return array{0:bool,1:string} [succès, identifiant chez le fournisseur ou message d'erreur] */
function msg_dispatch(array $m): array
{
    $driver = msg_driver($m['channel']);
    return match ($driver) {
        'log' => msg_driver_log($m),
        'http' => msg_driver_http($m),
        'orange' => msg_driver_orange($m),
        'twilio' => msg_driver_twilio($m),
        'whatsapp_cloud' => msg_driver_whatsapp_cloud($m),
        default => [false, 'Canal désactivé'],
    };
}

function msg_driver_log(array $m): array
{
    $line = sprintf("[%s] %s %s : %s\n", date('Y-m-d H:i:s'), strtoupper($m['channel']), $m['recipient'], str_replace(["\r", "\n"], ['', ' / '], $m['body']));
    if (file_put_contents(config('storage_dir') . '/logs/messages.log', $line, FILE_APPEND | LOCK_EX) === false) {
        return [false, 'Écriture impossible dans storage/logs/messages.log'];
    }
    return [true, 'journal'];
}

/** Requête HTTP sortante (cURL si disponible). @return array{0:int,1:string} [code HTTP, corps] */
function msg_http(string $method, string $url, array $headers = [], ?string $body = null, ?string $userPwd = null): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        if ($userPwd !== null) {
            curl_setopt($ch, CURLOPT_USERPWD, $userPwd);
        }
        $resp = curl_exec($ch);
        if ($resp === false) {
            $err = curl_error($ch);
            throw new RuntimeException('Connexion au fournisseur impossible : ' . $err);
        }
        return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string) $resp];
    }
    if ($userPwd !== null) {
        $headers[] = 'Authorization: Basic ' . base64_encode($userPwd);
    }
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body ?? '', 'timeout' => 12, 'ignore_errors' => true]]);
    $resp = @file_get_contents($url, false, $ctx);
    if ($resp === false) {
        throw new RuntimeException('Connexion au fournisseur impossible (activez l\'extension PHP curl ou openssl).');
    }
    $code = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $mm)) {
            $code = (int) $mm[1];
        }
    }
    return [$code, (string) $resp];
}

function msg_http_error(int $code, string $resp): string
{
    $j = json_decode($resp, true);
    $detail = is_array($j) ? ($j['error']['message'] ?? $j['message'] ?? $j['requestError']['serviceException']['text'] ?? $j['requestError']['policyException']['text'] ?? '') : '';
    return 'Refus du fournisseur (HTTP ' . $code . ')' . ($detail !== '' ? ' : ' . $detail : ($resp !== '' ? ' : ' . mb_substr(strip_tags($resp), 0, 150) : ''));
}

/** Variables d'environnement obligatoires manquantes pour un pilote. */
function msg_missing_env(string $driver): array
{
    $req = [
        'http' => ['MSG_SMS_HTTP_URL'],
        'orange' => ['MSG_ORANGE_CLIENT_ID', 'MSG_ORANGE_CLIENT_SECRET', 'MSG_ORANGE_SENDER'],
        'twilio' => ['MSG_TWILIO_SID', 'MSG_TWILIO_TOKEN'],
        'whatsapp_cloud' => ['MSG_WA_TOKEN', 'MSG_WA_PHONE_NUMBER_ID'],
    ][$driver] ?? [];
    return array_values(array_filter($req, fn ($k) => trim((string) env($k, '')) === ''));
}

/**
 * Passerelle HTTP générique (opérateur local, agrégateur SMS…).
 * MSG_SMS_HTTP_URL, MSG_SMS_HTTP_METHOD (POST), MSG_SMS_HTTP_CONTENT_TYPE (application/json ou application/x-www-form-urlencoded),
 * MSG_SMS_HTTP_BODY (modèle), MSG_SMS_HTTP_HEADERS (« En-tête: valeur » séparés par |), MSG_SMS_HTTP_SUCCESS (texte attendu dans la réponse, facultatif).
 * Variables des modèles : {to} (+2376…), {to_digits} (2376…), {to_local} (6…), {message}, {sender}.
 */
function msg_driver_http(array $m): array
{
    if ($miss = msg_missing_env('http')) {
        return [false, 'Configuration incomplète : ' . implode(', ', $miss)];
    }
    $type = strtolower((string) env('MSG_SMS_HTTP_CONTENT_TYPE', 'application/json'));
    $cc = preg_replace('/\D/', '', (string) setting('msg_country_code', '237'));
    $digits = ltrim($m['recipient'], '+');
    $vars = ['to' => $m['recipient'], 'to_digits' => $digits, 'to_local' => str_starts_with($digits, $cc) ? substr($digits, strlen($cc)) : $digits,
        'message' => $m['body'], 'sender' => (string) env('MSG_SMS_SENDER', 'NEO')];
    $fill = function (string $tpl, callable $esc) use ($vars): string {
        return preg_replace_callback('/\{(to|to_digits|to_local|message|sender)\}/', fn ($x) => $esc($vars[$x[1]]), $tpl);
    };
    $url = $fill((string) env('MSG_SMS_HTTP_URL'), 'rawurlencode');
    $method = strtoupper((string) env('MSG_SMS_HTTP_METHOD', 'POST'));
    $body = null;
    if ($method !== 'GET') {
        $tpl = (string) env('MSG_SMS_HTTP_BODY', str_contains($type, 'json') ? '{"to":"{to}","from":"{sender}","text":"{message}"}' : 'to={to}&from={sender}&text={message}');
        $body = str_contains($type, 'json') ? $fill($tpl, fn ($v) => substr(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1)) : $fill($tpl, 'rawurlencode');
    }
    $headers = ['Content-Type: ' . $type, 'Accept: application/json'];
    foreach (array_filter(array_map('trim', explode('|', (string) env('MSG_SMS_HTTP_HEADERS', '')))) as $h) {
        $headers[] = $h;
    }
    [$code, $resp] = msg_http($method, $url, $headers, $body);
    $expect = (string) env('MSG_SMS_HTTP_SUCCESS', '');
    if ($code >= 200 && $code < 300 && ($expect === '' || str_contains($resp, $expect))) {
        return [true, 'http-' . $code];
    }
    return [false, msg_http_error($code, $resp)];
}

/** Orange SMS API (developer.orange.com) : MSG_ORANGE_CLIENT_ID, MSG_ORANGE_CLIENT_SECRET, MSG_ORANGE_SENDER (+237…), MSG_ORANGE_SENDER_NAME. */
function msg_driver_orange(array $m): array
{
    if ($miss = msg_missing_env('orange')) {
        return [false, 'Configuration incomplète : ' . implode(', ', $miss)];
    }
    static $token = null;
    if ($token === null) {
        [$code, $resp] = msg_http('POST', 'https://api.orange.com/oauth/v3/token',
            ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], 'grant_type=client_credentials',
            env('MSG_ORANGE_CLIENT_ID') . ':' . env('MSG_ORANGE_CLIENT_SECRET'));
        $token = $code === 200 ? (json_decode($resp, true)['access_token'] ?? '') : '';
        if ($token === '') {
            $token = null;
            return [false, 'Authentification Orange : ' . msg_http_error($code, $resp)];
        }
    }
    $sender = 'tel:' . phone_e164((string) env('MSG_ORANGE_SENDER'));
    $req = ['address' => 'tel:' . $m['recipient'], 'senderAddress' => $sender, 'outboundSMSTextMessage' => ['message' => $m['body']]];
    if ($name = trim((string) env('MSG_ORANGE_SENDER_NAME', ''))) {
        $req['senderName'] = $name;
    }
    [$code, $resp] = msg_http('POST', 'https://api.orange.com/smsmessaging/v1/outbound/' . rawurlencode($sender) . '/requests',
        ['Authorization: Bearer ' . $token, 'Content-Type: application/json', 'Accept: application/json'],
        json_encode(['outboundSMSMessageRequest' => $req], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    if ($code === 201 || $code === 200) {
        $j = json_decode($resp, true);
        return [true, (string) ($j['outboundSMSMessageRequest']['resourceURL'] ?? 'orange')];
    }
    if ($code === 401) {
        $token = null;
    }
    return [false, msg_http_error($code, $resp)];
}

/** Twilio (SMS et WhatsApp) : MSG_TWILIO_SID, MSG_TWILIO_TOKEN, MSG_TWILIO_FROM, MSG_TWILIO_WHATSAPP_FROM. */
function msg_driver_twilio(array $m): array
{
    if ($miss = msg_missing_env('twilio')) {
        return [false, 'Configuration incomplète : ' . implode(', ', $miss)];
    }
    $wa = $m['channel'] === 'whatsapp';
    $from = trim((string) env($wa ? 'MSG_TWILIO_WHATSAPP_FROM' : 'MSG_TWILIO_FROM', ''));
    if ($from === '') {
        return [false, 'Configuration incomplète : ' . ($wa ? 'MSG_TWILIO_WHATSAPP_FROM' : 'MSG_TWILIO_FROM')];
    }
    $sid = (string) env('MSG_TWILIO_SID');
    [$code, $resp] = msg_http('POST', 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($sid) . '/Messages.json',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query(['To' => ($wa ? 'whatsapp:' : '') . $m['recipient'], 'From' => ($wa ? 'whatsapp:' : '') . $from, 'Body' => $m['body']]),
        $sid . ':' . env('MSG_TWILIO_TOKEN'));
    if ($code >= 200 && $code < 300) {
        return [true, (string) (json_decode($resp, true)['sid'] ?? 'twilio')];
    }
    return [false, msg_http_error($code, $resp)];
}

/**
 * WhatsApp Business – Meta Cloud API : MSG_WA_TOKEN, MSG_WA_PHONE_NUMBER_ID, MSG_WA_API_VERSION (v21.0).
 * Un message à l'initiative de l'entreprise doit utiliser un modèle approuvé par Meta :
 * MSG_WA_TEMPLATE (défaut neo_alerte), MSG_WA_TEMPLATE_LANG (défaut fr), corps du modèle « NEO VISITEURS : {{1}} ».
 * MSG_WA_MODE=text envoie un texte libre (accepté uniquement dans les 24 h suivant un message du destinataire).
 */
function msg_driver_whatsapp_cloud(array $m): array
{
    if ($miss = msg_missing_env('whatsapp_cloud')) {
        return [false, 'Configuration incomplète : ' . implode(', ', $miss)];
    }
    $to = ltrim($m['recipient'], '+');
    if (strtolower((string) env('MSG_WA_MODE', 'template')) === 'text') {
        $payload = ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'text', 'text' => ['body' => $m['body'], 'preview_url' => true]];
    } else {
        // Les variables d'un modèle ne peuvent contenir ni retour à la ligne ni tabulation
        $text = mb_substr(trim((string) preg_replace('/\s*\n\s*/', ' – ', $m['body'])), 0, 1000);
        $payload = ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template', 'template' => [
            'name' => (string) env('MSG_WA_TEMPLATE', 'neo_alerte'), 'language' => ['code' => (string) env('MSG_WA_TEMPLATE_LANG', 'fr')],
            'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $text]]]],
        ]];
    }
    [$code, $resp] = msg_http('POST', 'https://graph.facebook.com/' . env('MSG_WA_API_VERSION', 'v21.0') . '/' . rawurlencode((string) env('MSG_WA_PHONE_NUMBER_ID')) . '/messages',
        ['Authorization: Bearer ' . env('MSG_WA_TOKEN'), 'Content-Type: application/json'], json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    if ($code >= 200 && $code < 300) {
        return [true, (string) (json_decode($resp, true)['messages'][0]['id'] ?? 'whatsapp')];
    }
    return [false, msg_http_error($code, $resp)];
}

/** État de la configuration, pour Administration → Messages et le diagnostic. */
function msg_config_status(): array
{
    $r = [];
    foreach (MSG_CHANNELS as $ch => $label) {
        $d = msg_driver($ch);
        $miss = msg_missing_env($d);
        if ($d === 'twilio' && trim((string) env($ch === 'whatsapp' ? 'MSG_TWILIO_WHATSAPP_FROM' : 'MSG_TWILIO_FROM', '')) === '') {
            $miss[] = $ch === 'whatsapp' ? 'MSG_TWILIO_WHATSAPP_FROM' : 'MSG_TWILIO_FROM';
        }
        $state = $d === 'none' ? 'warn' : ($miss ? 'error' : ($d === 'log' ? 'warn' : 'ok'));
        $detail = MSG_DRIVERS[$ch][$d] . ($miss ? ' – paramètres manquants dans .env : ' . implode(', ', $miss) : '')
            . ($d === 'log' ? ' : les messages sont écrits dans storage/logs/messages.log, rien n\'est envoyé' : '');
        $r[$ch] = [$label, $state, $detail, $d];
    }
    return $r;
}

// ---------------------------------------------------------------------
// Liens d'action à usage unique (ex. « Accepter / Refuser » depuis le téléphone)
// ---------------------------------------------------------------------

/** Crée un jeton ; seule son empreinte SHA-256 est conservée. Retourne le jeton en clair (à placer dans le lien). */
function action_token_create(string $purpose, int $entityId, int $userId, int $minutes): string
{
    $raw = bin2hex(random_bytes(24));
    insert('action_tokens', ['token_hash' => hash('sha256', $raw), 'purpose' => $purpose, 'entity_id' => $entityId, 'user_id' => $userId,
        'expires_at' => date('Y-m-d H:i:s', time() + $minutes * 60)]);
    return $raw;
}

/** Jeton correspondant (même expiré ou utilisé : la page l'indique), ou null. */
function action_token_find(string $raw, string $purpose): ?array
{
    if (!preg_match('/^[a-f0-9]{48}$/', $raw)) {
        return null;
    }
    $t = one('SELECT t.*, u.full_name, u.username, u.is_active, u.is_suspended FROM action_tokens t JOIN users u ON u.id = t.user_id WHERE t.token_hash = ? AND t.purpose = ?',
        [hash('sha256', $raw), $purpose]);
    if (!$t) {
        return null;
    }
    $t['expired'] = strtotime($t['expires_at']) < time();
    $t['used'] = $t['used_at'] !== null;
    $t['usable'] = !$t['expired'] && !$t['used'] && $t['is_active'] && !$t['is_suspended'];
    return $t;
}

function action_token_consume(int $id): void
{
    if (q('UPDATE action_tokens SET used_at = NOW(), used_ip = ? WHERE id = ? AND used_at IS NULL', [client_ip(), $id])->rowCount() !== 1) {
        throw new BusinessRuleException('Ce lien a déjà été utilisé.');
    }
}

/** Mise en page des pages publiques (sans menu ni connexion) : réponse au SMS, invitation du visiteur. */
function public_page(string $title, string $body, string $extraHead = ''): string
{
    return '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow"><title>' . e($title) . ' – ' . e(config('app_name')) . '</title>'
        . '<link rel="icon" href="' . e(asset('Assets/images/favicon.png')) . '" type="image/png"><meta name="theme-color" content="#8a3815">'
        . '<link rel="stylesheet" href="' . e(asset('Assets/vendor/bootstrap/css/bootstrap.min.css')) . '">'
        . '<link rel="stylesheet" href="Assets/vendor/bootstrap-icons/font/bootstrap-icons.min.css">'
        . '<link rel="stylesheet" href="' . e(asset('Assets/css/app.css')) . '">' . $extraHead . '</head>'
        . '<body class="login-page"><main class="login-card public-card shadow-lg"><div class="login-brand py-3">'
        . '<img src="' . e(asset('Assets/images/logo-neo.png')) . '" alt="NEO INDUSTRY SA" style="height:84px"><div class="small mt-1">NEO VISITEURS</div></div>'
        . '<div class="p-4">' . $body . '</div></main></body></html>';
}
