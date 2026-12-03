<?php
/**
 * Grafik statt der Karten: keine Daten für Tag/Fenster, Seite nicht gefunden (404) oder interner Fehler.
 * Die Grafiken liegen in assets/ im Repo-Root (je eine helle und eine dunkle Fassung, Text in der Grafik).
 *
 * @var Closure $e
 * @var string $state no-data | not-found | error
 * @var array{window: string, sort: string, type: ?string, date: ?string} $query
 * @var ?string $error Fehler-ID
 */

use Viewer\Model\Window;
use Viewer\View\Html;

[$file, $alt] = match ($state) {
    'no-data' => ['cthorny-no-data-text', 'Nothing on the radar… yet. Just tumbleweeds out here for now. Data appears once our sensor spots something.'],
    'not-found' => ['cthorny-404-text', '404 – Page off the radar.'],
    default => ['cthorny-error-text', 'Oops, our radar got tangled up. Something went seriously sideways on our end. Give it a moment and try again.'],
};
?>
<main class="state state-<?= $e($state) ?>">
    <img class="only-light" src="/assets/<?= $file ?>.svg" alt="<?= $e($alt) ?>" width="400" height="300">
    <img class="only-dark" src="/assets/<?= $file ?>-dark.svg" alt="<?= $e($alt) ?>" width="400" height="300">

    <?php if ($state === 'no-data'): ?>
        <p class="state-detail">
            No results for <strong><?= $e($query['date']) ?></strong> in the <strong><?= $e(strtolower(Window::LABELS[$query['window']])) ?></strong> window.
            Pick another day in the timeline or <a href="<?= $e(Html::url($query, ['date' => null])) ?>">show the latest results</a>.
        </p>
    <?php elseif ($state === 'not-found'): ?>
        <p class="state-detail">
            Addresses look like <code>/2026-11-30/last_31d</code> (day, then one of <code>last_7d</code>, <code>last_31d</code>, <code>last_365d</code>, <code>all</code>).
            <a href="/">Show the latest results</a>.
        </p>
    <?php else: ?>
        <p class="state-detail">Error ID: <code><?= $e($error) ?></code> · <a href="/">Try the latest results</a></p>
    <?php endif ?>
</main>
