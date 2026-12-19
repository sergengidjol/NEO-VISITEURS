<?php
declare(strict_types=1);

/**
 * Réponse du responsable sollicité depuis son téléphone (lien reçu par SMS / WhatsApp).
 * Le lien est personnel, à usage unique et limité dans le temps : il permet seulement
 * d'accepter ou de refuser CETTE visite, au nom du destinataire du message.
 */

header('Cache-Control: no-store');
$raw = (string) ($_GET['t'] ?? '');
$tok = messaging_ready() ? action_token_find($raw, 'spontaneous_decision') : null;

$out = function (string $title, string $html, string $type = 'secondary', string $icon = 'info-circle'): never {
    echo public_page($title, '<div class="text-center mb-3"><i class="bi bi-' . $icon . ' text-' . $type . '" style="font-size:2.6rem"></i></div>'
        . '<h1 class="h5 text-center">' . e($title) . '</h1>' . $html);
    exit;
};

if (!$tok) {
    http_response_code(404);
    $out('Lien invalide', '<p class="text-center text-muted">Ce lien n\'est pas reconnu. Ouvrez la demande dans NEO VISITEURS.</p>', 'danger', 'x-octagon');
}
$s = spontaneous_get((int) $tok['entity_id']);
$decided = $s['status'] !== 'en_attente';
$summary = '<div class="border rounded p-3 mb-3 bg-light">'
    . '<div class="fw-bold fs-5">' . e(person_name($s)) . '</div>'
    . ($s['organization'] ? '<div class="text-muted">' . e($s['organization']) . '</div>' : '')
    . '<div class="small mt-2"><i class="bi bi-signpost"></i> ' . e(label('spontaneous_motif', $s['motif'])) . ($s['motif_details'] ? ' : ' . e($s['motif_details']) : '') . '</div>'
    . ($s['person_sought'] ? '<div class="small"><i class="bi bi-person"></i> Demande : ' . e($s['person_sought']) . '</div>' : '')
    . '<div class="small"><i class="bi bi-building"></i> Service ' . e($s['department_name']) . '</div>'
    . '<div class="small"><i class="bi bi-clock"></i> Arrivé à ' . e(date('H:i', strtotime($s['arrival_at']))) . ' le ' . e(date('d/m/Y', strtotime($s['arrival_at']))) . '</div>'
    . '<div class="small text-muted">Dossier ' . e($s['reference']) . '</div></div>';

if (is_post() && !$decided && $tok['usable']) {
    csrf_verify();
    $accept = ($_POST['decision'] ?? '') === 'accept';
    $comment = trim((string) ($_POST['comment'] ?? '')) ?: null;
    try {
        $GLOBALS['audit_actor'] = ['id' => (int) $tok['user_id'], 'username' => mb_substr($tok['username'] . ' (lien SMS)', 0, 60)];
        tx(function () use ($tok, $s, $accept, $comment) {
            action_token_consume((int) $tok['id']);
            spontaneous_decide((int) $s['id'], $accept, $comment, (int) $tok['user_id']);
            audit('decision_par_lien', 'Visites spontanées', 'spontaneous_visit', $s['id'], null, ['decision' => $accept ? 'acceptee' : 'refusee', 'ip' => client_ip()]);
        });
    } catch (BusinessRuleException $e) {
        $out('Réponse non enregistrée', $summary . '<div class="alert alert-danger">' . e($e->getMessage()) . '</div>'
            . '<a class="btn btn-outline-secondary w-100" href="' . e(url('respond', ['t' => $raw])) . '">Revenir</a>', 'danger', 'exclamation-triangle');
    }
    $out($accept ? 'Visite acceptée' : 'Visite refusée', $summary . '<p class="text-center">' . ($accept
        ? 'L\'agent de sécurité est informé : le visiteur peut être orienté vers vous.'
        : 'L\'agent de sécurité est informé du refus.') . '</p><p class="text-center small text-muted mb-0">Merci, ' . e($tok['full_name']) . '.</p>',
        $accept ? 'success' : 'danger', $accept ? 'check-circle' : 'x-circle');
}

if ($decided) {
    $state = ['acceptee' => ['Visite déjà acceptée', 'success', 'check-circle'], 'refusee' => ['Visite déjà refusée', 'danger', 'x-circle']][$s['status']]
        ?? ['Demande déjà traitée', 'secondary', 'info-circle'];
    $out($state[0], $summary . '<p class="text-center small">' . e(label('spontaneous_status', $s['status']))
        . ($s['host_name'] ? ' par ' . e($s['host_name']) : '') . ($s['host_decision_at'] ? ' à ' . e(date('H:i', strtotime($s['host_decision_at']))) : '')
        . ($s['host_comment'] ? '<br><em>« ' . e($s['host_comment']) . ' »</em>' : '') . '</p>', $state[1], $state[2]);
}
if (!$tok['usable']) {
    $why = $tok['used'] ? 'Ce lien a déjà été utilisé.' : ($tok['expired'] ? 'Ce lien a expiré.' : 'Votre compte n\'est plus actif.');
    $out('Lien inutilisable', $summary . '<p class="text-center">' . e($why) . ' Répondez dans NEO VISITEURS ou appelez l\'accueil.</p>', 'warning', 'hourglass-bottom');
}

$form = fn (string $decision, string $inner) => '<form method="post" action="' . e(url('respond', ['t' => $raw])) . '">' . csrf_field()
    . '<input type="hidden" name="decision" value="' . $decision . '">' . $inner . '</form>';
echo public_page('Visiteur à l\'accueil',
    '<h1 class="h5 text-center mb-1">Un visiteur vous attend à l\'accueil</h1><p class="text-center small text-muted">Bonjour ' . e($tok['full_name']) . ', acceptez-vous de le recevoir ?</p>'
    . $summary
    . $form('accept', '<input type="hidden" name="comment" value=""><button class="btn btn-success btn-lg w-100 mb-3"><i class="bi bi-check-circle"></i> Accepter</button>')
    . '<details class="border rounded p-2"><summary class="text-danger fw-semibold"><i class="bi bi-x-circle"></i> Refuser</summary>'
    . $form('refuse', '<label class="form-label small mt-2" for="comment">Motif du refus (communiqué à l\'accueil)</label>'
        . '<textarea class="form-control mb-2" id="comment" name="comment" rows="2" maxlength="255" required placeholder="Ex. : absent aujourd\'hui, prendre rendez-vous"></textarea>'
        . '<button class="btn btn-danger w-100">Confirmer le refus</button>')
    . '</details><p class="small text-muted text-center mt-3 mb-0">Lien personnel valable jusqu\'à ' . e(date('H:i', strtotime($tok['expires_at']))) . ', utilisable une seule fois.</p>');
