<?php
declare(strict_types=1);

/**
 * Tâches planifiées NEO VISITEURS (ligne de commande uniquement).
 *
 *   php cron.php            alertes (expirations, présences tardives, badges, véhicules) – toutes les 10 à 15 minutes
 *   php cron.php --daily    + purge des photographies hors durée de conservation + sauvegarde quotidienne
 *
 * Planification Windows (Laragon) : Planificateur de tâches → « php.exe C:\laragon\www\NEO-VISITEURS\cron.php ».
 * Planification Linux (crontab) : toutes les 10 minutes « php cron.php », et chaque nuit à 01:30 « php cron.php --daily ».
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/Includes/bootstrap.php';

$daily = in_array('--daily', $argv, true);
$t = microtime(true);
$r = alerts_refresh(true);
echo date('c') . ' alertes : ' . json_encode($r, JSON_UNESCAPED_UNICODE) . PHP_EOL;
if ($daily) {
    echo date('c') . ' photos purgées : ' . retention_purge_photos() . PHP_EOL;
    try {
        echo date('c') . ' sauvegarde : ' . implode(', ', backup_create(true)) . PHP_EOL;
        // Rotation : conserver les 30 dernières sauvegardes de chaque type
        foreach (['db', 'fichiers'] as $type) {
            $files = glob(backup_dir() . "/neo_visiteurs-$type-*") ?: [];
            rsort($files);
            foreach (array_slice($files, 30) as $old) {
                unlink($old);
            }
        }
    } catch (Throwable $e) {
        fwrite(STDERR, date('c') . ' ÉCHEC sauvegarde : ' . $e->getMessage() . PHP_EOL);
        notify(['permission' => 'admin.backup'], 'incident', 'Échec de la sauvegarde automatique', $e->getMessage(), null, 'backup-fail-' . date('Ymd'));
        exit(1);
    }
}
echo 'Terminé en ' . round(microtime(true) - $t, 2) . " s\n";
