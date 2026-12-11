<?php
use App\Support\Symbole;
use App\Support\View;

$path = parse_url((string) ($activePath ?? '/'), PHP_URL_PATH) ?: '/';
$is = static fn (string $prefix): string => ($path === $prefix || str_starts_with($path, rtrim($prefix, '/') . '/')) ? ' active' : '';

/*
 * Die Gruppen der Seitenleiste: einklappbar, die Gruppe der aktuellen
 * Seite steht offen. Jede Gruppe ist ein <details> – auf- und zuklappen
 * kann der Browser selbst, auch wenn app.js nicht ankommt (ein Proxy oder
 * Filter, der die Datei abbricht). Welche Gruppen sonst offen stehen, setzt
 * das Skript direkt nach der Leiste (layout/app.php), gemerkt wird in
 * app.js. Dritter Wert: das Symbol (App\Support\Symbole) –
 * schmal gestellt bleibt nur es stehen, die Beschriftung steht im Tooltip.
 * Vierter Wert: das Recht, ohne das der Eintrag nicht erscheint.
 */
$groups = [
    'Übersicht' => [
        ['/dashboard', 'Übersicht & Live', 'uebersicht', 'dashboard.view'],
        ['/karte',     'Karte',            'karte',      'karte.view'],
        ['/aufbau',    'Aufbau & Abgleich', 'aufbau',    'anlagen.view'],
        ['/berichte',  'Übergabeberichte', 'bericht',    'berichte.view'],
    ],
    'Anlagen' => [
        ['/anlagen',              'Alle Anlagen',        'anlagen',        'anlagen.view'],
        ['/anlagen?fest=1',        'Feststromanschlüsse', 'feststrom',     'anlagen.view'],
        ['/anlagen?art=verteilung','Verteilungen',        'verteilung',    'anlagen.view'],
        ['/anlagen?art=generator', 'Generatoren',         'generator',     'anlagen.view'],
        ['/anlagen?art=wechselrichter', 'Wechselrichter', 'wechselrichter', 'anlagen.view'],
        ['/anlagen?art=tank',      'Tanks',               'tank',          'anlagen.view'],
        ['/anlagen/baum',         'Verteilbaum',         'verteilbaum',    'anlagen.view'],
        ['/anlagen/katalog',      'Standard-Verteiler',  'katalog',        'anlagen.view'],
        ['/inventar',             'Inventar',            'inventar',       'datenquellen.view'],
        ['/verteiler-abgleich',   'Verteiler-Abgleich',  'abgleich',       'inventory.pull'],
        ['/stecker',              'Steckverbinder',      'stecker',        'stecker.manage'],
    ],
    'Auswertung' => [
        ['/statistik',            'Statistik',           'statistik',      'statistik.view'],
        ['/bereiche',             'Bereiche',            'bereiche',       'anlagen.view'],
        ['/steuerung/protokoll',  'Schaltprotokoll',     'schalten',       'steuern.protokoll'],
    ],
    'Messtechnik' => [
        ['/datenquellen',         'Datenquellen & Geräte', 'datenquellen', 'datenquellen.view'],
        ['/datenquellen/profile', 'Registerprofile',       'liste',        'datenquellen.view'],
        ['/datenquellen/mqtt-zugaenge', 'MQTT-Zugänge',    'schluessel',   'datenquellen.view'],
    ],
    'Standorte' => [
        ['/standorte',            'Standorte & Etagen',  'standorte',      'plans.manage'],
        ['/location',             'Location-Abgleich',   'git',            'inventory.pull'],
        ['/instanzen',            'Andere Instanzen',    'instanzen',      'api.partner'],
        ['/vorschlaege',          'Änderungsvorschläge', 'eingang',        'api.vorschlaege'],
    ],
    'Kunden' => [
        ['/kunden',               'Kunden & Kundenbereich', 'kunden',      'kunden.view'],
        ['/geraetepruefung',      'Geräteprüfung',          'pruefung',    'geraetepruefung.view'],
    ],
    'System' => [
        ['/system/benutzer',      'Benutzer & Freigaben', 'benutzer',      'system.users.manage'],
        ['/system/rollen',        'Rollen & Rechte',      'rollen',        'system.users.manage'],
        ['/system/einstellungen', 'Einstellungen',        'einstellungen', 'settings.manage'],
        ['/system/schnittstelle', 'Schnittstelle (API)',  'code',          'api.manage'],
        ['/system/sso',           'Anmeldung (SSO)',      'anmelden',      'sso.manage'],
        ['/audit',                'Audit-Log',            'verlauf',       'audit.view'],
        ['/system/update',        'Update',               'update',        'system.update'],
    ],
];
$query = (string) (parse_url((string) ($activePath ?? '/'), PHP_URL_QUERY) ?? '');
// Der längste passende Pfad gewinnt: auf /anlagen/katalog ist es
// „Standard-Verteiler“, nicht zugleich „Alle Anlagen“ (/anlagen).
$genauester = '';
foreach ($groups as $items) {
    foreach ($items as $item) {
        $pfad = explode('?', $item[0], 2)[0];
        if ($is($pfad) !== '' && strlen($pfad) > strlen($genauester)) {
            $genauester = $pfad;
        }
    }
}
// Hinweise an Einträgen (neue Stände, gescheitertes Update) – nur für den, der handeln darf.
$hinweise = View::can('system.update') ? array_filter(['/system/update' => \App\Services\UpdateService::navHinweis()]) : [];
/*
 * Kopf der Leiste wie in Rentalmanagement: das Setnetz-Logo, darunter klein
 * der Name der Oberfläche (app.name). Schmal gestellt steht statt des Logos
 * die Marke (app.short_name). Das helle Logo gilt; das inverse ist schon da
 * für einen späteren Dunkelmodus (in app.css verborgen, „lazy“ – der
 * Browser holt es nicht, solange es nicht zu sehen ist).
 */
