<?php use App\Support\View; ?>
<?php
/*
 * Nach dem Abmelden einer Sitzung über SSO – einmal (der Hinweis ist danach
 * aus der Sitzung): hier abgemeldet, beim Anmeldedienst womöglich nicht.
 * „Auch bei … abmelden“ ist ein Link, keine Weiterleitung; sein Ziel kommt
 * nur aus der geprüften Discovery (Anbieter::abmeldeAdresse), nie aus der
 * Anfrage. Die Seite hat no-store und no-referrer (SsoController).
 */
?>
<div class="login-wrap">
    <div class="login-card">
        <img class="login-logo" src="<?= View::asset('/assets/img/setnetz-logo.svg') ?>" alt="Setnetz – Network &amp; Power" width="170" height="68">
        <p class="label"><?= View::e($appName ?? 'PowerManagement') ?> · <?= View::e($appSubtitle ?: 'Stromverteilung & Energiedaten') ?></p>
        <h1>Abgemeldet</h1>

        <?= View::partial('partials/flash', ['flashes' => $flashes ?? []]) ?>

        <p>Sie sind hier abgemeldet. Bei <?= View::e($name) ?> sind Sie womöglich noch angemeldet – auf einem geteilten Gerät dort auch abmelden.</p>
        <p><a class="btn btn-primary btn-block" href="<?= View::e($adresse) ?>" rel="noreferrer">Auch bei <?= View::e($name) ?> abmelden</a></p>
        <p><a class="btn btn-block" href="/login">Zur Anmeldung</a></p>
    </div>
    <footer class="login-fuss">Setnetz GmbH · Network &amp; Power</footer>
</div>
