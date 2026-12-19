<?php
declare(strict_types=1);

/**
 * Mises à jour de la base de données d'une installation existante.
 *
 * Une installation neuve (Database/install.php) contient déjà tout : les migrations servent
 * aux bases créées avec une version antérieure. Chaque migration est idempotente : elle
 * vérifie elle-même ce qui manque, on peut donc la relancer sans risque.
 *
 *   php Database/migrate.php            applique les migrations en attente
 *   Administration → Diagnostic         affiche les migrations en attente (bouton « Mettre à jour »)
 */

function db_table_exists(string $table): bool
{
    return (bool) val('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$table]);
}

function db_column_exists(string $table, string $column): bool
{
    return (bool) val('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$table, $column]);
}

/** Extrait l'instruction CREATE TABLE d'une table depuis Database/schema.sql (source unique de vérité). */
function schema_create_statement(string $table): string
{
    $sql = (string) file_get_contents(APP_ROOT . '/Database/schema.sql');
    if (!preg_match('/CREATE TABLE ' . preg_quote($table, '/') . ' \(.*?\) ENGINE=InnoDB[^;]*;/s', $sql, $m)) {
        throw new RuntimeException("Définition de la table $table introuvable dans schema.sql.");
    }
    return $m[0];
}

/**
 * Liste des migrations : identifiant => [description, fonction « appliquée ? », fonction d'application].
 * @return array<string, array{0:string, 1:callable, 2:callable}>
 */
function migrations_list(): array
{
    return [
        '2026_12_messages_invitations' => [
            'Alertes SMS / WhatsApp et pré-enregistrement des visiteurs avec QR code',
            fn () => db_table_exists('invitations') && db_table_exists('message_outbox') && db_table_exists('action_tokens')
                && db_column_exists('users', 'notify_whatsapp')
                && (int) val("SELECT COUNT(*) FROM permissions WHERE code IN ('invitations.view','invitations.create')") === 2
                && (bool) val("SELECT COUNT(*) FROM system_settings WHERE setting_key = 'msg_alert_spontaneous'"),
            function (): void {
                if (!db_column_exists('users', 'notify_sms')) {
                    db()->exec("ALTER TABLE users ADD COLUMN notify_sms TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'Alertes par SMS (si un téléphone est renseigné)' AFTER phone");
                }
                if (!db_column_exists('users', 'notify_whatsapp')) {
                    db()->exec("ALTER TABLE users ADD COLUMN notify_whatsapp TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Alertes par WhatsApp' AFTER notify_sms");
                }
                foreach (['message_outbox', 'action_tokens', 'invitations'] as $t) {
                    if (!db_table_exists($t)) {
                        db()->exec(schema_create_statement($t));
                    }
                }
                q("INSERT IGNORE INTO permissions (code, module, label) VALUES
                   ('invitations.view','Pré-enregistrement','Consulter les visiteurs pré-enregistrés (accueil, scan du QR code)'),
                   ('invitations.create','Pré-enregistrement','Pré-enregistrer ses visiteurs (invitation avec QR code)')");
                q("INSERT IGNORE INTO role_permissions (role_id, permission_id)
                   SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code IN ('invitations.view','invitations.create') WHERE r.code IN ('SUPERADMIN','ADMIN')");
                q("INSERT IGNORE INTO role_permissions (role_id, permission_id)
                   SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code = 'invitations.create'
                   WHERE r.code IN ('DG','DI','SEC','SEC_RESP','QHSE','AD','COM','SERVICE_RESP')");
                q("INSERT IGNORE INTO role_permissions (role_id, permission_id)
                   SELECT r.id, p.id FROM roles r JOIN permissions p ON p.code = 'invitations.view'
                   WHERE r.code IN ('DG','SEC','SEC_RESP','SEC_AGENT','CONSULT')");
                q("INSERT IGNORE INTO system_settings (setting_key, setting_value, description) VALUES
                   ('msg_alert_spontaneous','1','SMS / WhatsApp au service sollicité quand un visiteur se présente à l''accueil (1 = oui)'),
                   ('msg_decision_link_minutes','120','Durée de validité (minutes) du lien « Accepter / Refuser » envoyé par SMS / WhatsApp (0 = pas de lien)'),
                   ('msg_country_code','237','Indicatif pays ajouté aux numéros saisis sans indicatif (237 = Cameroun)'),
                   ('invitation_max_days','30','Pré-enregistrement : durée maximale de validité d''une invitation (jours)')");
            },
        ],
    ];
}

/** @return array<string, string> identifiant => description des migrations non appliquées */
function migrations_pending(): array
{
    $p = [];
    foreach (migrations_list() as $id => [$label, $applied]) {
        if (!$applied()) {
            $p[$id] = $label;
        }
    }
    return $p;
}

/** Applique les migrations en attente ; retourne la liste des migrations appliquées. */
function migrations_apply(): array
{
    $done = [];
    foreach (migrations_list() as $id => [$label, $applied, $apply]) {
        if (!$applied()) {
            $apply(); // DDL : validation implicite, pas de transaction possible
            if (!$applied()) {
                throw new RuntimeException("La migration $id n'a pas pu être appliquée entièrement.");
            }
            audit('migration', 'Administration', 'migration', $id, null, ['description' => $label]);
            $done[$id] = $label;
        }
    }
    return $done;
}
