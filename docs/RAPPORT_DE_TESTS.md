# Rapport de tests – NEO VISITEURS

- Date d'exécution : 19/12/2026 00:44
- Version : 1.0.0
- Environnement : PHP 8.3.6, 10.11.14-MariaDB-0ubuntu0.24.04.1
- Base de test : `neo_visiteurs_test` (recréée à chaque exécution)
- Commande : `php tests/run_tests.php --report`

**Résultat : 25 / 25 scénarios conformes.**

| N° | Scénario | Résultat attendu | Vérifications | Statut |
|---|---|---|---|---|
| 1 | Enregistrement d'une demande officielle | Dossier créé | ✔ Lettre officielle obligatoire avant transmission<br>✔ Référence attribuée au format VIS-AAAA-NNNN<br>✔ Statut initial brouillon<br>✔ Transmis à la DG (statut soumise)<br>✔ Notification envoyée à la DG<br>✔ Création tracée dans le journal d'audit | **Conforme** |
| 2 | Avis favorable des trois services | Validation possible par la DG | ✔ Ordre DI → Sécurité → QHSE imposé<br>✔ Autorisation impossible tant que les avis manquent<br>✔ Dossier en attente de décision<br>✔ Un avis rendu ne peut plus être modifié [refus base de données]<br>✔ Visite autorisée par la DG<br>✔ Tâches transmises aux services (DI, QHSE, Sécurité, AD, COM)<br>✔ Tâche logistique (salle) créée<br>✔ Tâche communication créée | **Conforme** |
| 3 | Avis défavorable d'un service | Autorisation finale bloquée | ✔ Avis défavorable non motivé refusé<br>✔ Autorisation définitive bloquée par l'avis défavorable<br>✔ Le dossier reste en attente de décision | **Conforme** |
| 4 | Dérogation exceptionnelle | Décision historisée | ✔ Justification et conditions obligatoires<br>✔ Pas de dérogation sur un avis favorable<br>✔ Dérogation enregistrée avec avis disponibles et manquants<br>✔ Autorisation possible sous dérogation<br>✔ Une dérogation ne peut pas être modifiée [refus base de données]<br>✔ Une dérogation ne peut pas être supprimée [refus base de données]<br>✔ Dérogation tracée dans l'audit<br>✔ Avis manquant en urgence : régularisation a posteriori exigée<br>✔ Danger grave signalé par le QHSE : aucune dérogation possible | **Conforme** |
| 5 | Génération d'une note officielle | PDF conforme | ✔ Note impossible pour une visite non autorisée<br>✔ Fichier PDF produit<br>✔ Référence de note attribuée (NA-AAAA-NNNN)<br>✔ La note mentionne la référence du dossier, l'organisation et l'effectif<br>✔ Fichier stocké hors de l'espace public (Uploads protégé) | **Conforme** |
| 6 | Enregistrement d'un visiteur spontané | Fiche créée | ✔ Fiche visiteur créée (nom en majuscules)<br>✔ Pas de doublon pour la même pièce d'identité<br>✔ Visite spontanée créée (VSP-)<br>✔ Service sollicité notifié<br>✔ Entrée impossible avant acceptation du service<br>✔ Un autre service ne peut pas décider<br>✔ Acceptation enregistrée<br>✔ Refus tracé dans le registre des refus | **Conforme** |
| 7 | Capture d'une photographie | Photo enregistrée | ✔ Photo enregistrée et rattachée à la fiche<br>✔ Fichier image présent sur le disque<br>✔ Nom de fichier aléatoire (non devinable)<br>✔ Contenu non image rejeté<br>✔ Historique des photos conservé<br>✔ Photo supprimée : fiche reprise par la photo la plus récente restante<br>✔ Photo supprimée : fichier effacé du disque<br>✔ Suppression de photo tracée dans l'audit<br>✔ Suppression d'une photo via la fiche d'une autre personne refusée<br>✔ Choix de la photo de la fiche | **Conforme** |
| 8 | Enregistrement d'un prestataire | Fiche individuelle créée | ✔ Fiche individuelle du travailleur créée et rattachée à l'entreprise<br>✔ Autorisation refusée sans formation sécurité valide (QHSE)<br>✔ Entrée refusée sans autorisation valide<br>✔ Autorisation validée (AUT-)<br>✔ Période au-delà du contrat refusée | **Conforme** |
| 9 | Affectation d'une zone | Droits correctement appliqués | ✔ Accès autorisé à la zone affectée (production)<br>✔ Accès refusé à une zone non affectée (technique)<br>✔ Incident « accès non autorisé » créé automatiquement<br>✔ Zone en accès général autorisée<br>✔ Contrôles journalisés | **Conforme** |
| 10 | Autorisation expirée | Nouvelle entrée bloquée | ✔ Autorisation passée automatiquement au statut « expirée »<br>✔ Entrée bloquée avec autorisation expirée<br>✔ Aucun badge attribué lors du refus<br>✔ Réactivation directe d'une autorisation expirée interdite<br>✔ Renouvellement : nouvelle autorisation liée à l'ancienne | **Conforme** |
| 11 | Attribution d'un badge | Badge indisponible | ✔ Badge passé au statut « attribué »<br>✔ Le même badge ne peut pas être remis à une autre personne<br>✔ Entrée sans badge refusée (badge obligatoire) | **Conforme** |
| 12 | Restitution du badge | Badge disponible | ✔ Sortie impossible sans traitement du badge<br>✔ Badge restitué : de nouveau disponible<br>✔ Restitution historisée<br>✔ Badge perdu : statut « perdu » et incident créé | **Conforme** |
| 13 | Enregistrement d'une entrée | Présence actualisée | ✔ Présence enregistrée (statut présent, agent, point, heure)<br>✔ Nombre de personnes présentes actualisé<br>✔ Entrée sans autorisation refusée<br>✔ Dépassement de l'effectif autorisé refusé<br>✔ Point d'entrée inconnu refusé | **Conforme** |
| 14 | Enregistrement d'une sortie | Présence clôturée | ✔ Sortie enregistrée (heure, agent)<br>✔ Personne n'est plus présente<br>✔ Double sortie refusée<br>✔ Heure de sortie antérieure à l'entrée refusée (contrôle base) [refus base de données]<br>✔ Suppression d'un mouvement interdite [refus base de données] | **Conforme** |
| 15 | Double entrée | Opération refusée | ✔ Seconde entrée d'un travailleur déjà présent refusée<br>✔ Garantie en base (contrainte d'unicité de présence) [refus base de données]<br>✔ Une seule présence ouverte | **Conforme** |
| 16 | Véhicule entrant | Mouvement créé | ✔ Mouvement véhicule créé, immatriculation normalisée<br>✔ Véhicule déjà présent : double entrée refusée | **Conforme** |
| 17 | Livraison reçue | Confirmation enregistrée | ✔ Confirmation de réception enregistrée distinctement du passage du véhicule<br>✔ Référence LIV- attribuée<br>✔ Sortie du véhicule enregistrée | **Conforme** |
| 18 | Déclaration d'incident | Fiche créée | ✔ Fiche incident créée (INC-), statut nouveau<br>✔ Historique de suivi initialisé<br>✔ Incident confidentiel notifié aux seuls habilités<br>✔ Nature et description obligatoires | **Conforme** |
| C1 | Journal d'audit inaltérable | Modification et suppression impossibles | ✔ Modification du journal refusée [refus base de données]<br>✔ Suppression du journal refusée [refus base de données] | **Conforme** |
| C2 | Sortie non enregistrée et régularisation | Anomalie signalée puis régularisation tracée | ✔ Alerte de présence anormale générée<br>✔ Sortie régularisée, motif conservé<br>✔ Correction historisée | **Conforme** |
| C3 | Visiteur sans pièce d'identité | Validation exceptionnelle obligatoire | ✔ Justification obligatoire<br>✔ Entrée bloquée avant validation du responsable sécurité<br>✔ Entrée possible après validation exceptionnelle | **Conforme** |
| C4 | Politique de mots de passe et hachage | Mots de passe robustes, hachés en Argon2id/bcrypt | ✔ Mot de passe faible rejeté<br>✔ Mot de passe robuste accepté<br>✔ Aucun mot de passe en clair (hachage Argon2id ou bcrypt)<br>✔ Double authentification (TOTP) : code valide accepté<br>✔ Double authentification : rejeu du même code refusé | **Conforme** |
| 19 | Rapport journalier | Export disponible | ✔ Connexion du responsable sécurité<br>✔ Rapport journalier affiché<br>✔ Export Excel (XLSX) disponible<br>✔ Export CSV disponible<br>✔ Export PDF disponible<br>✔ Export tracé dans le journal d'audit | **Conforme** |
| 20 | Tentative d'accès non autorisé | Permission refusée | ✔ Connexion de l'agent de sécurité<br>✔ Administration refusée à un agent (403)<br>✔ Journal d'audit refusé à un agent (403)<br>✔ Décision DG refusée à un agent (403), même par requête forgée<br>✔ Tentative journalisée (acces_refuse)<br>✔ Utilisateur non connecté redirigé vers la connexion | **Conforme** |
| C5 | Protections web (CSRF, XSS, verrouillage, fichiers) | Attaques courantes bloquées | ✔ Requête POST sans jeton CSRF refusée (403)<br>✔ Données affichées échappées (XSS)<br>✔ Compte verrouillé après 5 échecs, même avec le bon mot de passe<br>✔ Répertoires protégés inaccessibles (Uploads, .env)<br>✔ Photo inaccessible sans authentification<br>✔ Photo inaccessible sans habilitation (403)<br>✔ Photo consultable par un agent habilité | **Conforme** |

