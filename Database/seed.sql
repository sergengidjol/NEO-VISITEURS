/* --------------------------------------------------------------------- */
/* NEO VISITEURS - Données de référence initiales */
/* Mot de passe des comptes de démonstration : Neo@2026! */
/* (changement obligatoire à la première connexion) */
/* --------------------------------------------------------------------- */
SET NAMES utf8mb4;

/* --------------------------------------------------------------------- */
/* Services et départements */
/* --------------------------------------------------------------------- */
INSERT INTO departments (code, name) VALUES
('DG',   'Direction Générale'),
('DI',   'Direction Industrielle'),
('SEC',  'Service Sécurité'),
('QHSE', 'Département QHSE'),
('AD',   'Assistance de Direction'),
('COM',  'Service Communication'),
('RH',   'Ressources Humaines'),
('FIN',  'Direction Financière'),
('COMPTA','Comptabilité'),
('ACH',  'Achats et Approvisionnements'),
('LOG',  'Logistique et Magasins'),
('PROD', 'Production'),
('MAINT','Maintenance'),
('COMM', 'Direction Commerciale'),
('DSI',  'Informatique (DSI)');

/* --------------------------------------------------------------------- */
/* Permissions */
/* --------------------------------------------------------------------- */
INSERT INTO permissions (code, module, label) VALUES
('dashboard.view','Tableau de bord','Consulter le tableau de bord'),
('visits.view','Visites programmées','Consulter les demandes de visite'),
('visits.create','Visites programmées','Enregistrer une demande de visite'),
('visits.transmit','Visites programmées','Transmettre une demande à la Direction Industrielle (DG)'),
('visits.opinion.di','Visites programmées','Rendre l''avis de la Direction Industrielle'),
('visits.opinion.sec','Visites programmées','Rendre l''avis du Service Sécurité'),
('visits.opinion.qhse','Visites programmées','Rendre l''avis du Département QHSE'),
('visits.decide','Visites programmées','Décision finale (Direction Générale)'),
('visits.derogate','Visites programmées','Accorder une dérogation (DG ou délégation formelle)'),
('visits.classify','Visites programmées','Gérer la classification et les prestations'),
('visits.note','Visites programmées','Générer la note officielle d''autorisation'),
('visits.tasks','Visites programmées','Mettre à jour les tâches de son service'),
('spontaneous.view','Visites spontanées','Consulter les visites spontanées'),
('spontaneous.create','Visites spontanées','Enregistrer une visite spontanée'),
('spontaneous.decide','Visites spontanées','Accepter ou refuser de recevoir un visiteur'),
('invitations.view','Pré-enregistrement','Consulter les visiteurs pré-enregistrés (accueil, scan du QR code)'),
('invitations.create','Pré-enregistrement','Pré-enregistrer ses visiteurs (invitation avec QR code)'),
('groups.view','Groupes','Consulter les groupes et délégations'),
('groups.manage','Groupes','Gérer les participants et contrôler les effectifs'),
('contractors.view','Prestataires','Consulter les prestataires'),
('contractors.manage','Prestataires','Gérer les entreprises, travailleurs et équipes'),
('contractors.authorize','Prestataires','Valider, suspendre ou clôturer les autorisations'),
('identification.capture','Identification','Capturer une photographie'),
('identification.view','Identification','Consulter les photographies'),
('badges.view','Badges','Consulter les badges'),
('badges.manage','Badges','Gérer le référentiel et les anomalies de badges'),
('zones.view','Zones','Consulter les zones et autorisations'),
('zones.manage','Zones','Gérer les zones et les autorisations par zone'),
('zones.check','Zones','Contrôler un accès à une zone'),
('movements.view','Entrées et sorties','Consulter les mouvements'),
('movements.entry','Entrées et sorties','Enregistrer une entrée'),
('movements.exit','Entrées et sorties','Enregistrer une sortie'),
('movements.correct','Entrées et sorties','Corriger / régulariser un mouvement (historisé)'),
('movements.validate_noid','Entrées et sorties','Valider un visiteur sans pièce d''identité'),
('movements.refuse','Entrées et sorties','Enregistrer un refus d''accès'),
('vehicles.view','Véhicules','Consulter les véhicules'),
('vehicles.manage','Véhicules','Enregistrer les véhicules et leurs mouvements'),
('deliveries.view','Livraisons','Consulter les livraisons'),
('deliveries.create','Livraisons','Enregistrer une livraison'),
('deliveries.receive','Livraisons','Confirmer une réception'),
('qhse.view','QHSE','Consulter l''espace QHSE'),
('qhse.manage','QHSE','Gérer inductions, EPI, formations et habilitations'),
('incidents.view','Incidents','Consulter les incidents'),
('incidents.create','Incidents','Déclarer un incident'),
('incidents.manage','Incidents','Traiter les incidents'),
('incidents.sensitive','Incidents','Accéder aux incidents sensibles'),
('logistics.view','Logistique','Consulter la logistique des visites'),
('logistics.manage','Logistique','Gérer la logistique des visites'),
('communication.view','Communication','Consulter la couverture audiovisuelle'),
('communication.manage','Communication','Gérer la couverture audiovisuelle'),
('reports.view','Rapports','Consulter les rapports'),
('reports.export','Rapports','Exporter les rapports (PDF, Excel, CSV)'),
('notifications.view','Notifications','Consulter ses notifications'),
('admin.users','Administration','Gérer les comptes utilisateurs'),
('admin.roles','Administration','Gérer les rôles et permissions'),
('admin.settings','Administration','Gérer les paramètres généraux'),
('admin.referentials','Administration','Gérer les référentiels (services, catégories)'),
('admin.backup','Administration','Sauvegardes et restauration'),
('audit.view','Journal d''audit','Consulter le journal d''audit'),
('remote.access','Sécurité','Accès distant (HTTPS + double authentification)');

