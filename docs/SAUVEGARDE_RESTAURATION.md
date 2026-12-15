# Sauvegarde et restauration – NEO VISITEURS

## 1. Ce qui est sauvegardé

| Élément | Fichier produit | Contenu |
|---|---|---|
| Base de données | `storage/backups/neo_visiteurs-db-AAAAMMJJ-HHMMSS.sql.gz` | Export complet `mysqldump` (structure, données, déclencheurs), compressé |
| Fichiers | `storage/backups/neo_visiteurs-fichiers-AAAAMMJJ-HHMMSS.zip` | Dossier `Uploads/` : photos, lettres officielles, notes, justificatifs, pièces jointes |

Les identifiants de la base ne figurent jamais sur la ligne de commande : ils sont passés par un fichier temporaire supprimé immédiatement.

Le fichier `.env` n'est pas inclus : **en conserver une copie à part, en lieu sûr**.

## 2. Sauvegarder

| Méthode | Commande / action |
|---|---|
| Automatique (recommandée) | `php cron.php --daily`, planifié chaque nuit ; conserve les 30 dernières sauvegardes |
| Manuelle, ligne de commande | `php Database/backup.php` (base + fichiers) ou `php Database/backup.php --db-only` |
| Manuelle, interface | Administration → Sauvegardes → *Lancer une sauvegarde* (permission `admin.backup`, réseau interne) ; téléchargement possible depuis la même page |

### Externalisation (obligatoire)

Une sauvegarde stockée sur le même serveur ne protège pas contre une panne de disque, un vol ou un rançongiciel. Il faut copier chaque nuit `storage/backups/` vers :

- un **second support** (NAS, autre serveur) ;
- **et** une copie hors site ou hors ligne, au moins une fois par semaine.

Exemple Windows : `robocopy C:\laragon\www\NEO-VISITEURS\storage\backups \\NAS\neo-backups /MIR`.

Les sauvegardes contiennent des données personnelles : leur accès doit être aussi restreint que celui de l'application.

## 3. Restaurer

> La restauration **remplace** la base actuelle. Elle commence par une sauvegarde de sécurité automatique de l'état présent.

1. Prévenir les utilisateurs et arrêter la saisie (mettre le poste de garde sur le registre papier de secours).
2. Placer les fichiers à restaurer dans `storage/backups/`.
3. Lancer :
   ```bash
   php Database/restore.php neo_visiteurs-db-20261215-013000.sql.gz neo_visiteurs-fichiers-20261215-013000.zip
   ```
   Taper `RESTAURER` pour confirmer (ou ajouter `--yes` dans un script).
4. Le script :
   - fait une sauvegarde de sécurité de l'état actuel ;
   - réimporte la base ;
   - réextrait les fichiers en refusant tout chemin hors de `Uploads/`.
5. Vérifier : connexion, tableau de bord, liste des présents, ouverture d'une photo et d'une lettre.
6. Ressaisir, en saisie différée, les mouvements notés sur le registre papier depuis l'heure de la sauvegarde.

### Restauration sur un nouveau serveur

1. Installer l'application (Guide d'administration §2) sans `--demo`.
2. Recopier le `.env` conservé à part et l'adapter.
3. Exécuter la restauration comme ci-dessus.

## 4. Test de restauration

Le cahier des charges (§42) exige que les sauvegardes et restaurations aient été testées.

### 4.1 Test réalisé à la recette (15/12/2026)

Le test a été fait sur une base de test (`neo_visiteurs_test`) chargée avec les données de démonstration.

| Étape | Résultat |
|---|---|
| Sauvegarde complète (base + fichiers) | Fichiers `.sql.gz` et `.zip` produits |
| Dégradation volontaire : suppression de la table `badge_assignments`, modification des noms de visiteurs | Base altérée |
| `php Database/restore.php … --yes` | Sauvegarde de sécurité créée, base réimportée |
| Contrôle : tables, nombre de lignes, noms des visiteurs, déclencheurs de protection | **Identiques à l'état sauvegardé** ; déclencheurs actifs (une suppression dans `audit_logs` est toujours refusée) |

### 4.2 Test périodique (à réaliser tous les trimestres)

1. Restaurer la dernière sauvegarde externalisée sur un serveur de recette.
2. Vérifier les points du §3, étape 5.
3. Consigner la date, la sauvegarde utilisée, la durée et le résultat dans le registre d'exploitation de la DSI.

## 5. Objectifs indicatifs

| Indicateur | Objectif proposé (à valider par NEO INDUSTRY SA) |
|---|---|
| Perte de données maximale admissible | 24 h (sauvegarde nocturne), couverte par le registre papier de secours |
| Durée de restauration | Moins de 2 h |
| Conservation | 30 sauvegardes quotidiennes sur le serveur, plus 12 mensuelles externalisées |
