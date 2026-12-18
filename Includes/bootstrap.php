<?php
declare(strict_types=1);

/**
 * Initialisation commune (application web, CLI, tests).
 */
define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/Config/environment.php';
require_once APP_ROOT . '/Config/constants.php';
require_once APP_ROOT . '/Includes/functions.php';
require_once APP_ROOT . '/Config/database.php';
require_once APP_ROOT . '/Auth/session.php';
require_once APP_ROOT . '/Auth/permissions.php';
require_once APP_ROOT . '/Auth/totp.php';
require_once APP_ROOT . '/Includes/ui.php';
foreach (glob(APP_ROOT . '/Includes/Services/*.php') as $service) {
    require_once $service;
}

date_default_timezone_set(config('timezone'));
mb_internal_encoding('UTF-8');

error_reporting(E_ALL);
ini_set('display_errors', config('debug') ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', config('storage_dir') . '/logs/php-errors.log');

// Répertoires de travail (absents d'une copie Git neuve : ils ne sont pas versionnés)
foreach ([config('storage_dir') . '/logs', config('storage_dir') . '/backups', config('upload_dir')] as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
}

// Erreurs fatales PHP (mémoire, délai, extension manquante…) : journalisées avec une référence
if (PHP_SAPI !== 'cli') {
    register_shutdown_function(function (): void {
        $err = error_get_last();
        if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            report_fatal($err);
        }
    });
}
