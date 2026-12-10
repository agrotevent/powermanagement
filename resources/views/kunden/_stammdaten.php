<?php
/**
 * Reiter Stammdaten: Name, Kundennummer, aktiv, Ende, Notizen, dazu
 * Anschrift und Kontakt (freiwillig, für Prüfberichte der Geräteprüfung und
 * die Datei des Prüfgeräts – nie im Kundenbereich) – ändern und löschen nur
 * mit „kunden.manage“. Gelöscht wird nur ein beendeter Kunde ohne Prüflinge
 * der Geräteprüfung, mit seinem Namen als Bestätigung.
 *
 * @var array<string,mixed> $kunde
 * @var array<string,int> $zahlen
 * @var bool $pflegen
 * @var bool $prueflingeSehen „geraetepruefung.view“: Link auf die Prüflinge des Kunden
 * @var array<string,mixed> $eingabe
 * @var array{darf:bool,eingerichtet:bool,firma:?array<string,mixed>,suche:?array{text:string,treffer:list<array<string,mixed>>,message:string},rueckfrage:?array{firma_id:string,text:string}} $rental
 *      Karte „Rentalmanagement“: verknüpfte Firma; suchen und verknüpfen mit „kunden.manage“ und „berichte.rental“.
 *      Treffer und Rückfrage stehen nur in der Antwort auf Suche bzw. Verknüpfen.
 */
use App\Kunden\KundenService;
use App\Support\Csrf;
use App\Support\View;
use App\Support\Zeit;

$id = (int) $kunde['id'];
$e = ($eingabe['form'] ?? '') === 'stammdaten' ? $eingabe : [];
$wert = static fn (string $feld): string => (string) ($e[$feld] ?? $kunde[$feld] ?? '');
$bisDatum = array_key_exists('gueltig_bis', $e) ? (string) $e['gueltig_bis'] : Zeit::anzeige($kunde['gueltig_bis'] ?? null, 'Y-m-d');
$bisDatum = preg_match('/^\d{4}-\d{2}-\d{2}$/', $bisDatum) === 1 ? $bisDatum : '';
$aktiv = array_key_exists('aktiv', $e) ? !empty($e['aktiv']) : (int) $kunde['aktiv'] === 1;
$prueflinge = (int) ($zahlen['prueflinge'] ?? 0);
// Anschrift und Kontakt im Formular: je Gruppe eine Zeile.
$gruppen = [
    'Anschrift' => ['strasse', 'plz', 'ort'],
    'Kontakt'   => ['telefon', 'fax', 'email'],
    'Ansprechpartner' => ['ansprechpartner', 'ansprechpartner_abteilung', 'ansprechpartner_telefon', 'ansprechpartner_email'],
];
// E-Mail als Text mit passender Tastatur: der Browser lehnte sonst Adressen ab, die aus dem Prüfgerät kommen.
$typen = ['telefon' => 'tel', 'fax' => 'tel', 'ansprechpartner_telefon' => 'tel'];
$kontaktDa = array_filter(array_keys(KundenService::KONTAKT), static fn (string $f): bool => (string) ($kunde[$f] ?? '') !== '') !== [];
?>
<div class="grid grid-2">
<?php if ($pflegen): ?>
    <form method="post" action="/kunden/speichern" class="card">
        <?= Csrf::field() ?>
        <input type="hidden" name="id" value="<?= $id ?>">
        <div class="card-head"><h2>Stammdaten</h2></div>
        <div class="card-body">
            <div class="field"><label for="s-name">Name</label>
                <input id="s-name" name="name" required minlength="2" maxlength="255" value="<?= View::e($wert('name')) ?>"></div>
            <div class="field-row">
                <div class="field"><label for="s-nummer">Kundennummer</label>
                    <input id="s-nummer" name="kundennummer" maxlength="64" value="<?= View::e($wert('kundennummer')) ?>"></div>
                <div class="field"><label for="s-bis">Zugang endet am</label>
                    <input id="s-bis" name="gueltig_bis" type="date" value="<?= View::e($bisDatum) ?>"></div>
            </div>
            <label class="check"><input type="checkbox" name="aktiv" value="1"<?= $aktiv ? ' checked' : '' ?>> aktiv – ausgeschaltet sind alle Zugänge sofort zu (Daten bleiben)</label>
            <div class="field mt"><label for="s-notizen">Notizen (nur für uns, nie im Kundenbereich)</label>
                <textarea id="s-notizen" name="notizen" rows="4" maxlength="5000"><?= View::e($wert('notizen')) ?></textarea></div>
            <details class="mt"<?= $kontaktDa || array_intersect_key($e, KundenService::KONTAKT) !== [] ? ' open' : '' ?>>
                <summary>Anschrift und Kontakt (freiwillig)</summary>
                <p class="help">Für Prüfberichte der Geräteprüfung und die Datei des Prüfgeräts – nie im Kundenbereich, nie im Audit.</p>
                <?php foreach ($gruppen as $gruppe => $felder): ?>
                    <div class="field-row" role="group" aria-label="<?= View::e($gruppe) ?>">
                        <?php foreach ($felder as $f): ?>
                            <div class="field"><label for="s-<?= View::e($f) ?>"><?= View::e(KundenService::KONTAKT_NAMEN[$f]) ?></label>
                                <input id="s-<?= View::e($f) ?>" name="<?= View::e($f) ?>" type="<?= View::e($typen[$f] ?? 'text') ?>"<?= str_ends_with($f, 'email') ? ' inputmode="email"' : '' ?> maxlength="<?= (int) KundenService::KONTAKT[$f] ?>"
                                       value="<?= View::e($wert($f)) ?>" autocomplete="off"></div>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </details>
        </div>
        <div class="card-footer"><button class="btn btn-primary" type="submit">Speichern</button></div>
    </form>
