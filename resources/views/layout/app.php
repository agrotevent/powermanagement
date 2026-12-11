<?php
/** @var string $content */
use App\Support\Symbole;
use App\Support\View;

$title    = $title ?? ($appName ?? 'PowerManagement');
$subtitle = $subtitle ?? '';
$user     = $currentUser ?? null;
$initials = $user ? strtoupper(substr((string) ($user['full_name'] ?: $user['username']), 0, 2)) : '–';
?><!DOCTYPE html>
<html lang="de">
<head>
<meta charset="utf-8">
<title><?= View::e($title) ?> · <?= View::e($appName ?? 'PowerManagement') ?></title>
<?= View::partial('partials/webapp-kopf') ?>
<link rel="stylesheet" href="<?= View::asset('/assets/css/app.css') ?>">
<link rel="stylesheet" href="<?= View::asset('/assets/css/strom.css') ?>">
<?php foreach (($stylesheets ?? []) as $css): ?>
<link rel="stylesheet" href="<?= View::asset($css) ?>">
<?php endforeach; ?>
<?php /* Der Menüzustand muss vor dem ersten Zeichnen stehen, sonst springt die Seite. */ ?>
<script nonce="<?= \App\Support\View::e(\App\Support\View::nonce()) ?>">
try {
    if (localStorage.getItem('menue') === 'schmal') {
        document.documentElement.classList.add('menue-schmal');
    }
} catch (e) { /* privater Modus: dann eben breit */ }
</script>
</head>
<body>
<?php
/*
 * Das Menü am Telefon und Tablet (unter 1000 px) öffnet ein Kästchen, kein
 * Skript – es geht auch, wenn app.js nicht ankommt. Es steht vor .layout,
 * damit app.css über „:checked ~ .layout“ die Leiste hereinschiebt, und ist
 * nur fürs Auge versteckt: per Tastatur erreichbar (Leertaste), Vorleser
 * sagen „Navigation anzeigen“ und ob es an ist. Geklickt wird auf die beiden
 * <label>: den Knopf in der Kopfleiste und die Fläche neben dem offenen Menü.
 * autocomplete="off": Der Browser stellt den Haken beim Zurückgehen sonst
 * wieder her, und das Menü stünde ungefragt offen.
 */