/* --------------------------------------------------------------------- */
/* Rôles */
/* --------------------------------------------------------------------- */
INSERT INTO roles (code, name, description, is_system) VALUES
('SUPERADMIN','Superadministrateur','Configuration technique et globale',1),
('ADMIN','Administrateur','Administration fonctionnelle',1),
('DG','Direction Générale','Décisions finales, dérogations, classification',1),
('DI','Direction Industrielle','Avis et préparation industrielle',1),
('SEC','Service Sécurité','Contrôle et gestion des accès',1),
('SEC_RESP','Responsable Sécurité','Supervision des opérations de sécurité',1),
('SEC_AGENT','Agent de Sécurité','Enregistrement des visiteurs et mouvements',1),
('QHSE','Département QHSE','Avis, induction et EPI',1),
('AD','Assistance de Direction','Préparation logistique',1),
('COM','Service Communication','Organisation de la couverture audiovisuelle',1),
('SERVICE_RESP','Responsable de service','Autorisation de réception des visiteurs',1),
('REFERENT','Référent prestataire','Suivi des travailleurs affectés',1),
('CONSULT','Consultation','Consultation selon habilitation',1);

/* Superadministrateur : toutes les permissions */
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r CROSS JOIN permissions p WHERE r.code = 'SUPERADMIN';

/* Administrateur : tout sauf décisions métier réservées */
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r CROSS JOIN permissions p
WHERE r.code = 'ADMIN' AND p.code NOT IN ('visits.decide','visits.derogate','visits.opinion.di','visits.opinion.sec','visits.opinion.qhse','spontaneous.decide','admin.backup','remote.access');

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
 'dashboard.view','visits.view','visits.create','visits.transmit','visits.decide','visits.derogate','visits.classify','visits.note','visits.tasks',
 'spontaneous.view','spontaneous.decide','groups.view','contractors.view','badges.view','zones.view','movements.view','vehicles.view','deliveries.view',
 'qhse.view','incidents.view','incidents.sensitive','logistics.view','communication.view','reports.view','reports.export','notifications.view','identification.view','audit.view')
