<?php
declare(strict_types=1);

/**
 * Fonctions utilitaires communes : configuration, base de données, sécurité,
 * affichage, journalisation, notifications, fichiers.
 */

/** Exception levée quand une règle de gestion interdit l'opération. */
final class BusinessRuleException extends RuntimeException
{
}

// ---------------------------------------------------------------------
// Configuration
// ---------------------------------------------------------------------

function config(?string $key = null, mixed $default = null): mixed
{
    static $cfg = null;
    if ($cfg === null) {
        $cfg = require dirname(__DIR__) . '/Config/config.php';
    }
    if ($key === null) {
        return $cfg;
    }
    return $cfg[$key] ?? $default;
}

function setting(string $key, ?string $default = null): ?string
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            foreach (all('SELECT setting_key, setting_value FROM system_settings') as $r) {
                $cache[$r['setting_key']] = $r['setting_value'];
            }
        } catch (Throwable) {
            // base indisponible : valeurs par défaut
        }
    }
    return $cache[$key] ?? $default;
}

// ---------------------------------------------------------------------
// Base de données
// ---------------------------------------------------------------------

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function one(string $sql, array $params = []): ?array
{
    $r = q($sql, $params)->fetch();
    return $r === false ? null : $r;
}

function all(string $sql, array $params = []): array
{
    return q($sql, $params)->fetchAll();
}

function val(string $sql, array $params = []): mixed
{
    $v = q($sql, $params)->fetchColumn();
    return $v === false ? null : $v;
}

function insert(string $table, array $data): int
{
    $cols = array_keys($data);
    $sql = sprintf(
        'INSERT INTO `%s` (%s) VALUES (%s)',
        $table,
        implode(',', array_map(fn ($c) => "`$c`", $cols)),
        implode(',', array_map(fn ($c) => ':' . $c, $cols))
    );
    q($sql, array_combine(array_map(fn ($c) => ':' . $c, $cols), array_values($data)));
    return (int) db()->lastInsertId();
}

function update(string $table, array $data, string $where, array $params = []): int
{
    if (!$data) {
        return 0;
    }
    $set = [];
    $p = [];
    foreach ($data as $c => $v) {
        $set[] = "`$c` = ?";
        $p[] = $v;
    }
    $st = q(sprintf('UPDATE `%s` SET %s WHERE %s', $table, implode(', ', $set), $where), array_merge($p, array_values($params)));
    return $st->rowCount();
}

