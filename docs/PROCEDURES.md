# Procédures d'exploitation – NEO VISITEURS

Procédures prévues au §44 du cahier des charges. Elles complètent les contrôles automatiques de l'application et doivent être validées par la Direction Générale avant la mise en service.

## P1 – Gestion des accès utilisateurs

| Événement | Demandeur | Action | Délai |
|---|---|---|---|
| Arrivée / changement de poste | Chef de service, visé par la RH | Fiche de demande indiquant les rôles ; l'administrateur crée le compte avec les rôles strictement nécessaires | 48 h |
| Droit ponctuel supplémentaire | Chef de service | Permission individuelle accordée, avec une date de retrait notée sur la fiche | 24 h |
| Départ | RH | Compte **désactivé** le jour du départ (jamais supprimé, pour conserver l'historique) | Jour même |
| Absence longue / enquête | RH ou Responsable Sécurité | Compte **suspendu** | Immédiat |
| Suspicion de compromission | Toute personne | Réinitialisation du mot de passe et révocation des sessions, puis analyse du journal d'audit | Immédiat |
| Accès distant | DG | La permission `remote.access` n'est attribuée qu'aux profils approuvés par la DG ; double authentification obligatoire | 48 h |

**Revue trimestrielle** : l'administrateur exporte la liste des utilisateurs, de leurs rôles et des permissions individuelles. Chaque chef de service confirme ou corrige. Les comptes sans connexion depuis 90 jours sont suspendus.

**Règles**

- Un compte par personne, jamais de compte partagé : les agents d'un même poste ont chacun leur identifiant.
- Les mots de passe ne se communiquent pas, y compris à l'administrateur.

## P2 – Dérogations

Une dérogation permet à la DG d'autoriser une visite malgré un avis manquant ou défavorable. Elle reste **exceptionnelle**.

1. **Conditions préalables**
   - Aucun danger grave ou exigence non dérogeable signalé dans un avis (l'application bloque la dérogation dans ce cas).
   - Motif impérieux : urgence institutionnelle, autorité, contrainte calendaire.
2. **Décision** : la DG saisit dans l'application la justification, les conditions imposées (accompagnement, zones limitées, EPI…), le caractère urgent et la date de fin de validité.
3. **Information** : les services dont l'avis était manquant ou défavorable sont notifiés.
4. **Régularisation** : un avis manquant au moment de la dérogation doit être rendu après coup, dans les 48 h.
5. **Contrôle à l'entrée** : l'agent vérifie que la dérogation est encore valide ; l'application refuse l'entrée au-delà de la date de fin de validité.
6. **Suivi** : le rapport *Dérogations* est revu chaque mois par la DG et le Responsable Sécurité.

Une dérogation enregistrée ne peut être ni modifiée ni supprimée.

## P3 – Visite spontanée

1. Accueil, contrôle de la pièce, saisie et photographie (avec lecture de la notice d'information).
2. Notification du service sollicité. Sans réponse sous 30 minutes, l'agent appelle le service par téléphone.
3. Sans décision, l'accès n'est pas accordé ; un dépôt de courrier reste possible.
4. **Visiteur sans pièce** : entrée uniquement après validation du Responsable Sécurité, accompagnement permanent.

## P4 – Prestataires

1. Le service demandeur crée l'entreprise, le contrat et les travailleurs.
2. Le QHSE vérifie les justificatifs (formation sécurité, aptitude, habilitations) avant toute autorisation.
3. Le valideur autorise chaque travailleur pour une période ne dépassant pas la fin du contrat.
4. Les alertes à J-7 déclenchent le renouvellement ; sans renouvellement, l'entrée est refusée automatiquement.
5. Un comportement dangereux entraîne la suspension immédiate de l'autorisation et la déclaration d'un incident.

## P5 – Badges

1. Un badge est remis contre enregistrement de l'entrée et récupéré à la sortie.
2. **Badge perdu ou non restitué** : incident automatique ; le Responsable Sécurité désactive le badge physique dans le système de contrôle d'accès s'il en existe un.
3. **Inventaire hebdomadaire** des badges : les écarts sont rapprochés du rapport *Badges*.

## P6 – Fonctionnement dégradé (panne de l'application ou du réseau)

1. Le poste de garde bascule sur le **registre papier** : nom, pièce, société, heure d'entrée et de sortie, numéro de badge, signature de l'agent.
2. Seules les personnes figurant sur la dernière liste imprimée des visites autorisées et des prestataires autorisés peuvent entrer ; il est conseillé d'imprimer ce rapport chaque matin.
3. Au rétablissement, le Responsable Sécurité ressaisit les mouvements en **saisie différée** (mention de la panne en justification).
4. Le registre papier est archivé avec la date de la panne.

## P7 – Incidents

1. Déclaration immédiate dans l'application (ou sur papier en mode dégradé).
2. Gravité *élevée* ou *critique* : appel immédiat au Responsable Sécurité et, selon le cas, au QHSE et à la DG.
3. Les incidents sensibles (sûreté, personnes) sont marqués **confidentiels** : visibles seulement par les profils habilités.
4. La clôture exige un commentaire décrivant les mesures prises.

## P8 – Données personnelles

1. La notice d'information est affichée au poste de garde et lue ou remise aux visiteurs photographiés.
2. Les photographies sont purgées automatiquement après la durée validée (`photo_retention_months`).
3. Une demande d'accès ou de rectification est adressée à la DG, qui fait extraire les données par l'administrateur ; la réponse est donnée sous un mois.
4. Les exports contenant des données personnelles ne sont ni envoyés par messagerie externe ni stockés sur des supports personnels.

## P9 – Sauvegarde

Voir [SAUVEGARDE_RESTAURATION.md](SAUVEGARDE_RESTAURATION.md) : sauvegarde nocturne automatique, externalisation quotidienne, test de restauration trimestriel consigné.