<?php else: ?>
    <section class="card">
        <div class="card-head"><h2>Stammdaten</h2></div>
        <div class="card-body">
            <dl class="zugangsdaten">
                <dt>Name</dt><dd><?= View::e((string) $kunde['name']) ?></dd>
                <dt>Kundennummer</dt><dd><?= View::e((string) $kunde['kundennummer'] !== '' ? (string) $kunde['kundennummer'] : '–') ?></dd>
                <dt>Zugang endet</dt><dd><?= View::e(!empty($kunde['gueltig_bis']) ? Zeit::anzeige((string) $kunde['gueltig_bis']) : '–') ?></dd>
                <dt>Aktiv</dt><dd><?= (int) $kunde['aktiv'] === 1 ? 'ja' : 'nein' ?></dd>
                <?php foreach (KundenService::KONTAKT_NAMEN as $f => $name): ?>
                    <?php if ((string) ($kunde[$f] ?? '') !== ''): ?><dt><?= View::e($name) ?></dt><dd><?= View::e((string) $kunde[$f]) ?></dd><?php endif; ?>
                <?php endforeach; ?>
            </dl>
            <?php if ((string) ($kunde['notizen'] ?? '') !== ''): ?><p class="small"><?= nl2br(View::e((string) $kunde['notizen'])) ?></p><?php endif; ?>
        </div>
    </section>
<?php endif; ?>

    <section class="card">
        <div class="card-head"><h2>Herkunft</h2></div>
        <div class="card-body">
            <dl class="zugangsdaten">
                <dt>Angelegt</dt><dd><?= View::e(Zeit::anzeige($kunde['created_at'] ?? null)) ?></dd>
                <dt>Geändert</dt><dd><?= View::e(Zeit::anzeige($kunde['updated_at'] ?? null)) ?></dd>
                <dt>Rentalmanagement</dt><dd><?= $rental['firma'] !== null
                    ? View::e((string) $rental['firma']['name'] . ($rental['firma']['nummer'] !== '' ? ' (' . $rental['firma']['nummer'] . ')' : ''))
                    : '<span class="muted">nicht verknüpft</span>' ?></dd>
                <?php if ((string) ($kunde['ewx_kunde_ref'] ?? '') !== ''): ?>
                    <dt>Eventworx (früher)</dt><dd><?= View::e((string) $kunde['ewx_kunde_name']) ?> <span class="small muted mono"><?= View::e((string) $kunde['ewx_host']) ?></span></dd>
                <?php endif; ?>
                <?php if ($prueflingeSehen ?? false): ?>
                    <dt>Geräteprüfung</dt><dd><a href="/geraetepruefung/prueflinge?besitzer=<?= $id ?>&amp;betrieb=alle">Prüflinge dieses Kunden</a>
                        <span class="small muted">(<?= $prueflinge ?>)</span></dd>
                <?php endif; ?>
            </dl>
        </div>
    </section>