/** Exécute $fn dans une transaction (imbrication tolérée). */
function tx(callable $fn): mixed
{
    $pdo = db();
    if ($pdo->inTransaction()) {
        return $fn();
    }
    $pdo->beginTransaction();
    try {
        $r = $fn();
        $pdo->commit();
        return $r;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/** Référence séquentielle atomique : VIS-2026-0001 */
function next_reference(string $prefix): string
{
    return tx(function () use ($prefix) {
        $year = (int) date('Y');
        q('INSERT INTO reference_sequences (prefix, year, seq_value) VALUES (?, ?, 0)
           ON DUPLICATE KEY UPDATE seq_value = seq_value', [$prefix, $year]);
        $v = (int) val('SELECT seq_value FROM reference_sequences WHERE prefix = ? AND year = ? FOR UPDATE', [$prefix, $year]) + 1;
        q('UPDATE reference_sequences SET seq_value = ? WHERE prefix = ? AND year = ?', [$v, $prefix, $year]);
        return sprintf('%s-%d-%04d', $prefix, $year, $v);
    });
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function today(): string
{
    return date('Y-m-d');
}

// ---------------------------------------------------------------------
// Requête HTTP, navigation, messages
// ---------------------------------------------------------------------

function e(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $page, array $params = []): string
{
    $params = array_filter($params, fn ($v) => $v !== null && $v !== '');
    return 'index.php?' . http_build_query(['page' => $page] + $params);
}

function redirect(string $page, array $params = []): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Location: ' . url($page, $params));
    exit;
}

function redirect_back(string $fallbackPage = 'dashboard'): never
{
    $ref = $_SERVER['HTTP_REFERER'] ?? '';
    $parts = parse_url($ref);
    $refHost = isset($parts['host']) ? $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') : null;
    if ($ref !== '' && $refHost !== null && strcasecmp($refHost, (string) ($_SERVER['HTTP_HOST'] ?? '')) === 0 && isset($parts['query'])) {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Location: index.php?' . $parts['query']);
        exit;
    }
    redirect($fallbackPage);
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function input(string $key, mixed $default = null): mixed
{
    $v = $_POST[$key] ?? $_GET[$key] ?? $default;
    if (is_string($v)) {
        $v = trim($v);
        return $v === '' ? $default : $v;
    }
    return $v;
}

function input_int(string $key): ?int
{
    $v = input($key);
    return ($v !== null && is_numeric($v)) ? (int) $v : null;
}

function input_date(string $key): ?string
{
    $v = input($key);
    if ($v === null) {
        return null;
    }
    $d = DateTime::createFromFormat('Y-m-d', (string) $v);
    return ($d && $d->format('Y-m-d') === $v) ? $v : null;
}

function input_time(string $key): ?string
{
    $v = input($key);
    if ($v === null || !preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', (string) $v)) {
        return null;
    }
    return strlen($v) === 5 ? $v . ':00' : $v;
}

function input_datetime(string $key): ?string
{
    $v = input($key);
    if ($v === null) {
        return null;
    }
    $v = str_replace('T', ' ', (string) $v);
    foreach (['Y-m-d H:i', 'Y-m-d H:i:s'] as $f) {
        $d = DateTime::createFromFormat($f, $v);
        if ($d && $d->format($f) === $v) {
            return $d->format('Y-m-d H:i:s');
        }
    }
    return null;
}

/** Vérifie les champs obligatoires ; lève une exception métier listant les manquants. */
function require_fields(array $labels): void
{
    $missing = [];
    foreach ($labels as $key => $label) {
        $v = input($key);
        if ($v === null || (is_array($v) && $v === [])) {
            $missing[] = $label;
        }
    }
    if ($missing) {
        throw new BusinessRuleException('Champs obligatoires manquants : ' . implode(', ', $missing) . '.');
    }
}

function valid_email(?string $v): bool
{
    return $v === null || filter_var($v, FILTER_VALIDATE_EMAIL) !== false;
}

function flash(string $type, string $message): void
{
    $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array
{
    $f = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $f;
}

function remember_old_input(): void
{
    $_SESSION['_old'] = array_diff_key($_POST, ['_csrf' => 1, 'password' => 1, 'new_password' => 1, 'photo_data' => 1]);
}

function old(string $key, mixed $default = ''): mixed
{
    return $_SESSION['_old_current'][$key] ?? $default;
}

function abort(int $code, string $message = ''): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    $title = match ($code) { 403 => 'Accès refusé', 404 => 'Page introuvable', default => 'Erreur' };
    echo '<!doctype html><html lang="fr"><head><meta charset="utf-8"><title>' . e($title) . '</title>'
        . '<link rel="icon" href="favicon.ico"><link rel="stylesheet" href="Assets/vendor/bootstrap/css/bootstrap.min.css"><link rel="stylesheet" href="Assets/css/app.css"></head><body>'
        . '<div class="container py-5 text-center"><img src="Assets/images/logo-neo.png" alt="NEO INDUSTRY SA" height="110" class="mb-3"><h1 class="display-5 text-primary">' . $code . '</h1><p class="lead">' . e($title) . '</p>'
        . '<p>' . e($message) . '</p><a class="btn btn-primary" href="index.php">Retour à l\'accueil</a></div></body></html>';
    exit;
}

/**
 * Erreur technique : journalisation avec un code de référence, puis page 500.
 * Le détail technique est affiché en mode débogage, ou à un administrateur connecté depuis le réseau interne,
 * pour permettre le diagnostic sans consulter les fichiers du serveur.
 */
function report_fatal(Throwable|array $e): never
{
    $ref = 'ERR-' . date('Ymd-His') . '-' . strtoupper(bin2hex(random_bytes(2)));
    if ($e instanceof Throwable) {
        $detail = $e::class . ' : ' . $e->getMessage() . ' (' . str_replace(APP_ROOT . DIRECTORY_SEPARATOR, '', $e->getFile()) . ':' . $e->getLine() . ')';
        $trace = $e->getTraceAsString();
    } else {
        $detail = 'Erreur fatale PHP : ' . $e['message'] . ' (' . str_replace(APP_ROOT . DIRECTORY_SEPARATOR, '', $e['file']) . ':' . $e['line'] . ')';
        $trace = '';
    }
    error_log("[$ref] " . $detail . ' – ' . ($_SERVER['REQUEST_METHOD'] ?? 'CLI') . ' ' . ($_SERVER['REQUEST_URI'] ?? '') . ($trace ? "\n" . $trace : ''));
    $showDetail = (bool) config('debug');
    if (!$showDetail) {
        try {
            $showDetail = function_exists('user_id') && user_id() && is_internal_network() && can('admin.settings');
        } catch (Throwable) {
            $showDetail = false;
        }
    }
    abort(500, 'Une erreur technique est survenue. Référence : ' . $ref . '.'
        . ($showDetail ? ' Détail : ' . $detail : ' Communiquez cette référence à l\'administrateur.'));
}

/** URL d'un fichier statique avec sa version (date de modification) : le navigateur recharge le fichier après chaque mise à jour. */
function asset(string $path): string
{
    $abs = APP_ROOT . '/' . ltrim($path, '/');
    return $path . (is_file($abs) ? '?v=' . filemtime($abs) : '');
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 45);
}

function user_agent(): string
{
    return substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? 'cli'), 0, 255);
}

function ip_in_cidr(string $ip, string $cidr): bool
{
    if (!str_contains($cidr, '/')) {
        $cidr .= str_contains($cidr, ':') ? '/128' : '/32';
    }
    [$subnet, $bits] = explode('/', $cidr, 2);
    $ipBin = @inet_pton($ip);
    $subBin = @inet_pton($subnet);
    if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
        return false;
    }
    $bits = (int) $bits;
    $bytes = intdiv($bits, 8);
    $rem = $bits % 8;
    if (substr($ipBin, 0, $bytes) !== substr($subBin, 0, $bytes)) {
        return false;
    }
    if ($rem === 0) {
        return true;
    }
    $mask = chr((0xFF << (8 - $rem)) & 0xFF);
    return (($ipBin[$bytes] & $mask) === ($subBin[$bytes] & $mask));
}