$start = \App\Auth\Auth::landingPath();
?>
<nav class="sidebar" aria-label="Hauptnavigation">
    <div class="brand">
        <a class="brand-logo" href="<?= View::e($start) ?>">
            <img class="logo-hell" src="<?= View::asset('/assets/img/setnetz-logo.svg') ?>" alt="Setnetz" width="112" height="45">
            <img class="logo-dunkel" src="<?= View::asset('/assets/img/setnetz-logo-inverse.svg') ?>" alt="Setnetz" width="112" height="45" loading="lazy">
            <span class="brand-name"><?= View::e($appName ?? 'PowerManagement') ?></span>
        </a>
        <a class="logo" href="<?= View::e($start) ?>" title="<?= View::e($appName ?? 'PowerManagement') ?>"><?= View::e($appShort ?? 'PM') ?></a>
        <button class="menue-schalter" type="button" id="menue-schalter"
                aria-label="Menü schmaler stellen" aria-pressed="false"
                title="Menü ein- und ausklappen"><?= Symbole::svg('menue') ?></button>
    </div>

    <?php foreach ($groups as $groupName => $items): ?>
        <?php
        $visible = array_values(array_filter($items, static fn ($item) => View::can($item[3])));
        if ($visible === []) {
            continue;
        }
        $aktivIn = static function (string $href) use ($path, $query, $is, $genauester): bool {
            $teile = explode('?', $href, 2);
            if (isset($teile[1])) {
                return $path === $teile[0] && str_contains('&' . $query . '&', '&' . $teile[1] . '&');
            }
            return $is($teile[0]) !== '' && $teile[0] === $genauester
                && ($query === '' || $teile[0] !== '/anlagen' || (!str_contains($query, 'art=') && !str_contains($query, 'fest=1')));
        };
        $offen = false;
        foreach ($visible as $item) {
            if ($aktivIn($item[0])) {
                $offen = true;
                break;
            }
        }
        $schluessel = 'g' . substr(md5($groupName), 0, 8);
        $gruppenHinweis = null;
        foreach ($visible as $item) {
            if (isset($hinweise[$item[0]]) && ($gruppenHinweis === null || $hinweise[$item[0]]['stufe'] === 'bad')) {
                $gruppenHinweis = $hinweise[$item[0]];
            }
        }
        ?>
        <details class="nav-group" data-nav-gruppe="<?= View::e($schluessel) ?>"<?= $offen ? ' open' : '' ?>>
            <summary class="nav-group-title"<?= $offen ? ' data-nav-aktiv="1"' : '' ?>>
                <span class="nav-text"><?= View::e($groupName) ?></span>
                <?php if ($gruppenHinweis !== null): ?><span class="nav-punkt <?= View::e($gruppenHinweis['stufe']) ?>" title="<?= View::e($gruppenHinweis['text']) ?>"></span><?php endif; ?>
                <span class="nav-group-pfeil" aria-hidden="true"></span>
            </summary>
            <div class="nav-group-items">
            <?php foreach ($visible as [$href, $label, $symbol, $perm]): ?>
                <a class="nav-item<?= $aktivIn($href) ? ' active' : '' ?>" href="<?= View::e($href) ?>" title="<?= View::e($label) ?>"<?= $aktivIn($href) ? ' aria-current="page"' : '' ?>>
                    <?= Symbole::svg($symbol, 'nav-symbol') ?>
                    <span class="nav-text"><?= View::e($label) ?></span>
                    <?php if (isset($hinweise[$href])): ?>
                        <span class="nav-hinweis <?= View::e($hinweise[$href]['stufe']) ?>" title="<?= View::e($hinweise[$href]['text']) ?>"><?= isset($hinweise[$href]['zahl']) ? (int) $hinweise[$href]['zahl'] : '!' ?><span class="sr-only"> – <?= View::e($hinweise[$href]['text']) ?></span></span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
            </div>
        </details>
    <?php endforeach; ?>

    <div class="sidebar-footer nav-text">
        <?php if (!empty($demoMode)): ?>Demo-Daten aktiv<?php else: ?>Produktivbetrieb<?php endif; ?>
    </div>
</nav>
