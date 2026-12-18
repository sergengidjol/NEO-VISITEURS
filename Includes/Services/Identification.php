<?php
declare(strict_types=1);

/**
 * Identification photographique (module 6) : enregistrement des captures webcam.
 * Aucune reconnaissance faciale automatique.
 */

function identification_save_photo(string $type, int $id, string $dataUrl, int $userId): int
{
    if (!in_array($type, ['visitor', 'worker'], true)) {
        throw new BusinessRuleException('Type de fiche invalide.');
    }
    $table = $type === 'visitor' ? 'visitors' : 'contractor_workers';
    if (!val("SELECT id FROM `$table` WHERE id = ?", [$id])) {
        throw new BusinessRuleException('Fiche introuvable.');
    }
    return tx(function () use ($type, $id, $dataUrl, $userId, $table) {
        $f = store_data_url_photo($dataUrl, $type === 'visitor' ? 'visitors' : 'prestataires');
        $pid = insert('visitor_photos', [
            'visitor_id' => $type === 'visitor' ? $id : null,
            'worker_id' => $type === 'worker' ? $id : null,
            'file_path' => $f['path'], 'mime_type' => $f['mime'], 'file_size' => $f['size'], 'taken_by' => $userId,
        ]);
        update($table, ['current_photo_id' => $pid], 'id = ?', [$id]);
        audit('capture_photo', 'Identification', $type, $id, null, ['photo_id' => $pid]);
        return $pid;
    });
}

/** Photo d'une fiche donnée (contrôle que la photo appartient bien à cette personne). */
function identification_photo_of(string $type, int $personId, int $photoId): array
{
    $col = $type === 'worker' ? 'worker_id' : 'visitor_id';
    $p = one("SELECT * FROM visitor_photos WHERE id = ? AND $col = ?", [$photoId, $personId]);
    if (!$p) {
        throw new BusinessRuleException('Photographie introuvable pour cette fiche.');
    }
    return $p;
}

/** Désigne la photographie affichée sur la fiche (badge, contrôle d'accès). */
function identification_set_current(string $type, int $personId, int $photoId, int $userId): void
{
    identification_photo_of($type, $personId, $photoId);
    $table = $type === 'worker' ? 'contractor_workers' : 'visitors';
    $old = val("SELECT current_photo_id FROM `$table` WHERE id = ?", [$personId]);
    update($table, ['current_photo_id' => $photoId], 'id = ?', [$personId]);
    audit('photo_principale', 'Identification', $type, $personId, ['photo_id' => $old], ['photo_id' => $photoId]);
}

/**
 * Supprime une photographie (ratée, floue, mauvaise personne…) : fichier effacé du disque,
 * suppression tracée dans le journal d'audit. Si c'était la photo de la fiche, la plus récente
 * des photos restantes la remplace.
 */
function identification_delete_photo(string $type, int $personId, int $photoId, int $userId): void
{
    $table = $type === 'worker' ? 'contractor_workers' : 'visitors';
    $col = $type === 'worker' ? 'worker_id' : 'visitor_id';
    $file = tx(function () use ($type, $personId, $photoId, $userId, $table, $col) {
        $p = identification_photo_of($type, $personId, $photoId);
        $current = (int) val("SELECT current_photo_id FROM `$table` WHERE id = ? FOR UPDATE", [$personId]);
        $replacement = null;
        if ($current === $photoId) {
            $replacement = val("SELECT id FROM visitor_photos WHERE $col = ? AND id <> ? ORDER BY created_at DESC, id DESC LIMIT 1", [$personId, $photoId]) ?: null;
            update($table, ['current_photo_id' => $replacement], 'id = ?', [$personId]);
        }
        q('DELETE FROM visitor_photos WHERE id = ?', [$photoId]);
        audit('suppression_photo', 'Identification', $type, $personId,
            ['photo_id' => $photoId, 'prise_le' => $p['created_at'], 'prise_par' => $p['taken_by'], 'fichier' => basename($p['file_path'])],
            ['photo_principale' => $current === $photoId ? $replacement : $current]);
        return $p['file_path'];
    });
    // Effacement physique après validation en base (le fichier n'est jamais supprimé si la base refuse)
    $base = realpath(config('upload_dir'));
    $abs = realpath(config('upload_dir') . '/' . $file);
    if ($base && $abs && str_starts_with($abs, $base . DIRECTORY_SEPARATOR) && is_file($abs)) {
        @unlink($abs);
    }
}

/** Widget de capture (API MediaDevices) – nécessite Assets/js/camera.js */
function camera_widget(bool $withSave = true): string
{
    return '<div class="camera-box mb-2" id="camera"><video playsinline muted></video><img id="photo-preview" class="d-none" alt="Prévisualisation"><div class="camera-guide"></div></div>'
        . '<div class="small text-muted mb-2" id="cam-status">Cliquez sur « Activer la caméra ». Le navigateur demandera l\'autorisation d\'accès.</div>'
        . '<div class="d-flex flex-wrap gap-2">'
        . '<button type="button" class="btn btn-outline-primary btn-sm" id="cam-start"><i class="bi bi-camera-video"></i> Activer la caméra</button>'
        . '<button type="button" class="btn btn-primary btn-sm" id="cam-shot" disabled><i class="bi bi-camera"></i> Capturer</button>'
        . '<button type="button" class="btn btn-outline-secondary btn-sm d-none" id="cam-retake"><i class="bi bi-arrow-repeat"></i> Reprendre</button>'
        . '<label class="btn btn-outline-secondary btn-sm mb-0" title="Choisir une photo enregistrée ou prise avec l\'appareil"><i class="bi bi-image"></i> Importer une photo'
        . '<input type="file" id="cam-file" accept="image/jpeg,image/png,image/webp" capture="user" class="d-none"></label>'
        . ($withSave ? '<button type="submit" class="btn btn-success btn-sm" id="cam-save" disabled><i class="bi bi-check-lg"></i> Valider et enregistrer</button>'
            : '<button type="button" class="d-none" id="cam-save" disabled></button>')
        . '</div>';
}
