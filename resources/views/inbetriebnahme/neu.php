<?php
/**
 * Generatoren für ein Inbetriebnahmeprotokoll wählen – mobil zuerst: erst
 * „Wo?“ (Standort oder ohne Standort), dann Kacheln (eine Spalte am
 * Telefon) mit Filter. Mit `zu` kommen Generatoren zu einem Entwurf dazu;
 * was schon im Protokoll steht, ist angehakt und gesperrt.
 */
use App\Services\AnlagenService;
use App\Services\AufbauService;
use App\Support\Csrf;
use App\Support\View;

$title = $zu !== null ? 'Generatoren hinzufügen' : 'Neue Inbetriebnahme';
$subtitle = $zu !== null ? ((string) ($zu['nummer'] ?? ('Entwurf #' . (int) $zu['id']))) : ($site !== null ? (string) $site['name'] : ($ohneStandort ? 'ohne Standort' : 'Stromerzeuger – Standort wählen'));
$datum = static fn (string $d): string => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) === 1 ? $m[3] . '.' . $m[2] . '.' . $m[1] : $d;
$zuletzt = static fn (?array $l): string => $l !== null ? 'zuletzt in Betrieb genommen: ' . ($l['nummer'] !== '' ? $l['nummer'] : '#' . $l['id']) . ' am ' . $datum((string) $l['pruefdatum']) : '';
$anlageGewaehlt = [];
foreach ($anlagen as $k) {
    $anlageGewaehlt[(int) $k['objekt']['id']] = $k['gewaehlt'] || $k['schon'];
}
$kva = static fn (mixed $v): string => $v !== null && $v !== '' ? str_replace('.', ',', rtrim(rtrim(number_format((float) $v, 1, '.', ''), '0'), '.')) . ' kVA' : '';
?>
<?php if (!$gewaehlt): ?>
    <div class="grid grid-2">
        <form method="get" action="/berichte/inbetriebnahme/neu" class="card">
            <div class="card-head"><h2>Für einen Standort</h2></div>
            <div class="card-body">
                <?php if ($standorte === []): ?>
                    <p class="muted small mb0">Auf keinem Standort hast du eine Freigabe mit „bearbeiten“ – Protokolle mit Generatoren eines Standorts legt an, wer dort ändern darf.</p>
                <?php else: ?>
                    <p class="small muted">Danach die Generatoren wählen – Anlagen des Standorts und Generatoren aus dem Inventar. Stammdaten stehen dann schon im
                        Protokoll; Messwerte, Netzform und Prüfpunkte nie.</p>
                    <div class="field"><label for="ib-site">Standort</label>
                        <select id="ib-site" name="site" required>
                            <?php foreach ($standorte as $s): ?><option value="<?= (int) $s['id'] ?>"><?= View::e($s['name']) ?></option><?php endforeach; ?>
                        </select></div>
                    <button class="btn btn-primary" type="submit">Weiter</button>
                <?php endif; ?>
            </div>
        </form>
        <div class="card">
            <div class="card-head"><h2>Ohne Standort</h2></div>
            <div class="card-body">
                <p class="small muted">Lager, Depot oder ein Ort, der nicht in der App geplant ist: dann nur Generatoren aus dem Inventar und „von Hand“.
                    Sehen kann das Protokoll nur, wer es anlegt (und wer alle Standorte sieht).</p>
                <a class="btn" href="/berichte/inbetriebnahme/neu?site=ohne">Ohne Standort weiter</a>
            </div>
        </div>
    </div>
