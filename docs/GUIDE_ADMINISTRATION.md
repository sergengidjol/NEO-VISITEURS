# Guide d'administration – NEO VISITEURS

Destinataires : Superadministrateur (DSI) et Administrateur fonctionnel.

## 1. Prérequis

| Composant | Version |
|---|---|
| PHP | 8.2 ou supérieur, extensions `pdo_mysql`, `mbstring`, `fileinfo`, `zip`, `gd`, `intl` |
| MySQL / MariaDB | MySQL 8.0+ ou MariaDB 10.6+ (InnoDB, utf8mb4) |
| Serveur web | Apache 2.4 avec `mod_rewrite` et `mod_headers` (Laragon sous Windows) |
| Composer | 2.x (installe Dompdf) |
| Navigateur des postes | Chrome, Edge ou Firefox récents ; webcam pour la prise de photo |

## 2. Installation

### 2.1 Windows / Laragon (serveur interne)

1. Copier le dossier dans `C:\laragon\www\NEO-VISITEURS`, démarrer Apache et MySQL.
2. Dans le terminal Laragon, à la racine du projet :
   ```bat
   composer install --no-dev
   copy .env.example .env
   ```
3. Éditer `.env` (voir §3).
4. Créer la base et les données de référence :
   ```bat
   php Database\install.php --admin-password="MotDePasseFort#2026"
   ```
   Options : `--demo` (données de démonstration, **jamais en production**), `--fresh --yes` (supprime puis recrée la base : **destructif**).
5. Ouvrir `http://<serveur>/NEO-VISITEURS/` et se connecter avec `superadmin`.

### 2.2 Linux (Apache)

```bash
sudo apt install apache2 php8.3 php8.3-mysql php8.3-mbstring php8.3-zip php8.3-gd php8.3-intl mariadb-server
sudo a2enmod rewrite headers
# VirtualHost : DocumentRoot sur le dossier du projet, "AllowOverride All"
cd /var/www/NEO-VISITEURS && composer install --no-dev && cp .env.example .env
php Database/install.php --admin-password='MotDePasseFort#2026'
sudo chown -R www-data: Uploads storage
```

### 2.3 Compte de base de données

Ne pas utiliser `root` en production. Créer un compte dédié :

```sql
CREATE USER 'neo_app'@'localhost' IDENTIFIED BY '<mot de passe long>';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, TRIGGER,
      LOCK TABLES, SHOW VIEW, CREATE TEMPORARY TABLES ON neo_visiteurs.* TO 'neo_app'@'localhost';
```

`TRIGGER`, `LOCK TABLES` et `SHOW VIEW` sont nécessaires à la sauvegarde et à la restauration.

### 2.4 Après l'installation

- Comptes livrés : `superadmin, admin, dg, di, chefsecu, agent1, qhse, assistante, com, rh, maint`, mot de passe initial `Neo@2026!` avec **changement obligatoire** à la première connexion.
- Renommer ou désactiver les comptes qui ne correspondent pas à une personne réelle, puis créer les comptes nominatifs.
- Vérifier les paramètres (Administration → Paramètres) et les référentiels (départements, catégories, zones, badges).
- **Base de test uniquement** : `php Database/test_data.php` ajoute un jeu de données d'essai. Il contient :
  - 30 visiteurs avec photo, répartis dans les services ;
  - 6 prestataires (POSEÏDON, REINE MULTI SERVICES, ECLYPSE, BULLER, TOUTHON, YOGA) avec travailleurs, formations et autorisations ;
  - 5 groupes ou délégations ;
  - 4 visiteurs pré-enregistrés avec QR code.

  Le script passe par les règles métier du logiciel et s'exécute en une seule transaction : en cas d'erreur, rien n'est ajouté. Une seconde exécution est refusée, sauf avec `--force`. `php Database/test_data_logistique.php` ajoute de la même façon 15 véhicules (9 camions, 4 berlines, 2 motos), 10 livraisons et 4 réceptions. Pour revenir en arrière, restaurez une sauvegarde faite avant, ou réinstallez avec `install.php --fresh`.

## 3. Configuration (`.env`)