function is_internal_network(): bool
{
    if (PHP_SAPI === 'cli') {
        return true;
    }
    foreach (config('internal_networks') as $cidr) {
        if (ip_in_cidr(client_ip(), $cidr)) {
            return true;
        }
    }
    return false;
}

// ---------------------------------------------------------------------
// CSRF
// ---------------------------------------------------------------------

function csrf_token(): string
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_verify(): void
{
    $sent = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        abort(403, 'Jeton de sécurité invalide ou expiré. Rechargez la page et réessayez.');
    }
}

// ---------------------------------------------------------------------
// Affichage
// ---------------------------------------------------------------------

function label(string $group, ?string $key): string
{
    if ($key === null) {
        return '';
    }
    return LABELS[$group][$key][0] ?? $key;
}

function status_badge(string $group, ?string $key): string
{
    if ($key === null || $key === '') {
        return '<span class="text-muted">—</span>';
    }
    [$text, $color] = LABELS[$group][$key] ?? [$key, 'secondary'];
    $textClass = in_array($color, ['warning', 'info', 'light'], true) ? ' text-dark' : '';
    return '<span class="badge bg-' . e($color) . $textClass . '">' . e($text) . '</span>';
}

function options(array $items, mixed $selected = null, bool $withEmpty = true, string $emptyLabel = '— Sélectionner —'): string
{
    $html = $withEmpty ? '<option value="">' . e($emptyLabel) . '</option>' : '';
    $selected = is_array($selected) ? array_map('strval', $selected) : [(string) $selected];
    foreach ($items as $value => $text) {
        if (is_array($text)) {
            $text = $text[0];
        }
        $sel = in_array((string) $value, $selected, true) ? ' selected' : '';
        $html .= '<option value="' . e($value) . '"' . $sel . '>' . e($text) . '</option>';
    }
    return $html;
}

function label_options(string $group, mixed $selected = null, bool $withEmpty = true): string
{
    return options(array_map(fn ($v) => $v[0], LABELS[$group]), $selected, $withEmpty);
}

