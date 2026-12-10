<?php
use App\Support\Config;
use App\Support\Csrf;
use App\Support\Settings;
use App\Support\View;
use App\Support\Zeit;

$title = 'Einstellungen';
$subtitle = 'InfluxDB, MQTT, Grenzwerte, Tanks, Location-Abgleich, Firma & Übergabeberichte, Rentalmanagement, Kundenbereich';
$feld = static function (string $schluessel, string $typ = 'text', string $platzhalter = '') use ($werte): string {
    $name = str_replace('.', '__', $schluessel);
    $wert = $werte[$schluessel] ?? '';
    $vorgabe = (string) Config::get($schluessel, '');
    return '<div class="field"><label for="e_' . $name . '">' . View::e(Settings::OVERRIDABLE[$schluessel]) . '</label>'
        . '<input id="e_' . $name . '" type="' . $typ . '" name="' . $name . '" value="' . View::e($wert) . '" placeholder="' . View::e($platzhalter !== '' ? $platzhalter : $vorgabe) . '">'
        . '<div class="help mono">' . View::e($schluessel) . ($wert === '' ? ' · aus config.php: ' . View::e($vorgabe === '' ? '–' : $vorgabe) : '') . '</div></div>';
};
?>
<form method="post" action="/system/einstellungen/speichern">
    <?= Csrf::field() ?>
    <div class="grid grid-2">
        <div class="card">
            <div class="card-head"><h2>Oberfläche</h2></div>
            <div class="card-body">
                <?= $feld('app.name') ?><?= $feld('app.subtitle') ?><?= $feld('app.short_name') ?><?= $feld('app.timezone') ?>
            </div>
        </div>
        <div class="card">
            <div class="card-head"><h2>Grenzwerte</h2></div>
            <div class="card-body">
                <?= $feld('grenzen.warnung', 'number', '80') ?><?= $feld('grenzen.alarm', 'number', '95') ?><?= $feld('grenzen.spannungsfall', 'text', '3') ?>
                <?= $feld('material.reserve', 'number', '10') ?>
                <p class="help">Auslastung = höchster Phasenstrom durch Nennstrom der Anlage. Der Spannungsfall gilt für die Planungshinweise an Kabeln.
                    Die Kabelreserve kommt in der Materialliste auf die Länge im Plan (Durchhang, Weg zur Dose), bevor in Stücke geteilt wird.</p>
            </div>
        </div>
        <div class="card">
            <div class="card-head"><h2>Tanks</h2></div>
            <div class="card-body">
                <?php $vorgabe = \App\Tanks\TankRechnung::GRENZEN; ?>
                <div class="field-row">
                    <?= $feld('grenzen.tank_warnung', 'text', \App\Tanks\TankRechnung::zahl($vorgabe['tank_warnung'])) ?>
                    <?= $feld('grenzen.tank_alarm', 'text', \App\Tanks\TankRechnung::zahl($vorgabe['tank_alarm'])) ?>
                </div>
                <div class="field-row">
                    <?= $feld('grenzen.tank_rest_warnung_h', 'text', \App\Tanks\TankRechnung::zahl($vorgabe['tank_rest_warnung_h'])) ?>
                    <?= $feld('grenzen.tank_rest_alarm_h', 'text', \App\Tanks\TankRechnung::zahl($vorgabe['tank_rest_alarm_h'])) ?>
                </div>
                <div class="field-row">
                    <?= $feld('grenzen.tank_stumm_h', 'text', \App\Tanks\TankRechnung::zahl($vorgabe['tank_stumm_h'])) ?>
                    <?= $feld('grenzen.tank_vorlauf_h', 'text', \App\Tanks\TankRechnung::zahl($vorgabe['tank_vorlauf_h'])) ?>
                </div>
                <p class="help">Warnung und Alarm am Tank selbst (Eigenschaften) gehen vor. Ein Sensorfehler ist immer rot – nie „leer“.
                    Ein Shelly meldet nur bei Änderung: Stumm ist ein Tanksensor erst, wenn das Gerät offline ist oder so lange nichts kam.</p>
            </div>
        </div>
        <div class="card">
            <div class="card-head"><h2>InfluxDB</h2></div>
            <div class="card-body">
                <?= $feld('influx.url') ?><?= $feld('influx.database') ?><?= $feld('influx.org') ?><?= $feld('influx.username') ?>
                <div class="field"><label for="influx_token">API-Token (2.x/3.x)</label><input id="influx_token" name="influx_token" type="password" autocomplete="new-password" placeholder="<?= $geheim['influx'] ? 'hinterlegt – leer lassen zum Behalten' : '' ?>"></div>
                <div class="field"><label for="influx_password">Kennwort (1.8)</label><input id="influx_password" name="influx_password" type="password" autocomplete="new-password"></div>
                <p class="help">Abgefragt wird mit InfluxQL über /query – das verstehen 1.8, 2.x (DBRP-Zuordnung) und 3.x. „-“ entfernt ein Geheimnis.
                    Token und Kennwort gelten nur für die Adresse (das Kennwort auch nur für den Benutzer), für die sie eingetragen sind – wer sie ändert, trägt sie neu ein.</p>
            </div>
        </div>
        <div class="card">
            <div class="card-head"><h2>MQTT und Sammler</h2></div>
            <div class="card-body">
                <?= $feld('mqtt.host') ?><?= $feld('mqtt.port', 'number') ?><?= $feld('mqtt.username') ?>
                <div class="field"><label for="mqtt_password">Kennwort</label><input id="mqtt_password" name="mqtt_password" type="password" autocomplete="new-password" placeholder="<?= $geheim['mqtt'] ? 'hinterlegt – leer lassen zum Behalten' : '' ?>"></div>
                <?= $feld('sammler.ziel', 'text', 'mqtt') ?>
                <p class="help">Der Sammler (Modbus, Clouds) schreibt nach <code>pm/messwert/&lt;gerät&gt;/&lt;kanal&gt;</code>; Node-RED übernimmt in die InfluxDB.
                    Mit „influx“ schreibt er direkt, ohne Node-RED. Das Kennwort gilt nur für Host, Port und Benutzer, für die es eingetragen ist – wer sie ändert, trägt es neu ein.</p>
            </div>
        </div>
    </div>
    <div class="btn-row">
        <button class="btn btn-primary" type="submit">Speichern</button>
    </div>
