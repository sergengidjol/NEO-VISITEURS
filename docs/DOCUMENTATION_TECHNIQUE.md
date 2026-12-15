# Documentation technique – NEO VISITEURS

Version 1.0.0 – décembre 2026

## 1. Architecture

NEO VISITEURS est une application PHP 8.2+ sans framework, organisée autour d'un **point d'entrée unique** et de **services métier** indépendants de l'interface.

```
Navigateur ──HTTPS──► index.php ──► Auth (session, droits, réseau) ──► Config/routes.php (liste blanche)
                                                     │
                                                     ▼
                                     Modules/<Module>/index.php  (contrôleur + vue)
                                                     │
                                                     ▼
                              Includes/Services/*.php  (règles de gestion, transactions)
                                                     │
                                                     ▼
                                       MySQL / MariaDB (PDO, requêtes préparées)
```

### 1.1 Cycle d'une requête (`index.php`)

1. En-têtes de sécurité : CSP, `X-Frame-Options: DENY`, `nosniff`, `Referrer-Policy`, `Permissions-Policy` (caméra limitée au site), HSTS en HTTPS.
2. Redirection HTTPS si `APP_FORCE_HTTPS=1`. Hors réseau interne, toute page (y compris la connexion) exige HTTPS.
3. Démarrage de session sécurisée (cookie `HttpOnly`, `SameSite=Strict`, `Secure` en HTTPS, identifiant régénéré à la connexion).
4. `page=login` / `page=logout` traités à part ; sinon l'utilisateur doit être authentifié.
5. Contrôle de validité de session : inactivité (`session_idle_minutes`), révocation côté serveur (`user_sessions`), compte suspendu/désactivé.
6. Accès distant : session ouverte avec double authentification et permission `remote.access` obligatoires.
7. Mot de passe à changer → redirection forcée vers `profile`.
8. La page demandée doit figurer dans `Config/routes.php` ; la permission associée est vérifiée.
9. Toute requête POST doit porter un jeton CSRF valide.
10. Le module s'exécute dans un tampon ; l'entête et le menu sont ajoutés ensuite. Une `BusinessRuleException` devient un message d'erreur et un retour au formulaire (saisie conservée) ; toute autre exception est journalisée et un message générique est affiché (détail visible seulement si `APP_DEBUG=1`).

### 1.2 Arborescence

