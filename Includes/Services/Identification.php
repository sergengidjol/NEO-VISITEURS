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
