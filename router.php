<?php
/**
 * Routeur pour le serveur PHP intégré (développement / tests uniquement) :
 *   php -S 127.0.0.1:8080 router.php
 * Reproduit les protections du fichier .htaccess (Apache) : seuls index.php et Assets/ sont servis.
 */
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
if ($path === '/' || $path === '/index.php') {
    require __DIR__ . '/index.php';
    return true;
}
if ($path === '/favicon.ico') {
    return false;
}
if (str_starts_with($path, '/Assets/') && !str_contains($path, '..') && is_file(__DIR__ . $path)) {
    return false; // fichier statique
}
http_response_code(preg_match('#^/(Uploads|storage|Config|Database|Includes|Auth|Modules|vendor|tests|docs)(/|$)|/\.|\.(php|sql|md|json|lock|log|env|gz|zip)$#i', $path) ? 403 : 404);
echo 'Accès refusé.';
return true;