WHERE r.code = 'DG';

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
 'dashboard.view','visits.view','visits.opinion.di','visits.tasks','spontaneous.view','spontaneous.decide','groups.view','contractors.view','contractors.authorize',
 'zones.view','movements.view','vehicles.view','deliveries.view','deliveries.receive','qhse.view','incidents.view','incidents.create','reports.view','notifications.view')
WHERE r.code = 'DI';

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
 'dashboard.view','visits.view','visits.create','visits.opinion.sec','visits.tasks','spontaneous.view','spontaneous.create','groups.view','groups.manage',
 'contractors.view','contractors.manage','identification.capture','identification.view','badges.view','badges.manage','zones.view','zones.manage','zones.check',
 'movements.view','movements.entry','movements.exit','movements.refuse','vehicles.view','vehicles.manage','deliveries.view','deliveries.create',
 'incidents.view','incidents.create','incidents.manage','reports.view','reports.export','notifications.view')
WHERE r.code = 'SEC';

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
 'dashboard.view','visits.view','visits.create','visits.opinion.sec','visits.tasks','spontaneous.view','spontaneous.create','groups.view','groups.manage',
 'contractors.view','contractors.manage','contractors.authorize','identification.capture','identification.view','badges.view','badges.manage',
 'zones.view','zones.manage','zones.check','movements.view','movements.entry','movements.exit','movements.correct','movements.validate_noid','movements.refuse',
 'vehicles.view','vehicles.manage','deliveries.view','deliveries.create','incidents.view','incidents.create','incidents.manage','incidents.sensitive',
 'reports.view','reports.export','notifications.view','audit.view')
WHERE r.code = 'SEC_RESP';

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
 'dashboard.view','visits.view','spontaneous.view','spontaneous.create','groups.view','groups.manage','contractors.view','identification.capture','identification.view',
 'badges.view','zones.view','zones.check','movements.view','movements.entry','movements.exit','movements.refuse','vehicles.view','vehicles.manage',
 'deliveries.view','deliveries.create','incidents.view','incidents.create','notifications.view')
WHERE r.code = 'SEC_AGENT';

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
 'dashboard.view','visits.view','visits.opinion.qhse','visits.tasks','groups.view','contractors.view','contractors.authorize','identification.view','zones.view',
 'movements.view','qhse.view','qhse.manage','incidents.view','incidents.create','incidents.manage','reports.view','reports.export','notifications.view')
WHERE r.code = 'QHSE';

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
 'dashboard.view','visits.view','visits.create','visits.tasks','spontaneous.view','spontaneous.decide','groups.view','logistics.view','logistics.manage','notifications.view')
WHERE r.code = 'AD';

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
 'dashboard.view','visits.view','visits.tasks','communication.view','communication.manage','notifications.view')
WHERE r.code = 'COM';

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
 'dashboard.view','spontaneous.view','spontaneous.decide','deliveries.view','deliveries.receive','visits.view','visits.tasks','notifications.view')
WHERE r.code = 'SERVICE_RESP';

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
 'dashboard.view','contractors.view','contractors.manage','movements.view','qhse.view','notifications.view','zones.view')
WHERE r.code = 'REFERENT';

INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN (
 'dashboard.view','visits.view','spontaneous.view','groups.view','contractors.view','badges.view','zones.view','movements.view','vehicles.view',
 'deliveries.view','incidents.view','reports.view','notifications.view')
WHERE r.code = 'CONSULT';

/* Accès distant (31.2) : responsables habilités uniquement, avec double authentification */
INSERT INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code = 'remote.access'
WHERE r.code IN ('DG','DI','SEC_RESP','QHSE');

/* Pré-enregistrement des visiteurs (invitation avec QR code) */
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code = 'invitations.create'
WHERE r.code IN ('DG','DI','SEC','SEC_RESP','QHSE','AD','COM','SERVICE_RESP');
INSERT IGNORE INTO role_permissions (role_id, permission_id)
SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code = 'invitations.view'
WHERE r.code IN ('DG','SEC','SEC_RESP','SEC_AGENT','CONSULT');

