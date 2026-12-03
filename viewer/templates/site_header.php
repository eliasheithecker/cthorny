<?php
/**
 * Seitenkopf wie in den Docs: dunkle Leiste mit Logo, Links zu Docs und GitHub
 * und dem Farbmodus-Schalter (System → Hell → Dunkel, siehe Skript in page.php).
 *
 * @var Closure $e
 */

use Viewer\Config;
use Viewer\View\Icon;
?>
<header class="site-header">
    <div class="container site-header-inner">
        <a class="brand" href="/" title="Scanner Quartett – latest results">
            <img src="/assets/cthorny-icon-no-background.svg" alt="" width="40" height="40">
            <span class="brand-name">cthorny</span>
            <span class="brand-app">Scanner Quartett</span>
        </a>
        <nav class="site-nav" aria-label="Site">
            <a href="<?= $e(Config::DOCS_URL) ?>">
                <?= Icon::svg(Icon::DOCS) ?>
                <span>Docs</span>
            </a>
            <a href="<?= $e(Config::REPO_URL) ?>" title="cthorny on GitHub">
                <?= Icon::svg(Icon::GITHUB) ?>
                <span>GitHub</span>
            </a>
            <button type="button" class="theme-toggle" aria-label="Switch colour scheme">
                <?= Icon::svg(Icon::THEME_AUTO, 'icon-auto') ?>
                <?= Icon::svg(Icon::THEME_LIGHT, 'icon-light') ?>
                <?= Icon::svg(Icon::THEME_DARK, 'icon-dark') ?>
            </button>
        </nav>
    </div>
</header>