Les scénarios 1 à 20 correspondent au §41 du cahier des charges ; les scénarios C1 à C5 couvrent des exigences de sécurité complémentaires (§24, §28, §31).

## Tests complémentaires

### Parcours bout en bout par formulaires (`php tests/http_flows.php`)

Ces 101 contrôles passent par l'interface web, avec de vrais formulaires et jetons CSRF, sur la base de test chargée des données de démonstration. Ils couvrent :

- le circuit complet d'une visite programmée : création, lettre, transmissions, avis DI → Sécurité → QHSE, décision, note officielle ;
- l'entrée groupée d'une délégation ;
- la visite spontanée et le dépôt de courrier ;
- les prestataires et autorisations ;
- les entrées et sorties avec badge, les véhicules, les livraisons ;
- la QHSE, les incidents, la logistique et la communication ;
- les rapports et exports ;
- l'administration : utilisateurs, rôles, permissions individuelles, paramètres, suspension, sauvegarde depuis l'interface ;
- le changement de mot de passe ;
- les groupes : heure commune d'arrivée et de départ (heure future refusée, départ de tout le groupe à la même heure, badges restitués) ;
- le registre des visiteurs : visite d'un jour précédent retrouvée par le registre, la fiche visiteur, la recherche par nom et la recherche globale ;
- l'alerte SMS / WhatsApp au service visité (pilote « journal ») :
  - message vers le numéro du responsable au format +237, avec un lien personnel ;
  - page de réponse sans connexion ; lien inconnu refusé ;
  - refus sans motif rejeté, le lien restant utilisable ;
  - acceptation depuis le téléphone, journalisée au nom du responsable ; agent informé ;
  - lien réutilisé ou expiré sans effet ;
  - jetons masqués dans l'historique ; aucune alerte si le responsable l'a désactivée ;