</form>
<form method="post" action="/system/einstellungen/pruefen" class="mt">
    <?= Csrf::field() ?>
    <button class="btn" type="submit">InfluxDB, MQTT und Node-RED prüfen</button>
</form>

<?php if (View::can('settings.manage')): ?>
<form method="post" action="/system/einstellungen/location" class="card mt">
    <?= Csrf::field() ?>
    <div class="card-head"><h2>Location- und Verteiler-Abgleich</h2><span class="hint">dasselbe Repository wie in MasterAdmin</span></div>
    <div class="card-body grid grid-2">
        <div>
            <div class="field"><label for="repo_url">Adresse des Repositories</label><input id="repo_url" name="repo_url" value="<?= View::e((string) ($werte['inventory.repo_url'] ?? Config::get('inventory.repo_url', ''))) ?>" placeholder="https://github.com/…/masteradmin-locations.git"></div>
            <div class="field"><label for="branch">Zweig</label><input id="branch" name="branch" value="<?= View::e((string) ($werte['inventory.branch'] ?? Config::get('inventory.branch', 'main'))) ?>"></div>
        </div>
        <div>
            <div class="field"><label for="token">Zugangstoken</label><input id="token" name="token" type="password" autocomplete="new-password"
                placeholder="<?= $geheim['repo'] === 'eingetragen' ? 'hinterlegt – leer lassen zum Behalten' : ($geheim['repo'] === 'anderes_ziel' ? 'für einen anderen Server hinterlegt – geht hier nicht mit' : ($geheim['repo'] === 'umgebung' ? 'kommt aus der Umgebung' : ($geheim['repo'] === 'umgebung_fremd' ? 'aus der Umgebung – gilt nicht für diesen Server' : ''))) ?>">
                <div class="help">Verschlüsselt abgelegt, nie wieder angezeigt. „-“ entfernt es. Gilt nur für den Server, für den es eingetragen ist. Alternativ Umgebungsvariable POWERMANAGEMENT_REPO_TOKEN im PHP-FPM-Pool – die gilt nur für den Server aus config.php (inventory.repo_url) und für den, auf den die Adresse beim Update zeigte, das diese Regel einführte.</div>
                <?php if ($geheim['repo'] === 'umgebung_fremd'): ?><div class="help">Das Token aus der Umgebung gilt nicht für den Server dieser Adresse – hier eintragen oder inventory.repo_url in config.php auf diese Adresse stellen.</div><?php endif; ?></div>
        </div>
    </div>
    <div class="card-footer"><button class="btn btn-primary" type="submit">Speichern</button></div>
