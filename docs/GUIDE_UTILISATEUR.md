# Guide utilisateur – NEO VISITEURS

## 1. Généralités

### 1.1 Connexion

- Adresse : celle communiquée par la DSI (ex. `https://visiteurs.neo-industry.local/`).
- Saisir l'identifiant et le mot de passe. À la première connexion, un nouveau mot de passe est demandé : au moins 10 caractères, avec majuscule, minuscule, chiffre et caractère spécial, et ne contenant pas l'identifiant.
- Après plusieurs échecs, le compte est bloqué temporairement : patienter ou contacter l'administrateur.
- Sans activité pendant 30 minutes, la session est fermée automatiquement.
- **Hors de l'usine** : seuls les profils autorisés peuvent se connecter, en HTTPS, avec le code à 6 chiffres de leur application d'authentification (à activer au préalable dans *Mon profil*, depuis le réseau de l'usine).

### 1.2 Écran

- **Menu de gauche** : seuls les modules autorisés pour votre profil apparaissent.
- **Cloche** : notifications. Un clic sur une notification ouvre l'élément concerné.
- **Tableau de bord** : indicateurs du jour (présents, visites prévues, prestataires, alertes) et raccourcis selon votre rôle.
- **Tableaux** : recherche instantanée, tri par colonne, pagination.
- Un message vert confirme une action ; un message rouge explique pourquoi une action est refusée (règle de gestion non respectée).

### 1.3 Retrouver une personne

- **Registre des visiteurs** (menu de gauche) : toutes les personnes enregistrées, **quelle que soit la date** de leur visite. Recherche par nom, organisation, téléphone ou numéro de pièce. Un clic ouvre la **fiche visiteur** : identité, photographie, visites spontanées, visites programmées, entrées / sorties et refus (chaque partie selon vos droits).
- **Recherche en haut de l'écran** : nom, dossier, entreprise, badge ou autorisation ; les visiteurs renvoient vers leur fiche.
- **Attention** : la liste *Visites spontanées* affiche par défaut **les visites du jour** (la période est indiquée en haut de la liste). Une personne enregistrée hier n'y apparaît plus : saisissez son nom dans le champ *Visiteur* (recherche sur toutes les dates), changez les dates, ou passez par le registre.

## 2. Agent de sécurité

### 2.1 Accueillir un visiteur attendu (visite programmée autorisée)

1. Menu **Entrées / sorties → Enregistrer une entrée**.
2. Rechercher la personne (nom, numéro de pièce, référence de visite). Seules les visites autorisées du jour sont proposées.
3. Vérifier la pièce d'identité et la photo ; prendre la photo si elle manque (**Identification**, bouton *Activer la caméra*, puis *Capturer*). Si la caméra est indisponible, le cadre photo explique pourquoi. Le bouton *Importer une photo* permet alors de joindre une image.
4. Choisir le point d'entrée et le badge disponible, valider.
5. Pour une délégation, ouvrir le groupe (**Groupes** → nom de la délégation). En bas de la liste nominative :
   - **Heure commune** : elle est enregistrée pour tous les participants traités. Elle vaut l'heure actuelle par défaut et peut être avancée jusqu'à 2 heures en arrière (paramètre `group_time_max_delay`), jamais dans le futur.
   - **Arrivée de tout le groupe** : enregistre en une fois l'entrée de tous les participants non encore entrés, à l'heure commune, avec attribution automatique des badges.
   - **Arrivée des cochés** : seulement pour les participants cochés (par exemple quand la liste dépasse l'effectif autorisé, ou quand une partie du groupe arrive plus tard).
   - **Départ de tout le groupe** / **Départ des cochés** : enregistre la sortie à l'heure commune et la restitution des badges.

   L'application refuse de dépasser l'effectif autorisé ; en cas d'erreur, aucun participant n'est enregistré.

### 2.1 bis Gérer les photographies d'une personne

Dans **Identification**, ouvrez la fiche de la personne. Le panneau *Photographies historiques* propose, sous chaque photo :
- **Utiliser** : cette photo devient la photo de la fiche ;
- **Supprimer** : la photo est effacée définitivement (après confirmation), par exemple si elle est floue, noire ou s'il s'agit de la mauvaise personne. Si c'était la photo de la fiche, la plus récente des autres photos la remplace. Chaque suppression est inscrite au journal d'audit.

**Image noire avec une caméra barrée** : la webcam est coupée au niveau du poste, pas par l'application. Vérifiez :
- le cache de confidentialité de la webcam ;
- la touche « caméra » du clavier (souvent F8 ou F10) ;
- *Paramètres Windows → Confidentialité et sécurité → Caméra*.

L'application signale ce cas et refuse de capturer une photo noire. Si le poste a plusieurs caméras, une liste permet de choisir celle à utiliser.

### 2.1 ter Visiteur pré-enregistré (QR code)

Le visiteur a reçu un **code d'accès** (XXXX-XXXX) et un **QR code** de la part de la personne qu'il vient voir.

1. **Visiteurs attendus → Scanner un QR code** (ou bouton *Visiteur pré-enregistré (QR)* sur *Nouvelle entrée*). La liste « Attendus aujourd'hui » est affichée à droite.
2. Lire le code : avec une **douchette** (le curseur est déjà dans la zone), avec **la caméra** du poste (*Lire avec la caméra*), ou en le tapant. La référence INV-… est aussi acceptée.
3. Un bandeau vert *INVITATION VALABLE* s'affiche : la visite est **déjà acceptée** par la personne visitée. **Vérifiez la pièce d'identité** et complétez la fiche pré-remplie, prenez la photo selon le protocole.
4. *Confirmer l'arrivée* : la personne visitée est prévenue (application, et SMS / WhatsApp si configuré). L'écran passe directement à l'**enregistrement de l'entrée** (badge).

Bandeau rouge : code annulé, expiré, pas encore valable (visite prévue un autre jour) ou déjà utilisé aujourd'hui. Faites alors une visite spontanée.

### 2.2 Visiteur spontané

1. **Visites spontanées → Nouvelle visite** : identité, pièce, motif, service sollicité, personne recherchée, photo.
2. Le service sollicité est notifié dans l'application et, si son téléphone est renseigné, **par SMS / WhatsApp** avec un lien pour accepter ou refuser. La fiche de la visite indique qui a été prévenu (*Service prévenu sur téléphone*) ; si la réponse tarde, les boutons **Appeler** et **WhatsApp** permettent de joindre directement les responsables. **Faire patienter le visiteur à l'accueil** jusqu'à la décision.
3. Si la visite est acceptée, enregistrer l'entrée. Si elle est refusée, le visiteur ne peut pas entrer ; le refus est enregistré automatiquement.
4. Dépôt de courrier sans entrée : cocher *Dépôt de courrier* et renseigner le destinataire.
5. **Visiteur sans pièce** : renseigner la justification ; l'entrée n'est possible qu'après validation du Responsable Sécurité.

### 2.3 Prestataire

Rechercher le travailleur à l'entrée. L'application vérifie automatiquement son autorisation (date et heure), le contrat de l'entreprise et ses justificatifs QHSE. En cas de refus, le motif est affiché : **ne pas laisser entrer** et prévenir le référent.

### 2.4 Sortie

1. **Entrées / sorties → Présents**, bouton *Sortie* sur la ligne.
2. Indiquer l'état du badge : restitué, endommagé, perdu ou non restitué. Un badge perdu ou non restitué crée automatiquement un incident.

### 2.5 Véhicules et livraisons

- **Véhicules** : saisir l'immatriculation, le conducteur et le motif à l'entrée ; enregistrer la sortie au départ.
- **Livraisons** : créer la livraison (fournisseur, bon, transporteur) ; le service destinataire confirme la réception.

### 2.6 Refus et incidents

- **Refuser l'accès** : bouton *Refus* (motif obligatoire) ; la personne est inscrite au registre des refus.
- **Incident** : menu **Incidents → Déclarer** (type, gravité, lieu, description, pièces jointes).

### 2.7 Contrôle de zone

Depuis la fiche du mouvement (**Entrées / sorties → Présents**, ouvrir la ligne), bloc *Contrôle de zone* : choisir la zone et vérifier. Si la personne n'a pas de droit sur une zone restreinte, l'accès est refusé et un incident est créé.

## 3. Responsable Sécurité

En plus des tâches de l'agent :

- Avis sécurité sur les visites programmées (**Visites programmées**, onglet *Avis*).
- Validation des visiteurs sans pièce.
- **Corrections** : régulariser une sortie oubliée ou corriger une heure (motif obligatoire ; l'ancienne valeur reste visible dans l'historique).
- **Saisie différée** : reporter les entrées notées sur le registre papier en cas de panne.
- Suivi des incidents, des badges perdus et des présences tardives (alertes).

## 4. Initiateur d'une visite programmée (Assistance de Direction, services)

1. **Visites programmées → Nouvelle demande** : organisme, catégorie, objet, date et heures, effectif, responsable de la délégation, participants, prestations souhaitées (accueil, restauration, couverture audiovisuelle…), zones à visiter.
2. **Joindre la lettre officielle numérisée** (PDF ou image) : obligatoire avant la transmission.
3. Cliquer sur **Transmettre à la DG** (statut *Reçue par la DG*).
4. Suivre l'avancement : statut, avis rendus, décision. Si un complément est demandé, compléter puis transmettre à nouveau.
5. Une fois la visite autorisée, les tâches logistiques apparaissent dans **Logistique** : les mettre à jour (à faire, en cours, terminée).

## 5. Direction Industrielle, Sécurité, QHSE : avis

1. La notification *Avis demandé* ouvre la visite.
2. Les avis sont rendus dans l'ordre **DI → Sécurité → QHSE**.
3. Choisir *Favorable* ou *Défavorable* ; un avis défavorable doit être motivé. Les réserves et conditions s'écrivent dans le commentaire.
4. Un avis défavorable peut signaler un **danger grave / exigence non dérogeable** : aucune dérogation ne sera alors possible. Le QHSE précise en outre les consignes d'induction.
5. **Un avis rendu ne peut plus être modifié.**

## 6. Direction Générale

- Examiner la demande reçue (statut *Reçue par la DG*) et la **transmettre à la Direction Industrielle** pour instruction (ouvre le circuit d'avis).
- **Décider** : autoriser (effectif, prestations, zones, instructions), refuser (motif), demander un complément ou reporter.
- L'autorisation est bloquée tant qu'un avis est défavorable ou manquant. En cas de nécessité, utiliser **Dérogation** : justification, conditions, caractère urgent et date de fin de validité obligatoires. Les avis manquants devront être régularisés ensuite.
- Générer la **note officielle** (PDF) d'une visite autorisée.

## 7. QHSE

- **QHSE → Tableau de bord** : visites à préparer, justificatifs expirant ou à vérifier, travailleurs sans formation sécurité.
- Fiche de préparation d'une visite : EPI (quantités), consignes, risques.
- Justificatifs des travailleurs (formation sécurité, aptitude médicale, habilitations) avec date d'expiration et document joint.
- Induction : date, animateur, participants, attestation.

## 8. Gestion des prestataires (référent, service demandeur)

1. **Prestataires → Nouvelle entreprise** : raison sociale, contrat (numéro, dates), référent interne.
2. Ajouter les travailleurs (identité, pièce, fonction, photo).
3. Créer une **autorisation** par travailleur : période (limitée à la fin du contrat), horaires, zones. La soumettre à validation.
4. Le valideur autorise, suspend ou clôture. Une autorisation expirée doit être **renouvelée**.
5. Les alertes préviennent avant les expirations (autorisations, contrat, justificatifs).

## 9. Responsable de service (visites spontanées)

La notification *Visiteur à l'accueil* ouvre la demande : **Accepter** (avec, éventuellement, la personne qui reçoit) ou **Refuser** (motif). Seuls les membres du service sollicité peuvent décider.

**Depuis votre téléphone** : si votre numéro est renseigné (*Mon profil → Alertes sur mon téléphone*), vous recevez un SMS ou un message WhatsApp « *X est à l'accueil pour le service …* » avec un lien. Le lien ouvre une page sans connexion : **Accepter**, ou **Refuser** avec un motif. Ce lien est personnel, valable 2 heures et utilisable une seule fois ; l'agent est informé immédiatement. Ne le transférez pas.

### 9.1 Pré-enregistrer un visiteur (QR code)

Pour éviter l'attente de votre visiteur à l'accueil : **Visiteurs attendus → Pré-enregistrer un visiteur**.

1. Identité du visiteur et **téléphone** (pour lui envoyer le QR code), date, heure, motif. *Valable jusqu'au* permet une invitation sur plusieurs jours (audit, mission).
2. Choisissez l'envoi par **SMS** et/ou **WhatsApp**. Le visiteur reçoit son code d'accès et un lien vers une page avec son **QR code** (imprimable).
3. Sur la fiche de l'invitation : *Copier* le lien ou le message, *WhatsApp (depuis ce poste)* pour l'envoyer vous-même, *Renvoyer*, ou *Annuler l'invitation* (le visiteur peut être prévenu ; le code ne fonctionne plus).
4. Le jour venu, l'agent scanne le code : la visite est créée **déjà acceptée** et vous êtes prévenu de l'arrivée de votre visiteur.

Les onglets *Aujourd'hui*, *À venir* et *Historique* listent vos invitations. Une assistante peut pré-enregistrer un visiteur pour une autre personne (champ *Personne visitée*).

## 10. Communication

**Communication** : liste des visites autorisées avec couverture audiovisuelle ; mettre à jour les tâches (photographe, vidéaste, publication) et leurs observations.

## 11. Rapports

**Rapports** : choisir un rapport (présents, mouvements, refus, dérogations, prestataires, expirations, incidents…), la période et les filtres, puis exporter en **Excel, CSV ou PDF** si votre profil le permet. Chaque export est tracé.

## 12. Mon profil

Changer son mot de passe, activer ou désactiver la double authentification, renseigner son **téléphone portable** et choisir de recevoir les alertes **par SMS et/ou WhatsApp** (visiteur à l'accueil, arrivée d'un visiteur pré-enregistré), consulter la notice d'information sur les données personnelles.