<?php
$rm = $rental;
$rmFirma = $rm['firma'];
$rmSuche = $rm['suche'];
$rmRueckfrage = $rm['rueckfrage'];
?>
    <section class="card" id="rental">
        <div class="card-head"><h2>Rentalmanagement</h2><span class="hint">Firma – Vorschläge für Übergabeberichte</span></div>
        <div class="card-body">
            <?php if ($rmRueckfrage !== null): ?>
                <form method="post" action="/kunden/<?= $id ?>/rental/verknuepfen" class="notice warn" id="rental-rueckfrage">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="firma_id" value="<?= View::e($rmRueckfrage['firma_id']) ?>">
                    <p><?= View::e($rmRueckfrage['text']) ?></p>
                    <label class="check"><input type="checkbox" name="bestaetigt" value="1" required> <span>Ja, das ist dieser Kunde</span></label>
                    <button class="btn btn-sm mt" type="submit">Verknüpfen</button>
                    <a class="btn btn-sm btn-ghost mt" href="/kunden/<?= $id ?>?tab=stammdaten#rental">Abbrechen</a>
                </form>
            <?php endif; ?>
            <?php if ($rmFirma !== null): ?>
                <dl class="zugangsdaten">
                    <dt>Firma</dt><dd><strong><?= View::e((string) $rmFirma['name']) ?></strong><?= $rmFirma['nummer'] !== '' ? ' <span class="small muted">' . View::e((string) $rmFirma['nummer']) . '</span>' : '' ?></dd>
                    <dt>Bei</dt><dd class="small mono"><?= View::e((string) $rmFirma['host'] !== '' ? (string) $rmFirma['host'] : 'Demo') ?></dd>
                </dl>
                <?php if ($rmFirma['andere_adresse']): ?>
                    <p class="notice warn small">Verknüpft unter einer anderen Adresse von Rentalmanagement als der jetzigen – Vorschläge gibt es erst nach dem
                        Lösen und neuen Verknüpfen.</p>
                <?php elseif (!$rmFirma['in_merkliste'] && $rm['eingerichtet']): ?>
                    <p class="small muted">Die Firma steht nicht (mehr) in der Merkliste – in Rentalmanagement zusammengeführt? Dann lösen und neu verknüpfen
                        (die Suche findet auch frühere KO-Nummern).</p>
                <?php endif; ?>
                <?php if ($pflegen): ?>
                    <form method="post" action="/kunden/<?= $id ?>/rental/loesen" data-confirm="Verknüpfung mit „<?= View::e((string) $rmFirma['name']) ?>“ lösen? Zugeordnete Berichte bleiben zugeordnet.">
                        <?= Csrf::field() ?><button class="btn btn-sm btn-ghost" type="submit">Lösen</button></form>
                <?php endif; ?>
            <?php elseif (!$rm['eingerichtet']): ?>
                <p class="muted mb0">Rentalmanagement ist nicht eingerichtet (Systemeinstellungen).</p>
            <?php elseif ($rm['darf']): ?>
                <form method="post" action="/kunden/<?= $id ?>/rental/suche" class="kunden-formular" data-laeuft="sucht …" data-laeuft-seite>
                    <?= Csrf::field() ?>
                    <div class="field"><label for="rm-q">Firma in Rentalmanagement (Name oder KO-Nummer)</label>
                        <input id="rm-q" name="q" required minlength="2" maxlength="64" value="<?= View::e((string) ($rmSuche['text'] ?? '')) ?>" placeholder="z. B. KO-1004"></div>
                    <button class="btn btn-primary" type="submit">In der Merkliste suchen</button>
                </form>
                <?php if ($rmSuche !== null): ?>
                    <?php if ($rmSuche['message'] !== ''): ?><p class="small muted mt"><?= View::e($rmSuche['message']) ?></p><?php endif; ?>
                    <ul class="liste-schlicht mt" id="rental-treffer">
                        <?php foreach ($rmSuche['treffer'] as $t): ?>
                            <li>
                                <strong><?= View::e((string) $t['name']) ?></strong> <span class="small muted"><?= View::e((string) $t['nummer']) ?></span>
                                <?php if ($t['frueher'] !== []): ?><span class="small muted">früher <?= View::e(implode(', ', $t['frueher'])) ?></span><?php endif; ?>
                                <?php if (!$t['kunde']): ?><span class="badge">kein Kunde</span><?php endif; ?>
                                <?php if ($t['archiviert']): ?><span class="badge">archiviert</span><?php endif; ?>
                                <?php if ($t['verknuepft'] === 'dieser'): ?>
                                    <span class="badge ok">verknüpft</span>
                                <?php elseif ($t['verknuepft'] !== null): ?>
                                    <span class="badge">bei „<?= View::e((string) $t['verknuepft']) ?>“</span>
                                <?php else: ?>
                                    <form method="post" action="/kunden/<?= $id ?>/rental/verknuepfen" class="inline-form">
                                        <?= Csrf::field() ?><input type="hidden" name="firma_id" value="<?= View::e((string) $t['id']) ?>">
                                        <button class="btn btn-sm" type="submit">Verknüpfen</button></form>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php else: ?>
                <p class="muted mb0">Nicht verknüpft.<?= $pflegen ? ' Verknüpfen darf, wer zusätzlich „Kundendaten aus Rentalmanagement suchen und übernehmen“ hat.' : '' ?></p>
            <?php endif; ?>
            <p class="help mt mb0">Verknüpft mit einer Firma in Rentalmanagement erscheinen Übergabeberichte zu deren Projekten als Vorschlag (Reiter
                „Protokolle“, Karte „Kundenbereich“ am Bericht) – zugeordnet wird nie automatisch. Der Kunde sieht im Kundenbereich nichts aus
                Rentalmanagement.</p>
        </div>
    </section>