</form>

<?php
$bw = $berichte;
$bname = static fn (string $schluessel): string => str_replace('.', '__', $schluessel);
$bfeld = static function (string $schluessel, string $label, string $hilfe = '', string $platzhalter = '', int $max = 190) use ($bw, $bname): string {
    $id = 'f_' . $bname($schluessel);
    return '<div class="field"><label for="' . $id . '">' . View::e($label) . '</label>'
        . '<input id="' . $id . '" name="' . $bname($schluessel) . '" maxlength="' . $max . '" value="' . View::e($bw[$schluessel] ?? '') . '"'
        . ($platzhalter !== '' ? ' placeholder="' . View::e($platzhalter) . '"' : '') . '>'
        . ($hilfe !== '' ? '<div class="help">' . View::e($hilfe) . '</div>' : '') . '</div>';
};
$btext = static function (string $schluessel, string $label, string $hilfe = '', int $zeilen = 3, int $max = 2000) use ($bw, $bname): string {
    $id = 'f_' . $bname($schluessel);
    return '<div class="field"><label for="' . $id . '">' . View::e($label) . '</label>'
        . '<textarea id="' . $id . '" name="' . $bname($schluessel) . '" rows="' . $zeilen . '" maxlength="' . $max . '">' . View::e($bw[$schluessel] ?? '') . '</textarea>'
        . ($hilfe !== '' ? '<div class="help">' . View::e($hilfe) . '</div>' : '') . '</div>';
};
$bwahl = static function (string $schluessel, string $label, array $optionen, string $hilfe = '') use ($bw, $bname): string {
    $id = 'f_' . $bname($schluessel);
    $html = '<div class="field"><label for="' . $id . '">' . View::e($label) . '</label><select id="' . $id . '" name="' . $bname($schluessel) . '">';
    foreach ($optionen as $w => $t) {
        $html .= '<option value="' . View::e((string) $w) . '"' . ((string) ($bw[$schluessel] ?? '') === (string) $w ? ' selected' : '') . '>' . View::e($t) . '</option>';
    }
    return $html . '</select>' . ($hilfe !== '' ? '<div class="help">' . View::e($hilfe) . '</div>' : '') . '</div>';
};
$gewaehlteNormen = array_filter(array_map('trim', explode(',', (string) ($bw['berichte.normen'] ?? ''))));
$gewaehlteIbNormen = array_filter(array_map('trim', explode(',', (string) ($bw['inbetriebnahme.normen'] ?? ''))));
?>
<form method="post" action="/system/einstellungen/firma" class="card mt" id="firma">
    <?= Csrf::field() ?>
    <div class="card-head"><h2>Firma &amp; Übergabeberichte</h2><span class="hint">Kopf und Fuß der Berichte und Inbetriebnahmeprotokolle, Nummern, Vorgaben, Texte</span></div>
    <div class="card-body grid grid-2">
        <div>
            <h3>Firmendaten</h3>
            <?= $bfeld('firma.name', 'Firmenname', 'Pflicht vor der ersten Prüfer-Unterschrift – steht im Kopf als Auftragnehmer.', '', 120) ?>
            <?= $bfeld('firma.zusatz', 'Zusatz', 'z. B. „Veranstaltungstechnik“ – unter dem Namen im Kopf.') ?>
            <?= $btext('firma.anschrift', 'Anschrift', '', 3, 500) ?>
            <?= $btext('firma.kontakt', 'Kontakt', 'Telefon, E-Mail, Web – im Fuß.', 3, 500) ?>
            <?= $btext('firma.bank', 'Bankverbindung', 'Optional, im Fuß.', 3, 500) ?>
            <?= $btext('firma.register', 'Register und Geschäftsführung',
                'Bei einer GmbH gehören Sitz, Registergericht, Registernummer und Geschäftsführer auf Geschäftsbriefe (§ 35a GmbHG).', 3, 500) ?>
        </div>
        <div>
            <h3>Berichte</h3>
            <div class="field-row">
                <?= $bfeld('berichte.praefix', 'Kürzel der Nummer', '1–6 Großbuchstaben: UB-2026-0042.', 'UB', 6) ?>
                <?= $bfeld('berichte.aufbewahrung_jahre', 'Aufbewahrung (Jahre)', 'bis 31.12. des Jahres Prüfdatum + Jahre', '10', 2) ?>
            </div>
            <div class="field-row">
                <?= $bfeld('berichte.ort', 'Ort (Ersatz)', 'Wenn der Standort keine Anschrift hat.', '', 120) ?>
                <?= $bfeld('berichte.bereitschaft', 'Bereitschaft (Telefon)', 'In der Einweisung und im Bericht.', '', 120) ?>
            </div>
            <fieldset><legend>Prüfung nach (Vorgabe)</legend>
                <input type="hidden" name="berichte__normen[]" value="">
                <?php foreach (\App\Berichte\Katalog::normen() as $k => $t): ?>
                    <label class="check"><input type="checkbox" name="berichte__normen[]" value="<?= View::e($k) ?>"<?= in_array($k, $gewaehlteNormen, true) ? ' checked' : '' ?>> <span><?= View::e($t) ?></span></label>
                <?php endforeach; ?>
            </fieldset>
            <div class="field-row">
                <?= $bwahl('berichte.riso_u', 'Messspannung R_iso', ['250' => '250 V', '500' => '500 V', '1000' => '1000 V']) ?>
                <?= $bwahl('berichte.zs_faktor', 'Faktor für Zs', ['1.0' => '1,0', '0.8' => '0,8', '0.67' => '0,67'], 'Zs ≤ f · U0 / Ia') ?>
                <?= $bwahl('berichte.ul', 'Berührungsspannung U_L', ['50' => '50 V', '25' => '25 V']) ?>
            </div>
            <div class="field-row">
                <?= $bfeld('berichte.erde_generator', 'Erdung Generator (Ω)', 'Grenzwert im TN-System', '50', 12) ?>
                <?= $bfeld('berichte.rpe_hinweis', 'R_PE Hinweis ab (Ω)', '', '1,0', 12) ?>
            </div>
            <p class="help">Neue Berichte übernehmen diese Werte beim Anlegen und behalten sie – eine Änderung hier wirkt nur auf neue Berichte.</p>
        </div>
    </div>
    <div class="card-body grid grid-2">
        <?= $btext('berichte.text_kunde', 'Text zur Kundenbestätigung', 'Was der Kunde mit der Unterschrift bestätigt (nicht den prüftechnischen Inhalt).', 4, 2000) ?>
        <?= $btext('berichte.text_einweisung', 'Text zur Einweisung', '{telefon} wird durch die Bereitschaft ersetzt.', 4, 2000) ?>
        <?= $btext('berichte.text_errichter', 'Text der Errichterbestätigung', 'DGUV Vorschrift 3 § 5 Abs. 4 – nur bei „entspricht: Ja“.', 4, 2000) ?>
        <?= $btext('berichte.datenschutz', 'Datenschutzhinweis (Art. 13 DSGVO)', 'Steht über der Unterschrift des Kunden.', 4, 3000) ?>
    </div>
    <div class="card-body grid grid-2" id="inbetriebnahme">
        <div>
            <h3>Inbetriebnahmeprotokolle</h3>
            <p class="help">Stromerzeuger vor der Inbetriebnahme: Firmendaten, Ort, Bereitschaft, Grenzwerte (U_L, Erdung, R_PE, Messspannung) und
                Aufbewahrung gelten wie bei den Übergabeberichten. Die Nummern zählen gemeinsam mit ihnen – das Kürzel zeigt die Art.</p>
            <div class="field-row">
                <?= $bfeld('inbetriebnahme.praefix', 'Kürzel der Nummer', '1–6 Großbuchstaben, anders als bei den Übergabeberichten: IB-2026-0043.', 'IB', 6) ?>
            </div>
            <fieldset><legend>Prüfung nach (Vorgabe)</legend>
                <input type="hidden" name="inbetriebnahme__normen[]" value="">
                <?php foreach (\App\Berichte\InbetriebnahmeKatalog::normen() as $k => $t): ?>
                    <label class="check"><input type="checkbox" name="inbetriebnahme__normen[]" value="<?= View::e($k) ?>"<?= in_array($k, $gewaehlteIbNormen, true) ? ' checked' : '' ?>> <span><?= View::e($t) ?></span></label>
                <?php endforeach; ?>
            </fieldset>
        </div>
        <div>
            <?= $btext('inbetriebnahme.text_kunde', 'Text zur Kundenbestätigung', 'Übergabe-/Dokumentbestätigung – nicht der prüftechnische Inhalt.', 4, 2000) ?>
            <?= $btext('inbetriebnahme.text_einweisung', 'Text zur Einweisung', '{telefon} wird durch die Bereitschaft ersetzt.', 4, 2000) ?>
            <?= $btext('inbetriebnahme.datenschutz', 'Datenschutzhinweis (Art. 13 DSGVO)', 'Steht über der Unterschrift des Kunden.', 4, 3000) ?>
        </div>
    </div>
    <div class="card-footer"><button class="btn btn-primary" type="submit">Speichern</button></div>
