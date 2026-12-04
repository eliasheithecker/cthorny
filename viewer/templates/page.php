<?php
/**
 * @var array{window: string, sort: string, type: ?string, date: ?string} $query
 * @var string $state ok | no-data | not-found | error
 * @var ?Viewer\View\Timeline $timeline null bei not-found und error
 * @var ?Viewer\Model\WindowResult $result
 * @var ?Viewer\Model\Window $window
 * @var list<Viewer\View\ActorCard> $cards
 * @var array<string, int> $typeCounts
 * @var list<Viewer\Model\WindowSensor> $sensors
 * @var array<string, int> $groupsPerSensor Sensor-IP => Anzahl Scanner-Gruppen
 * @var array<string, Viewer\Model\WindowSensor> $sensorsByIp Sensor-IP => Sensor
 * @var ?string $error Fehler-ID; die Meldung steht im Server-Log
 */

use Viewer\Model\Window;
use Viewer\View\ActorCard;
use Viewer\View\Html;
use Viewer\View\Radar;
use Viewer\View\Timeline;
use Viewer\View\TimelineChart;

$e = Html::e(...);
$title = match ($state) {
    'not-found' => 'Page not found',
    'error' => 'Error',
    default => $query['date'] . ' · ' . Window::LABELS[$query['window']],
};
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $e($title) ?> · Scanner Quartett · cthorny</title>
    <script>
        // Farbmodus vor dem ersten Rendern setzen: gespeicherte Wahl (light/dark), sonst Betriebssystem
        try {
            const t = localStorage.getItem('cthorny-theme');
            if (t === 'light' || t === 'dark') document.documentElement.dataset.theme = t;
        } catch (e) {}
    </script>
    <link rel="icon" href="/assets/cthorny-icon.svg" type="image/svg+xml">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Roboto:ital,wght@0,300;0,400;0,700;1,400&family=Roboto+Mono:wght@400;700&display=fallback">
    <?php foreach (['tokens', 'base', 'site', 'timeline', 'cards', 'dialogs'] as $css): ?>
        <link rel="stylesheet" href="/css/<?= $css ?>.css">
    <?php endforeach ?>
</head>
<body>
<?php require __DIR__ . '/site_header.php' ?>