| Clé | Rôle |
|---|---|
| `APP_ENV` / `APP_DEBUG` | `production` / `0` en exploitation (aucun détail technique affiché) |
| `APP_URL` | URL publique de l'application |
| `APP_TIMEZONE` | Fuseau horaire (ex. `Africa/Douala`) |
| `APP_FORCE_HTTPS` | `1` dès qu'un certificat est installé |
| `INTERNAL_NETWORKS` | Plages CIDR du réseau interne ; tout le reste est « accès distant » |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` | Connexion à la base |
| `MYSQL_BIN_DIR` | Dossier de `mysqldump` / `mysql` si absents du PATH |

Le fichier `.env` ne doit jamais être copié dans un dépôt Git ni être lisible par le web (bloqué par `.htaccess`).

## 4. HTTPS et accès distant

Le cahier des charges impose l'accès distant uniquement en HTTPS avec authentification renforcée.

1. Installer un certificat (autorité interne ou publique) sur Apache, activer `mod_ssl`, rediriger le port 80 vers 443.
2. Mettre `APP_FORCE_HTTPS=1`.
3. Renseigner `INTERNAL_NETWORKS` avec les plages exactes de l'usine.

Comportement de l'application :

- **Réseau interne** : connexion par identifiant et mot de passe ; la double authentification est appliquée si l'utilisateur l'a activée.
- **Hors réseau interne** :
  - toute page est refusée hors HTTPS ;
  - seuls les utilisateurs ayant la permission `remote.access` (par défaut DG, DI, Responsable Sécurité, QHSE) **et** une double authentification active peuvent se connecter ;
  - le module Administration reste inaccessible.
- **Activation de la double authentification** : l'utilisateur, depuis le réseau interne, ouvre *Mon profil → Double authentification*, scanne le QR code avec une application TOTP (Google Authenticator, Microsoft Authenticator, FreeOTP…) et confirme avec un code.
- **Perte du téléphone** : un administrateur réinitialise le mot de passe de l'utilisateur, puis l'utilisateur désactive et réactive la double authentification depuis le réseau interne.

Si un reverse proxy est placé devant Apache, s'assurer que l'adresse IP du client réel est transmise à PHP (module `mod_remoteip`), sinon tous les accès paraîtront internes.

### 4.1 Caméra des postes de garde

Les navigateurs n'autorisent la webcam que sur une adresse sécurisée : `https://…`, ou `http://localhost`. Avec une adresse comme `http://neo-visiteurs.cm`, la caméra est bloquée par le navigateur, même si le serveur tourne sur le même poste.

- **Laragon** :
  1. Ouvrez *Menu → Apache → SSL → Enabled*. Laragon crée le certificat et l'hôte `https://neo-visiteurs.cm`.
  2. Faites approuver ce certificat par le poste. Pour cela, cliquez sur *Menu → Apache → SSL → Add laragon.crt to Trust Store*.
  3. Mettez `APP_URL=https://neo-visiteurs.cm` dans `.env`.
- **En production** : utilisez un certificat de l'autorité interne ou un certificat public (§4).
- **En attendant** : le bouton « Importer une photo » permet de joindre une image prise avec un autre appareil.

### 4.2 Page de diagnostic

*Administration → Diagnostic* (réseau interne, permission `admin.settings`) vérifie :
- la version de PHP et les extensions requises ;
- `vendor/`, `.env`, et les droits d'écriture sur `Uploads/` et `storage/` ;
- la base : version, tables, version du schéma, déclencheurs, données de référence ;
- `mysqldump` ;
- l'adresse utilisée pour la caméra.

Elle affiche aussi les dernières erreurs techniques. Chaque ligne en rouge indique comment corriger le problème.

En cas d'« erreur technique », la page affichée donne une **référence** (`ERR-AAAAMMJJ-HHMMSS-XXXX`). Cette même référence se retrouve dans le journal (`storage/logs/php-errors.log`) et dans la page de diagnostic. Un administrateur connecté depuis le réseau interne voit directement la cause de l'erreur.

## 5. Utilisateurs, rôles et permissions

### 5.1 Principes

