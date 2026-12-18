<?php
declare(strict_types=1);

/**
 * Service protégé des fichiers (29) : les répertoires Uploads/ ne sont jamais accessibles directement.
 * Les droits sont contrôlés avant chaque envoi.
 */

$kind = (string) input('kind', '');
$fid = input_int('id') ?? 0;
$path = null;
$name = 'document';
$mime = null;

switch ($kind) {
    case 'photo':
        if (!can_view_photo($fid)) {
            require_perm('identification.view'); // refus journalisé
        }
        $r = one('SELECT file_path, mime_type FROM visitor_photos WHERE id = ?', [$fid]);
        [$path, $mime, $name] = [$r['file_path'] ?? null, $r['mime_type'] ?? null, 'photo-' . $fid];
        break;
    case 'note':
        require_perm('visits.view');
        $r = one('SELECT note_path, note_reference FROM visit_requests WHERE id = ?', [$fid]);
        [$path, $name] = [$r['note_path'] ?? null, ($r['note_reference'] ?? 'note') . '.pdf'];
        break;
    case 'visit_letter':
    case 'visit_list':
        require_perm('visits.view');
        $col = $kind === 'visit_letter' ? 'official_letter_path' : 'participants_list_path';
        $r = one("SELECT $col p, reference FROM visit_requests WHERE id = ?", [$fid]);
        [$path, $name] = [$r['p'] ?? null, ($r['reference'] ?? '') . ($kind === 'visit_letter' ? '-lettre' : '-liste')];
        break;
    case 'incident':
        require_perm('incidents.view');
        $r = one('SELECT a.file_path, a.mime_type, a.original_name, i.is_sensitive FROM incident_attachments a JOIN incidents i ON i.id = a.incident_id WHERE a.id = ?', [$fid]);
        if ($r && $r['is_sensitive']) {
            require_perm('incidents.sensitive');
        }
        [$path, $mime, $name] = [$r['file_path'] ?? null, $r['mime_type'] ?? null, $r['original_name'] ?? 'piece'];
        break;
    case 'qhse':
        require_perm('qhse.view', 'contractors.view');
        $r = one('SELECT document_path, label FROM qhse_records WHERE id = ?', [$fid]);
        [$path, $name] = [$r['document_path'] ?? null, $r['label'] ?? 'document'];
        break;
    case 'vehicle':
        require_perm('vehicles.view');
        $r = one('SELECT photo_path, plate FROM vehicles WHERE id = ?', [$fid]);
        [$path, $name] = [$r['photo_path'] ?? null, $r['plate'] ?? 'vehicule'];
        break;
    default:
        abort(404);
}

$base = realpath(config('upload_dir'));
$abs = $path ? realpath(config('upload_dir') . '/' . $path) : false;
if (!$abs || !$base || !str_starts_with($abs, $base . DIRECTORY_SEPARATOR) || !is_file($abs)) {
    abort(404, 'Fichier introuvable.');
}
$mime ??= detect_mime((string) file_get_contents($abs, false, null, 0, 8192));
$ext = pathinfo($abs, PATHINFO_EXTENSION);
$filename = preg_replace('/[^A-Za-z0-9._-]/', '_', pathinfo($name, PATHINFO_FILENAME)) . '.' . $ext;
if (in_array($kind, ['photo'], true) === false) {
    audit('consultation_fichier', 'Fichiers', $kind, $fid);
}

begin_raw_output();
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($abs));
header('Content-Disposition: ' . (input('dl') ? 'attachment' : 'inline') . '; filename="' . $filename . '"');
header('Cache-Control: private, max-age=300');
header('X-Content-Type-Options: nosniff');
if ($mime !== 'application/pdf') {
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
}
readfile($abs);
exit;
