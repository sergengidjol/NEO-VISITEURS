<?php
declare(strict_types=1);

/** Page personnelle du visiteur pré-enregistré : QR code et code d'accès à présenter à l'accueil. */

header('Cache-Control: no-store');
$raw = (string) ($_GET['t'] ?? '');
$inv = null;
if (preg_match('/^[a-f0-9]{64}$/', $raw) && db_table_exists('invitations')) {
    $id = val('SELECT id FROM invitations WHERE access_token = ?', [$raw]);
    $inv = $id ? invitation_get((int) $id) : null;
}
if (!$inv) {
    http_response_code(404);
    echo public_page('Invitation', '<div class="text-center"><i class="bi bi-x-octagon text-danger" style="font-size:2.6rem"></i>'
        . '<h1 class="h5 mt-2">Invitation introuvable</h1><p class="text-muted mb-0">Vérifiez le lien reçu ou contactez la personne qui vous a invité.</p></div>');
    exit;
}
$today = date('Y-m-d');
$valid = in_array($inv['status'], ['prevue', 'arrivee'], true) && $inv['valid_to'] >= $today;
$when = date('d/m/Y', strtotime($inv['expected_date'])) . ($inv['expected_time'] ? ' à ' . substr($inv['expected_time'], 0, 5) : '');
$head = '<script defer src="' . e(asset('Assets/vendor/qrcode/qrcode.js')) . '"></script><script defer src="' . e(asset('Assets/js/invitations.js')) . '"></script>';

$body = '<h1 class="h5 text-center mb-1">Bonjour ' . e($inv['first_name']) . ' ' . e($inv['last_name']) . '</h1>'
    . '<p class="text-center text-muted small mb-3">Vous êtes attendu(e) chez ' . e(setting('company_name', 'NEO INDUSTRY SA')) . '</p>';
if (!$valid) {
    $why = $inv['status'] === 'annulee' ? 'Cette invitation a été annulée.' : 'Cette invitation n\'est plus valable.';
    $body .= '<div class="alert alert-warning text-center"><i class="bi bi-exclamation-triangle"></i> ' . e($why) . '<br>Contactez ' . e($inv['host_name']) . '.</div>';
} else {
    $body .= '<div class="text-center"><div class="qr-box mx-auto" data-qr="' . e($inv['code']) . '"></div>'
        . '<div class="invitation-code mt-2">' . e(invitation_code_display($inv['code'])) . '</div>'
        . '<p class="small text-muted mb-3">Présentez ce QR code (ou ce code) à l\'accueil, avec votre pièce d\'identité.</p></div>';
}
$body .= '<ul class="list-group mb-3">'
    . '<li class="list-group-item"><i class="bi bi-calendar-event text-primary"></i> <strong>' . e($when) . '</strong>'
    . ($inv['valid_to'] !== $inv['expected_date'] ? '<div class="small text-muted">Valable jusqu\'au ' . e(date('d/m/Y', strtotime($inv['valid_to']))) . '</div>' : '') . '</li>'
    . '<li class="list-group-item"><i class="bi bi-person-badge text-primary"></i> ' . e($inv['host_name']) . '<div class="small text-muted">' . e($inv['department_name']) . '</div></li>'
    . '<li class="list-group-item"><i class="bi bi-geo-alt text-primary"></i> ' . e(setting('company_address', '')) . '</li>'
    . ($inv['visitor_message'] ? '<li class="list-group-item small"><i class="bi bi-chat-left-text text-primary"></i> ' . e($inv['visitor_message']) . '</li>' : '')
    . '</ul>'
    . ($valid ? '<button type="button" class="btn btn-outline-secondary w-100 d-print-none" data-print><i class="bi bi-printer"></i> Imprimer</button>' : '')
    . '<p class="small text-muted text-center mt-3 mb-0">Réf. ' . e($inv['reference']) . ' – ' . e(setting('privacy_notice', '')) . '</p>';
echo public_page('Votre invitation', $body, $head);