<?php if ($pflegen): ?>
    <form method="post" action="/kunden/<?= $id ?>/loeschen" class="card" id="loeschen"
          data-confirm="Kunde mit allen Zugängen, Freigaben und Prüfnachweisen endgültig löschen?">
        <?= Csrf::field() ?>
        <div class="card-head"><h2>Kunde löschen</h2></div>
        <div class="card-body">
            <?php if ((int) $kunde['aktiv'] === 1): ?>
                <p class="muted">Löschen lässt sich nur ein beendeter Kunde: erst „aktiv“ ausschalten und speichern.
                    Beenden schließt alle Zugänge sofort, die Daten bleiben.</p>
            <?php elseif ($prueflinge > 0): ?>
                <p class="muted">Der Kunde hat <strong><?= $prueflinge ?></strong> <?= $prueflinge === 1 ? 'Prüfling' : 'Prüflinge' ?> der Geräteprüfung –
                    gelöscht wird er erst, wenn sie entfernt sind. Prüflinge ohne Prüfungen lassen sich löschen; geprüfte bleiben mit ihren
                    Prüfberichten (Aufbewahrung), der Kunde bleibt dann beendet.</p>
                <?php if ($prueflingeSehen ?? false): ?><p><a class="btn btn-sm" href="/geraetepruefung/prueflinge?besitzer=<?= $id ?>&amp;betrieb=alle">Prüflinge dieses Kunden</a></p><?php endif; ?>
            <?php else: ?>
                <p>Weg sind danach: <strong><?= (int) $zahlen['zugaenge'] ?></strong> Zugänge, <strong><?= (int) $zahlen['freigaben'] ?></strong> Freigaben,
                    <?php if ((int) $zahlen['vorgaenge'] > 0): ?><strong><?= (int) $zahlen['vorgaenge'] ?></strong> frühere Eventworx-Vorgänge,<?php endif; ?> die Verknüpfung mit Rentalmanagement, die Prüfnachweise des Kunden und
                    <strong><?= (int) $zahlen['abrufe'] ?></strong> Abrufe. <strong><?= (int) $zahlen['berichte'] ?></strong> Übergabeberichte bleiben
                    (Aufbewahrung), nur ohne Zuordnung zum Kunden.</p>
                <div class="field"><label for="l-name">Zur Bestätigung den Namen des Kunden eintragen</label>
                    <input id="l-name" name="bestaetigung" required autocomplete="off" placeholder="<?= View::e((string) $kunde['name']) ?>"></div>
                <button class="btn btn-danger" type="submit">Endgültig löschen</button>
            <?php endif; ?>
        </div>
    </form>
<?php endif; ?>
</div>
