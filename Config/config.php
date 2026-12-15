<?php
declare(strict_types=1);

require_once __DIR__ . '/environment.php';

return [
    'app_name'        => 'NEO VISITEURS',
    'app_tagline'     => 'Identifier – Autoriser – Contrôler – Tracer',
    'version'         => '1.0.0',
    'env'             => env('APP_ENV', 'production'),
    'debug'           => env('APP_DEBUG', '0') === '1',
    'url'             => rtrim((string) env('APP_URL', ''), '/'),
    'timezone'        => env('APP_TIMEZONE', 'Africa/Douala'),
    'force_https'     => env('APP_FORCE_HTTPS', '0') === '1',
    'internal_networks' => array_filter(array_map('trim', explode(',', (string) env('INTERNAL_NETWORKS', '127.0.0.1/32,::1/128,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16')))),
    'upload_dir'      => dirname(__DIR__) . '/Uploads',
    'storage_dir'     => dirname(__DIR__) . '/storage',
    'max_upload_size' => 5 * 1024 * 1024,
    'max_photo_size'  => 2 * 1024 * 1024,
    'db' => [
        'host' => env('DB_HOST', '127.0.0.1'),
        'port' => (int) env('DB_PORT', '3306'),
        'name' => env('DB_NAME', 'neo_visiteurs'),
        'user' => env('DB_USER', 'root'),
        'pass' => env('DB_PASS', ''),
    ],
    'mysql_bin_dir'   => (string) env('MYSQL_BIN_DIR', ''),
];