- le pré-enregistrement avec QR code :
  - invitation créée par la personne visitée et envoyée par SMS (code + lien) ;
  - page du visiteur avec QR code ; invitation invisible pour un autre service ;
  - scan à l'accueil, y compris un code tapé par une douchette QWERTY sur un poste AZERTY ; code inconnu refusé ;
  - arrivée : visite créée déjà acceptée, pièce d'identité enregistrée, hôte prévenu, aucune demande d'accord envoyée ; puis entrée avec badge ;
  - second passage le même jour refusé ; invitation sur plusieurs jours non valable la veille ;
  - annulation avec message au visiteur ; date passée refusée ;
- l'administration des messages : historique, message d'essai, diagnostic, préférences d'alerte du profil, numéro invalide refusé.

La mise à jour d'une base créée avec la version précédente (`php Database/migrate.php`) a été vérifiée : structure identique à une installation neuve, droits attribués aux rôles, migration relancée sans effet. Le QR code affiché a été décodé avec la bibliothèque de lecture de l'accueil (jsQR) : le contenu correspond au code d'accès.

**Résultat : 101 réussis, 0 échec ; aucune erreur PHP journalisée.**

### Navigation par profil

86 pages ont été parcourues avec les profils superadmin, agent de sécurité, DG, RH, QHSE, communication et maintenance. Seules les réponses 200, 302 et 403 attendues ont été obtenues, sans aucune erreur serveur.

