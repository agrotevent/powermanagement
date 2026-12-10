<?php
use App\Berichte\Felder;
use App\Support\View;
use App\Support\Zeit;

$kopf = $inhalt['kopf'];
$kunde = $kopf['kunde'];
$rmDa = $rental['recht'] && $rental['eingerichtet'];
// Verweis: auf ein Projekt in Rentalmanagement – oder, bei älteren Berichten, auf einen Eventworx-Vorgang (nur Text, ohne Netz).
$rmVerweis = (string) $bericht['rm_projekt_id'] !== '';
$ewxVerweis = !$rmVerweis && (string) $bericht['ewx_id'] !== '';
$ewxArten = ['order' => 'Auftrag', 'offer' => 'Angebot', 'deliverynote' => 'Lieferschein'];
$verweisText = $rmVerweis ? 'Projekt ' . (string) $bericht['rm_nummer']
    : ($ewxVerweis ? trim(($ewxArten[(string) $bericht['ewx_art']] ?? 'Vorgang') . ' ' . (string) $bericht['ewx_nummer']) : '');
$verweisAm = $rmVerweis ? $bericht['rm_am'] : ($ewxVerweis ? $bericht['ewx_am'] : null);
?>
<section class="card bericht-abschnitt" id="abschnitt-kopf" data-abschnitt="kopf">
    <div class="card-head"><h2>Kopf &amp; Kunde</h2></div>
    <div class="card-body">
        <div class="feld-raster">
            <?= Felder::text('kopf.veranstaltung', $kopf['veranstaltung'], 'Veranstaltung', ['max' => 255, 'klasse' => 'breit']) ?>
            <?= Felder::text('kopf.zeitraum', $kopf['zeitraum'], 'Zeitraum', ['max' => 255, 'platzhalter' => 'z. B. Aufbau 12.06., Betrieb 13.–15.06.2026']) ?>
            <?= Felder::text('kopf.auftrag_nr', $kopf['auftrag_nr'], 'Auftrag-Nr.', ['max' => 64]) ?>
            <?= Felder::text('kopf.projekt_nr', $kopf['projekt_nr'], 'Projekt-Nr.', ['max' => 64]) ?>
            <?= Felder::text('kopf.pruefdatum', $kopf['pruefdatum'], 'Prüfdatum', ['typ' => 'date']) ?>
            <?= Felder::text('kopf.ort', $kopf['ort'], 'Ort der Prüfung', ['max' => 120]) ?>
        </div>
        <div class="pruefer-zeile" data-feld-ziel="kopf.qualifikation" tabindex="-1">
            <span class="form-label">Prüfer</span>
            <strong><?= View::e($pruefer['name']) ?></strong>
            <?php if ($pruefer['qualifikation'] !== ''): ?>
                <span class="small"><?= View::e($pruefer['qualifikation']) ?></span>
            <?php else: ?>
                <span class="small text-warn">Für dein Konto ist keine Prüfer-Qualifikation hinterlegt – ohne sie keine Prüfer-Unterschrift (Benutzerverwaltung).</span>
            <?php endif; ?>
            <?php if (!$pruefer['recht']): ?><span class="small muted">Unterschreiben wird jemand mit „als Prüfer unterschreiben“.</span><?php endif; ?>
        </div>

        <h3 class="mt">Kunde</h3>
        <div class="reiter" role="tablist" aria-label="Woher kommen die Kundendaten?">
            <button type="button" role="tab" class="reiter-knopf" aria-selected="true" data-reiter="freitext">Freitext</button>
            <button type="button" role="tab" class="reiter-knopf<?= $rmDa ? '' : ' grau' ?>" aria-selected="false" data-reiter="rental">Rentalmanagement</button>
            <button type="button" role="tab" class="reiter-knopf<?= $quellen !== [] ? '' : ' grau' ?>" aria-selected="false" data-reiter="bericht">Aus früherem Bericht</button>
        </div>
        <div class="reiter-feld" data-reiter-feld="freitext" role="tabpanel">
            <input type="hidden" data-feld="kopf.kunde.quelle" value="<?= View::e($kunde['quelle']) ?>">
            <div class="feld-raster">
                <?= Felder::text('kopf.kunde.firma', $kunde['firma'], 'Kunde (Firma oder Name)', ['max' => 255, 'klasse' => 'breit', 'auto' => 'organization']) ?>
                <?= Felder::text('kopf.kunde.anschrift', $kunde['anschrift'], 'Anschrift', ['mehrzeilig' => true, 'zeilen' => 3, 'max' => 1000]) ?>
                <?= Felder::text('kopf.kunde.kundennummer', $kunde['kundennummer'], 'Kundennummer', ['max' => 64]) ?>
                <?= Felder::text('kopf.kunde.ansprechpartner', $kunde['ansprechpartner'], 'Ansprechpartner', ['max' => 190]) ?>
                <?= Felder::text('kopf.kunde.telefon', $kunde['telefon'], 'Telefon', ['typ' => 'tel', 'max' => 64]) ?>
                <?= Felder::text('kopf.kunde.email', $kunde['email'], 'E-Mail', ['typ' => 'email', 'max' => 190]) ?>
            </div>
            <p class="help mb0" data-quelle-text><?= match ((string) $kunde['quelle']) {
                'rental'    => 'Übernommen aus Rentalmanagement – änderbar.',
                'eventworx' => 'Übernommen aus Eventworx – änderbar.',
                'bericht'   => 'Übernommen aus einem früheren Bericht – änderbar.',
                default     => '',
            } ?></p>
        </div>
        <div class="reiter-feld" data-reiter-feld="rental" role="tabpanel" hidden>
            <?php if (!$rental['recht']): ?>
                <p class="notice mb0">Für Rentalmanagement fehlt dir das Recht „Kundendaten aus Rentalmanagement“ – bitte die Kundendaten als Freitext eintragen.</p>
            <?php elseif (!$rental['eingerichtet']): ?>
                <p class="notice mb0">Rentalmanagement ist nicht eingerichtet (Systemeinstellungen) – bitte die Kundendaten als Freitext eintragen.</p>
            <?php else: ?>
                <p class="small muted">Die Kundendaten kommen aus dem Projekt in Rentalmanagement – PowerManagement liest dort nur. Gesucht wird nach
                    Projekt- oder Auftragsnummer, Titel oder Kunde. Übernommen wird, was du anhakst; danach bleibt alles hier als Text änderbar.</p>
                <div class="quelle-suche">
                    <input type="search" data-rm-q aria-label="Projekt- oder Auftragsnummer, Titel oder Kunde" placeholder="z. B. P-1042 oder AU-260122" maxlength="64" autocomplete="off" enterkeyhint="search">
                    <button class="btn btn-primary" type="button" data-rm-suchen>Suchen</button>
                </div>
                <label class="check small"><input type="checkbox" data-rm-archiv> <span>auch archivierte Projekte</span></label>
                <p class="small" data-rm-meldung role="status"></p>
                <ul class="quelle-treffer" data-rm-treffer></ul>
            <?php endif; ?>
        </div>
        <div class="reiter-feld" data-reiter-feld="bericht" role="tabpanel" hidden>
            <?php if ($quellen === []): ?>
                <p class="notice mb0">Für <?= $bericht['site_id'] !== null ? 'diesen Standort' : 'einen Bericht ohne Standort' ?> gibt es keinen abgeschlossenen Bericht mit Kundendaten.</p>
            <?php else: ?>
                <p class="small muted">Übernimmt Kunde, Ansprechpartner und Projektleiter des Kunden – und den Verweis auf das Projekt in Rentalmanagement,
                    falls der Bericht einen hat. Das geht auch ohne Verbindung zu Rentalmanagement.</p>
                <div class="quelle-suche">
                    <select data-quelle-wahl aria-label="Früherer Bericht">
                        <?php foreach ($quellen as $q): ?>
                            <option value="<?= (int) $q['id'] ?>"><?= View::e(($q['nummer'] ?? ('#' . $q['id'])) . ' · ' . $q['kunde_name'] . ($q['veranstaltung'] !== '' ? ' · ' . $q['veranstaltung'] : '')) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn-primary" type="button" data-quelle-uebernehmen>Übernehmen</button>
                </div>
                <p class="small" data-quelle-meldung role="status"></p>
            <?php endif; ?>
        </div>
        <div class="quelle-verweis" data-rm-verweis data-rm-id="<?= View::e((string) $bericht['rm_projekt_id']) ?>"<?= $rmVerweis || $ewxVerweis ? '' : ' hidden' ?>>
            <span><span data-rm-quelle><?= $ewxVerweis ? 'Verknüpft mit Eventworx (früher):' : 'Verknüpft mit Rentalmanagement:' ?></span>
                <strong data-rm-nummer><?= View::e($verweisText) ?></strong>
                <span class="small muted" data-rm-am><?= $verweisAm ? 'geladen ' . View::e(Zeit::anzeige((string) $verweisAm)) : '' ?></span></span>
            <span class="btn-row">
                <?php if ($rmDa): ?><button class="btn btn-sm" type="button" data-rm-neu-laden<?= $rmVerweis ? '' : ' hidden' ?>>Neu laden</button><?php endif; ?>
                <button class="btn btn-sm btn-ghost" type="button" data-rm-entfernen>Verweis entfernen</button>
            </span>
        </div>

        <h3 class="mt">Verantwortliche</h3>
        <div class="feld-raster">
            <?= Felder::text('kopf.projektleiter_kunde', $kopf['projektleiter_kunde'], 'Projektleiter Kunde', ['max' => 190]) ?>
            <?= Felder::text('kopf.projektleiter_montage', $kopf['projektleiter_montage'], 'Projektleiter Montage', ['max' => 190]) ?>
            <?= Felder::text('kopf.anlagenverantwortlicher', $kopf['anlagenverantwortlicher'], 'Anlagenverantwortlicher', ['max' => 190]) ?>
            <?= Felder::text('kopf.bereitschaft', $kopf['bereitschaft'], 'Bereitschaft (Telefon)', ['typ' => 'tel', 'max' => 120]) ?>
        </div>
    </div>
</section>