/* --------------------------------------------------------------------- */
/* Catégories de visiteurs (classification DG) */
/* --------------------------------------------------------------------- */
INSERT INTO visit_categories (code, name, protocol_level) VALUES
('AUT_GOUV','Autorités gouvernementales',1),
('AUT_ADM','Autorités administratives',1),
('AUT_TRAD','Autorités traditionnelles',1),
('PART_STRAT','Partenaires stratégiques',2),
('PART_COMM','Partenaires commerciaux',2),
('ASSOC','Associations',3),
('ORG','Organisations',3),
('SCOLAIRE','Établissements scolaires',3),
('UNIV','Universités',3),
('DELEG_PRO','Délégations professionnelles',2),
('ORDINAIRE','Visiteurs ordinaires',4),
('AUTRE','Autres',4);

/* --------------------------------------------------------------------- */
/* Zones du site industriel */
/* --------------------------------------------------------------------- */
INSERT INTO zones (code, name, access_level, conditions) VALUES
('ADM','Zone administrative','general',NULL),
('PROD','Zone de production','restreint','Induction QHSE et EPI complets obligatoires. Accompagnement permanent.'),
('STOCK','Zone de stockage','controle','Accompagnement par un agent du magasin.'),
('TECH','Zone technique','restreint','Habilitation technique requise.'),
('LOGI','Zone logistique','controle','Gilet haute visibilité obligatoire.'),
('RECEP','Zone de réception','controle','Gilet haute visibilité obligatoire.'),
('EXPE','Zone d''expédition','controle','Gilet haute visibilité obligatoire.'),
('REGL','Zone réglementée','specifique','Autorisation spécifique de la Direction Industrielle et du QHSE.');

/* --------------------------------------------------------------------- */
/* Badges physiques */
/* --------------------------------------------------------------------- */
INSERT INTO badges (number, category, location) VALUES
('V-001','visiteur','Poste de garde principal'),('V-002','visiteur','Poste de garde principal'),('V-003','visiteur','Poste de garde principal'),
('V-004','visiteur','Poste de garde principal'),('V-005','visiteur','Poste de garde principal'),('V-006','visiteur','Poste de garde principal'),
('V-007','visiteur','Poste de garde principal'),('V-008','visiteur','Poste de garde principal'),('V-009','visiteur','Poste de garde principal'),
('V-010','visiteur','Poste de garde principal'),
('P-001','prestataire','Poste de garde principal'),('P-002','prestataire','Poste de garde principal'),('P-003','prestataire','Poste de garde principal'),
('P-004','prestataire','Poste de garde principal'),('P-005','prestataire','Poste de garde principal'),
('VIP-01','vip','Accueil Direction Générale'),('VIP-02','vip','Accueil Direction Générale'),('VIP-03','vip','Accueil Direction Générale'),
('T-001','temporaire','Poste de garde logistique'),('T-002','temporaire','Poste de garde logistique');

/* --------------------------------------------------------------------- */
/* Paramètres généraux */
/* --------------------------------------------------------------------- */
INSERT INTO system_settings (setting_key, setting_value, description) VALUES
('company_name','NEO INDUSTRY SA','Raison sociale affichée sur les documents'),
('company_address','Zone Industrielle, Douala - Cameroun','Adresse figurant sur les notes officielles'),
('entry_points','Poste de garde principal|Poste de garde logistique|Accueil Direction Générale','Points d''entrée / sortie (séparés par |)'),
('badge_required','1','Attribution d''un badge obligatoire pour toute entrée (1 = oui)'),
('authorization_alert_days','7','Nombre de jours avant expiration pour alerter (autorisations, contrats, documents)'),
('presence_alert_hour','19:00','Heure au-delà de laquelle une présence sans sortie génère une alerte'),
('group_time_max_delay','120','Groupes : retard maximal (minutes) accepté pour l''heure commune d''arrivée / de départ'),
('msg_alert_spontaneous','1','SMS / WhatsApp au service sollicité quand un visiteur se présente à l''accueil (1 = oui)'),
('msg_decision_link_minutes','120','Durée de validité (minutes) du lien « Accepter / Refuser » envoyé par SMS / WhatsApp (0 = pas de lien)'),
('msg_country_code','237','Indicatif pays ajouté aux numéros saisis sans indicatif (237 = Cameroun)'),
('invitation_max_days','30','Pré-enregistrement : durée maximale de validité d''une invitation (jours)'),
('required_qhse_types','formation_securite','Types de justificatifs QHSE obligatoires pour un travailleur (séparés par ,)'),
('login_max_attempts','5','Nombre maximal de tentatives de connexion échouées'),
('login_lock_minutes','15','Durée de blocage après tentatives échouées (minutes)'),
('session_idle_minutes','30','Durée d''inactivité avant déconnexion'),
('photo_retention_months','24','Durée de conservation des photographies (à valider par NEO INDUSTRY SA)'),
('data_retention_months','60','Durée de conservation des historiques (à valider par NEO INDUSTRY SA)'),
('privacy_notice','Les informations collectées sont utilisées exclusivement pour la sécurité du site de NEO INDUSTRY SA. Vous disposez d''un droit d''accès et de rectification auprès du Service Sécurité.','Mention d''information des personnes concernées');