?>
<input type="checkbox" class="nav-offen" id="nav-offen" autocomplete="off" aria-label="Navigation anzeigen">
<div class="layout">
    <label class="nav-backdrop" id="nav-backdrop" for="nav-offen"></label>
    <?= View::partial('partials/nav', ['activePath' => $_SERVER['REQUEST_URI'] ?? '/']) ?>
    <?php
    /*
     * Welche Gruppen der Seitenleiste (<details>) offen stehen – hier statt in
     * app.js, damit nichts springt und es auch gilt, wenn app.js nicht ankommt.
     * Schmal gestellt (nur ab 1000 px, siehe app.css) gibt es keine
     * Überschriften: dann sind alle offen, und gemerkt wird das nicht. Breit
     * die gemerkten (localStorage „menue-gruppen“, app.js merkt sie) und immer
     * die der Seite. app.js ruft gruppen() beim Umschalten noch einmal auf.
     */
    ?>
    <script nonce="<?= \App\Support\View::e(\App\Support\View::nonce()) ?>">
    (function () {
        var html = document.documentElement;
        var eng = window.matchMedia ? window.matchMedia('(max-width: 1000px)') : null;
        var schmal = function () { return html.classList.contains('menue-schmal') && !(eng && eng.matches); };
        var gruppen = function () {
            var alle = schmal();
            var offen = null;
            if (!alle) {
                try { offen = JSON.parse(localStorage.getItem('menue-gruppen') || 'null'); } catch (e) { /* privater Modus */ }
            }
            document.querySelectorAll('details[data-nav-gruppe]').forEach(function (gruppe) {
                var auf = alle || gruppe.querySelector('[data-nav-aktiv]') !== null
                    || (Array.isArray(offen) && offen.indexOf(gruppe.dataset.navGruppe) !== -1);
                if (gruppe.open !== auf) { gruppe.open = auf; }
            });
        };
        window.PMMenue = { schmal: schmal, gruppen: gruppen };
        // Über die 1000 px hinweg (Tablet gedreht) wechselt schmal ↔ breit.
        var gewechselt = function () { if (html.classList.contains('menue-schmal')) { gruppen(); } };
        if (eng && eng.addEventListener) { eng.addEventListener('change', gewechselt); } else if (eng && eng.addListener) { eng.addListener(gewechselt); }
        gruppen();
    })();
    </script>
    <div class="main">
        <header class="topbar">
            <label class="nav-toggle" id="nav-toggle" for="nav-offen">
                <span></span>
            </label>
            <?php /* Das Logo in der Kopfleiste nur, solange die Seitenleiste zu ist (app.css, unter 1000 px). */ ?>
            <a class="topbar-logo" href="<?= View::e(\App\Auth\Auth::landingPath()) ?>">
                <img class="logo-hell" src="<?= View::asset('/assets/img/setnetz-logo.svg') ?>" alt="Setnetz" width="70" height="28">
                <img class="logo-dunkel" src="<?= View::asset('/assets/img/setnetz-logo-inverse.svg') ?>" alt="Setnetz" width="70" height="28" loading="lazy">
            </a>
            <div>
                <h1 class="page-title"><?= View::e($title) ?></h1>
                <?php if ($subtitle !== ''): ?><div class="page-sub"><?= View::e($subtitle) ?></div><?php endif; ?>
            </div>
            <div class="spacer"></div>
            <?php if (!empty($demoMode)): ?><span class="demo-flag">DEMO-MODUS</span><?php endif; ?>
            <?php $auswahl = count(\App\Services\MesspunktService::auswertung()); ?>
            <?php if ($auswahl > 0 && View::can('statistik.view')): ?>
                <a class="auswertung-zeichen" href="/statistik" title="Messgeräte in der Auswertung">
                    <?= Symbole::svg('statistik') ?> <span data-auswertung-zahl><?= $auswahl ?></span>
                    <span class="sr-only">Messgeräte in der Auswertung</span>
                </a>
            <?php endif; ?>
            <?php $updateHinweis = empty($demoMode) && View::can('system.update') ? \App\Services\UpdateService::navHinweis() : null; ?>
            <?php if ($updateHinweis !== null): ?>
                <a class="update-zeichen <?= View::e($updateHinweis['stufe']) ?>" href="/system/update" title="<?= View::e($updateHinweis['text']) ?>">
                    <?= Symbole::svg('neu') ?> <span class="zahl"><?= isset($updateHinweis['zahl']) ? (int) $updateHinweis['zahl'] : '!' ?></span>
                    <span class="sr-only"><?= View::e($updateHinweis['text']) ?></span>
                </a>
            <?php endif; ?>
            <div class="userbox">
                <div class="avatar"><?= View::e($initials) ?></div>
                <div class="userbox-name">
                    <div><?= View::e($user !== null ? (string) ($user['full_name'] ?: $user['username']) : '') ?></div>
                    <div class="small muted"><a href="/profil">Profil</a></div>
                </div>
                <form method="post" action="/logout" style="margin:0">
                    <?= \App\Support\Csrf::field() ?>
                    <button class="btn btn-sm btn-ghost" type="submit" title="Abmelden" aria-label="Abmelden"><?= Symbole::svg('abmelden') ?><span class="abmelden-wort">Abmelden</span></button>
                </form>
            </div>
        </header>
        <main class="content">
            <?php if ($user !== null && \App\Auth\Auth::anmeldeweg() === 'notzugang'): ?>
                <div class="notzugang" role="alert"><strong>Angemeldet über den Notzugang</strong> – nur für den Notfall.
                    Diese Anmeldung steht im Audit und im Fehlerprotokoll; im Alltag über SSO anmelden.</div>
            <?php endif; ?>
            <?= View::partial('partials/flash', ['flashes' => $flashes ?? []]) ?>
            <?= $content ?>
        </main>
    </div>
</div>
<script nonce="<?= \App\Support\View::e(\App\Support\View::nonce()) ?>">window.PM_TOKEN = <?= json_encode(\App\Support\Csrf::token()) ?>;</script>
<script src="<?= View::asset('/assets/js/app.js') ?>"></script>
<?php foreach (($scripts ?? []) as $js): ?>
<script src="<?= View::asset($js) ?>"<?= str_ends_with($js, '.mjs') || str_contains($js, '/module/') ? ' type="module"' : '' ?>></script>
<?php endforeach; ?>
</body>
</html>