function fmt_dt(?string $v, string $format = 'd/m/Y H:i'): string
{
    if (!$v) {
        return '—';
    }
    $t = strtotime($v);
    return $t ? date($format, $t) : e($v);
}

function fmt_d(?string $v): string
{
    return fmt_dt($v, 'd/m/Y');
}

function duration_since(string $from, ?string $to = null): string
{
    $s = max(0, strtotime($to ?? now()) - strtotime($from));
    $h = intdiv($s, 3600);
    $m = intdiv($s % 3600, 60);
    return $h > 0 ? sprintf('%dh%02d', $h, $m) : sprintf('%d min', $m);
}

function dept_options(mixed $selected = null, bool $withEmpty = true): string
{
    $rows = all('SELECT id, name FROM departments WHERE is_active = 1 ORDER BY name');
    return options(array_column($rows, 'name', 'id'), $selected, $withEmpty);
}

function user_options(mixed $selected = null, ?string $permission = null): string
{
    if ($permission) {
        $rows = users_with_permission($permission);
    } else {
        $rows = all('SELECT id, full_name FROM users WHERE is_active = 1 AND is_suspended = 0 ORDER BY full_name');
    }
    return options(array_column($rows, 'full_name', 'id'), $selected);
}

function entry_points(): array
{
    return array_values(array_filter(array_map('trim', explode('|', (string) setting('entry_points', 'Poste de garde principal')))));
}

function person_name(array $r, string $prefix = ''): string
{
    return trim(($r[$prefix . 'last_name'] ?? '') . ' ' . ($r[$prefix . 'first_name'] ?? ''));
}

// ---------------------------------------------------------------------
// Journal d'audit
// ---------------------------------------------------------------------

function audit(string $action, string $module, ?string $entityType = null, int|string|null $entityId = null, mixed $old = null, mixed $new = null): void
{
    // Acteur hors session (lien d'action reçu par SMS / WhatsApp) : défini par la page publique
    $u = $_SESSION['user'] ?? ($GLOBALS['audit_actor'] ?? null);
    insert('audit_logs', [
        'user_id'     => $u['id'] ?? null,
        'username'    => $u['username'] ?? (PHP_SAPI === 'cli' ? 'system' : null),
        'action'      => $action,
        'module'      => $module,
        'entity_type' => $entityType,
        'entity_id'   => $entityId === null ? null : mb_substr((string) $entityId, 0, 40),
        'old_values'  => $old === null ? null : json_encode($old, JSON_UNESCAPED_UNICODE),
        'new_values'  => $new === null ? null : json_encode($new, JSON_UNESCAPED_UNICODE),
        'ip_address'  => client_ip(),
        'user_agent'  => mb_substr(user_agent(), 0, 255),
    ]);
}

// ---------------------------------------------------------------------
// Notifications
// ---------------------------------------------------------------------

function users_with_permission(string $permission): array
{
    return all(
        "SELECT DISTINCT u.id, u.full_name FROM users u
         LEFT JOIN user_roles ur ON ur.user_id = u.id
         LEFT JOIN role_permissions rp ON rp.role_id = ur.role_id
         LEFT JOIN permissions p ON p.id = rp.permission_id
         LEFT JOIN user_permissions up ON up.user_id = u.id
         LEFT JOIN permissions p2 ON p2.id = up.permission_id
         WHERE u.is_active = 1 AND u.is_suspended = 0
           AND ((p.code = :p AND NOT EXISTS (SELECT 1 FROM user_permissions x JOIN permissions px ON px.id = x.permission_id
                                              WHERE x.user_id = u.id AND px.code = :p2 AND x.grant_type = 'revoke'))
                OR (p2.code = :p3 AND up.grant_type = 'grant'))
         ORDER BY u.full_name",
        [':p' => $permission, ':p2' => $permission, ':p3' => $permission]
    );
}

/**
 * Crée une notification pour chaque utilisateur cible.
 * $targets : ['users' => [ids], 'permission' => 'code', 'department' => 'CODE']
 */
