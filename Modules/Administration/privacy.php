<?php
declare(strict_types=1);

/** Protection des données personnelles (30) : information, finalités, durées de conservation, droits. */

echo page_header('Protection des données personnelles');
echo '<div class="row g-3"><div class="col-lg-8">';
echo card('Mention d\'information', '<p>' . nl2br(e(setting('privacy_notice', ''))) . '</p>'
    . '<p class="small text-muted mb-0">Cette mention doit être portée à la connaissance des visiteurs (affichage au poste de garde, mention orale lors de l\'enregistrement).</p>');
echo card('Finalités et principes', '<ul class="mb-0">'
    . '<li>Les données sont collectées <strong>exclusivement</strong> pour la sécurité du site, le contrôle des accès et la traçabilité des présences.</li>'
    . '<li>Seules les données nécessaires sont enregistrées (identité, pièce, organisation, motif, photographie, mouvements).</li>'
    . '<li>Les photographies et pièces justificatives ne sont accessibles qu\'aux personnes habilitées ; chaque consultation de fichier est journalisée.</li>'
    . '<li>Les fichiers sont stockés hors de l\'espace public du serveur et servis uniquement après contrôle des droits.</li>'
    . '<li>Les historiques ne peuvent pas être supprimés ou modifiés silencieusement ; toute correction est tracée.</li></ul>');
echo '</div><div class="col-lg-4">';
echo card('Durées de conservation', kv([
    'Photographies' => (int) setting('photo_retention_months', '24') . ' mois',
    'Historiques d\'accès' => (int) setting('data_retention_months', '60') . ' mois',
]) . '<p class="small text-muted mt-2 mb-0">Durées paramétrables par l\'administrateur, à valider par NEO INDUSTRY SA.</p>');
echo card('Droits des personnes', '<p class="small mb-0">Toute personne enregistrée peut exercer ses droits d\'accès et de rectification auprès du Service Sécurité. Les rectifications sont réalisées par un utilisateur habilité et sont tracées dans le journal d\'audit.</p>');
echo '</div></div>';