- Un utilisateur peut cumuler plusieurs rôles ; ses droits sont l'union des permissions des rôles, plus les permissions accordées individuellement, moins les permissions retirées individuellement.
- Les droits sont vérifiés **côté serveur** à chaque page et chaque action ; les changements prennent effet sous deux minutes, ou immédiatement après une révocation des sessions.
- Seul un Superadministrateur peut attribuer le rôle Superadministrateur ; le dernier Superadministrateur actif ne peut pas être suspendu ni perdre ce rôle.

### 5.2 Rôles livrés

| Code | Rôle | Usage |
|---|---|---|
| SUPERADMIN | Superadministrateur | Toutes les permissions, configuration technique |
| ADMIN | Administrateur | Administration fonctionnelle, sans décision métier |
| DG | Direction Générale | Décision finale, dérogations, classification, note officielle |
| DI | Direction Industrielle | Avis, préparation industrielle |
| SEC_RESP | Responsable Sécurité | Supervision, corrections, validation des visiteurs sans pièce |
| SEC | Service Sécurité | Avis sécurité, gestion des accès |
| SEC_AGENT | Agent de sécurité | Identification, entrées / sorties, badges, refus |
| QHSE | Département QHSE | Avis, justificatifs, inductions, EPI |
| AD | Assistance de Direction | Tâches logistiques |
| COM | Service Communication | Couverture audiovisuelle |
| SERVICE_RESP | Responsable de service | Décision sur les visites spontanées de son service |
| REFERENT | Référent prestataire | Suivi des travailleurs affectés |
| CONSULT | Consultation | Lecture selon habilitation |

### 5.3 Opérations courantes (Administration → Utilisateurs)

| Opération | Effet |
|---|---|
| Créer | Mot de passe temporaire affiché une seule fois, changement imposé à la première connexion |
| Suspendre | Bloque la connexion et ferme les sessions ouvertes ; réversible |
| Désactiver | Départ définitif ; l'historique est conservé (aucune suppression) |
| Réinitialiser le mot de passe | Nouveau mot de passe temporaire, sessions fermées |
| Permissions individuelles | Accorder ou retirer une permission précise à une personne |
| Sessions | Liste des sessions actives, révocation ; historique des connexions et échecs |

Toutes ces opérations sont tracées dans le journal d'audit.

## 6. Paramètres (Administration → Paramètres)