<div class="page container">
<header class="page-head">
    <?php if ($timeline !== null): ?>
        <?php $asOf = $query['date'] ?>
        <section class="timeline" aria-label="Timeline">
            <div class="timeline-head">
                <div class="timeline-field">
                    <span class="tile-label">Results as of</span>
                    <div class="as-of-nav">
                        <?php if ($timeline->prev): ?>
                            <a class="step" href="<?= $e(Html::url($query, ['date' => $timeline->prev])) ?>" title="Previous result (<?= $e($timeline->prev) ?>)">‹</a>
                        <?php else: ?>
                            <span class="step disabled">‹</span>
                        <?php endif ?>
                        <form method="get" action="/" class="date-form">
                            <?php foreach (['window', 'sort', 'type'] as $k): ?>
                                <?php if ($query[$k] !== null): ?><input type="hidden" name="<?= $k ?>" value="<?= $e($query[$k]) ?>"><?php endif ?>
                            <?php endforeach ?>
                            <input type="date" name="date" value="<?= $e($asOf) ?>"
                                   max="<?= $e($timeline->latest) ?>"
                                   onchange="this.form.submit()" aria-label="Date">
                            <noscript><button type="submit">Show</button></noscript>
                        </form>
                        <?php if ($timeline->next): ?>
                            <a class="step" href="<?= $e(Html::url($query, ['date' => $timeline->next])) ?>" title="Next result (<?= $e($timeline->next) ?>)">›</a>
                        <?php else: ?>
                            <span class="step disabled">›</span>
                        <?php endif ?>
                        <?php if ($asOf !== $timeline->latest): ?>
                            <a class="latest" href="<?= $e(Html::url($query, ['date' => null])) ?>">Latest</a>
                        <?php endif ?>
                    </div>
                </div>
                <div class="timeline-field">
                    <span class="tile-label">Window</span>
                    <div class="window-switch">
                        <?php foreach (['rolling' => ['last_7d', 'last_31d', 'last_365d'], 'all' => ['all']] as $group => $names): ?>
                            <div class="segmented <?= $group ?>" role="group"
                                 aria-label="<?= $group === 'rolling' ? 'Rolling window, counted back from the selected day' : 'Everything since the first result' ?>">
                                <?php foreach ($names as $name): ?>
                                    <a href="<?= $e(Html::url($query, ['window' => $name])) ?>"
                                       class="<?= $query['window'] === $name ? 'active' : '' ?>"><?= $e(Window::LABELS[$name]) ?></a>
                                <?php endforeach ?>
                            </div>
                        <?php endforeach ?>
                    </div>
                </div>
                <?php if ($window !== null): ?>
                <div class="timeline-field">
                    <span class="tile-label">Range</span>
                    <strong><?= $e($window->start->format('Y-m-d')) ?> – <?= $e($window->end->format('Y-m-d')) ?></strong>
                    <span class="sub"><?= $e($window->coverage->daysIncluded) ?> / <?= $e($window->coverage->daysExpected) ?> days with data</span>
                </div>
                <div class="timeline-field">
                    <span class="tile-label">Sensors</span>
                    <strong><?= $e($window->sensorIpCount()) ?></strong>
                    <span class="sub">generated <?= $e($result->generatedAt->format('Y-m-d H:i')) ?> UTC</span>
                </div>
                <?php endif ?>
            </div>

            <?php if (!$timeline->selectedVisible): ?>
                <p class="track-note">The selected day <?= $e($asOf) ?> is outside the last <?= $e(Timeline::DAYS) ?> days shown here.</p>
            <?php endif ?>
            <?php $max = TimelineChart::maxima($timeline->days, $timeline->series) ?>
            <div class="track">
                <?= TimelineChart::svg($timeline->days, $timeline->series) ?>
                <?php foreach ($timeline->days as $i => $day): ?>
                    <?php
                    $cls = 'day' . ($day['available'] ? '' : ' missing') . ($day['inWindow'] ? ' in-window' : '')
                        . ($day['selected'] ? ' selected' : '') . ($day['month'] ? ' month-start' : '')
                        . ($day['weekend'] ? ' weekend' : '') . ($day['yearStart'] ? ' year-start' : '');
                    $inner = '<span class="bar"></span><span class="num">' . $day['day'] . '</span>'
                        . ($day['month'] ? '<span class="month">' . $e($day['month']) . '</span>' : '');
                    ?>
                    <?php if ($day['available']): ?>
                        <a class="<?= $cls ?>" data-i="<?= $i ?>" href="<?= $e(Html::url($query, ['date' => $day['date']])) ?>" title="<?= $e(Timeline::title($day)) ?>"><?= $inner ?></a>
                    <?php else: ?>
                        <span class="<?= $cls ?>" data-i="<?= $i ?>" title="<?= $e(Timeline::title($day)) ?>"><?= $inner ?></span>
                    <?php endif ?>
                <?php endforeach ?>
            </div>
            <div class="chart-tip" role="tooltip" hidden></div>
            <script type="application/json" id="timeline-data"><?= json_encode($timeline->tooltipData(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR) ?></script>
            <ul class="legend track-legend">
                <li><span class="swatch conn-half"></span>Half-open connections</li>
                <li><span class="swatch conn-full"></span>Full connections <small>(stacked, peak <?= $e(Html::number($max['total'])) ?>/day)</small></li>
                <?php foreach ($timeline->series as $type): ?>
                    <li><span class="line-key <?= $e(ActorCard::classForType($type)) ?>"></span><?= $e($type) ?> groups</li>
                <?php endforeach ?>
                <li><small>Groups on their own scale, peak <?= $e(Html::number($max['groups'])) ?>/day</small></li>
                <li><span class="swatch sel"></span>Selected day</li>
                <?php if ($window === null): ?>
                <?php elseif ($query['window'] === 'all'): ?>
                    <li><span class="swatch win"></span>All time (since first result)</li>
                <?php else: ?>
                    <li><span class="swatch win"></span>In window (<?= $e(Window::LABELS[$query['window']]) ?> back from selected day)</li>
                <?php endif ?>
                <li><span class="swatch avail"></span>Result available</li>
                <li><span class="swatch none"></span>No result</li>
            </ul>
        </section>

        <?php if ($window !== null && !$window->coverage->isComplete()): ?>
            <p class="warning">
                <?= $e($window->coverage->daysMissing) ?> day(s) missing in this window
            </p>
        <?php endif ?>
    <?php endif ?>
</header>

<?php if ($state !== 'ok'): ?>
    <?php require __DIR__ . '/state.php' ?>
<?php else: ?>
    <nav class="controls">
        <div class="filters">
            <div class="group" aria-label="Type">
                <a href="<?= $e(Html::url($query, ['type' => null])) ?>"
                   class="pill <?= $query['type'] === null ? 'active' : '' ?>">All <small><?= $e(array_sum($typeCounts)) ?></small></a>
                <?php foreach ($typeCounts as $type => $count): ?>
                    <a href="<?= $e(Html::url($query, ['type' => $type])) ?>"
                       class="pill chip <?= $e(ActorCard::classForType((string) $type)) ?> <?= $query['type'] === (string) $type ? 'active' : '' ?>">
                        <?= $e($type) ?> <small><?= $e($count) ?></small></a>
                <?php endforeach ?>
            </div>
            <div class="group" aria-label="Sort">
                <span>Sort:</span>
                <?php foreach (ActorCard::SORTS as $key => $label): ?>
                    <a href="<?= $e(Html::url($query, ['sort' => $key])) ?>"
                       class="pill <?= $query['sort'] === $key ? 'active' : '' ?>"><?= $e($label) ?></a>
                <?php endforeach ?>
            </div>
        </div>

        <button type="button" class="action" popovertarget="sensors-modal">
            <svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true">
                <rect x="1.5" y="2.5" width="13" height="11" rx="1.5"/>
                <path d="M1.5 6.5h13M1.5 10h13M6 6.5v7"/>
            </svg>
            Sensor list <span class="count"><?= $e(count($sensors)) ?></span>
        </button>
    </nav>

    <?php if ($cards === []): ?>
        <p class="empty">No scanner groups observed in this window.</p>
    <?php endif ?>

    <main class="cards">
        <?php foreach ($cards as $card): ?>
            <?php $a = $card->actor ?>
            <article class="card <?= $e($card->typeClass()) ?>">
                <header class="card-head">
                    <div class="card-top">
                        <span class="card-type"><?= $e($card->type) ?></span>
                        <span class="trump" title="Sum of the four protocol scores (max. 4)">Σ <?= $e(number_format($card->totalScore, 2)) ?></span>
                    </div>
                    <div class="card-name"><?= $e($a->id) ?></div>
                    <div class="card-id"><?= $e($a->editorialSuffix ?? ($a->iscIds !== [] ? 'ISC: ' . implode(', ', $a->iscIds) : $a->idSource)) ?></div>
                </header>

                <div class="card-body">
                    <?= Radar::svg($a->protocols) ?>

                    <table class="stats">
                        <?php foreach ($card->stats as $label => $value): ?>
                            <tr>
                                <td><?= $e($label) ?></td>
                                <td><?= $e($value) ?></td>
                            </tr>
                        <?php endforeach ?>
                    </table>

                    <button type="button" class="more" popovertarget="<?= $e($card->domId()) ?>">
                        More
                        <svg class="more-arrow" viewBox="0 0 24 24" aria-hidden="true">
                            <path class="shaft" d="M5 12h13"/>
                            <path class="head" d="M13 6l6 6-6 6"/>
                        </svg>
                    </button>
                </div>
            </article>
            <?php require __DIR__ . '/actor_detail.php' ?>
        <?php endforeach ?>
    </main>

    <div id="sensors-modal" class="modal" popover>
        <div class="modal-head">
            <div>
                <h2>Sensors</h2>
                <p class="meta">
                    <?= $e($window->start->format('Y-m-d')) ?> – <?= $e($window->end->format('Y-m-d')) ?>
                    · <?= $e(count($sensors)) ?> sensors
                    · <?= $e(Html::number(array_sum(array_map(fn ($s) => $s->connectionsTotal, $sensors)))) ?> connections
                </p>
            </div>
            <button type="button" class="close" popovertarget="sensors-modal" popovertargetaction="hide" aria-label="Close">×</button>
        </div>
        <div class="modal-body">
            <table class="sensors">
                <thead>
                <tr>
                    <th>Hostname</th>
                    <th>Region</th>
                    <th title="thorny release of the latest lifecycle">Version</th>
                    <th>IPv4</th>
                    <th>Status</th>
                    <th title="Start of the latest lifecycle">Last start (UTC)</th>
                    <th class="num" title="Lifecycles that ended in this window">Lifecycles ended</th>
                    <th class="num">Connections</th>
                    <th class="num">Full</th>
                    <th class="num">Half-open</th>
                    <th class="num" title="Scanner groups that contacted this sensor IP">Groups</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($sensors as $s): ?>
                    <tr class="<?= $s->connectionsTotal === 0 ? 'muted' : '' ?>">
                        <td><?= $e($s->hostname) ?></td>
                        <td><?= $e($s->region) ?></td>
                        <td class="mono"><?= $e($s->version ?? '–') ?></td>
                        <td class="mono"><?= $e($s->ipv4) ?></td>
                        <td><?= $s->running
                                ? '<span class="tag">running</span>'
                                : '<span class="tag warn">ended ' . $e($s->lastEnd?->format('Y-m-d H:i')) . '</span>' ?></td>
                        <td><?= $e($s->lastStart->format('Y-m-d H:i')) ?></td>
                        <td class="num"><?= $e($s->lifecyclesCompleted) ?></td>
                        <td class="num"><?= $e(Html::number($s->connectionsTotal)) ?></td>
                        <td class="num"><?= $e(Html::number($s->connectionsFull)) ?></td>
                        <td class="num"><?= $e(Html::number($s->connectionsHalfOpen)) ?></td>
                        <td class="num"><?= $e($groupsPerSensor[$s->ipv4] ?? 0) ?></td>
                    </tr>
                <?php endforeach ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif ?>
</div>

<?php require __DIR__ . '/site_footer.php' ?>

<script src="/js/viewer.js" defer></script>
</body>
</html>