function notify(array $targets, string $category, string $title, ?string $message = null, ?string $link = null, ?string $dedupeKey = null): int
{
    $ids = $targets['users'] ?? [];
    if (!empty($targets['permission'])) {
        $ids = array_merge($ids, array_column(users_with_permission($targets['permission']), 'id'));
    }
    if (!empty($targets['department'])) {
        $deptIds = array_column(all(
            'SELECT u.id FROM users u JOIN departments d ON d.id = u.department_id WHERE d.code = ? AND u.is_active = 1',
            [$targets['department']]
        ), 'id');
        if (!empty($targets['department_permission'])) {
            $allowed = array_column(users_with_permission($targets['department_permission']), 'id');
            $deptIds = array_intersect($deptIds, $allowed);
        }
        $ids = array_merge($ids, $deptIds);
    }
    if (!empty($targets['department_id'])) {
        $ids = array_merge($ids, array_column(all('SELECT id FROM users WHERE department_id = ? AND is_active = 1', [$targets['department_id']]), 'id'));
    }
    $ids = array_unique(array_filter(array_map('intval', $ids)));
    $n = 0;
    foreach ($ids as $uid) {
        $st = q(
            'INSERT IGNORE INTO notifications (user_id, category, title, message, link, dedupe_key) VALUES (?, ?, ?, ?, ?, ?)',
            [$uid, $category, mb_substr($title, 0, 200), $message, $link, $dedupeKey]
        );
        $n += $st->rowCount();
    }
    return $n;
}

// ---------------------------------------------------------------------
// Fichiers (téléversement sécurisé)
// ---------------------------------------------------------------------

const UPLOAD_TYPES_DOCS = [
    'application/pdf' => 'pdf',
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
];
const UPLOAD_TYPES_IMAGES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

function random_filename(string $ext): string
{
    return bin2hex(random_bytes(20)) . '.' . $ext;
}

/**
 * Type MIME réel d'un contenu, déterminé par sa signature (et non par l'extension ou le navigateur).
 * Utilise l'extension fileinfo si elle est disponible ; sinon, contrôle des signatures des formats acceptés
 * (images, PDF, Word, Excel), pour que l'application fonctionne même si fileinfo n'est pas activée.
 */
function detect_mime(string $bin): string
{
    if (class_exists('finfo')) {
        try {
            $m = (new finfo(FILEINFO_MIME_TYPE))->buffer($bin);
            if (is_string($m) && $m !== '') {
                return $m;
            }
        } catch (Throwable) {
            // extension présente mais désactivée : signatures ci-dessous
        }
    }
    $img = @getimagesizefromstring($bin);
    if ($img !== false && !empty($img['mime'])) {
        return $img['mime'];
    }
    if (str_starts_with($bin, '%PDF-')) {
        return 'application/pdf';
    }
    if (str_starts_with($bin, "PK\x03\x04") && str_contains($bin, '[Content_Types].xml')) {
        if (str_contains($bin, 'word/')) {
            return 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        }
        if (str_contains($bin, 'xl/')) {
            return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        }
    }
    return 'application/octet-stream';
}

/**
 * Enregistre un fichier téléversé : type réel vérifié (signature du contenu), taille limitée,
 * nom aléatoire, répertoire protégé. Retourne [chemin relatif, mime, taille, nom d'origine] ou null.
 */
function store_upload(string $field, string $subdir, array $allowed = UPLOAD_TYPES_DOCS, ?int $maxSize = null): ?array
{
    if (empty($_FILES[$field]) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    $f = $_FILES[$field];
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        throw new BusinessRuleException('Échec du téléversement du fichier.');
    }
    $maxSize ??= (int) config('max_upload_size');
    if ($f['size'] > $maxSize) {
        throw new BusinessRuleException(sprintf('Fichier trop volumineux (maximum %d Mo).', $maxSize / 1048576));
    }
    $mime = detect_mime((string) file_get_contents($f['tmp_name']));
    if (!isset($allowed[$mime])) {
        throw new BusinessRuleException('Type de fichier non autorisé (' . $mime . ').');
    }
    $rel = trim($subdir, '/') . '/' . date('Y/m') . '/' . random_filename($allowed[$mime]);
    $abs = config('upload_dir') . '/' . $rel;
    if (!is_dir(dirname($abs))) {
        @mkdir(dirname($abs), 0750, true);
    }
    if (!@move_uploaded_file($f['tmp_name'], $abs)) {
        throw new BusinessRuleException('Impossible d\'enregistrer le fichier : le dossier Uploads n\'est pas accessible en écriture (voir Administration → Diagnostic).');
    }
    return ['path' => $rel, 'mime' => $mime, 'size' => (int) $f['size'], 'name' => mb_substr(basename((string) $f['name']), 0, 255)];
}

