<?php
declare(strict_types=1);

/**
 * Script d'installation NEO VISITEURS (ligne de commande).
 *
 *   php Database/install.php                 crée la base, le schéma et les référentiels
 *   php Database/install.php --demo          ajoute des données de démonstration
 *   php Database/install.php --fresh         supprime puis recrée la base (DESTRUCTIF)
 *   php Database/install.php --admin-password="MotDePasse!2026"   définit le mot de passe du superadministrateur
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Installation uniquement en ligne de commande.');
}

require dirname(__DIR__) . '/Includes/bootstrap.php';

$opts = getopt('', ['fresh', 'demo', 'admin-password:', 'yes']);
$c = config('db');
$dbName = $c['name'];
if (!preg_match('/^[A-Za-z0-9_]+$/', $dbName)) {
    fwrite(STDERR, "Nom de base invalide.\n");
    exit(1);
}

$server = new PDO(sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $c['host'], $c['port']), $c['user'], $c['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$exists = (bool) $server->query("SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = " . $server->quote($dbName))->fetchColumn();

if ($exists && isset($opts['fresh'])) {
    if (!isset($opts['yes'])) {
        echo "ATTENTION : la base « $dbName » va être SUPPRIMÉE. Tapez OUI pour confirmer : ";
        if (trim((string) fgets(STDIN)) !== 'OUI') {
            exit("Abandon.\n");
        }
    }
    $server->exec("DROP DATABASE `$dbName`");
    $exists = false;
}
if ($exists) {
    $tables = (int) $server->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . $server->quote($dbName))->fetchColumn();
    if ($tables > 0) {
        fwrite(STDERR, "La base « $dbName » existe déjà et contient des tables. Utilisez --fresh pour la recréer.\n");
        exit(1);
    }
}
$server->exec("CREATE DATABASE IF NOT EXISTS `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
echo "✔ Base « $dbName » prête\n";

/** Exécute un fichier SQL (instructions terminées par « ; » en fin de ligne). */
function run_sql_file(PDO $pdo, string $file): int
{
    $sql = (string) file_get_contents($file);
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);
    $n = 0;
    foreach (preg_split('/;\s*\R/', $sql) as $stmt) {
        $stmt = trim($stmt);
        if ($stmt === '') {
            continue;
        }
        $pdo->exec(rtrim($stmt, ';'));
        $n++;
    }
    return $n;
}

$pdo = db();
echo '✔ Schéma : ' . run_sql_file($pdo, __DIR__ . '/schema.sql') . " instructions\n";
echo '✔ Référentiels : ' . run_sql_file($pdo, __DIR__ . '/seed.sql') . " instructions\n";

if (!empty($opts['admin-password'])) {
    $pwd = (string) $opts['admin-password'];
    if ($errors = password_policy_errors($pwd)) {
        fwrite(STDERR, 'Mot de passe trop faible : ' . implode(', ', $errors) . "\n");
        exit(1);
    }
    q('UPDATE users SET password_hash = ?, must_change_password = 0, password_changed_at = NOW() WHERE username = ?', [hash_password($pwd), 'superadmin']);
    echo "✔ Mot de passe du superadministrateur défini\n";
}

if (isset($opts['demo'])) {
    require __DIR__ . '/demo_data.php';
    echo "✔ Données de démonstration chargées\n";
}

foreach (['visitors', 'prestataires', 'vehicles', 'documents', 'reports'] as $d) {
    @mkdir(config('upload_dir') . '/' . $d, 0750, true);
}
@mkdir(config('storage_dir') . '/logs', 0750, true);
@mkdir(config('storage_dir') . '/backups', 0750, true);

echo "\nInstallation terminée.\nComptes : superadmin, admin, dg, di, chefsecu, agent1, qhse, assistante, com, rh, maint\n";
echo isset($opts['admin-password']) ? '' : "Mot de passe initial : Neo@2026! (changement imposé à la 1re connexion)\n";
