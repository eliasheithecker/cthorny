<?php

/**
 * Router für den eingebauten PHP-Server (php -S … -t public router.php).
 *
 * Die Startseite und vorhandene Dateien in public/ (CSS, Logos) liefert der Server wie gewohnt
 * aus. Jeder andere Pfad wird auf "/" umgeleitet; ohne Router würde der Server dort index.php
 * ausliefern, und die relativen Links auf css/ und assets/ liefen ins Leere.
 */

declare(strict_types=1);

$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');

if ($path === '/' || $path === '/index.php' || is_file($_SERVER['DOCUMENT_ROOT'] . $path)) {
    return false; // normal ausliefern
}

header('Location: /', true, 302);
return true;