/** Enregistre une photo issue de la webcam (data URL base64). */
function store_data_url_photo(string $dataUrl, string $subdir): array
{
    if (!preg_match('#^data:(image/(?:jpeg|png|webp));base64,([A-Za-z0-9+/=]+)$#', $dataUrl, $m)) {
        throw new BusinessRuleException('Format de photographie invalide.');
    }
    $bin = base64_decode($m[2], true);
    if ($bin === false || strlen($bin) > (int) config('max_photo_size')) {
        throw new BusinessRuleException('Photographie invalide ou trop volumineuse.');
    }
    $mime = detect_mime($bin);
    if (!isset(UPLOAD_TYPES_IMAGES[$mime]) || @getimagesizefromstring($bin) === false) {
        throw new BusinessRuleException('Le contenu transmis n\'est pas une image valide.');
    }
    $rel = trim($subdir, '/') . '/' . date('Y/m') . '/' . random_filename(UPLOAD_TYPES_IMAGES[$mime]);
    $abs = config('upload_dir') . '/' . $rel;
    if ((!is_dir(dirname($abs)) && !@mkdir(dirname($abs), 0750, true) && !is_dir(dirname($abs))) || @file_put_contents($abs, $bin) === false) {
        throw new BusinessRuleException('Impossible d\'enregistrer la photographie : le dossier Uploads n\'est pas accessible en écriture (voir Administration → Diagnostic).');
    }
    return ['path' => $rel, 'mime' => $mime, 'size' => strlen($bin)];
}

/** URL protégée pour servir un fichier (contrôle des droits côté serveur). */
function file_url(string $kind, int $id, bool $download = false): string
{
    return url('file', ['kind' => $kind, 'id' => $id, 'dl' => $download ? 1 : null]);
}

/**
 * Droit de voir une photographie (29 / 30) : les habilités à l'identification voient toutes les photos ;
 * un service voit celles des visiteurs qui le concernent (visite spontanée adressée à son service,
 * participant d'une visite programmée qu'il reçoit) ; un référent voit celles des travailleurs qu'il suit.
 */
function can_view_photo(int $photoId): bool
{
    static $cache = [];
    if (isset($cache[$photoId])) {
        return $cache[$photoId];
    }
    if (can('identification.view')) {
        return $cache[$photoId] = true;
    }
    $p = one('SELECT visitor_id, worker_id FROM visitor_photos WHERE id = ?', [$photoId]);
    $me = current_user();
    $uid = (int) ($me['id'] ?? 0);
    $dept = (int) ($me['department_id'] ?? 0);
    $ok = false;
    if ($p && $p['visitor_id']) {
        $vid = (int) $p['visitor_id'];
        if ($dept && can('spontaneous.view', 'spontaneous.decide')) {
            $ok = (bool) val('SELECT 1 FROM spontaneous_visits WHERE visitor_id = ? AND department_id = ? LIMIT 1', [$vid, $dept]);
        }
        if (!$ok && $dept && can('visits.view')) {
            $ok = (bool) val('SELECT 1 FROM visit_participants vp JOIN visit_requests vr ON vr.id = vp.visit_request_id
                              WHERE vp.visitor_id = ? AND vr.host_department_id = ? LIMIT 1', [$vid, $dept]);
        }
    } elseif ($p && $p['worker_id']) {
        $ok = can('contractors.authorize')
            || (bool) val('SELECT 1 FROM contractor_workers WHERE id = ? AND referent_user_id = ?', [(int) $p['worker_id'], $uid]);
    }
    return $cache[$photoId] = $ok;
}

function photo_tag(?int $photoId, string $class = 'avatar', string $alt = 'Photo'): string
{
    if ($photoId && can_view_photo($photoId)) {
        return '<img src="' . e(file_url('photo', $photoId)) . '" class="' . e($class) . '" alt="' . e($alt) . '" loading="lazy">';
    }
    return '<span class="' . e($class) . ' avatar-placeholder"><i class="bi bi-person"></i></span>';
}

/** Vide les tampons et prépare l'envoi d'une réponse brute (fichier, export). */
function begin_raw_output(): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
}
