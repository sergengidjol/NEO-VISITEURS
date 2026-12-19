/* --------------------------------------------------------------------- */
/* NEO VISITEURS - Schéma de la base de données */
/* Cible : MySQL 8.0+ (compatible MariaDB 10.6+) - InnoDB - utf8mb4 */
/* --------------------------------------------------------------------- */

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

/* --------------------------------------------------------------------- */
/* Référentiels, utilisateurs et droits */
/* --------------------------------------------------------------------- */

CREATE TABLE departments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(20) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE roles (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(50) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  description VARCHAR(255) NULL,
  is_system TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE permissions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(80) NOT NULL UNIQUE,
  module VARCHAR(50) NOT NULL,
  label VARCHAR(200) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE role_permissions (
  role_id INT UNSIGNED NOT NULL,
  permission_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (role_id, permission_id),
  CONSTRAINT fk_rp_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
  CONSTRAINT fk_rp_perm FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(60) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  full_name VARCHAR(150) NOT NULL,
  email VARCHAR(150) NULL,
  phone VARCHAR(40) NULL,
  notify_sms TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Alertes par SMS (si un téléphone est renseigné)',
  notify_whatsapp TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Alertes par WhatsApp',
  department_id INT UNSIGNED NULL,
  job_title VARCHAR(150) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  is_suspended TINYINT(1) NOT NULL DEFAULT 0,
  suspended_reason VARCHAR(255) NULL,
  must_change_password TINYINT(1) NOT NULL DEFAULT 1,
  password_changed_at DATETIME NULL,
  last_login_at DATETIME NULL,
  last_login_ip VARCHAR(45) NULL,
  totp_secret VARCHAR(64) NULL COMMENT 'Secret TOTP (authentification forte pour l''accès distant)',
  totp_enabled TINYINT(1) NOT NULL DEFAULT 0,
  totp_last_step BIGINT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_users_dept FOREIGN KEY (department_id) REFERENCES departments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_roles (
  user_id INT UNSIGNED NOT NULL,
  role_id INT UNSIGNED NOT NULL,
  PRIMARY KEY (user_id, role_id),
  CONSTRAINT fk_ur_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_ur_role FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* Permissions attribuées ou retirées individuellement (surcharge des rôles) */
CREATE TABLE user_permissions (
  user_id INT UNSIGNED NOT NULL,
  permission_id INT UNSIGNED NOT NULL,
  grant_type ENUM('grant','revoke') NOT NULL DEFAULT 'grant',
  PRIMARY KEY (user_id, permission_id),
  CONSTRAINT fk_up_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_up_perm FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_history (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL,
  username VARCHAR(60) NOT NULL,
  ip_address VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  success TINYINT(1) NOT NULL,
  reason VARCHAR(100) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_lh_user_time (username, created_at),
  INDEX idx_lh_ip_time (ip_address, created_at),
  CONSTRAINT fk_lh_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_sessions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  session_hash CHAR(64) NOT NULL UNIQUE,
  ip_address VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at DATETIME NULL,
  revoked_by INT UNSIGNED NULL,
  INDEX idx_us_user (user_id, revoked_at),
  CONSTRAINT fk_us_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE system_settings (
  setting_key VARCHAR(80) PRIMARY KEY,
  setting_value TEXT NULL,
  description VARCHAR(255) NULL,
  updated_by INT UNSIGNED NULL,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* Numérotation atomique des références (VIS-2026-0001, ...) */
CREATE TABLE reference_sequences (
  prefix VARCHAR(10) NOT NULL,
  year SMALLINT UNSIGNED NOT NULL,
  seq_value INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (prefix, year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE visit_categories (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(40) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  protocol_level TINYINT UNSIGNED NOT NULL DEFAULT 3 COMMENT '1 = protocole le plus élevé',
  description VARCHAR(255) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE zones (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(30) NOT NULL UNIQUE,
  name VARCHAR(150) NOT NULL,
  access_level ENUM('general','controle','restreint','specifique') NOT NULL DEFAULT 'controle',
  description VARCHAR(255) NULL,
  conditions TEXT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* --------------------------------------------------------------------- */
/* Prestataires */
/* --------------------------------------------------------------------- */

CREATE TABLE contractors (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(200) NOT NULL,
  address VARCHAR(255) NULL,
  phone VARCHAR(40) NULL,
  email VARCHAR(150) NULL,
  manager_name VARCHAR(150) NULL,
  services_nature VARCHAR(255) NULL,
  referent_user_id INT UNSIGNED NOT NULL,
  contract_reference VARCHAR(100) NULL,
  contract_start DATE NULL,
  contract_end DATE NULL,
  contract_status ENUM('actif','suspendu','expire','resilie') NOT NULL DEFAULT 'actif',
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  archived_at DATETIME NULL,
  INDEX idx_contractors_name (name),
  CONSTRAINT fk_contr_ref FOREIGN KEY (referent_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* Historique des référents NEO */
CREATE TABLE contractor_referents (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  contractor_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  start_at DATETIME NOT NULL,
  end_at DATETIME NULL,
  assigned_by INT UNSIGNED NULL,
  reason VARCHAR(255) NULL,
  INDEX idx_cref_contr (contractor_id, end_at),
  CONSTRAINT fk_cref_contr FOREIGN KEY (contractor_id) REFERENCES contractors(id),
  CONSTRAINT fk_cref_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE contractor_workers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  contractor_id INT UNSIGNED NOT NULL,
  first_name VARCHAR(100) NOT NULL,
  last_name VARCHAR(100) NOT NULL,
  phone VARCHAR(40) NULL,
  id_type VARCHAR(40) NULL,
  id_number VARCHAR(80) NULL,
  function_title VARCHAR(150) NULL,
  external_manager VARCHAR(150) NULL,
  referent_user_id INT UNSIGNED NULL,
  intervention_start DATE NULL,
  intervention_end DATE NULL,
  status ENUM('actif','suspendu','retire','inactif') NOT NULL DEFAULT 'actif',
  status_reason VARCHAR(255) NULL,
  current_photo_id INT UNSIGNED NULL,
  notes TEXT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_cw_name (last_name, first_name),
  INDEX idx_cw_idnum (id_number),
  CONSTRAINT fk_cw_contr FOREIGN KEY (contractor_id) REFERENCES contractors(id),
  CONSTRAINT fk_cw_ref FOREIGN KEY (referent_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* Intervention (regroupe une équipe de travailleurs d'une même entreprise) */
CREATE TABLE contractor_interventions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reference VARCHAR(30) NOT NULL UNIQUE,
  contractor_id INT UNSIGNED NOT NULL,
  title VARCHAR(200) NOT NULL,
  description TEXT NULL,
  referent_user_id INT UNSIGNED NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  status ENUM('planifiee','en_cours','terminee','annulee') NOT NULL DEFAULT 'planifiee',
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_ci_contr FOREIGN KEY (contractor_id) REFERENCES contractors(id),
  CONSTRAINT fk_ci_ref FOREIGN KEY (referent_user_id) REFERENCES users(id),
  CONSTRAINT chk_ci_dates CHECK (end_date >= start_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE contractor_authorizations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reference VARCHAR(30) NOT NULL UNIQUE,
  worker_id INT UNSIGNED NOT NULL,
  contractor_id INT UNSIGNED NOT NULL,
  intervention_id INT UNSIGNED NULL,
  activity VARCHAR(255) NOT NULL,
  start_date DATE NOT NULL,
  end_date DATE NOT NULL,
  start_time TIME NULL,
  end_time TIME NULL,
  referent_user_id INT UNSIGNED NOT NULL,
  qhse_conditions TEXT NULL,
  status ENUM('en_preparation','en_attente_validation','autorise','suspendu','expire','cloture') NOT NULL DEFAULT 'en_preparation',
  status_reason VARCHAR(255) NULL,
  validated_by INT UNSIGNED NULL,
  validated_at DATETIME NULL,
  renewed_from_id INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_ca_worker_status (worker_id, status),
  INDEX idx_ca_dates (end_date, status),
  CONSTRAINT fk_ca_worker FOREIGN KEY (worker_id) REFERENCES contractor_workers(id),
  CONSTRAINT fk_ca_contr FOREIGN KEY (contractor_id) REFERENCES contractors(id),
  CONSTRAINT fk_ca_interv FOREIGN KEY (intervention_id) REFERENCES contractor_interventions(id),
  CONSTRAINT fk_ca_ref FOREIGN KEY (referent_user_id) REFERENCES users(id),
  CONSTRAINT fk_ca_renew FOREIGN KEY (renewed_from_id) REFERENCES contractor_authorizations(id),
  CONSTRAINT chk_ca_dates CHECK (end_date >= start_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* --------------------------------------------------------------------- */
/* Visiteurs et visites */
/* --------------------------------------------------------------------- */

CREATE TABLE visitors (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  first_name VARCHAR(100) NOT NULL,
  last_name VARCHAR(100) NOT NULL,
  organization VARCHAR(200) NULL,
  phone VARCHAR(40) NULL,
  email VARCHAR(150) NULL,
  id_type VARCHAR(40) NULL,
  id_number VARCHAR(80) NULL,
  category_id INT UNSIGNED NULL,
  without_id TINYINT(1) NOT NULL DEFAULT 0,
  without_id_justification VARCHAR(255) NULL,
  without_id_validated_by INT UNSIGNED NULL,
  without_id_validated_at DATETIME NULL,
  current_photo_id INT UNSIGNED NULL,
  notes TEXT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  archived_at DATETIME NULL,
  INDEX idx_visitors_name (last_name, first_name),
  INDEX idx_visitors_idnum (id_number),
  INDEX idx_visitors_phone (phone),
  CONSTRAINT fk_vis_cat FOREIGN KEY (category_id) REFERENCES visit_categories(id),
  CONSTRAINT fk_vis_noid FOREIGN KEY (without_id_validated_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE visitor_photos (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  visitor_id INT UNSIGNED NULL,
  worker_id INT UNSIGNED NULL,
  file_path VARCHAR(255) NOT NULL,
  mime_type VARCHAR(50) NOT NULL,
  file_size INT UNSIGNED NOT NULL,
  taken_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_vp_visitor (visitor_id),
  INDEX idx_vp_worker (worker_id),
  CONSTRAINT fk_vp_visitor FOREIGN KEY (visitor_id) REFERENCES visitors(id),
  CONSTRAINT fk_vp_worker FOREIGN KEY (worker_id) REFERENCES contractor_workers(id),
  CONSTRAINT chk_vp_subject CHECK (visitor_id IS NOT NULL OR worker_id IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE visitors ADD CONSTRAINT fk_vis_photo FOREIGN KEY (current_photo_id) REFERENCES visitor_photos(id);
ALTER TABLE contractor_workers ADD CONSTRAINT fk_cw_photo FOREIGN KEY (current_photo_id) REFERENCES visitor_photos(id);

CREATE TABLE visit_requests (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reference VARCHAR(30) NOT NULL UNIQUE,
  organization VARCHAR(200) NOT NULL,
  category_id INT UNSIGNED NOT NULL,
  representative_name VARCHAR(150) NOT NULL,
  representative_phone VARCHAR(40) NOT NULL,
  representative_email VARCHAR(150) NULL,
  purpose TEXT NOT NULL,
  desired_date DATE NOT NULL,
  desired_time TIME NOT NULL,
  announced_count INT UNSIGNED NOT NULL DEFAULT 1,
  authorized_count INT UNSIGNED NULL,
  is_group TINYINT(1) NOT NULL DEFAULT 0,
  host_department_id INT UNSIGNED NULL,
  participants_list_path VARCHAR(255) NULL,
  official_letter_path VARCHAR(255) NULL,
  observations TEXT NULL,
  status ENUM('brouillon','soumise','en_instruction','en_attente_decision','autorisee','refusee','complement_demande','reportee','annulee','cloturee') NOT NULL DEFAULT 'brouillon',
  is_urgent TINYINT(1) NOT NULL DEFAULT 0,
  urgency_reason TEXT NULL,
  submitted_at DATETIME NULL,
  transmitted_at DATETIME NULL,
  transmitted_by INT UNSIGNED NULL,
  decision ENUM('autorisation','refus','complement','report') NULL,
  decision_comment TEXT NULL,
  decision_by INT UNSIGNED NULL,
  decision_at DATETIME NULL,
  postponed_to DATE NULL,
  special_instructions TEXT NULL,
  prestations TEXT NULL COMMENT 'Liste JSON des prestations accordées',
  note_reference VARCHAR(40) NULL,
  note_path VARCHAR(255) NULL,
  note_generated_at DATETIME NULL,
  regularization_required TINYINT(1) NOT NULL DEFAULT 0,
  regularized_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  archived_at DATETIME NULL,
  INDEX idx_vr_status (status),
  INDEX idx_vr_date (desired_date),
  INDEX idx_vr_org (organization),
  CONSTRAINT fk_vr_cat FOREIGN KEY (category_id) REFERENCES visit_categories(id),
  CONSTRAINT fk_vr_dept FOREIGN KEY (host_department_id) REFERENCES departments(id),
  CONSTRAINT fk_vr_creator FOREIGN KEY (created_by) REFERENCES users(id),
  CONSTRAINT fk_vr_decider FOREIGN KEY (decision_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE visit_participants (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  visit_request_id INT UNSIGNED NOT NULL,
  visitor_id INT UNSIGNED NULL,
  full_name VARCHAR(200) NOT NULL,
  function_title VARCHAR(150) NULL,
  phone VARCHAR(40) NULL,
  id_number VARCHAR(80) NULL,
  is_leader TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_vpart_vr (visit_request_id),
  CONSTRAINT fk_vpart_vr FOREIGN KEY (visit_request_id) REFERENCES visit_requests(id),
  CONSTRAINT fk_vpart_vis FOREIGN KEY (visitor_id) REFERENCES visitors(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* Avis des services (DI -> Sécurité -> QHSE). Un avis rendu n'est jamais modifié. */
CREATE TABLE visit_approvals (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  visit_request_id INT UNSIGNED NOT NULL,
  step ENUM('DI','SEC','QHSE') NOT NULL,
  step_order TINYINT UNSIGNED NOT NULL,
  status ENUM('en_attente','favorable','defavorable') NOT NULL DEFAULT 'en_attente',
  comment TEXT NULL,
  blocking_danger TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Danger grave / exigence non dérogeable',
  epi_required TEXT NULL,
  induction_instructions TEXT NULL,
  requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  decided_by INT UNSIGNED NULL,
  decided_at DATETIME NULL,
  UNIQUE KEY uq_va_step (visit_request_id, step),
  CONSTRAINT fk_va_vr FOREIGN KEY (visit_request_id) REFERENCES visit_requests(id),
  CONSTRAINT fk_va_user FOREIGN KEY (decided_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE visit_derogations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  visit_request_id INT UNSIGNED NOT NULL,
  approval_id INT UNSIGNED NULL,
  approval_step ENUM('DI','SEC','QHSE') NOT NULL,
  opinion_status_at_decision VARCHAR(20) NOT NULL,
  reason TEXT NOT NULL,
  conditions TEXT NOT NULL,
  valid_until DATETIME NOT NULL,
  urgency_justification TEXT NOT NULL,
  delegation_reference VARCHAR(150) NULL,
  available_opinions TEXT NULL,
  missing_opinions TEXT NULL,
  decided_by INT UNSIGNED NOT NULL,
  decided_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_vd_vr (visit_request_id),
  CONSTRAINT fk_vd_vr FOREIGN KEY (visit_request_id) REFERENCES visit_requests(id),
  CONSTRAINT fk_vd_appr FOREIGN KEY (approval_id) REFERENCES visit_approvals(id),
  CONSTRAINT fk_vd_user FOREIGN KEY (decided_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE visit_services_tasks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  visit_request_id INT UNSIGNED NOT NULL,
  department_id INT UNSIGNED NOT NULL,
  task_label VARCHAR(255) NOT NULL,
  responsible_name VARCHAR(150) NULL,
  responsible_user_id INT UNSIGNED NULL,
  status ENUM('a_traiter','en_cours','realise','non_realise','non_applicable') NOT NULL DEFAULT 'a_traiter',
  done_at DATETIME NULL,
  observations TEXT NULL,
  updated_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_vst_vr (visit_request_id),
  INDEX idx_vst_dept (department_id, status),
  CONSTRAINT fk_vst_vr FOREIGN KEY (visit_request_id) REFERENCES visit_requests(id),
  CONSTRAINT fk_vst_dept FOREIGN KEY (department_id) REFERENCES departments(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE logistics_tasks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  visit_request_id INT UNSIGNED NOT NULL,
  task_type ENUM('salle','rafraichissements','repas','accueil','documents','presentation','autre') NOT NULL,
  label VARCHAR(255) NOT NULL,
  details TEXT NULL,
  responsible_name VARCHAR(150) NULL,
  scheduled_at DATETIME NULL,
  status ENUM('a_traiter','en_cours','realise','non_realise','non_applicable') NOT NULL DEFAULT 'a_traiter',
  done_at DATETIME NULL,
  observations TEXT NULL,
  updated_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_lt_vr (visit_request_id),
  CONSTRAINT fk_lt_vr FOREIGN KEY (visit_request_id) REFERENCES visit_requests(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE communication_tasks (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  visit_request_id INT UNSIGNED NOT NULL,
  label VARCHAR(255) NOT NULL,
  equipment TEXT NULL,
  agents VARCHAR(255) NULL,
  status ENUM('a_traiter','en_cours','realise','non_realise','non_applicable') NOT NULL DEFAULT 'a_traiter',
  done_at DATETIME NULL,
  media_references TEXT NULL,
  observations TEXT NULL,
  updated_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_ct_vr (visit_request_id),
  CONSTRAINT fk_ct_vr FOREIGN KEY (visit_request_id) REFERENCES visit_requests(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* Visites spontanées (module 3) */
CREATE TABLE spontaneous_visits (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reference VARCHAR(30) NOT NULL UNIQUE,
  visitor_id INT UNSIGNED NOT NULL,
  motif ENUM('depot_courrier','suivi_courrier','depot_facture','demande_emploi','demande_stage','demande_sponsoring','demande_subvention','rencontre_professionnelle','rencontre_responsable','visite_commerciale','intervention_technique','autre') NOT NULL,
  motif_details VARCHAR(255) NULL,
  department_id INT UNSIGNED NOT NULL,
  person_sought VARCHAR(150) NULL,
  arrival_at DATETIME NOT NULL,
  transport_mode ENUM('pieton','vehicule','moto','transport_public','autre') NOT NULL DEFAULT 'pieton',
  vehicle_plate VARCHAR(30) NULL,
  status ENUM('en_attente','acceptee','refusee','terminee_sans_acces','entree','terminee','annulee') NOT NULL DEFAULT 'en_attente',
  host_decision_by INT UNSIGNED NULL,
  host_decision_at DATETIME NULL,
  host_comment VARCHAR(255) NULL,
  registered_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_sv_status (status, arrival_at),
  CONSTRAINT fk_sv_visitor FOREIGN KEY (visitor_id) REFERENCES visitors(id),
  CONSTRAINT fk_sv_dept FOREIGN KEY (department_id) REFERENCES departments(id),
  CONSTRAINT fk_sv_reg FOREIGN KEY (registered_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE mail_deposits (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  spontaneous_visit_id INT UNSIGNED NOT NULL UNIQUE,
  nature VARCHAR(100) NOT NULL,
  recipient VARCHAR(150) NOT NULL,
  mail_reference VARCHAR(100) NULL COMMENT 'Référence NEO COURRIER si disponible',
  subject VARCHAR(255) NULL,
  attachments_count INT UNSIGNED NOT NULL DEFAULT 0,
  deposit_confirmed TINYINT(1) NOT NULL DEFAULT 0,
  received_by INT UNSIGNED NULL,
  received_at DATETIME NULL,
  CONSTRAINT fk_md_sv FOREIGN KEY (spontaneous_visit_id) REFERENCES spontaneous_visits(id),
  CONSTRAINT fk_md_user FOREIGN KEY (received_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* Autorisations par zone (visiteur, visite, visite spontanée ou autorisation prestataire) */
CREATE TABLE access_permissions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  zone_id INT UNSIGNED NOT NULL,
  visitor_id INT UNSIGNED NULL,
  visit_request_id INT UNSIGNED NULL,
  spontaneous_visit_id INT UNSIGNED NULL,
  contractor_authorization_id INT UNSIGNED NULL,
  valid_from DATETIME NOT NULL,
  valid_to DATETIME NOT NULL,
  conditions VARCHAR(255) NULL,
  granted_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at DATETIME NULL,
  revoked_by INT UNSIGNED NULL,
  INDEX idx_ap_zone (zone_id),
  INDEX idx_ap_vr (visit_request_id),
  INDEX idx_ap_ca (contractor_authorization_id),
  CONSTRAINT fk_ap_zone FOREIGN KEY (zone_id) REFERENCES zones(id),
  CONSTRAINT fk_ap_visitor FOREIGN KEY (visitor_id) REFERENCES visitors(id),
  CONSTRAINT fk_ap_vr FOREIGN KEY (visit_request_id) REFERENCES visit_requests(id),
  CONSTRAINT fk_ap_sv FOREIGN KEY (spontaneous_visit_id) REFERENCES spontaneous_visits(id),
  CONSTRAINT fk_ap_ca FOREIGN KEY (contractor_authorization_id) REFERENCES contractor_authorizations(id),
  CONSTRAINT chk_ap_dates CHECK (valid_to >= valid_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* --------------------------------------------------------------------- */
/* Véhicules, badges, mouvements */
/* --------------------------------------------------------------------- */

CREATE TABLE vehicles (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  plate VARCHAR(30) NOT NULL UNIQUE,
  vehicle_type VARCHAR(60) NULL,
  brand VARCHAR(60) NULL,
  color VARCHAR(40) NULL,
  company VARCHAR(200) NULL,
  driver_name VARCHAR(150) NULL,
  driver_phone VARCHAR(40) NULL,
  category ENUM('leger','utilitaire','poids_lourd','engin','deux_roues','autre') NOT NULL DEFAULT 'leger',
  photo_path VARCHAR(255) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE vehicle_movements (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  vehicle_id INT UNSIGNED NOT NULL,
  driver_name VARCHAR(150) NOT NULL,
  driver_phone VARCHAR(40) NULL,
  motif ENUM('visite_officielle','livraison','reception','transport','maintenance','intervention_technique','expedition','autre') NOT NULL,
  department_id INT UNSIGNED NULL,
  entry_at DATETIME NOT NULL,
  exit_at DATETIME NULL,
  entry_agent_id INT UNSIGNED NOT NULL,
  exit_agent_id INT UNSIGNED NULL,
  entry_point VARCHAR(80) NULL,
  observations TEXT NULL,
  exit_observations TEXT NULL,
  active_vehicle_key INT UNSIGNED GENERATED ALWAYS AS (IF(exit_at IS NULL, vehicle_id, NULL)) STORED,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_vm_active (active_vehicle_key),
  INDEX idx_vm_entry (entry_at),
  CONSTRAINT fk_vm_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id),
  CONSTRAINT fk_vm_dept FOREIGN KEY (department_id) REFERENCES departments(id),
  CONSTRAINT fk_vm_agent_in FOREIGN KEY (entry_agent_id) REFERENCES users(id),
  CONSTRAINT fk_vm_agent_out FOREIGN KEY (exit_agent_id) REFERENCES users(id),
  CONSTRAINT chk_vm_times CHECK (exit_at IS NULL OR exit_at >= entry_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE visitor_movements (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  person_type ENUM('visiteur','travailleur') NOT NULL,
  visitor_id INT UNSIGNED NULL,
  worker_id INT UNSIGNED NULL,
  visit_request_id INT UNSIGNED NULL,
  spontaneous_visit_id INT UNSIGNED NULL,
  contractor_authorization_id INT UNSIGNED NULL,
  derogation_id INT UNSIGNED NULL,
  entry_at DATETIME NOT NULL,
  exit_at DATETIME NULL,
  entry_agent_id INT UNSIGNED NOT NULL,
  exit_agent_id INT UNSIGNED NULL,
  entry_point VARCHAR(80) NOT NULL,
  exit_point VARCHAR(80) NULL,
  vehicle_movement_id INT UNSIGNED NULL,
  status ENUM('present','sorti','anomalie_sortie') NOT NULL DEFAULT 'present',
  entry_observations TEXT NULL,
  exit_observations TEXT NULL,
  is_offline_entry TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Saisie différée depuis le registre papier de secours',
  regularized TINYINT(1) NOT NULL DEFAULT 0,
  regularization_reason TEXT NULL,
  active_person_key VARCHAR(30) GENERATED ALWAYS AS (IF(exit_at IS NULL, CONCAT(person_type, ':', COALESCE(visitor_id, worker_id)), NULL)) STORED,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_mv_active (active_person_key),
  INDEX idx_mv_entry (entry_at),
  INDEX idx_mv_status (status),
  INDEX idx_mv_visitor (visitor_id),
  INDEX idx_mv_worker (worker_id),
  INDEX idx_mv_vr (visit_request_id),
  CONSTRAINT fk_mv_visitor FOREIGN KEY (visitor_id) REFERENCES visitors(id),
  CONSTRAINT fk_mv_worker FOREIGN KEY (worker_id) REFERENCES contractor_workers(id),
  CONSTRAINT fk_mv_vr FOREIGN KEY (visit_request_id) REFERENCES visit_requests(id),
  CONSTRAINT fk_mv_sv FOREIGN KEY (spontaneous_visit_id) REFERENCES spontaneous_visits(id),
  CONSTRAINT fk_mv_ca FOREIGN KEY (contractor_authorization_id) REFERENCES contractor_authorizations(id),
  CONSTRAINT fk_mv_derog FOREIGN KEY (derogation_id) REFERENCES visit_derogations(id),
  CONSTRAINT fk_mv_vm FOREIGN KEY (vehicle_movement_id) REFERENCES vehicle_movements(id),
  CONSTRAINT fk_mv_agent_in FOREIGN KEY (entry_agent_id) REFERENCES users(id),
  CONSTRAINT fk_mv_agent_out FOREIGN KEY (exit_agent_id) REFERENCES users(id),
  CONSTRAINT chk_mv_times CHECK (exit_at IS NULL OR exit_at >= entry_at),
  CONSTRAINT chk_mv_person CHECK ((person_type = 'visiteur' AND visitor_id IS NOT NULL) OR (person_type = 'travailleur' AND worker_id IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* Corrections historisées des mouvements (l'enregistrement initial reste lisible) */
CREATE TABLE movement_corrections (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  movement_id INT UNSIGNED NOT NULL,
  field_name VARCHAR(50) NOT NULL,
  old_value VARCHAR(255) NULL,
  new_value VARCHAR(255) NULL,
  reason TEXT NOT NULL,
  corrected_by INT UNSIGNED NOT NULL,
  corrected_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_mc_mv FOREIGN KEY (movement_id) REFERENCES visitor_movements(id),
  CONSTRAINT fk_mc_user FOREIGN KEY (corrected_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE access_refusals (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  visitor_id INT UNSIGNED NULL,
  worker_id INT UNSIGNED NULL,
  full_name VARCHAR(200) NOT NULL,
  reason TEXT NOT NULL,
  context VARCHAR(100) NULL,
  decided_by INT UNSIGNED NOT NULL,
  refused_at DATETIME NOT NULL,
  observations TEXT NULL,
  INDEX idx_ar_date (refused_at),
  CONSTRAINT fk_ar_visitor FOREIGN KEY (visitor_id) REFERENCES visitors(id),
  CONSTRAINT fk_ar_worker FOREIGN KEY (worker_id) REFERENCES contractor_workers(id),
  CONSTRAINT fk_ar_user FOREIGN KEY (decided_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE badges (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  number VARCHAR(30) NOT NULL UNIQUE,
  category ENUM('visiteur','prestataire','vip','vehicule','temporaire') NOT NULL DEFAULT 'visiteur',
  status ENUM('disponible','attribue','perdu','endommage','suspendu','retire') NOT NULL DEFAULT 'disponible',
  location VARCHAR(100) NULL,
  notes VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_badges_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE badge_assignments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  badge_id INT UNSIGNED NOT NULL,
  movement_id INT UNSIGNED NOT NULL,
  assigned_at DATETIME NOT NULL,
  assigned_by INT UNSIGNED NOT NULL,
  returned_at DATETIME NULL,
  returned_by INT UNSIGNED NULL,
  return_state ENUM('bon','endommage','perdu','non_restitue') NULL,
  observations VARCHAR(255) NULL,
  active_badge_key INT UNSIGNED GENERATED ALWAYS AS (IF(returned_at IS NULL AND return_state IS NULL, badge_id, NULL)) STORED,
  UNIQUE KEY uq_ba_active (active_badge_key),
  INDEX idx_ba_mv (movement_id),
  CONSTRAINT fk_ba_badge FOREIGN KEY (badge_id) REFERENCES badges(id),
  CONSTRAINT fk_ba_mv FOREIGN KEY (movement_id) REFERENCES visitor_movements(id),
  CONSTRAINT fk_ba_user FOREIGN KEY (assigned_by) REFERENCES users(id),
  CONSTRAINT chk_ba_times CHECK (returned_at IS NULL OR returned_at >= assigned_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE zone_access_logs (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  zone_id INT UNSIGNED NOT NULL,
  movement_id INT UNSIGNED NOT NULL,
  result ENUM('autorise','refuse') NOT NULL,
  reason VARCHAR(255) NULL,
  agent_id INT UNSIGNED NOT NULL,
  incident_id INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_zal_date (created_at),
  CONSTRAINT fk_zal_zone FOREIGN KEY (zone_id) REFERENCES zones(id),
  CONSTRAINT fk_zal_mv FOREIGN KEY (movement_id) REFERENCES visitor_movements(id),
  CONSTRAINT fk_zal_agent FOREIGN KEY (agent_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* --------------------------------------------------------------------- */
/* Livraisons */
/* --------------------------------------------------------------------- */

CREATE TABLE deliveries (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reference VARCHAR(30) NOT NULL UNIQUE,
  supplier VARCHAR(200) NOT NULL,
  driver_name VARCHAR(150) NOT NULL,
  vehicle_plate VARCHAR(30) NULL,
  vehicle_movement_id INT UNSIGNED NULL,
  delivery_type ENUM('livraison','reception','expedition','enlevement') NOT NULL DEFAULT 'livraison',
  goods_nature VARCHAR(255) NOT NULL,
  delivery_note_number VARCHAR(80) NULL,
  department_id INT UNSIGNED NOT NULL,
  announced_at DATETIME NOT NULL,
  announced_quantity VARCHAR(100) NULL,
  status ENUM('annoncee','en_attente_verification','recue','partiellement_recue','refusee') NOT NULL DEFAULT 'annoncee',
  observations TEXT NULL,
  registered_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_del_status (status, announced_at),
  CONSTRAINT fk_del_vm FOREIGN KEY (vehicle_movement_id) REFERENCES vehicle_movements(id),
  CONSTRAINT fk_del_dept FOREIGN KEY (department_id) REFERENCES departments(id),
  CONSTRAINT fk_del_user FOREIGN KEY (registered_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE delivery_receipts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  delivery_id INT UNSIGNED NOT NULL,
  result ENUM('recue','partiellement_recue','refusee','en_attente_verification') NOT NULL,
  received_quantity VARCHAR(100) NULL,
  receiver_name VARCHAR(150) NOT NULL,
  received_by INT UNSIGNED NOT NULL,
  received_at DATETIME NOT NULL,
  observations TEXT NULL,
  INDEX idx_dr_del (delivery_id),
  CONSTRAINT fk_dr_del FOREIGN KEY (delivery_id) REFERENCES deliveries(id),
  CONSTRAINT fk_dr_user FOREIGN KEY (received_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* --------------------------------------------------------------------- */
/* QHSE */
/* --------------------------------------------------------------------- */

CREATE TABLE qhse_records (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  record_type ENUM('preparation_visite','formation_securite','habilitation','autorisation_travail','document','epi') NOT NULL,
  visit_request_id INT UNSIGNED NULL,
  worker_id INT UNSIGNED NULL,
  label VARCHAR(255) NOT NULL,
  details TEXT NULL,
  epi_required TEXT NULL,
  epi_available INT UNSIGNED NULL,
  induction_video VARCHAR(255) NULL,
  induction_guide VARCHAR(255) NULL,
  risks TEXT NULL,
  document_path VARCHAR(255) NULL,
  issued_on DATE NULL,
  valid_until DATE NULL,
  is_mandatory TINYINT(1) NOT NULL DEFAULT 0,
  status ENUM('en_attente','valide','refuse','expire') NOT NULL DEFAULT 'en_attente',
  verified_by INT UNSIGNED NULL,
  verified_at DATETIME NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_qr_worker (worker_id, record_type),
  INDEX idx_qr_vr (visit_request_id),
  INDEX idx_qr_valid (valid_until),
  CONSTRAINT fk_qr_vr FOREIGN KEY (visit_request_id) REFERENCES visit_requests(id),
  CONSTRAINT fk_qr_worker FOREIGN KEY (worker_id) REFERENCES contractor_workers(id),
  CONSTRAINT fk_qr_verif FOREIGN KEY (verified_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE inductions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  visit_request_id INT UNSIGNED NULL,
  worker_id INT UNSIGNED NULL,
  done_at DATETIME NOT NULL,
  responsible_name VARCHAR(150) NOT NULL,
  participants TEXT NULL,
  participants_count INT UNSIGNED NOT NULL DEFAULT 1,
  support VARCHAR(150) NULL,
  observations TEXT NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ind_vr FOREIGN KEY (visit_request_id) REFERENCES visit_requests(id),
  CONSTRAINT fk_ind_worker FOREIGN KEY (worker_id) REFERENCES contractor_workers(id),
  CONSTRAINT fk_ind_user FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* --------------------------------------------------------------------- */
/* Incidents */
/* --------------------------------------------------------------------- */

CREATE TABLE incidents (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reference VARCHAR(30) NOT NULL UNIQUE,
  incident_type ENUM('acces_non_autorise','refus_obtemperer','badge_perdu','badge_non_restitue','zone_interdite','sortie_non_enregistree','depassement_periode','comportement_suspect','dommage','incident_vehicule','autre') NOT NULL,
  occurred_at DATETIME NOT NULL,
  location VARCHAR(150) NULL,
  zone_id INT UNSIGNED NULL,
  visitor_id INT UNSIGNED NULL,
  worker_id INT UNSIGNED NULL,
  contractor_id INT UNSIGNED NULL,
  vehicle_id INT UNSIGNED NULL,
  movement_id INT UNSIGNED NULL,
  person_name VARCHAR(200) NULL,
  company VARCHAR(200) NULL,
  nature VARCHAR(255) NOT NULL,
  description TEXT NOT NULL,
  severity ENUM('faible','moyenne','elevee','critique') NOT NULL DEFAULT 'moyenne',
  is_sensitive TINYINT(1) NOT NULL DEFAULT 0,
  reported_by INT UNSIGNED NOT NULL,
  responsible_informed VARCHAR(150) NULL,
  measures_taken TEXT NULL,
  status ENUM('nouveau','en_cours','en_attente','resolu','cloture') NOT NULL DEFAULT 'nouveau',
  closed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_inc_status (status, occurred_at),
  CONSTRAINT fk_inc_zone FOREIGN KEY (zone_id) REFERENCES zones(id),
  CONSTRAINT fk_inc_visitor FOREIGN KEY (visitor_id) REFERENCES visitors(id),
  CONSTRAINT fk_inc_worker FOREIGN KEY (worker_id) REFERENCES contractor_workers(id),
  CONSTRAINT fk_inc_contr FOREIGN KEY (contractor_id) REFERENCES contractors(id),
  CONSTRAINT fk_inc_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id),
  CONSTRAINT fk_inc_mv FOREIGN KEY (movement_id) REFERENCES visitor_movements(id),
  CONSTRAINT fk_inc_user FOREIGN KEY (reported_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE zone_access_logs ADD CONSTRAINT fk_zal_inc FOREIGN KEY (incident_id) REFERENCES incidents(id);

CREATE TABLE incident_attachments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  incident_id INT UNSIGNED NOT NULL,
  file_path VARCHAR(255) NOT NULL,
  original_name VARCHAR(255) NOT NULL,
  mime_type VARCHAR(80) NOT NULL,
  file_size INT UNSIGNED NOT NULL,
  uploaded_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ia_inc FOREIGN KEY (incident_id) REFERENCES incidents(id),
  CONSTRAINT fk_ia_user FOREIGN KEY (uploaded_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE incident_updates (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  incident_id INT UNSIGNED NOT NULL,
  old_status VARCHAR(20) NULL,
  new_status VARCHAR(20) NOT NULL,
  comment TEXT NULL,
  updated_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_iu_inc FOREIGN KEY (incident_id) REFERENCES incidents(id),
  CONSTRAINT fk_iu_user FOREIGN KEY (updated_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* --------------------------------------------------------------------- */
/* Notifications et audit */
/* --------------------------------------------------------------------- */

CREATE TABLE notifications (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NOT NULL,
  category ENUM('validation','expiration','sortie','incident','info') NOT NULL DEFAULT 'info',
  title VARCHAR(200) NOT NULL,
  message TEXT NULL,
  link VARCHAR(255) NULL,
  dedupe_key VARCHAR(120) NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  read_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_notif_user (user_id, is_read, created_at),
  UNIQUE KEY uq_notif_dedupe (user_id, dedupe_key),
  CONSTRAINT fk_notif_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* Messages SMS / WhatsApp : file d'attente d'envoi et historique */
CREATE TABLE message_outbox (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  channel ENUM('sms','whatsapp') NOT NULL,
  recipient VARCHAR(30) NOT NULL,
  user_id INT UNSIGNED NULL,
  body TEXT NOT NULL,
  status ENUM('en_attente','en_cours','envoye','echec','ignore') NOT NULL DEFAULT 'en_attente',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  last_error VARCHAR(255) NULL,
  provider_id VARCHAR(120) NULL,
  related_type VARCHAR(40) NULL,
  related_id INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  next_attempt_at DATETIME NULL,
  sent_at DATETIME NULL,
  INDEX idx_msg_status (status, next_attempt_at),
  INDEX idx_msg_related (related_type, related_id),
  CONSTRAINT fk_msg_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* Liens d'action à usage unique envoyés par SMS / WhatsApp (seule l'empreinte du jeton est conservée) */
CREATE TABLE action_tokens (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  token_hash CHAR(64) NOT NULL UNIQUE,
  purpose VARCHAR(40) NOT NULL,
  entity_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  used_ip VARCHAR(45) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_tok_entity (purpose, entity_id),
  CONSTRAINT fk_tok_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

/* Pré-enregistrement des visiteurs (invitation avec code d'accès / QR code) */
CREATE TABLE invitations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  reference VARCHAR(30) NOT NULL UNIQUE,
  code CHAR(8) NOT NULL UNIQUE COMMENT 'Code d''accès lu par QR code ou saisi à l''accueil',
  access_token CHAR(64) NOT NULL UNIQUE COMMENT 'Lien personnel du visiteur (page du QR code)',
  visitor_id INT UNSIGNED NOT NULL,
  host_user_id INT UNSIGNED NOT NULL,
  department_id INT UNSIGNED NOT NULL,
  motif VARCHAR(40) NOT NULL,
  motif_details VARCHAR(255) NULL,
  expected_date DATE NOT NULL,
  expected_time TIME NULL,
  valid_to DATE NOT NULL,
  visitor_message VARCHAR(255) NULL,
  status ENUM('prevue','arrivee','annulee','expiree') NOT NULL DEFAULT 'prevue',
  spontaneous_visit_id INT UNSIGNED NULL COMMENT 'Dernière visite enregistrée à l''arrivée',
  checkin_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  arrived_at DATETIME NULL,
  checked_in_by INT UNSIGNED NULL,
  sent_at DATETIME NULL,
  sent_channels VARCHAR(60) NULL,
  cancelled_at DATETIME NULL,
  cancelled_by INT UNSIGNED NULL,
  cancel_reason VARCHAR(255) NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_inv_status (status, expected_date),
  CONSTRAINT fk_inv_visitor FOREIGN KEY (visitor_id) REFERENCES visitors(id),
  CONSTRAINT fk_inv_host FOREIGN KEY (host_user_id) REFERENCES users(id),
  CONSTRAINT fk_inv_dept FOREIGN KEY (department_id) REFERENCES departments(id),
  CONSTRAINT fk_inv_sv FOREIGN KEY (spontaneous_visit_id) REFERENCES spontaneous_visits(id),
  CONSTRAINT fk_inv_creator FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE audit_logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL,
  username VARCHAR(60) NULL,
  action VARCHAR(80) NOT NULL,
  module VARCHAR(50) NOT NULL,
  entity_type VARCHAR(50) NULL,
  entity_id VARCHAR(40) NULL,
  old_values TEXT NULL,
  new_values TEXT NULL,
  ip_address VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_audit_time (created_at),
  INDEX idx_audit_entity (entity_type, entity_id),
  INDEX idx_audit_user (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

/* --------------------------------------------------------------------- */
/* Protection de l'historique (aucune suppression / altération possible) */
/* --------------------------------------------------------------------- */
DELIMITER $$
CREATE TRIGGER trg_audit_no_update BEFORE UPDATE ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Journal d''audit non modifiable' $$
CREATE TRIGGER trg_audit_no_delete BEFORE DELETE ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Journal d''audit non effaçable' $$
CREATE TRIGGER trg_mv_no_delete BEFORE DELETE ON visitor_movements FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Les mouvements d''accès ne peuvent pas être supprimés' $$
CREATE TRIGGER trg_va_no_delete BEFORE DELETE ON visit_approvals FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Les avis ne peuvent pas être supprimés' $$
CREATE TRIGGER trg_vd_no_delete BEFORE DELETE ON visit_derogations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Les dérogations ne peuvent pas être supprimées' $$
CREATE TRIGGER trg_vd_no_update BEFORE UPDATE ON visit_derogations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Les dérogations ne peuvent pas être modifiées' $$
CREATE TRIGGER trg_va_no_rewrite BEFORE UPDATE ON visit_approvals FOR EACH ROW BEGIN IF OLD.status <> 'en_attente' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Un avis rendu ne peut pas être modifié'; END IF; END $$
CREATE TRIGGER trg_mc_no_delete BEFORE DELETE ON movement_corrections FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Les corrections historisées ne peuvent pas être supprimées' $$
DELIMITER ;
