# NEO VISITEURS

**Identifier – Autoriser – Contrôler – Tracer**

Application web de gestion des visiteurs, des prestataires et du contrôle d'accès du site industriel de **NEO INDUSTRY SA**, réalisée selon le cahier des charges fonctionnel et technique (décembre 2026).

- PHP 8.2+ natif (sans framework), MySQL 8 / MariaDB 10.6+ via PDO
- Bootstrap 5.3, Bootstrap Icons, DataTables, Chart.js, SweetAlert2 (fournis localement : aucun accès Internet requis)
- Capture photo par webcam (MediaDevices), notes officielles PDF (Dompdf), exports PDF / Excel / CSV
- Point d'entrée unique `index.php?page=…` avec routage contrôlé (`Config/routes.php`)

## Modules

| # | Module | Page |
|---|---|---|
| 1 | Tableau de bord (indicateurs, présents, alertes, accès rapide poste de garde) | `dashboard` |
| 2 | Visites programmées : circuit DG → DI → Sécurité → QHSE → décision DG, dérogations, note officielle, tâches | `visits` |
| 3 | Visites spontanées : accueil, accord du service sollicité (dans l'application ou par SMS / WhatsApp avec lien « Accepter / Refuser »), dépôt de courrier | `spontaneous` |
| 3 bis | Visiteurs attendus : pré-enregistrement par la personne visitée, code d'accès et QR code envoyés au visiteur, scan à l'accueil | `invitations` |
| 4 | Groupes et délégations : participants, effectif, entrée/sortie groupée | `groups` |
| 5 | Prestataires : entreprises, travailleurs, référents, autorisations, équipes | `contractors` |
| 6 | Identification photographique (webcam) | `identification` |
| 7 | Badges : stock, attribution, restitution, pertes | `badges` |
| 8 | Zones d'accès et contrôles | `zones` |
| 9 | Entrées et sorties : contrôle d'éligibilité, double entrée impossible, régularisations | `movements` |
| 10 | Véhicules | `vehicles` |
| 11 | Livraisons et réceptions | `deliveries` |
| 12 | QHSE : préparation des visites, inductions, justificatifs | `qhse` |
| 13 | Incidents de sécurité | `incidents` |
| 14 | Logistique | `logistics` |
| 15 | Communication | `communication` |
| 16 | Rapports et statistiques (PDF / Excel / CSV) | `reports` |
| 17 | Notifications internes | `notifications` |
| 18 | Administration (utilisateurs, rôles, permissions, référentiels, paramètres, messages SMS / WhatsApp, sessions, sauvegardes, diagnostic) | `admin` |
| 19 | Journal d'audit | `audit` |

## Installation rapide (Laragon / Windows)

1. Copier le dossier dans `C:\laragon\www\NEO-VISITEURS` et démarrer Apache + MySQL dans Laragon.
2. Ouvrir le terminal Laragon dans ce dossier :
   ```bat
   composer install --no-dev
   copy .env.example .env
   ```
3. Éditer `.env` : identifiants MySQL (`DB_USER`, `DB_PASS`), `APP_URL`, et `MYSQL_BIN_DIR` (ex. `C:/laragon/bin/mysql/mysql-8.0.30-winx64/bin`).
4. Installer la base :
   ```bat
   php Database\install.php --admin-password="VotreMotDePasse#2026"
   ```
   Ajouter `--demo` pour charger des données de démonstration.
   **Import manuel (phpMyAdmin / HeidiSQL)**, si vous ne pouvez pas utiliser `install.php` :
   1. Créez la base `neo_visiteurs`, interclassement `utf8mb4_unicode_ci`, et sélectionnez-la.
   2. Importez `Database/schema.sql`, puis `Database/seed.sql`. Utilisez la fonction *Importer* ou *Exécuter un fichier SQL*, et non un copier-coller partiel.
   3. Si un import précédent a échoué à mi-chemin, supprimez la base et recommencez à l'étape 1 : les tables déjà créées provoqueraient l'erreur « Table already exists ».
5. Ouvrir `http://localhost/NEO-VISITEURS/` et se connecter avec `superadmin`.

Comptes créés : `superadmin, admin, dg, di, chefsecu, agent1, qhse, assistante, com, rh, maint` — mot de passe initial `Neo@2026!`, **changement obligatoire à la première connexion**. Désactivez ou supprimez les comptes inutiles avant la mise en production.

### Données de test

Pour essayer le logiciel avec un jeu de données réaliste (base de **test** uniquement) :

```bat
cd C:\laragon\www\NEO-VISITEURS
php Database\test_data.php
```

Cela ajoute :
- 30 visiteurs avec photo, reçus dans les différents services (présents, en attente, refusés, courriers, visites des jours passés) ;
- 6 prestataires (POSEÏDON, REINE MULTI SERVICES, ECLYPSE, BULLER, TOUTHON, YOGA) et leurs travailleurs ;
- 5 groupes ou délégations à différents stades ;
- 4 visiteurs pré-enregistrés avec QR code (2 attendus aujourd'hui, 1 demain, 1 audit sur 3 jours).

Pour les véhicules et la logistique :

```bat
php Database\test_data_logistique.php
```

Cela ajoute :
- 15 véhicules (9 camions, 4 berlines, 2 motos) et leurs passages ;
- 10 livraisons (cacao, gaz, matériel électrique, ciment, gasoil, pièces détachées, EPI, fournitures) ;
- 4 réceptions, à différents stades.

Faites une sauvegarde avant (`php Database\backup.php`) : c'est le moyen le plus simple de revenir en arrière.

Installation détaillée, configuration HTTPS et serveur Linux : voir [docs/GUIDE_ADMINISTRATION.md](docs/GUIDE_ADMINISTRATION.md).

## En cas de problème

- **« Erreur technique » (500)** : la page donne une référence `ERR-…`. Connectez-vous en `superadmin` depuis le réseau interne, puis ouvrez *Administration → Diagnostic*. Cette page vérifie l'installation et affiche l'erreur correspondante.
- **La caméra ne s'active pas** : les navigateurs exigent `https://` ou `http://localhost`. Sous Laragon, activez SSL (*Menu → Apache → SSL → Enabled*). Voir [docs/GUIDE_ADMINISTRATION.md](docs/GUIDE_ADMINISTRATION.md) §4.1.
- **Mise à jour d'une installation existante** : après avoir remplacé les fichiers, lancez `php Database/migrate.php` (ou *Administration → Diagnostic → Mettre à jour la base*). Les données sont conservées.
- **SMS / WhatsApp** : par défaut, les messages sont seulement écrits dans `storage/logs/messages.log`. Pour un envoi réel, renseignez un fournisseur dans `.env` (voir [docs/GUIDE_ADMINISTRATION.md](docs/GUIDE_ADMINISTRATION.md) §13).
- **« Forbidden » sur `Database/install.php`** : c'est normal, ce script se lance uniquement en ligne de commande.

## Tâches planifiées

```bat
php cron.php            :: toutes les 5 à 10 minutes : expirations, présences tardives, badges, véhicules,
                        ::   nouvelles tentatives des SMS / WhatsApp, invitations expirées
php cron.php --daily    :: chaque nuit : purge des photos hors délai de conservation + sauvegarde
```

## Tests

```bash
php tests/run_tests.php --report   # 20 scénarios du §41 + règles de sécurité → docs/RAPPORT_DE_TESTS.md
php tests/http_flows.php           # parcours complets par l'interface web (formulaires réels)
```

Les tests utilisent une base séparée `<DB_NAME>_test`, recréée à chaque exécution.

## Documentation

| Document | Contenu |
|---|---|
| [docs/DOCUMENTATION_TECHNIQUE.md](docs/DOCUMENTATION_TECHNIQUE.md) | Architecture, base de données, règles de gestion, sécurité |
| [docs/GUIDE_ADMINISTRATION.md](docs/GUIDE_ADMINISTRATION.md) | Installation, configuration, utilisateurs, droits, exploitation |
| [docs/GUIDE_UTILISATEUR.md](docs/GUIDE_UTILISATEUR.md) | Utilisation par profil (agent, DG, services, QHSE, référents…) |
| [docs/SAUVEGARDE_RESTAURATION.md](docs/SAUVEGARDE_RESTAURATION.md) | Sauvegarde, restauration, plan de reprise |
| [docs/PROCEDURES.md](docs/PROCEDURES.md) | Procédures de gestion des accès et des dérogations |
| [docs/RAPPORT_DE_TESTS.md](docs/RAPPORT_DE_TESTS.md) | Résultats de la recette automatisée |

## Arborescence

```
Assets/       CSS, JS, images, bibliothèques front (vendor/)
Auth/         connexion, sessions, permissions, double authentification
Config/       configuration, constantes, routes
Database/     schema.sql, seed.sql, install.php, demo_data.php, backup.php, restore.php
Includes/     fonctions communes, interface, services métier (Includes/Services)
Modules/      un dossier par module fonctionnel
Uploads/      fichiers téléversés (jamais servis directement)
storage/      journaux techniques, sauvegardes
tests/        recette automatisée
index.php     point d'entrée unique
```