<?php else: ?>
    <form method="post" action="<?= $zu !== null ? '/berichte/' . (int) $zu['id'] . '/aggregate' : '/berichte/inbetriebnahme/anlegen' ?>" class="card" data-ib-auswahl>
        <?= Csrf::field() ?>
        <?php if ($zu !== null): ?>
            <input type="hidden" name="version" value="<?= (int) $zu['version'] ?>">
        <?php elseif ($site !== null): ?>
            <input type="hidden" name="site_id" value="<?= (int) $site['id'] ?>">
        <?php else: ?>
            <input type="hidden" name="ohne" value="1">
        <?php endif; ?>
        <div class="card-head"><h2>Welche Generatoren?</h2><div class="spacer"></div>
            <?php if ($zu !== null): ?>
                <a class="btn btn-sm btn-ghost" href="/berichte/<?= (int) $zu['id'] ?>">zurück zum Protokoll</a>
            <?php else: ?>
                <a class="btn btn-sm btn-ghost" href="/berichte/inbetriebnahme/neu">anderer Standort</a>
            <?php endif; ?></div>
        <div class="card-body">
            <?php if ($aufbauten !== []): ?>
                <div class="field"><label for="ib-aufbau">Aufbau</label>
                    <select id="ib-aufbau" name="aufbau_id">
                        <option value="">ohne Aufbau</option>
                        <?php foreach ($aufbauten as $a): ?>
                            <option value="<?= (int) $a['id'] ?>"<?= $aufbau !== null && (int) $aufbau['id'] === (int) $a['id'] ? ' selected' : '' ?>><?= View::e($a['name'] . ' · ' . (AufbauService::STATUS[$a['status']] ?? $a['status'])) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <div class="help">Mit Aufbau: Veranstaltung und Zeitraum kommen von dort, Grund „Inbetriebnahme am Einsatzort“.</div></div>
            <?php endif; ?>
            <div class="field"><label for="ib-filter">Suchen</label>
                <input type="search" id="ib-filter" data-ib-filter placeholder="Kennung, Name, Typ, Seriennummer …" autocomplete="off" enterkeyhint="search"></div>

            <?php if ($site !== null): ?>
                <h3 class="mt">Am Standort</h3>
                <?php if ($anlagen === []): ?>
                    <p class="muted small">Auf diesem Standort ist kein Generator geplant.</p>
                <?php else: ?>
                    <div class="port-grid breit bericht-anlagen aggregat-wahl">
                        <?php foreach ($anlagen as $k): ?>
                            <?php $o = $k['objekt']; $l = $letzte['objekte'][(int) $o['id']] ?? null;
                            $meta = array_filter([(string) $o['kennung'], (string) $o['modell'], $kva($o['nennleistung_kva']), AnlagenService::STATUS[$o['status']] ?? (string) $o['status'],
                                $k['stueck'] !== null ? 'im Einsatz: ' . $k['stueck']['kennung'] : '', $k['schon'] ? 'schon im Protokoll' : '', $zuletzt($l)]); ?>
                            <label class="port" data-suchtext="<?= View::e(mb_strtolower($o['name'] . ' ' . implode(' ', $meta))) ?>">
                                <input type="checkbox" name="objekte[]" value="<?= (int) $o['id'] ?>"<?= $k['stueck'] !== null ? ' data-stueck="' . (int) $k['stueck']['inventar_id'] . '"' : '' ?><?= $k['gewaehlt'] || $k['schon'] ? ' checked' : '' ?><?= $k['schon'] ? ' disabled' : '' ?>>
                                <span class="pname"><span class="art-zeichen klein">G</span><?= View::e($o['name']) ?></span>
                                <span class="pmeta"><?= View::e(implode(' · ', $meta)) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <?php if ($mitInventar): ?>
                <h3 class="mt">Aus dem Inventar</h3>
                <?php if ($inventar === []): ?>
                    <p class="muted small">Im Inventar steht kein Generator.</p>
                <?php else: ?>
                    <div class="port-grid breit bericht-anlagen aggregat-wahl">
                        <?php foreach ($inventar as $k): ?>
                            <?php $i = $k['stueck']; $l = $letzte['inventar'][(int) $i['id']] ?? null; $e = $i['einsatz'];
                            $mitAnlage = $k['mit_anlage'] !== null && ($anlageGewaehlt[(int) $k['mit_anlage']] ?? false);
                            $gesperrt = $k['schon'] || $mitAnlage;
                            $meta = array_filter([(string) $i['name'], (string) $i['typ'], (string) $i['seriennummer'] !== '' ? 'SN ' . $i['seriennummer'] : '',
                                $e !== null ? 'im Einsatz: ' . ($e['anlage_name'] ?? $e['objekt_name'] ?? '') : 'Lager', (int) $i['defekt'] === 1 ? 'defekt' : '',
                                $k['schon'] ? 'schon im Protokoll' : '', $zuletzt($l)]); ?>
                            <label class="port" data-suchtext="<?= View::e(mb_strtolower($i['kennung'] . ' ' . implode(' ', $meta))) ?>">
                                <input type="checkbox" name="inventar[]" value="<?= (int) $i['id'] ?>"<?= $k['mit_anlage'] !== null ? ' data-mit-anlage="' . (int) $k['mit_anlage'] . '"' : '' ?><?= $k['gewaehlt'] || $gesperrt ? ' checked' : '' ?><?= $gesperrt ? ' disabled' : '' ?>>
                                <span class="pname"><span class="art-zeichen klein">G</span><?= View::e((string) $i['kennung']) ?></span>
                                <span class="pmeta"><?= View::e(implode(' · ', $meta)) ?></span>
                                <?php if ($k['mit_anlage'] !== null && !$k['schon']): ?><span class="pmeta" data-mit-anlage-text<?= $mitAnlage ? '' : ' hidden' ?>>mit der Anlage gewählt</span><?php endif; ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <h3 class="mt">Ohne Bestand</h3>
            <div class="field"><label for="ib-hand">Generatoren von Hand (ohne Eintrag in der App)</label>
                <select id="ib-hand" name="von_hand">
                    <?php for ($n = 0; $n <= 5; $n++): ?><option value="<?= $n ?>"><?= $n ?></option><?php endfor; ?>
                </select>
                <div class="help">Etwa ein Fremdgerät – alle Angaben werden im Protokoll eingetragen.</div></div>
            <p class="small muted mb0">Ein Protokoll fasst höchstens 20 Generatoren. Defekte Stücke sind wählbar – der Hinweis steht dann am Prüfpunkt „Zustand“.</p>
        </div>
        <div class="card-footer btn-row">
            <button class="btn btn-primary" type="submit"><?= $zu !== null ? 'Hinzufügen' : 'Protokoll anlegen' ?></button>
            <a class="btn btn-ghost" href="<?= $zu !== null ? '/berichte/' . (int) $zu['id'] : '/berichte' ?>">Abbrechen</a>
        </div>
    </form>
<?php endif; ?>