| Dossier | Rôle |
|---|---|
| `Config/` | `config.php` (paramètres), `environment.php` (lecture du `.env`), `database.php` (connexion PDO), `constants.php` (statuts, libellés, prestations), `routes.php` |
| `Auth/` | `login.php`, `logout.php`, `session.php`, `permissions.php` (RBAC), `totp.php` (double authentification) |
| `Includes/` | `bootstrap.php`, `functions.php` (base de données, sécurité, formats, notifications, téléversements), `ui.php` (composants d'interface), `header/footer/sidebar/navbar/alerts.php` |
| `Includes/Services/` | Règles de gestion : `VisitWorkflow`, `AccessControl`, `Contractors`, `Alerts`, `Documents`, `Identification`, `Backup`, `Retention` |
| `Modules/` | Un dossier par module ; chaque `index.php` traite ses actions POST puis affiche la vue demandée (`action=`) |
| `Database/` | `schema.sql`, `seed.sql`, `install.php`, `demo_data.php`, `backup.php`, `restore.php` |
| `Assets/` | CSS, JS (`app.js`, `camera.js`), images, bibliothèques front dans `Assets/vendor/` |
| `Uploads/` | Fichiers téléversés (photos, lettres, notes, pièces) – **jamais servis directement** |
| `storage/` | `logs/` (erreurs PHP), `backups/` |
| `tests/` | Recette automatisée |

### 1.3 Conventions

- Toutes les requêtes passent par `q()`, `one()`, `all()`, `val()`, `insert()`, `update()` : **requêtes préparées exclusivement**.
- Les sorties HTML sont échappées par `e()` (`htmlspecialchars`, UTF-8).
- Les opérations multi-tables sont regroupées dans `tx()` (transaction, imbrication tolérée).
- Les règles de gestion lèvent `BusinessRuleException` avec un message destiné à l'utilisateur.
- Chaque opération significative appelle `audit()`.
- Les services reçoivent l'identifiant de l'acteur et vérifient ses droits avec `user_can()` (calculés en base), indépendamment de la session.

## 2. Base de données

Base `neo_visiteurs`, moteur InnoDB, `utf8mb4_unicode_ci`, clés étrangères systématiques. Le script `Database/schema.sql` crée 47 tables et les déclencheurs de protection.

### 2.1 Tables principales

| Domaine | Tables |
|---|---|
| Sécurité | `users`, `roles`, `permissions`, `role_permissions`, `user_roles`, `user_permissions`, `login_history`, `user_sessions`, `audit_logs` |
| Référentiels | `departments`, `visit_categories`, `zones`, `badges`, `system_settings`, `reference_sequences` |
| Visites | `visitors`, `visitor_photos`, `visit_requests`, `visit_participants`, `visit_approvals`, `visit_derogations`, `visit_services_tasks`, `logistics_tasks`, `communication_tasks`, `spontaneous_visits`, `mail_deposits` |
| Prestataires | `contractors`, `contractor_referents`, `contractor_workers`, `contractor_interventions`, `contractor_authorizations` |
| Accès | `access_permissions`, `visitor_movements`, `movement_corrections`, `access_refusals`, `badge_assignments`, `zone_access_logs` |
| Véhicules / livraisons | `vehicles`, `vehicle_movements`, `deliveries`, `delivery_receipts` |
| QHSE / incidents | `qhse_records`, `inductions`, `incidents`, `incident_attachments`, `incident_updates` |
| Notifications | `notifications` |

### 2.2 Garanties assurées par la base

| Règle | Mécanisme |
|---|---|
| Une personne ne peut pas être présente deux fois | Colonne générée `visitor_movements.active_person_key` (renseignée tant que la sortie est vide) + index unique |
| Un badge ne peut pas être remis à deux personnes | `badge_assignments.active_badge_key` + index unique |
| Un véhicule ne peut pas entrer deux fois | `vehicle_movements.active_vehicle_key` + index unique |
| Sortie postérieure à l'entrée | Contrainte `CHECK (exit_at IS NULL OR exit_at >= entry_at)` |
| Journal d'audit inaltérable | Déclencheurs refusant `UPDATE` et `DELETE` sur `audit_logs` |
| Historique des mouvements conservé | Déclencheurs refusant `DELETE` sur `visitor_movements`, `vehicle_movements`, `movement_corrections` |
| Avis rendu non modifiable | Déclencheur sur `visit_approvals` : un avis différent de « en attente » ne peut plus changer |
| Dérogation inaltérable | Déclencheurs refusant `UPDATE` / `DELETE` sur `visit_derogations` |
| Références uniques et continues | Table `reference_sequences` verrouillée (`SELECT … FOR UPDATE`) : `VIS-2026-0001`, `VSP-`, `AUT-`, `INT-`, `INC-`, `LIV-`, `NA-` |

### 2.3 Évolutions du schéma

Pour une mise à jour sur une base en production, écrire un script SQL `Database/migrations/AAAAMMJJ_description.sql` contenant uniquement des `ALTER TABLE` / `CREATE TABLE`, le tester sur une copie restaurée, puis l'appliquer après sauvegarde.

## 3. Règles de gestion implémentées

### 3.1 Visites programmées (`VisitWorkflow.php`)

- Statuts : brouillon → soumise → en instruction → en attente de décision → autorisée / refusée / complément demandé / reportée ; annulée ; clôturée.
- La lettre officielle numérisée est **obligatoire** avant transmission à la DG.
- Circuit d'avis strictement ordonné **DI → Sécurité → QHSE** ; un avis défavorable doit être motivé ; le QHSE renseigne EPI et consignes d'induction.
- **Autorisation finale impossible** si un avis est défavorable ou manquant, sauf dérogation valide.
- **Dérogation** (DG, permission `visits.derogate`) : justification, conditions, urgence, date de fin de validité obligatoires ; refusée sur un avis favorable, sur un danger grave signalé, ou sur une date échue ; les avis disponibles / manquants au moment de la décision sont figés ; régularisation a posteriori exigée si un avis manquait.
- Décision d'autorisation : effectif autorisé, prestations, zones, instructions ; création automatique des tâches des services (DI, QHSE, Sécurité, Assistance de Direction si prestations logistiques, Communication si couverture audiovisuelle) et notification de chacun.
- Note officielle PDF (référence `NA-`) générée pour une visite autorisée et archivée.
- Entrée d'un membre : visite autorisée, date du jour, dérogations encore valides, **effectif autorisé non dépassé**.

### 3.2 Visites spontanées

- Fiche visiteur (dédoublonnée par numéro de pièce), photo, motif, service sollicité, dépôt de courrier éventuel.
- Le service sollicité est notifié ; **seul un membre du service** disposant de `spontaneous.decide` (ou la DG / un administrateur) peut accepter ou refuser. Le refus est inscrit au registre des refus.
- Entrée possible seulement si la visite est acceptée et du jour.
- Visiteur sans pièce : justification obligatoire et **validation du Responsable Sécurité** avant toute entrée.

### 3.3 Prestataires (`Contractors.php`)

- Autorisation individuelle par travailleur : en préparation → en attente de validation → autorisée ↔ suspendue → expirée / clôturée.
- Validation impossible si : période échue, travailleur inactif, contrat de l'entreprise inactif ou échu, justificatif QHSE obligatoire manquant ou expiré.
- Période limitée à la fin du contrat. Renouvellement = nouvelle autorisation liée à l'ancienne.
- Contrôle à l'entrée : statut du travailleur, contrat, autorisation valide **ce jour et à cette heure**, justificatifs QHSE.
- Expirations automatiques (tâche planifiée) d'autorisations, de contrats et de justificatifs.

### 3.4 Entrées, sorties, badges, zones (`AccessControl.php`)

- Entrée : point d'entrée de la liste paramétrée, badge obligatoire (paramètre `badge_required`), contrôle d'éligibilité, véhicule associé déjà entré, double entrée refusée.
- Saisie différée (registre papier de secours) : réservée à `movements.correct`, avec justification ; marquée comme telle.
- Sortie : heure ≥ heure d'entrée, jamais future ; traitement obligatoire du badge (restitué, endommagé, perdu, non restitué) ; perte ou non-restitution → incident automatique et badge indisponible.
- Régularisation d'une sortie non enregistrée et corrections : motif obligatoire, valeur initiale conservée dans `movement_corrections`.
- Contrôle de zone : zones générales libres ; zones restreintes uniquement avec un droit (`access_permissions`) valide ; tout refus crée un **incident « accès non autorisé »**.

### 3.5 Alertes (`Alerts.php`)

Exécutées par `cron.php` (et au plus toutes les 10 minutes à l'affichage du tableau de bord) : expirations et échéances (`authorization_alert_days`), présences au-delà de `presence_alert_hour` ou d'un jour précédent, badges non restitués, véhicules présents, groupes dont l'effectif présent ne concorde pas. Les notifications sont dédoublonnées (`dedupe_key`).

## 4. Sécurité

| Exigence | Mise en œuvre |
|---|---|
| Injection SQL | Requêtes préparées PDO uniquement, émulation désactivée |
| XSS | Échappement systématique `e()`, CSP restrictive, aucune donnée injectée dans le JavaScript |
| CSRF | Jeton par session vérifié sur toute requête POST, comparaison à temps constant |
| Mots de passe | Argon2id (bcrypt à défaut), politique : 10 caractères, majuscule, minuscule, chiffre, caractère spécial, différent de l'identifiant ; changement imposé à la première connexion et après réinitialisation |
| Force brute | Verrouillage après `login_max_attempts` échecs par identifiant (et 4× ce seuil par adresse IP) pendant `login_lock_minutes` |
| Sessions | Régénération à la connexion, expiration d'inactivité, révocation serveur, fermeture des autres sessions au changement de mot de passe |
| Droits | RBAC multi-rôles + permissions individuelles (accorder / retirer), vérifiés côté serveur à chaque page et chaque action ; refus journalisés |
| Accès distant | HTTPS obligatoire, profil autorisé (`remote.access`) et **double authentification TOTP** (RFC 6238, anti-rejeu) |
| Administration | Module réservé au réseau interne (`INTERNAL_NETWORKS`) |
| Téléversements | Type réel vérifié (`finfo`), taille limitée, nom aléatoire, stockage hors web, exécution PHP désactivée dans `Uploads/`, service par `page=file` après contrôle des droits (et journalisation) |
| Fichiers sensibles | `.htaccess` racine et par dossier, routeur de développement équivalent |
| Exports | Neutralisation de l'injection de formules (CSV/Excel), exports journalisés |
| Traçabilité | `audit_logs` (utilisateur, action, module, objet, valeurs avant/après, IP, navigateur), inaltérable |

## 5. Bibliothèques

| Bibliothèque | Version | Emplacement |
|---|---|---|
| Bootstrap | 5.3.3 | `Assets/vendor/bootstrap` |
| Bootstrap Icons | 1.11.3 | `Assets/vendor/bootstrap-icons` |
| jQuery | 3.7.1 | `Assets/vendor/jquery` (requis par DataTables) |
| DataTables (+ Bootstrap 5) | 2.x | `Assets/vendor/datatables` |
| Chart.js | 4.x | `Assets/vendor/chartjs` |
| SweetAlert2 | 11.x | `Assets/vendor/sweetalert2` |
| Dompdf | 3.1 | `vendor/` (Composer) |

Extensions PHP requises : `pdo_mysql`, `mbstring`, `fileinfo`, `zip`, `gd` (Dompdf), `intl` recommandée, `curl` (tests).

## 6. Évolutivité (§46)

- **Lecteurs de badges / QR Codes** : `register_entry()` et `register_exit()` sont indépendants de l'interface ; un point d'API peut les appeler avec l'identifiant lu.
- **Contrôle électronique des portes** : `zone_access_allowed()` renvoie la décision d'accès pour une personne présente et une zone.
- **Multisite** : ajouter une table `sites` et une colonne `site_id` sur les points d'entrée, zones et mouvements.
- **Connexion à d'autres applications** : services réutilisables en ligne de commande (voir `cron.php`) ou derrière un futur contrôleur JSON.

## 7. Ajouter un module

1. Créer `Modules/MonModule/index.php` (traiter `is_post()` puis afficher selon `$action`).
2. Déclarer la page dans `Config/routes.php` (fichier, permission(s), titre, icône, rang de menu).
3. Ajouter les permissions dans `Database/seed.sql` (et en production via l'écran Rôles).
4. Mettre la logique métier dans `Includes/Services/` et l'appeler depuis le module.
5. Ajouter les scénarios de test correspondants dans `tests/`.
