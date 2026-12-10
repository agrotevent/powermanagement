<?php
/**
 * Kopf & Kunde eines Inbetriebnahmeprotokolls: Veranstaltung, Prüfdatum,
 * Ort und Einsatzort, Prüfgrundlage, Kunde (Freitext oder aus einem früheren
 * Protokoll – über /berichte/{id}/kunde-aus), Verantwortliche. Kein Verweis
 * auf einen Vorgang in Rentalmanagement.
 */
use App\Berichte\Felder;
use App\Berichte\InbetriebnahmeKatalog;
use App\Support\View;

$kopf = $inhalt['kopf'];
$kunde = $kopf['kunde'];
$grundlage = $inhalt['grundlage'];
$normen = array_map(static fn (string $t): string => (string) preg_replace('/ \(.*$/u', '', $t), InbetriebnahmeKatalog::normen());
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
            <?= Felder::text('kopf.einsatzort', $kopf['einsatzort'], 'Einsatzort (Anschrift, Gelände, Lage)', ['mehrzeilig' => true, 'zeilen' => 2, 'max' => 1000, 'klasse' => 'breit']) ?>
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

        <h3 class="mt">Prüfung nach</h3>
        <div data-feld-ziel="grundlage.normen" tabindex="-1">
            <?= Felder::chips('grundlage.normen', $grundlage['normen'], $normen) ?>
        </div>
        <div class="feld-raster">
            <?= Felder::text('grundlage.sonstige', $grundlage['sonstige'], 'Weitere Grundlage', ['max' => 255, 'platzhalter' => 'z. B. Herstellerangaben']) ?>
            <?= Felder::auswahl('grundlage.grund', $grundlage['grund'], 'Grund der Prüfung', ['' => '– bitte wählen –'] + InbetriebnahmeKatalog::gruende()) ?>
        </div>

        <h3 class="mt">Kunde</h3>
        <div class="reiter" role="tablist" aria-label="Woher kommen die Kundendaten?">
            <button type="button" role="tab" class="reiter-knopf" aria-selected="true" data-reiter="freitext">Freitext</button>
            <button type="button" role="tab" class="reiter-knopf<?= $quellen !== [] ? '' : ' grau' ?>" aria-selected="false" data-reiter="bericht">Aus früherem Protokoll</button>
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
            <p class="help mb0" data-quelle-text><?= (string) $kunde['quelle'] === 'bericht' ? 'Übernommen aus einem früheren Protokoll – änderbar.' : '' ?></p>
        </div>
        <div class="reiter-feld" data-reiter-feld="bericht" role="tabpanel" hidden>
            <?php if ($quellen === []): ?>
                <p class="notice mb0">Für <?= $bericht['site_id'] !== null ? 'diesen Standort' : 'ein Protokoll ohne Standort' ?> gibt es kein abgeschlossenes Protokoll mit Kundendaten.</p>
            <?php else: ?>
                <p class="small muted">Übernimmt Kunde, Ansprechpartner und Projektleiter des Kunden aus einem abgeschlossenen Übergabebericht oder Inbetriebnahmeprotokoll.</p>
                <div class="quelle-suche">
                    <select data-quelle-wahl aria-label="Früheres Protokoll">
                        <?php foreach ($quellen as $q): ?>
                            <option value="<?= (int) $q['id'] ?>"><?= View::e(($q['nummer'] ?? ('#' . $q['id'])) . ' · ' . $q['kunde_name'] . ($q['veranstaltung'] !== '' ? ' · ' . $q['veranstaltung'] : '')) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn-primary" type="button" data-quelle-uebernehmen>Übernehmen</button>
                </div>
                <p class="small" data-quelle-meldung role="status"></p>
            <?php endif; ?>
        </div>

        <h3 class="mt">Verantwortliche</h3>
        <div class="feld-raster">
            <?= Felder::text('kopf.projektleiter_kunde', $kopf['projektleiter_kunde'], 'Projektleiter Kunde', ['max' => 190]) ?>
            <?= Felder::text('kopf.anlagenverantwortlicher', $kopf['anlagenverantwortlicher'], 'Anlagenverantwortlicher', ['max' => 190]) ?>
            <?= Felder::text('kopf.bereitschaft', $kopf['bereitschaft'], 'Bereitschaft (Telefon)', ['typ' => 'tel', 'max' => 120]) ?>
        </div>
    </div>
</section>