### Sauvegarde et restauration (§42)

1. Sauvegarde complète.
2. Dégradation volontaire : suppression d'une table et modification de données.
3. `Database/restore.php` : la base est revenue à l'identique et les déclencheurs de protection sont actifs.

Détail dans [SAUVEGARDE_RESTAURATION.md](SAUVEGARDE_RESTAURATION.md) §4.1.

### Déploiement Apache

Déploiement vérifié sous Apache 2.4 en sous-dossier `/NEO-VISITEURS/` avec le fichier `.htaccess` fourni :

- l'application fonctionne : connexion, navigation, export XLSX ;
- `.env`, `Config/`, `Uploads/`, `Database/`, `Modules/`, `vendor/`, `storage/`, `.git`, `cron.php` et `composer.json` répondent tous 403 ;
- les en-têtes CSP, `X-Frame-Options` et `nosniff` sont présents.

### Compatibilité MySQL 8 (serveur de Laragon)

Tests repris sur **MySQL 8.0.46**, en mode strict par défaut (`ONLY_FULL_GROUP_BY`, `STRICT_TRANS_TABLES`), en plus de MariaDB 10.11 :

- import direct de `schema.sql` puis `seed.sql` : réussi ;
- `install.php` : réussi ;
- recette : 25/25 conformes ;
- parcours bout en bout : 61/61 ;
- 146 pages et exports parcourus avec 4 profils, sans erreur ;
- sauvegarde, dégradation puis restauration : base revenue à l'identique.

Corrections apportées :

- **Mot réservé.** La colonne `reference_sequences.last_value`, mot réservé de MySQL 8, a été renommée `seq_value`. Elle bloquait l'import du schéma (erreur 1064).
- **Collision de noms de sauvegarde.** Les sauvegardes prises dans la même seconde reçoivent désormais un suffixe (`-2`, `-3`…). Auparavant, la sauvegarde de sécurité prise juste avant une restauration pouvait écraser le fichier à restaurer.

### Points restant à vérifier sur site

- Capture photo avec la webcam réelle des postes de garde. Le code utilise l'API standard MediaDevices, qui exige HTTPS ou `localhost`.
- Certificat HTTPS, accès distant avec double authentification depuis l'extérieur, et valeur exacte de `INTERNAL_NETWORKS`.
- Planification des tâches (`cron.php`) sur le serveur de production.
- Envoi réel des SMS / WhatsApp avec le compte du fournisseur retenu (identifiants à saisir dans `.env`), modèle WhatsApp approuvé par Meta, et accès au lien « Accepter / Refuser » depuis un téléphone (Wi-Fi interne ou HTTPS public).
- Lecture du QR code avec la douchette et la webcam réelles des postes de garde.
