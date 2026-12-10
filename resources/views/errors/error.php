<?php
/*
 * Fehlerseite des Personals (und ohne Anmeldung): ein ganzes Dokument ohne
 * Layout – ohne Navigation, Profil und Abmelden (Response::fehlerSeite).
 * Im Stil der Anmeldung (Setnetz-CI wie Rentalmanagement); sie lädt nur
 * app.css, also nichts aus strom.css voraussetzen. Kein Skript.
 */
use App\Support\View;
?>
<!DOCTYPE html>
<html lang="de"><head><meta charset="utf-8"><title>Fehler <?= (int) $code ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<link rel="icon" href="<?= View::asset('/assets/img/favicon.svg') ?>" type="image/svg+xml">
<link rel="stylesheet" href="<?= View::asset('/assets/css/app.css') ?>"></head>
<body>
<div class="login-wrap">
    <div class="login-card">
        <img class="login-logo" src="<?= View::asset('/assets/img/setnetz-logo.svg') ?>" alt="Setnetz – Network &amp; Power" width="170" height="68">
        <p class="label"><?= View::e($appName ?? 'PowerManagement') ?></p>
        <h1>Fehler <?= (int) $code ?></h1>
        <p class="muted"><?= View::e($message) ?></p>
        <a class="btn btn-primary btn-block" href="<?= View::e(\App\Auth\Auth::check() ? \App\Auth\Auth::landingPath() : '/login') ?>">Weiter</a>
    </div>
    <footer class="login-fuss">Setnetz GmbH · Network &amp; Power</footer>
</div>
</body></html>
