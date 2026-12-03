<?php
/**
 * Seitenfuß wie in den Docs (docs/overrides/partials/copyright.html):
 * großes Logo, Projekt-Links und Danksagung.
 *
 * @var Closure $e
 */

use Viewer\Config;
use Viewer\View\Icon;
?>
<footer class="site-footer">
    <div class="container">
        <div class="footer-main">
            <a class="footer-logo" href="<?= $e(Config::DOCS_URL) ?>">
                <img class="only-light" src="/assets/cthorny-logo-light.svg" alt="cthorny">
                <img class="only-dark" src="/assets/cthorny-logo-dark.svg" alt="cthorny">
            </a>
            <div class="footer-columns">
                <div class="footer-column">
                    <div class="footer-title">Project</div>
                    <ul>
                        <li><a href="<?= $e(Config::DOCS_URL) ?>">Documentation</a></li>
                        <li><a href="<?= $e(Config::REPO_URL) ?>">Source code on GitHub</a></li>
                        <li><a href="<?= $e(Config::REPO_URL) ?>/releases">Releases</a></li>
                        <li><a href="<?= $e(Config::REPO_URL) ?>/blob/main/LICENSE">MIT License</a></li>
                    </ul>
                </div>
                <div class="footer-column">
                    <div class="footer-title">Acknowledgements</div>
                    <p>Created as a student research internship (<em>Forschungspraktikum</em>) in cooperation with the University of Münster.</p>
                    <ul>
                        <li><a href="https://github.com/juriroemer/thorny">thorny</a> by Juri Hoesselbarth: the original honeypot</li>
                        <li><a href="https://github.com/CAIDA/cloudtelescope-public">CAIDA cloud telescope</a>: basis of the deploy scripts</li>
                    </ul>
                </div>
            </div>
        </div>
        <div class="footer-meta">
            <span>Scanner Quartett · part of <a href="<?= $e(Config::DOCS_URL) ?>">cthorny</a></span>
            <a class="footer-social" href="<?= $e(Config::REPO_URL) ?>" title="cthorny on GitHub"><?= Icon::svg(Icon::GITHUB) ?></a>
        </div>
    </div>
</footer>
