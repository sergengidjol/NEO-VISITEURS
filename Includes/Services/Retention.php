<?php
declare(strict_types=1);

/**
 * Conservation des données (30) : purge des photographies au-delà de la durée paramétrée,
 * pour les personnes sans passage récent. Les historiques d'accès ne sont jamais supprimés automatiquement.
 */
function retention_purge_photos(bool $dryRun = false): int
{
    $months = max(1, (int) setting('photo_retention_months', '24'));
    $rows = all("SELECT p.id, p.file_path, p.visitor_id, p.worker_id FROM visitor_photos p
                 WHERE p.created_at < NOW() - INTERVAL $months MONTH
                   AND NOT EXISTS (SELECT 1 FROM visitor_movements m
                                   WHERE ((p.visitor_id IS NOT NULL AND m.visitor_id = p.visitor_id) OR (p.worker_id IS NOT NULL AND m.worker_id = p.worker_id))
                                     AND m.entry_at >= NOW() - INTERVAL $months MONTH)
                   AND NOT EXISTS (SELECT 1 FROM contractor_workers w WHERE w.id = p.worker_id AND w.status = 'actif')");
    if ($dryRun) {
        return count($rows);
    }
    $base = realpath(config('upload_dir'));
    foreach ($rows as $r) {
        tx(function () use ($r) {
            q('UPDATE visitors SET current_photo_id = NULL WHERE current_photo_id = ?', [$r['id']]);
            q('UPDATE contractor_workers SET current_photo_id = NULL WHERE current_photo_id = ?', [$r['id']]);
            q('DELETE FROM visitor_photos WHERE id = ?', [$r['id']]);
        });
        $abs = realpath(config('upload_dir') . '/' . $r['file_path']);
        if ($abs && $base && str_starts_with($abs, $base . DIRECTORY_SEPARATOR)) {
            @unlink($abs);
        }
    }
    if ($rows) {
        audit('purge_photos', 'Administration', 'visitor_photos', null, null, ['nombre' => count($rows), 'conservation_mois' => $months]);
    }
    return count($rows);
}
