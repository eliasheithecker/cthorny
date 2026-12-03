<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Viewer\Config;
use Viewer\Model\Window;
use Viewer\View\ActorCard;
use Viewer\View\Html;
use Viewer\View\Timeline;

/*
 * URL: /<tag>/<fenster>?sort=…&type=…, z. B. /2026-11-30/last_31d
 *   /                    -> Weiterleitung auf den jüngsten Tag (Fenster aus ?window=, sonst all)
 *   /<tag>               -> Weiterleitung auf /<tag>/all
 *   /?date=…&window=…    -> Weiterleitung auf /<tag>/<fenster> (Datumsfeld)
 *   falsches Format      -> 404-Seite
 *
 * $state: ok | no-data (gültige URL, aber keine Ergebnisse) | not-found (404) | error (interner Fehler)
 */

// Fenster ohne Angabe
const DEFAULT_WINDOW = 'all';

const WINDOW_LABELS = [
    'last_7d' => '7 days',
    'last_31d' => '31 days',
    'last_365d' => '365 days',
    'all' => 'All time',
];

$query = [
    'date' => null,
    'window' => DEFAULT_WINDOW,
    'sort' => array_key_exists($_GET['sort'] ?? '', ActorCard::SORTS) ? $_GET['sort'] : 'score',
    'type' => is_string($_GET['type'] ?? null) ? $_GET['type'] : null,
];

$state = 'ok';
$result = $window = $timeline = $error = null;
$cards = $typeCounts = $sensors = $groupsPerSensor = $sensorsByIp = [];

/** Leitet auf die kanonische URL um und beendet die Anfrage. */
function redirect(array $query): never
{
    header('Location: ' . Html::url($query, []), true, 302);
    exit;
}

function isValidDate(string $date): bool
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $d !== false && $d->format('Y-m-d') === $date;
}

function isValidWindow(string $window): bool
{
    return in_array($window, Window::NAMES, true);
}

$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$segments = array_values(array_filter(explode('/', $path), fn (string $s) => $s !== ''));
if (($segments[0] ?? null) === 'index.php') {
    array_shift($segments);
}

if ($segments === []) {
    // Startseite oder Datumsfeld: Tag und Fenster aus der Query, ohne Tag der jüngste
    $date = is_string($_GET['date'] ?? null) && $_GET['date'] !== '' ? $_GET['date'] : null;
    $windowName = is_string($_GET['window'] ?? null) && $_GET['window'] !== '' ? $_GET['window'] : DEFAULT_WINDOW;
    if (($date !== null && !isValidDate($date)) || !isValidWindow($windowName)) {
        $state = 'not-found';
    } else {
        $query['date'] = $date;
        $query['window'] = $windowName;
        if ($date !== null) {
            redirect($query); // Datumsfeld -> /<tag>/<fenster>
        }
    }
} elseif (count($segments) <= 2 && isValidDate($segments[0]) && isValidWindow($segments[1] ?? DEFAULT_WINDOW)) {
    $query['date'] = $segments[0];
    $query['window'] = $segments[1] ?? DEFAULT_WINDOW;
    if (count($segments) === 1) {
        redirect($query);
    }
} else {
    $state = 'not-found';
}

try {
    if ($state === 'not-found') {
        http_response_code(404);
    } else {
        $source = Config::source();
        $latest = $source->latestDate();
        if ($query['date'] === null) {
            $query['date'] = $latest;
            redirect($query);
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