</form>

<?php
$rm = $rental;
$rmPruefung = $rm['pruefung'];
$rmListe = $rm['merkliste'];
$rmToken = match ($rm['token']) {
    'hinterlegt'     => ['ok', 'hinterlegt' . ($rm['praefix'] !== '' ? ' (' . $rm['praefix'] . '_…)' : '')],
    'andere_adresse' => ['bad', 'für eine andere Adresse'],
    'unlesbar'       => ['bad', 'unlesbar (app.key?)'],
    default          => ['', 'fehlt'],
};
$zahl = static fn (int $n): string => number_format($n, 0, ',', '.');
?>
<div class="card mt" id="rental">
    <div class="card-head"><h2>Rentalmanagement</h2><span class="hint">Projekte, Firmen und Aufträge für Übergabeberichte und Kunden – nur lesend</span></div>
    <form method="post" action="/system/einstellungen/rental" id="rental-einstellungen">
        <?= Csrf::field() ?>
        <div class="card-body grid grid-2">
            <div>
                <div class="field"><label for="rental_adresse">Adresse von Rentalmanagement</label>
                    <input id="rental_adresse" name="rental_adresse" type="url" inputmode="url" maxlength="255" value="<?= View::e($rm['adresse']) ?>"
                        placeholder="https://rental.example.com" autocomplete="off" autocapitalize="off" spellcheck="false">
                    <div class="help">Nur https, ohne Benutzer und Kennwort – mit oder ohne <code>/api/open/v1</code>. Leer entfernt die Anbindung.</div></div>
                <div class="field"><label for="rental_schluessel">Schlüssel <span class="badge <?= $rmToken[0] ?>"><?= View::e($rmToken[1]) ?></span></label>
                    <input id="rental_schluessel" name="rental_schluessel" type="password" autocomplete="new-password" maxlength="200"
                        placeholder="<?= $rm['token'] === 'hinterlegt' ? 'hinterlegt – leer lassen zum Behalten' : 'rm_…' ?>">
                    <div class="help">Verschlüsselt abgelegt, nie wieder angezeigt (nur das Präfix), gilt nur für diese Adresse. „-“ entfernt ihn.</div></div>
                <p class="btn-row">
                    <?php if ($rm['demo']): ?>
                        <span class="badge info">Demo</span> <span class="help">Rentalmanagement wird nicht gefragt – Merkliste und Projekte kommen aus Beispieldaten.</span>
                    <?php elseif ($rm['eingerichtet']): ?>
                        <span class="badge ok">eingerichtet</span>
                    <?php elseif ($rm['adresse'] !== ''): ?>
                        <span class="badge warn">ohne Schlüssel</span> <span class="help">Ohne Schlüssel bleibt es bei Freitext.</span>
                    <?php else: ?>
                        <span class="badge">nicht eingerichtet</span> <span class="help">Kundendaten werden dann als Freitext eingetragen.</span>
                    <?php endif; ?>
                </p>
            </div>
            <div>
                <h3>Stand</h3>
                <dl class="kv">
                    <dt>Geprüft</dt><dd><?php if ($rmPruefung === null): ?><span class="muted">noch nicht – „Prüfen“</span><?php else: ?>
                        <?= View::e(Zeit::anzeige((string) ($rmPruefung['am'] ?? ''))) ?>, Rentalmanagement <?= View::e((string) ($rmPruefung['version'] ?? '') !== '' ? (string) $rmPruefung['version'] : '?') ?>
                        <?php if (!empty($rmPruefung['fehlt'])): ?><div class="small text-warn">Es fehlt: <?= View::e(implode(', ', (array) $rmPruefung['fehlt'])) ?></div><?php endif; ?>
                        <?php if (empty($rmPruefung['ansprechpartner'])): ?><div class="small muted">ohne firms:contacts – keine Ansprechpartner</div><?php endif; ?>
                        <?php if (!empty($rmPruefung['ohne_recht'])): ?><div class="small text-warn">im Schlüssel, aber ohne Recht: <?= View::e(implode(', ', (array) $rmPruefung['ohne_recht'])) ?></div><?php endif; ?>
                        <?php endif; ?></dd>
                    <dt>Merkliste</dt><dd><?= $zahl((int) $rmListe['firmen']) ?> Firmen, <?= $zahl((int) $rmListe['projekte']) ?> Projekte, <?= $zahl((int) $rmListe['auftraege']) ?> Aufträge
                        <div class="small muted"><?= $rmListe['am'] !== null ? 'abgeglichen ' . View::e(Zeit::anzeige((string) $rmListe['am'])) : 'noch nicht abgeglichen' ?></div></dd>
                </dl>
                <p class="help">Rentalmanagement hat keine Suche – PowerManagement merkt sich Firmen, Projekte und Aufträge (nur Nummern, Namen,
                    Zeiträume; keine Anschriften und Kontaktwege) und sucht dort. Vor einer Suche wird abgeglichen, wenn der letzte Abgleich älter als
                    zehn Minuten ist, und nachts mit der Wartung.</p>
            </div>
        </div>
        <div class="card-body">
            <details>
                <summary>So wird es eingerichtet</summary>
                <ol class="small">
                    <li>In Rentalmanagement unter <em>Verwaltung → Schnittstelle</em> die Schnittstelle einschalten.</li>
                    <li>Einen <strong>technischen Schlüssel</strong> „PowerManagement“ anlegen (nicht den einer Person) mit den Scopes
                        <code>projects:read</code>, <code>firms:read</code> und <code>quotes:read</code>, für Ansprechpartner dazu <code>firms:contacts</code>.
                        Keine Feldrechte „Preise“ und „Einkauf“; „Personal“ nur, wenn die Namen der Ansprechpartner mitkommen sollen.</li>
                    <li>Den Schlüssel gleich kopieren (Rentalmanagement zeigt ihn nur einmal), hier mit der Adresse eintragen, speichern, „Prüfen“, dann „Abgleichen“.</li>
                    <li>Steht ein Reverse-Proxy mit Anmeldung davor: <code>/api/open/v1/</code> ohne Anmeldung durchlassen – die Schnittstelle meldet sich mit dem Schlüssel an.</li>
                </ol>
            </details>
        </div>
    </form>
    <?php /* „Prüfen“ und „Abgleichen“ stehen in ihrem eigenen Formular – app.js sperrt bei
             data-laeuft nur Knöpfe im Formular (ein Knopf mit form= bliebe frei). */ ?>
    <div class="card-footer btn-row">
        <button class="btn btn-primary" type="submit" form="rental-einstellungen">Speichern</button>
        <form class="inline-form" method="post" action="/system/einstellungen/rental/pruefen" id="rental-pruefen" data-laeuft="prüft …"
              data-laeuft-hinweis="Fragt Rentalmanagement – das dauert höchstens eine Viertelminute."><?= Csrf::field() ?><button class="btn" type="submit">Prüfen</button></form>
        <form class="inline-form" method="post" action="/system/einstellungen/rental/abgleichen" id="rental-abgleichen" data-laeuft="gleicht ab …"
              data-laeuft-hinweis="Liest Firmen, Projekte und Aufträge aus Rentalmanagement – beim ersten Mal alles, das kann eine Weile dauern."><?= Csrf::field() ?><button class="btn" type="submit">Abgleichen</button></form>
    </div>
