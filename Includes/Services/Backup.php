<?php
declare(strict_types=1);

/**
 * Sauvegarde et restauration (32) : base de données (mysqldump compressé) + fichiers téléversés (ZIP).
 * Les identifiants sont transmis via un fichier d'options temporaire (jamais en ligne de commande).
 */

function backup_dir(): string
{
    $d = config('storage_dir') . '/backups';
    if (!is_dir($d)) {
        mkdir($d, 0750, true);
    }
    return $d;
}

/** Localise un binaire MySQL/MariaDB (MYSQL_BIN_DIR, puis PATH). */
function mysql_binary(string ...$names): string
{
    $dir = rtrim(config('mysql_bin_dir'), '/\\');
    foreach ($names as $n) {
        foreach ($dir !== '' ? [$dir . DIRECTORY_SEPARATOR . $n, $dir . DIRECTORY_SEPARATOR . $n . '.exe'] : [] as $c) {
            if (is_file($c)) {
                return $c;
            }
        }
    }
    foreach ($names as $n) {
        $found = trim((string) @shell_exec((PHP_OS_FAMILY === 'Windows' ? 'where ' : 'command -v ') . escapeshellarg($n) . ' 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null')));
        if ($found !== '') {
            return strtok($found, "\r\n");
        }
    }
    throw new BusinessRuleException('Outil ' . $names[0] . ' introuvable : renseignez MYSQL_BIN_DIR dans le fichier .env.');
}

function mysql_options_file(): string
{
    $db = config('db');
    $f = tempnam(sys_get_temp_dir(), 'neo');
    file_put_contents($f, "[client]\nhost=\"{$db['host']}\"\nport={$db['port']}\nuser=\"{$db['user']}\"\npassword=\"" . addcslashes((string) $db['pass'], "\"\\") . "\"\n");
    chmod($f, 0600);
    return $f;
}

/** Crée une sauvegarde complète. Retourne la liste des fichiers produits. */
function backup_create(bool $withUploads = true): array
{
    $dir = backup_dir();
    // Nom unique : ne jamais écraser une sauvegarde existante (deux sauvegardes dans la même seconde,
    // ou sauvegarde de sécurité prise juste avant la restauration du fichier du même horodatage).
    $base = date('Ymd-His');
    $stamp = $base;
    for ($i = 2; file_exists("$dir/neo_visiteurs-db-$stamp.sql.gz") || file_exists("$dir/neo_visiteurs-fichiers-$stamp.zip"); $i++) {
        $stamp = "$base-$i";
    }
    $sqlFile = $dir . "/neo_visiteurs-db-$stamp.sql.gz";
    $opt = mysql_options_file();
    try {
        $cmd = escapeshellarg(mysql_binary('mysqldump', 'mariadb-dump')) . ' --defaults-extra-file=' . escapeshellarg($opt)
            . ' --single-transaction --routines --triggers --hex-blob --default-character-set=utf8mb4 ' . escapeshellarg(config('db')['name']);
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new BusinessRuleException('Impossible de lancer la sauvegarde.');
        }
        $gz = gzopen($sqlFile, 'wb6');
        while (!feof($pipes[1])) {
            gzwrite($gz, (string) fread($pipes[1], 1 << 16));
        }
        gzclose($gz);
        $err = stream_get_contents($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) {
            @unlink($sqlFile);
            throw new BusinessRuleException('Échec de la sauvegarde de la base : ' . trim((string) $err));
        }
    } finally {
        @unlink($opt);
    }
    $files = [basename($sqlFile)];
    if ($withUploads && class_exists('ZipArchive')) {
        $zipFile = $dir . "/neo_visiteurs-fichiers-$stamp.zip";
        $zip = new ZipArchive();
        $zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $base = realpath(config('upload_dir'));
        if ($base) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile() && $f->getFilename() !== '.htaccess') {
                    $zip->addFile($f->getPathname(), substr($f->getPathname(), strlen($base) + 1));
                }
            }
        }
        $zip->addFromString('LISEZMOI.txt', "Fichiers téléversés NEO VISITEURS – sauvegarde du $stamp.\nÀ extraire dans le répertoire Uploads/ de l'application.");
        $zip->close();
        $files[] = basename($zipFile);
    }
    audit('sauvegarde', 'Administration', 'backup', $stamp, null, ['fichiers' => $files]);
    return $files;
}

function backup_list(): array
{
    $out = [];
    foreach (glob(backup_dir() . '/neo_visiteurs-*') ?: [] as $f) {
        $out[] = ['name' => basename($f), 'size' => filesize($f), 'mtime' => filemtime($f)];
    }
    usort($out, fn ($a, $b) => $b['mtime'] <=> $a['mtime']);
    return $out;
}

/** Chemin sûr d'un fichier de sauvegarde (aucune traversée de répertoire). */
function backup_path(string $name): string
{
    if (!preg_match('/^neo_visiteurs-(db|fichiers)-\d{8}-\d{6}(-\d{1,3})?\.(sql\.gz|zip)$/', $name)) {
        throw new BusinessRuleException('Nom de sauvegarde invalide.');
    }
    $p = backup_dir() . '/' . $name;
    if (!is_file($p)) {
        throw new BusinessRuleException('Sauvegarde introuvable.');
    }
    return $p;
}

/** Restauration de la base (CLI uniquement : Database/restore.php). */
function backup_restore_db(string $file): void
{
    $opt = mysql_options_file();
    try {
        $cmd = escapeshellarg(mysql_binary('mysql', 'mariadb')) . ' --defaults-extra-file=' . escapeshellarg($opt) . ' --default-character-set=utf8mb4 ' . escapeshellarg(config('db')['name']);
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 2 => ['pipe', 'w']], $pipes);
        $gz = gzopen($file, 'rb');
        while (!gzeof($gz)) {
            fwrite($pipes[0], (string) gzread($gz, 1 << 16));
        }
        gzclose($gz);
        fclose($pipes[0]);
        $err = stream_get_contents($pipes[2]);
        if (proc_close($proc) !== 0) {
            throw new RuntimeException('Échec de la restauration : ' . trim((string) $err));
        }
    } finally {
        @unlink($opt);
    }
}