/* --------------------------------------------------------------------- */
/* Comptes de démonstration (mot de passe : Neo@2026!) */
/* --------------------------------------------------------------------- */
SET @pwd = '$argon2id$v=19$m=65536,t=4,p=1$a1BGdEtuVHVFWnNGMFFJeA$WeWV2H56VxRIS/3v1xc6twn3BdBsCB6shSSnJFRbnfU';

INSERT INTO users (username, password_hash, full_name, email, department_id, job_title, must_change_password) VALUES
('superadmin', @pwd, 'Super Administrateur', NULL, (SELECT id FROM departments WHERE code='DSI'), 'Responsable informatique', 1),
('admin',      @pwd, 'Administrateur fonctionnel', NULL, (SELECT id FROM departments WHERE code='DSI'), 'Administrateur', 1),
('dg',         @pwd, 'Directeur Général', NULL, (SELECT id FROM departments WHERE code='DG'), 'Directeur Général', 1),
('di',         @pwd, 'Directeur Industriel', NULL, (SELECT id FROM departments WHERE code='DI'), 'Directeur Industriel', 1),
('chefsecu',   @pwd, 'Responsable Sécurité', NULL, (SELECT id FROM departments WHERE code='SEC'), 'Chef du Service Sécurité', 1),
('agent1',     @pwd, 'Agent de Sécurité 1', NULL, (SELECT id FROM departments WHERE code='SEC'), 'Agent de sécurité', 1),
('qhse',       @pwd, 'Responsable QHSE', NULL, (SELECT id FROM departments WHERE code='QHSE'), 'Responsable QHSE', 1),
('assistante', @pwd, 'Assistante de Direction', NULL, (SELECT id FROM departments WHERE code='AD'), 'Assistante de Direction', 1),
('com',        @pwd, 'Chargé de Communication', NULL, (SELECT id FROM departments WHERE code='COM'), 'Chargé de communication', 1),
('rh',         @pwd, 'Responsable RH', NULL, (SELECT id FROM departments WHERE code='RH'), 'Responsable des Ressources Humaines', 1),
('maint',      @pwd, 'Chef Maintenance', NULL, (SELECT id FROM departments WHERE code='MAINT'), 'Chef du service Maintenance', 1);

INSERT INTO user_roles (user_id, role_id)
SELECT u.id, r.id FROM users u JOIN roles r ON
 (u.username='superadmin' AND r.code='SUPERADMIN') OR (u.username='admin' AND r.code='ADMIN') OR
 (u.username='dg' AND r.code='DG') OR (u.username='di' AND r.code='DI') OR
 (u.username='chefsecu' AND r.code IN ('SEC_RESP','SEC')) OR (u.username='agent1' AND r.code='SEC_AGENT') OR
 (u.username='qhse' AND r.code='QHSE') OR (u.username='assistante' AND r.code='AD') OR (u.username='com' AND r.code='COM') OR
 (u.username='rh' AND r.code='SERVICE_RESP') OR (u.username='maint' AND r.code IN ('SERVICE_RESP','REFERENT'));
