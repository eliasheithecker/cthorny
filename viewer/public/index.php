<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Viewer\Config;
use Viewer\Http\Route;
use Viewer\View\ActorCard;
use Viewer\View\Html;
use Viewer\View\Timeline;

/*
 * Einzige Seite: /<tag>/<fenster>?sort=…&type=… (Adressen siehe Viewer\Http\Route).
 * $state: ok | no-data (gültige Adresse, aber keine Ergebnisse) | not-found (404) | error (interner Fehler)
 */

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');

$route = Route::parse(rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'), $_GET);

$query = [
    'date' => $route->date,
    'window' => $route->window,
    'sort' => array_key_exists($_GET['sort'] ?? '', ActorCard::SORTS) ? $_GET['sort'] : ActorCard::DEFAULT_SORT,
    'type' => is_string($_GET['type'] ?? null) && $_GET['type'] !== '' ? $_GET['type'] : null,
];

/** Leitet auf die kanonische Adresse um und beendet die Anfrage. */
$redirect = function (array $query): never {
    header('Location: ' . Html::url($query, []), true, 302);
    exit;
};

if ($route->kind === Route::REDIRECT) {
    $redirect($query);
}

$state = 'ok';
$result = $window = $timeline = $error = null;
$cards = $typeCounts = $sensors = $groupsPerSensor = $sensorsByIp = [];

try {
    if ($route->kind === Route::NOT_FOUND) {
        $state = 'not-found';
        http_response_code(404);
    } else {
        $source = Config::source();
        $latest = $source->latestDate();
        if ($route->kind === Route::LATEST) {
            $redirect(['date' => $latest] + $query);
        }
        $meta = $source->metadata($latest);

        // Gewählter Tag und gewähltes Fenster, nur bei Bedarf aus dem Bucket (gecacht)
        $result = $source->window($query['date'], $query['window']);
        if ($result === null) {
            $state = 'no-data';
            $query['type'] = null;
        } else {
            $window = $result->window;

            $allCards = array_map(fn ($a) => ActorCard::fromActor($a, $window), $window->actors);
            $typeCounts = array_count_values(array_map(fn (ActorCard $c) => $c->type, $allCards));
            ksort($typeCounts);
            if (!isset($typeCounts[$query['type'] ?? ''])) {
                $query['type'] = null;
            }

            $cards = array_values(array_filter($allCards, fn (ActorCard $c) => $query['type'] === null || $c->type === $query['type']));
            $cards = ActorCard::sort($cards, $query['sort']);

            // Sensoren für das Modal: meiste Verbindungen zuerst
            $sensors = $window->sensors;
            usort($sensors, fn ($x, $y) => [$y->connectionsTotal, $x->ipv4] <=> [$x->connectionsTotal, $y->ipv4]);
            // Sensor-IP => Sensor, um sensors_hit in den Details mit Hostname und Region anzuzeigen
            foreach ($window->sensors as $s) {
                $sensorsByIp[$s->ipv4] = $s;
            }
            // Anzahl der Scanner-Gruppen je Sensor-IP (alle Typen, unabhängig vom Filter)
            foreach ($window->actors as $actor) {
                foreach (array_unique($actor->traffic->sensorsHit) as $ip) {
                    $groupsPerSensor[$ip] = ($groupsPerSensor[$ip] ?? 0) + 1;
                }
            }
        }

        // Zeitstrahl: immer die letzten 365 Tage bis heute aus metadata.json des jüngsten Tages,
        // Gruppen-Linien mit demselben Typfilter wie die Karten
        $today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
        $timeline = Timeline::build($meta, $query['date'], $window, $query['type'], $today);
    }
} catch (Throwable $e) {
    // Öffentlich nur eine Fehler-ID; Meldung samt Ursachen (Bucket, AWS-Fehler, Request-ID) nur ins Server-Log
    http_response_code(500);
    $state = 'error';
    $result = $window = $timeline = null;
    $error = bin2hex(random_bytes(4));
    $log = "[viewer] error $error: " . get_class($e) . ': ' . $e->getMessage();
    for ($cause = $e->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
        $log .= ' | caused by ' . get_class($cause) . ': ' . $cause->getMessage();
    }
    error_log($log);
}

require __DIR__ . '/../templates/page.php';
