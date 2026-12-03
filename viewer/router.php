<?php

/**
 * Router für den eingebauten PHP-Server (php -S … -t public router.php).
 *
 * Vorhandene Dateien in public/ (CSS, Logos, Grafiken) liefert der Server wie gewohnt aus.
 * Jeder andere Pfad geht an index.php, das ihn als /<tag>/<fenster> auswertet
 * (bei falschem Format eine 404-Seite).
 */

declare(strict_types=1);

$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');

if ($path !== '/' && is_file($_SERVER['DOCUMENT_ROOT'] . $path)) {
    return false; // normal ausliefern
}

require $_SERVER['DOCUMENT_ROOT'] . '/index.php';
return true;
