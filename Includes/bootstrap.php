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
