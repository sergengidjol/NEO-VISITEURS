<?php
declare(strict_types=1);

/**
 * Sauvegarde manuelle en ligne de commande.
 *   php Database/backup.php            base de données + fichiers téléversés
 *   php Database/backup.php --db-only  base de données seulement
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require dirname(__DIR__) . '/Includes/bootstrap.php';
try {
    $files = backup_create(!in_array('--db-only', $argv, true));
    echo "✔ Sauvegarde créée dans " . backup_dir() . " :\n  - " . implode("\n  - ", $files) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, '✘ ' . $e->getMessage() . "\n");
    exit(1);
}
