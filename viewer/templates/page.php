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

use Viewer\View\ActorCard;
use Viewer\View\Html;
use Viewer\View\Radar;
use Viewer\View\Timeline;
use Viewer\View\TimelineChart;

$e = Html::e(...);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Scanner Quartett · cthorny</title>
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
                                       class="<?= $query['window'] === $name ? 'active' : '' ?>"><?= $e(WINDOW_LABELS[$name]) ?></a>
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
                    <li><span class="swatch win"></span>In window (<?= $e(WINDOW_LABELS[$query['window']]) ?> back from selected day)</li>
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

<script>
    // Farbmodus-Schalter wie in den Docs: System → Hell → Dunkel → System
    (() => {
        const button = document.querySelector('.theme-toggle');
        const root = document.documentElement;
        const next = { auto: 'light', light: 'dark', dark: 'auto' };
        const label = { auto: 'Switch to light mode', light: 'Switch to dark mode', dark: 'Switch to system preference' };
        const show = (mode) => {
            button.dataset.mode = mode;
            button.title = label[mode];
        };
        show(root.dataset.theme ?? 'auto');
        button.addEventListener('click', () => {
            const mode = next[button.dataset.mode];
            if (mode === 'auto') delete root.dataset.theme; else root.dataset.theme = mode;
            try {
                if (mode === 'auto') localStorage.removeItem('cthorny-theme'); else localStorage.setItem('cthorny-theme', mode);
            } catch (e) {}
            show(mode);
        });
    })();

    // Nur auf Touch-Geräten (ohne Hover): Tippen irgendwo auf eine Karte öffnet ihr
    // Detail-Modal wie der "More"-Knopf. Nicht bei Knöpfen/Links und nicht bei markiertem Text.
    const touchOnly = matchMedia('(hover: none)');
    document.addEventListener('click', (ev) => {
        const card = ev.target.closest('.card');
        if (!touchOnly.matches || !card || ev.target.closest('button, a') || getSelection().toString() !== '') return;
        card.querySelector('.more')?.click();
    });

    // Zeitstrahl horizontal so scrollen, dass der gewählte Tag mittig steht; liegt er außerhalb, ans Ende (heute).
    // Die Track ist position: relative, offsetLeft der Tage zählt also ab ihrem Anfang.
    (() => {
        const track = document.querySelector('.track');
        if (!track || track.scrollWidth <= track.clientWidth) return;
        const sel = track.querySelector('.selected');
        track.scrollLeft = sel ? sel.offsetLeft - track.clientWidth / 2 : track.scrollWidth;
    })();

    // Tooltip im Zeitstrahl (wie in Grafana): Tag und genaue Werte beim Überfahren oder Fokussieren eines Tages
    (() => {
        const track = document.querySelector('.track');
        const tip = document.querySelector('.chart-tip');
        const source = document.getElementById('timeline-data');
        if (!track || !tip || !source) return;
        const data = JSON.parse(source.textContent);
        // Direkt unter <body>: .timeline hat backdrop-filter und wäre sonst der Bezugsrahmen für position: fixed,
        // der Tooltip säße dann um den Abstand der Timeline zum Fensterrand verschoben
        document.body.appendChild(tip);
        // Ersetzt die title-Tooltips des Browsers, sonst erscheinen beide
        for (const el of track.querySelectorAll('.day[title]')) el.removeAttribute('title');

        const num = new Intl.NumberFormat('en-US');
        const weekday = new Intl.DateTimeFormat('en-US', { weekday: 'short', timeZone: 'UTC' });
        const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
        const row = (key, label, value, cls = '') =>
            `<tr class="${cls}"><td>${key}${esc(label)}</td><td>${num.format(value)}</td></tr>`;

        const render = (i) => {
            const d = data.days[i];
            const head = `<div class="tip-date">${esc(d.date)} <span>${weekday.format(new Date(d.date + 'T00:00:00Z'))}</span></div>`;
            if (!d.values) return head + '<p class="tip-empty">No data</p>';
            const [total, halfOpen, groups] = d.values;
            const groupRows = data.types.map((t, k) => row(
                `<span class="line-key ${esc(t.cls)}"></span>`, t.name, groups[k],
                (groups[k] === 0 ? 'zero' : '') + (t.name === data.filter ? ' active' : ''),
            )).join('');
            return head
                + '<table><tbody>'
                + row('', 'Connections', total, 'sum')
                + row('<span class="swatch conn-full"></span>', 'Full', total - halfOpen)
                + row('<span class="swatch conn-half"></span>', 'Half-open', halfOpen)
                + row('', 'Scanner groups', groups.reduce((a, b) => a + b, 0), 'sum')
                + groupRows
                + '</tbody></table>';
        };

        // neben dem Zeiger, am Fensterrand auf die andere Seite
        const place = (x, y) => {
            tip.hidden = false;
            const r = tip.getBoundingClientRect();
            let left = x + 14, top = y + 14;
            if (left + r.width > innerWidth - 8) left = x - 14 - r.width;
            if (top + r.height > innerHeight - 8) top = y - 14 - r.height;
            tip.style.left = Math.max(8, left) + 'px';
            tip.style.top = Math.max(8, top) + 'px';
        };
        let current = -1;
        const show = (day) => {
            const i = Number(day.dataset.i);
            if (i !== current) {
                tip.innerHTML = render(i);
                current = i;
            }
        };
        const hide = () => {
            tip.hidden = true;
            current = -1;
        };

        track.addEventListener('mousemove', (ev) => {
            const day = ev.target.closest('.day');
            if (!day) return hide();
            show(day);
            place(ev.clientX, ev.clientY);
        });
        track.addEventListener('mouseleave', hide);
        track.addEventListener('scroll', hide);
        track.addEventListener('focusin', (ev) => {
            const day = ev.target.closest('.day');
            if (!day) return;
            show(day);
            const r = day.getBoundingClientRect();
            place(r.right, r.top);
        });
        track.addEventListener('focusout', hide);
    })();

    // IP-Tabelle im Detail-Modal nach Text filtern
    document.addEventListener('input', (ev) => {
        const input = ev.target.closest('.ip-filter input');
        const table = input && document.getElementById(input.dataset.table);
        if (!table) return;
        const q = input.value.trim().toLowerCase();
        let shown = 0;
        for (const row of table.tBodies[0].rows) {
            row.hidden = q !== '' && !row.textContent.toLowerCase().includes(q);
            shown += row.hidden ? 0 : 1;
        }
        input.nextElementSibling.textContent = q === '' ? '' : `${shown} / ${table.tBodies[0].rows.length}`;
    });
</script>
</body>
</html>
