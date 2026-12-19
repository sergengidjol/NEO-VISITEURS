<?php
declare(strict_types=1);

/**
 * Routage interne contrôlé : seules les pages listées ici sont accessibles.
 * page => [fichier, permission(s) requise(s) (l'une d'elles), titre, icône, rang menu (null = hors menu)]
 */
return [
    'dashboard'     => ['Modules/Dashboard/index.php', ['dashboard.view'], 'Tableau de bord', 'speedometer2', 1],
    'visits'        => ['Modules/Visites_Programmees/index.php', ['visits.view'], 'Visites programmées', 'calendar-check', 2],
    'spontaneous'   => ['Modules/Visites_Spontanees/index.php', ['spontaneous.view'], 'Visites spontanées', 'person-walking', 3],
    'invitations'   => ['Modules/Invitations/index.php', ['invitations.view', 'invitations.create', 'spontaneous.create'], 'Visiteurs attendus', 'qr-code', 3.2],
    'visitors'      => ['Modules/Visiteurs/index.php', ['identification.view', 'identification.capture', 'movements.view', 'spontaneous.view', 'visits.view'], 'Registre des visiteurs', 'person-vcard', 3.5],
    'groups'        => ['Modules/Groupes/index.php', ['groups.view'], 'Groupes', 'people', 4],
    'contractors'   => ['Modules/Prestataires/index.php', ['contractors.view'], 'Prestataires', 'building-gear', 5],
    'identification'=> ['Modules/Identification/index.php', ['identification.capture', 'identification.view'], 'Identification', 'camera', 6],
    'badges'        => ['Modules/Badges/index.php', ['badges.view'], 'Badges', 'person-badge', 7],
    'zones'         => ['Modules/Zones/index.php', ['zones.view'], 'Zones d\'accès', 'diagram-3', 8],
    'movements'     => ['Modules/Entrees_Sorties/index.php', ['movements.view'], 'Entrées et sorties', 'arrow-left-right', 9],
    'vehicles'      => ['Modules/Vehicules/index.php', ['vehicles.view'], 'Véhicules', 'truck-front', 10],
    'deliveries'    => ['Modules/Livraisons/index.php', ['deliveries.view'], 'Livraisons et réceptions', 'box-seam', 11],
    'qhse'          => ['Modules/QHSE/index.php', ['qhse.view'], 'QHSE', 'cone-striped', 12],
    'incidents'     => ['Modules/Incidents/index.php', ['incidents.view'], 'Incidents', 'exclamation-octagon', 13],
    'logistics'     => ['Modules/Logistique/index.php', ['logistics.view'], 'Logistique', 'cup-hot', 14],
    'communication' => ['Modules/Communication/index.php', ['communication.view'], 'Communication', 'camera-reels', 15],
    'reports'       => ['Modules/Rapports/index.php', ['reports.view'], 'Rapports', 'bar-chart-line', 16],
    'notifications' => ['Modules/Notifications/index.php', ['notifications.view'], 'Notifications', 'bell', 17],
    'admin'         => ['Modules/Administration/index.php', ['admin.users', 'admin.roles', 'admin.settings', 'admin.referentials', 'admin.backup'], 'Administration', 'gear', 18],
    'audit'         => ['Modules/Audit/index.php', ['audit.view'], 'Journal d\'audit', 'journal-text', 19],
    // Pages techniques (hors menu)
    'search'        => ['Modules/Entrees_Sorties/search.php', ['movements.view', 'contractors.view', 'visits.view', 'spontaneous.view', 'identification.view', 'identification.capture'], 'Recherche', 'search', null],
    'file'          => ['Modules/Identification/file.php', null, 'Fichier', 'file', null],
    'profile'       => ['Modules/Administration/profile.php', null, 'Mon compte', 'person-circle', null],
    'privacy'       => ['Modules/Administration/privacy.php', null, 'Protection des données', 'shield-lock', null],
];
