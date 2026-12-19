<?php
declare(strict_types=1);

/**
 * Diagnostic de l'installation (Administration → Diagnostic) : version de PHP, extensions,
 * droits d'écriture, base de données, caméra, dernières erreurs journalisées.
 * Chaque contrôle : [libellé, état ('ok' | 'warn' | 'error'), détail, remède].
 */

function diagnostic_checks(): array
{
    $c = [];
    $add = function (string $section, string $label, string $state, string $detail = '', string $fix = '') use (&$c): void {
        $c[$section][] = [$label, $state, $detail, $fix];
    };

    // --- PHP -------------------------------------------------------------
    $add('PHP', 'Version de PHP', version_compare(PHP_VERSION, '8.2.0', '>=') ? 'ok' : (version_compare(PHP_VERSION, '8.1.0', '>=') ? 'warn' : 'error'),
        PHP_VERSION . ' (' . PHP_OS_FAMILY . ', ' . PHP_SAPI . ')', 'PHP 8.2 ou supérieur requis. Laragon : Menu → PHP → Version.');
    $ext = [
        'pdo_mysql' => ['Connexion à MySQL', true],
        'mbstring'  => ['Textes accentués', true],
        'fileinfo'  => ['Contrôle du type des fichiers (une vérification de secours est utilisée si elle manque)', false],
        'gd'        => ['Photos et génération des PDF', true],
        'zip'       => ['Exports Excel et sauvegarde des fichiers', true],
        'zlib'      => ['Compression des sauvegardes', true],
        'openssl'   => ['Sécurité (HTTPS, aléa)', true],
        'intl'      => ['Recommandée', false],
    ];
    foreach ($ext as $name => [$why, $required]) {
        $loaded = extension_loaded($name);
        $add('PHP', 'Extension ' . $name, $loaded ? 'ok' : ($required ? 'error' : 'warn'), $why,
            $loaded ? '' : 'Activez « extension=' . $name . ' » dans php.ini (Laragon : Menu → PHP → Extensions → ' . $name . '), puis redémarrez Apache.');
    }
    $toBytes = static function (string $v): int {
        $n = (int) $v;
        return match (strtolower(substr(trim($v), -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
    };
    $up = (string) ini_get('upload_max_filesize');
    $post = (string) ini_get('post_max_size');
    $add('PHP', 'Taille maximale des envois', ($toBytes($up) >= 8 << 20 && $toBytes($post) >= 10 << 20) ? 'ok' : 'warn',
        "upload_max_filesize = $up ; post_max_size = $post", 'Recommandé : upload_max_filesize = 10M et post_max_size = 12M dans php.ini.');
    if (is_file(APP_ROOT . '/vendor/autoload.php')) {
        require_once APP_ROOT . '/vendor/autoload.php';
    }
    $add('PHP', 'Bibliothèque PDF (Composer)', class_exists(\Dompdf\Dompdf::class) ? 'ok' : 'error',
        is_file(APP_ROOT . '/vendor/autoload.php') ? 'vendor/autoload.php présent' : 'dossier vendor/ absent',
        'Exécutez « composer install --no-dev » à la racine du projet.');

    // --- Fichiers --------------------------------------------------------
    foreach (['Uploads' => config('upload_dir'), 'storage/logs' => config('storage_dir') . '/logs', 'storage/backups' => config('storage_dir') . '/backups'] as $label => $dir) {
        $ok = is_dir($dir) && is_writable($dir);
        $add('Fichiers', 'Écriture dans ' . $label, $ok ? 'ok' : 'error', $ok ? 'accessible en écriture' : (is_dir($dir) ? 'dossier non modifiable' : 'dossier absent'),
            'Créez le dossier et donnez le droit d\'écriture au serveur web.');
    }
    $sp = session_save_path() ?: sys_get_temp_dir();
    $add('Fichiers', 'Sessions PHP', is_writable($sp) ? 'ok' : 'error', $sp, 'Le dossier session.save_path de php.ini doit être accessible en écriture.');
    $add('Fichiers', 'Fichier .env', is_file(APP_ROOT . '/.env') ? 'ok' : 'error', is_file(APP_ROOT . '/.env') ? 'présent' : 'absent', 'Copiez .env.example en .env et adaptez-le.');
    $add('Fichiers', 'Mode débogage', config('debug') ? 'warn' : 'ok', config('debug') ? 'APP_DEBUG=1 : détails techniques affichés' : 'désactivé',
        'Mettez APP_DEBUG=0 en production.');

    // --- Base de données -------------------------------------------------
    try {
        $version = (string) val('SELECT VERSION()');
        $isMaria = stripos($version, 'mariadb') !== false;
        $add('Base de données', 'Serveur', 'ok', ($isMaria ? 'MariaDB ' : 'MySQL ') . $version);
        $add('Base de données', 'Mode SQL', 'ok', (string) val('SELECT @@SESSION.sql_mode'));
        $expected = [];
        if (preg_match_all('/CREATE TABLE (\w+)/', (string) file_get_contents(APP_ROOT . '/Database/schema.sql'), $m)) {
            $expected = $m[1];
        }
        $present = array_column(all('SELECT table_name AS t FROM information_schema.tables WHERE table_schema = DATABASE()'), 't');
        $missing = array_diff($expected, $present);
        $add('Base de données', 'Tables', $missing ? 'error' : 'ok', count($present) . ' / ' . count($expected) . ($missing ? ' – manquantes : ' . implode(', ', $missing) : ''),
            'Mettez à jour la base (bouton « Mettre à jour la base » ci-dessus ou php Database/migrate.php) ; si des tables d\'origine manquent, réinstallez : php Database/install.php --fresh --yes (après sauvegarde).');
        $pending = migrations_pending();
        $add('Base de données', 'Mises à jour', $pending ? 'error' : 'ok', $pending ? implode(' ; ', $pending) : 'aucune en attente',
            'Cliquez sur « Mettre à jour la base » en haut de cette page, ou lancez : php Database/migrate.php');
        $cols = array_column(all("SELECT column_name AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'reference_sequences'"), 'c');
        $add('Base de données', 'Version du schéma', in_array('seq_value', $cols, true) ? 'ok' : 'error',
            in_array('seq_value', $cols, true) ? 'à jour' : 'ancienne version (colonne seq_value absente)', 'Réinstallez la base avec la version actuelle de Database/schema.sql.');
        $trg = (int) val('SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE()');
        $add('Base de données', 'Protections (déclencheurs)', $trg >= 8 ? 'ok' : 'error', "$trg / 8", 'Réimportez Database/schema.sql (le bloc DELIMITER final crée les déclencheurs).');
        $refs = (int) val('SELECT COUNT(*) FROM permissions');
        $add('Base de données', 'Données de référence', $refs > 0 ? 'ok' : 'error', "$refs permissions", 'Importez Database/seed.sql.');
        $add('Base de données', 'Fuseau horaire', 'ok', 'PHP ' . date('P') . ' ; base ' . val('SELECT TIME_FORMAT(TIMEDIFF(NOW(), UTC_TIMESTAMP()), \'%H:%i\')'));
    } catch (Throwable $e) {
        $add('Base de données', 'Connexion', 'error', $e->getMessage(), 'Vérifiez DB_HOST, DB_PORT, DB_NAME, DB_USER et DB_PASS dans .env.');
    }
    $dump = mysql_binary('mysqldump', 'mariadb-dump');
    $add('Base de données', 'Outil de sauvegarde (mysqldump)', is_file($dump) ? 'ok' : 'warn',
        $dump, 'Renseignez MYSQL_BIN_DIR dans .env (Laragon : C:/laragon/bin/mysql/mysql-8.x/bin).');

    // --- Messages SMS / WhatsApp ----------------------------------------
    foreach (msg_config_status() as [$label, $state, $detail]) {
        $add('Messages', $label, $state, $detail, 'Renseignez le fournisseur dans .env (MSG_SMS_DRIVER, MSG_WHATSAPP_DRIVER et leurs identifiants) : voir le guide d\'administration, § Messages.');
    }
    $base = config('url');
    $add('Messages', 'Adresse des liens envoyés (APP_URL)', $base === '' ? 'warn' : 'ok', $base === '' ? 'non renseignée : adresse du poste utilisé' : $base,
        'Renseignez APP_URL dans .env avec l\'adresse joignable depuis les téléphones (HTTPS si les téléphones sont hors du réseau interne).');

    // --- Navigateur / caméra ---------------------------------------------
    $host = strtolower((string) parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'), PHP_URL_HOST));
    $secure = is_https() || in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) || str_ends_with($host, '.localhost');
    $add('Poste de travail', 'Caméra (prise de photo)', $secure ? 'ok' : 'error',
        $secure ? 'adresse sécurisée : ' . $host : 'adresse non sécurisée : http://' . $host . ' – les navigateurs bloquent la caméra',
        'Ouvrez l\'application en HTTPS (Laragon : Menu → Apache → SSL → Enabled, puis https://' . $host . '/) ou par http://localhost/…');
    $add('Poste de travail', 'Accès depuis', is_internal_network() ? 'ok' : 'warn', client_ip() . (is_internal_network() ? ' (réseau interne)' : ' (hors réseau interne)'),
        'Ajustez INTERNAL_NETWORKS dans .env si ce poste fait partie du réseau de l\'usine.');

    return $c;
}

/** Dernières lignes du journal d'erreurs (chemins raccourcis). */
function diagnostic_log_tail(int $lines = 60): string
{
    $f = config('storage_dir') . '/logs/php-errors.log';
    if (!is_file($f)) {
        return '';
    }
    $size = filesize($f);
    $h = fopen($f, 'rb');
    fseek($h, max(0, $size - 65536));
    $data = (string) stream_get_contents($h);
    fclose($h);
    $all = preg_split('/\R/', trim($data));
    return str_replace([APP_ROOT . DIRECTORY_SEPARATOR, APP_ROOT . '/'], '', implode("\n", array_slice($all, -$lines)));
}
