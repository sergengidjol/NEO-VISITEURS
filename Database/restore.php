<?php
declare(strict_types=1);

/**
 * Restauration d'une sauvegarde (DESTRUCTIF : remplace les données actuelles).
 *   php Database/restore.php neo_visiteurs-db-AAAAMMJJ-HHMMSS.sql.gz [neo_visiteurs-fichiers-AAAAMMJJ-HHMMSS.zip] [--yes]
 * Les fichiers sont recherchés dans storage/backups/ s'ils ne sont pas donnés avec un chemin.
 * Une sauvegarde de sécurité de l'état actuel est réalisée avant toute restauration.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require dirname(__DIR__) . '/Includes/bootstrap.php';

$args = array_values(array_filter(array_slice($argv, 1), fn ($a) => !str_starts_with($a, '--')));
if (!$args) {
    fwrite(STDERR, "Usage : php Database/restore.php <sauvegarde.sql.gz> [<fichiers.zip>] [--yes]\n");
    exit(1);
}
$resolve = fn (string $f) => is_file($f) ? $f : backup_dir() . '/' . basename($f);
$db = $resolve($args[0]);
$zip = isset($args[1]) ? $resolve($args[1]) : null;
foreach (array_filter([$db, $zip]) as $f) {
    if (!is_file($f)) {
        fwrite(STDERR, "Fichier introuvable : $f\n");
        exit(1);
    }
}
if (!str_ends_with($db, '.sql.gz')) {
    fwrite(STDERR, "La sauvegarde de base doit être un fichier .sql.gz\n");
    exit(1);
}
if (!in_array('--yes', $argv, true)) {
    echo "ATTENTION : les données actuelles de « " . config('db')['name'] . " » vont être remplacées. Tapez RESTAURER pour confirmer : ";
    if (trim((string) fgets(STDIN)) !== 'RESTAURER') {
        exit("Abandon.\n");
    }
}
echo "… sauvegarde de sécurité de l'état actuel\n";
$safety = backup_create(false);
echo "  ✔ " . implode(', ', $safety) . "\n";
echo "… restauration de la base\n";
backup_restore_db($db);
echo "  ✔ base restaurée\n";
if ($zip) {
    $z = new ZipArchive();
    if ($z->open($zip) !== true) {
        fwrite(STDERR, "Archive de fichiers illisible.\n");
        exit(1);
    }
    $target = config('upload_dir');
    for ($i = 0; $i < $z->numFiles; $i++) {
        $name = $z->getNameIndex($i);
        if ($name === 'LISEZMOI.txt' || str_contains($name, '..') || str_starts_with($name, '/')) {
            continue;
        }
        $dest = $target . '/' . $name;
        if (!is_dir(dirname($dest))) {
            mkdir(dirname($dest), 0750, true);
        }
        file_put_contents($dest, $z->getFromIndex($i));
    }
    $z->close();
    echo "  ✔ fichiers restaurés dans Uploads/\n";
}
audit('restauration', 'Administration', 'backup', basename($db), null, ['fichiers' => $zip ? basename($zip) : null, 'securite' => $safety]);
echo "Restauration terminée. Vérifiez le fonctionnement de l'application.\n";