| Paramètre | Défaut | Rôle |
|---|---|---|
| `entry_points` | Poste de garde principal \| logistique \| Accueil DG | Points d'entrée proposés à l'enregistrement |
| `badge_required` | 1 | Badge obligatoire à l'entrée |
| `authorization_alert_days` | 7 | Délai d'alerte avant expiration (autorisations, contrats, justificatifs) |
| `presence_alert_hour` | 19:00 | Heure au-delà de laquelle une présence est signalée |
| `required_qhse_types` | formation_securite | Justificatifs QHSE obligatoires pour l'entrée d'un travailleur |
| `login_max_attempts` / `login_lock_minutes` | 5 / 15 | Protection contre les essais répétés |
| `session_idle_minutes` | 30 | Déconnexion après inactivité |
| `photo_retention_months` | 24 | Conservation des photographies |
| `data_retention_months` | 60 | Conservation indicative des historiques |
| `privacy_notice` | texte | Mention d'information affichée aux personnes photographiées |
| `msg_alert_spontaneous` | 1 | SMS / WhatsApp au service sollicité (visiteur à l'accueil) et à l'hôte (arrivée d'un visiteur pré-enregistré) |
| `msg_decision_link_minutes` | 120 | Validité du lien « Accepter / Refuser » envoyé au responsable (0 = message sans lien) |
| `msg_country_code` | 237 | Indicatif ajouté aux numéros saisis sans indicatif (6 99 00 00 00 → +237 699 00 00 00) |
| `invitation_max_days` | 30 | Durée maximale de validité d'une invitation (pré-enregistrement) |

**Les durées de conservation sont des valeurs provisoires : elles doivent être validées par la Direction et le juriste de NEO INDUSTRY.**

## 7. Référentiels

Départements, catégories de visiteurs, zones (générales, restreintes, interdites, avec niveau de sécurité et EPI), badges (numéro, type, état). Un badge perdu ou endommagé passe à l'état correspondant et n'est plus proposé.

## 8. Tâches planifiées

| Commande | Fréquence | Contenu |
|---|---|---|
| `php cron.php` | toutes les 5 à 10 minutes | Expirations, échéances, présences tardives, badges non restitués, véhicules présents, écarts d'effectif, nouvelles tentatives des SMS / WhatsApp en échec, invitations expirées |
| `php cron.php --daily` | chaque nuit (01:30) | Ce qui précède + purge des photos hors délai + sauvegarde complète (30 dernières conservées) |

Windows : Planificateur de tâches → action `C:\laragon\bin\php\php-8.x\php.exe`, argument `C:\laragon\www\NEO-VISITEURS\cron.php`.

Linux (`crontab -u www-data -e`) :

```cron
*/10 * * * * php /var/www/NEO-VISITEURS/cron.php > /dev/null 2>&1
30 1 * * *   php /var/www/NEO-VISITEURS/cron.php --daily >> /var/www/NEO-VISITEURS/storage/logs/cron.log 2>&1
```

En cas d'échec de la sauvegarde nocturne, les détenteurs de `admin.backup` reçoivent une notification.

## 9. Sauvegarde et restauration

Voir [SAUVEGARDE_RESTAURATION.md](SAUVEGARDE_RESTAURATION.md).

## 10. Supervision

- Erreurs PHP : `storage/logs/php-errors.log`.
- Journal d'audit (menu Audit) : connexions, refus de droits, modifications, exports, téléchargements de fichiers.
- Administration → Sessions : échecs de connexion par compte et par adresse IP.

## 11. Mise à jour de l'application

1. Sauvegarde complète (`php Database/backup.php`).
2. Remplacer les fichiers, sauf `.env`, `Uploads/` et `storage/`.
3. `composer install --no-dev`.
4. Mettre à jour la base : `php Database/migrate.php` (ou *Administration → Diagnostic → Mettre à jour la base*). Les migrations conservent les données et peuvent être relancées sans risque ; `php Database/migrate.php --check` liste celles en attente sans rien modifier.
5. Lancer `php tests/run_tests.php` sur un environnement de recette avant la production.


## 12. Charte graphique et logo

- Les couleurs reprennent celles du logo NEO INDUSTRY SA :
  - brun cacao `#8a3815` (couleur principale, menu, boutons, liens) et brun foncé `#5e260d` ;
  - or caramel `#c68a2e` (accents) ;
  - crème `#fbf3dc` (fonds clairs).

  Elles sont définies en tête de `Assets/css/app.css` (variables `--neo-…`).
- Fichiers du logo, dans `Assets/images/` :
  - `logo-neo.png` : logo complet du menu, de la page de connexion et des documents PDF ;
  - `logo-neo-embleme.png` : emblème rond ;
  - `favicon.png`, `apple-touch-icon.png` et `favicon.ico` (aussi à la racine) : icône de l'onglet du navigateur.

  Pour changer de logo, remplacez ces fichiers en gardant les mêmes noms, puis rechargez avec Ctrl+F5.

## 13. Messages SMS / WhatsApp et pré-enregistrement

### 13.1 Ce qui est envoyé

| Événement | Destinataire | Contenu |
|---|---|---|
| Visiteur spontané enregistré à l'accueil | Membres du service sollicité ayant le droit `spontaneous.decide`, un téléphone et l'alerte activée | « X est à l'accueil… » + lien personnel **Accepter / Refuser** |
| Visiteur pré-enregistré | Le visiteur | Date, personne visitée, **code d'accès** et lien vers son **QR code** |
| Arrivée d'un visiteur pré-enregistré | La personne visitée | « Votre visiteur X est arrivé à l'accueil » |
| Invitation annulée (case cochée) | Le visiteur | Annulation, code désactivé |

La notification dans l'application est toujours créée ; le message sur téléphone s'y ajoute. Les messages passent par une file d'attente (*Administration → Messages SMS / WhatsApp*) : un fournisseur indisponible ne bloque jamais l'accueil, les échecs sont réessayés par `cron.php` (4 tentatives, abandon après 6 heures), et un message en échec peut être renvoyé à la main.

### 13.2 Choisir un fournisseur (`.env`)

**Sans configuration, rien n'est envoyé** : le pilote `log` écrit les messages dans `storage/logs/messages.log` (formation, essais). Pour un envoi réel, il faut un compte chez un fournisseur et ses **identifiants (clés d'API), à saisir uniquement dans `.env`** :

| Pilote | Variables | Remarques |
|---|---|---|
| `MSG_SMS_DRIVER=orange` | `MSG_ORANGE_CLIENT_ID`, `MSG_ORANGE_CLIENT_SECRET`, `MSG_ORANGE_SENDER` | Orange SMS API (developer.orange.com), disponible au Cameroun |
| `MSG_SMS_DRIVER=http` | `MSG_SMS_HTTP_URL`, `MSG_SMS_HTTP_BODY`, `MSG_SMS_HTTP_HEADERS`… | Toute passerelle SMS locale ou agrégateur offrant une API HTTP : adapter le modèle de requête (variables `{to}`, `{to_digits}`, `{to_local}`, `{message}`, `{sender}`) |
| `MSG_SMS_DRIVER=twilio` / `MSG_WHATSAPP_DRIVER=twilio` | `MSG_TWILIO_SID`, `MSG_TWILIO_TOKEN`, `MSG_TWILIO_FROM`, `MSG_TWILIO_WHATSAPP_FROM` | International ; WhatsApp soumis aux règles de modèles de Meta |
| `MSG_WHATSAPP_DRIVER=whatsapp_cloud` | `MSG_WA_TOKEN`, `MSG_WA_PHONE_NUMBER_ID`, `MSG_WA_TEMPLATE` | WhatsApp Business (Meta). Un message à l'initiative de l'entreprise exige un **modèle approuvé** : créer dans le gestionnaire WhatsApp un modèle « Utilitaire », langue *fr*, nommé `neo_alerte`, corps `NEO VISITEURS : {{1}}` |

Puis : *Administration → Messages SMS / WhatsApp → Message d'essai*. L'état de la configuration apparaît aussi dans *Diagnostic*. L'extension PHP `curl` (activée par défaut sous Laragon) est recommandée.

### 13.3 Les liens envoyés

- `APP_URL` doit être l'adresse **joignable depuis les téléphones**. Sur le Wi-Fi de l'usine, l'adresse interne suffit. Depuis le réseau mobile, l'application doit être publiée en **HTTPS** : l'application refuse toute page en HTTP depuis l'extérieur.
- Le lien « Accepter / Refuser » (`page=respond`) ne demande pas de connexion. Il est **personnel** (un par responsable), **à usage unique** et **limité dans le temps** (`msg_decision_link_minutes`). Il ne permet que de répondre à cette visite, et seule son empreinte est conservée en base. La décision est journalisée au nom du responsable, avec la mention « lien SMS ». Pour désactiver ces liens, mettez `msg_decision_link_minutes` à 0 : le message invite alors à répondre dans l'application.
- La page du visiteur (`page=invitation`) affiche son QR code ; elle est accessible par un jeton aléatoire de 64 caractères. Les jetons sont masqués dans l'historique des messages une fois l'envoi fait.

### 13.4 Droits et préférences

- `invitations.create` (pré-enregistrer ses visiteurs) : DG, DI, Sécurité, Responsable Sécurité, QHSE, Assistance de Direction, Communication, Responsables de service.
- `invitations.view` (voir toutes les invitations) : DG, Sécurité, Responsable Sécurité, Agents de sécurité, Consultation. Les autres ne voient que les invitations dont ils sont l'hôte ou l'auteur. L'enregistrement de l'arrivée exige `spontaneous.create` (accueil).
- Chaque utilisateur renseigne son téléphone et choisit SMS / WhatsApp dans *Mon profil* ; l'administrateur peut le faire dans la fiche utilisateur. Par défaut : SMS activé, WhatsApp désactivé.

### 13.5 Codes d'accès et douchettes

Les codes comptent 8 caractères, sans 0/O, 1/I ni A, Q, W, Z, M. Une **douchette** (lecteur de QR code USB) configurée en clavier américain sur un poste AZERTY tape `&é"'(-è_çà` au lieu des chiffres : l'application les reconvertit automatiquement. La lecture par **caméra** du poste exige, comme la photo, HTTPS ou `localhost` (§4.1).