</div>
<?php
$kb = $kundenbereich;
$kbname = static fn (string $schluessel): string => str_replace('.', '__', $schluessel);
?>
<form method="post" action="/system/einstellungen/kundenbereich" class="card mt" id="kundenbereich">
    <?= Csrf::field() ?>
    <div class="card-head"><h2>Kundenbereich</h2><span class="hint">Zugänge für Kunden: Einrichtungslinks, Datenschutz, Aufbewahrung</span></div>
    <div class="card-body grid grid-2">
        <div>
            <h3>Adresse der Oberfläche</h3>
            <p class="btn-row">
                <?php if ($kb['adresse'] !== null): ?>
                    <span class="badge ok">app.url gesetzt</span> <code><?= View::e($kb['adresse']) ?></code>
                    <?php if ($kb['unverschluesselt']): ?><span class="badge bad">unverschlüsselt</span><?php endif; ?>
                <?php elseif ($kb['adresse_roh'] !== ''): ?>
                    <span class="badge bad">app.url ungültig</span> <code><?= View::e($kb['adresse_roh']) ?></code>
                <?php else: ?>
                    <span class="badge warn">app.url fehlt</span>
                <?php endif; ?>
            </p>
            <p class="help">Ohne gültige <code>app.url</code> (in <code>config/config.php</code>, z. B. <code>https://strom.example.de</code>) gibt es keine
                Einrichtungslinks – nur vorläufige Kennwörter. Die Adresse kommt nie aus der Anfrage.
                <?php if ($kb['unverschluesselt']): ?>Über http:// gingen Kennwörter und Links im Klartext durchs Netz – bitte HTTPS.<?php endif; ?></p>
            <div class="field-row">
                <div class="field"><label for="kb-stunden">Einrichtungslink gilt (Stunden)</label>
                    <input id="kb-stunden" name="<?= $kbname('kundenbereich.einrichtung_stunden') ?>" type="number" min="1" max="168" value="<?= View::e($kb['kundenbereich.einrichtung_stunden']) ?>">
                    <div class="help">1–168, Vorgabe 72</div></div>
                <div class="field"><label for="kb-jahre">Prüfnachweise aufbewahren (Jahre)</label>
                    <input id="kb-jahre" name="<?= $kbname('kundenbereich.nachweise_jahre') ?>" type="number" min="1" max="30" value="<?= View::e($kb['kundenbereich.nachweise_jahre']) ?>">
                    <div class="help">bis 31.12. des Jahres der Prüfung + Jahre</div></div>
            </div>
            <div class="field"><label for="kb-kontakt">Ansprechpartner für Kunden</label>
                <input id="kb-kontakt" name="<?= $kbname('kundenbereich.kontakt') ?>" maxlength="300" value="<?= View::e($kb['kundenbereich.kontakt']) ?>"
                       placeholder="leer: die Bereitschaft der Übergabeberichte">
                <div class="help">Name, Telefon oder E-Mail – steht im Kundenbereich.</div></div>
        </div>
        <div>
            <div class="field"><label for="kb-datenschutz">Datenschutzhinweis (Art. 13 DSGVO)</label>
                <textarea id="kb-datenschutz" name="<?= $kbname('kundenbereich.datenschutz') ?>" rows="9" maxlength="3000"><?= View::e($kb['kundenbereich.datenschutz']) ?></textarea>
                <div class="help">Auf der Einrichtungsseite und im Konto des Kunden. {firma.name} und {firma.anschrift} kommen aus den Firmendaten.
                    Mustertext, keine Rechtsberatung – leer setzt ihn zurück.</div></div>
        </div>
    </div>
    <div class="card-footer"><button class="btn btn-primary" type="submit">Speichern</button></div>
</form>
<?php endif; ?>
