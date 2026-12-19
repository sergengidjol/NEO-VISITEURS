<?php
declare(strict_types=1);

/**
 * Mise à jour de la base d'une installation existante (sans perte de données).
 *
 *   php Database/migrate.php          applique les migrations en attente
 *   php Database/migrate.php --check  liste les migrations en attente sans rien modifier
 *
 * Faites une sauvegarde avant (Administration → Sauvegardes ou php Database/backup.php).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Ligne de commande uniquement.');
}
require dirname(__DIR__) . '/Includes/bootstrap.php';

$pending = migrations_pending();
if (!$pending) {
    echo "✔ La base est à jour.\n";
    exit(0);
}
foreach ($pending as $id => $label) {
    echo "• En attente : $id – $label\n";
}
if (in_array('--check', $argv, true)) {
    exit(2);
}
try {
    foreach (migrations_apply() as $id => $label) {
        echo "✔ Appliquée : $id\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, '✘ Échec : ' . $e->getMessage() . "\n");
    exit(1);
}
echo "✔ La base est à jour.\n";
