<?php
use App\Berichte\BerichtService;
use App\Berichte\Felder;
use App\Berichte\Pruefgeraete;
use App\Support\View;
use App\Support\Zeit;

/*
 * Das Formular eines Inbetriebnahmeprotokolls (Entwurf). Der Zustand steht
 * in den Feldern (data-feld; je Aggregat und je Mangel relativ);
 * bericht-inbetriebnahme.js baut daraus das JSON und speichert laufend.
 * Generatoren kommen nur über „+ Generator hinzufügen“ dazu und gehen über
 * „Aggregat entfernen“ – nie im Autosave. Bewertet wird nur auf dem Server.
 */
$b = $bericht;
$id = (int) $b['id'];
$title = $b['nummer'] ?? ('Entwurf #' . $id);
$subtitle = BerichtService::ARTEN['inbetriebnahme'] . ' · ' . ($b['site_name'] ?? ($b['standort_name'] !== '' ? $b['standort_name'] : 'ohne Standort'));
$anzahl = count($inhalt['aggregate']);
$namen = ['kopf' => 'Kopf & Kunde', 'aggregate' => 'Aggregate (' . $anzahl . ')', 'ergebnis' => 'Ergebnis', 'abschluss' => 'Abschluss'];
$stand = static function (array $a): array {
    if ($a['mangel'] > 0) {
        return ['mangel', '! ' . $a['mangel']];
    }
    return $a['offen'] > 0 ? ['offen', (string) $a['offen']] : ['ok', '✓'];
};
$teil = [
    'bericht' => $b, 'inhalt' => $inhalt, 'bewertung' => $bewertung, 'quellen' => $quellen, 'pruefer' => $pruefer,
    'firmaFehlt' => $firmaFehlt, 'darfVerwerfen' => $darfVerwerfen, 'darfUnterschreiben' => $darfUnterschreiben,
];
$datum = (string) $inhalt['kopf']['pruefdatum'];
$optionen = [];
$zusatz = [];
foreach ($geraete as $g) {
    $optionen[(string) $g['id']] = trim($g['fabrikat'] . ' ' . $g['typ']) . ($g['seriennummer'] !== '' ? ' · Nr. ' . $g['seriennummer'] : '');
    if (Pruefgeraete::abgelaufen($g, $datum)) {
        $zusatz[(string) $g['id']] = 'Kalibrierung abgelaufen';
    } elseif ((int) $g['aktiv'] !== 1) {
        $zusatz[(string) $g['id']] = 'stillgelegt';
    }
}
?>
<div class="bericht ib-formular" data-bericht="<?= $id ?>" data-version="<?= (int) $b['version'] ?>" data-benutzer="<?= (int) ($currentUser['id'] ?? 0) ?>">
    <div class="toolbar-zeile bericht-kopfzeile">
        <span class="badge warn"><?= View::e(BerichtService::STATUS[$b['status']] ?? $b['status']) ?></span>
        <span class="small muted">angelegt <?= View::e(Zeit::anzeige((string) $b['created_at'])) ?><?= $b['updated_at'] && (string) ($b['geaendert_von_name'] ?? '') !== ''
            ? ' · zuletzt geändert ' . View::e(Zeit::anzeige((string) $b['updated_at'])) . ' von ' . View::e((string) $b['geaendert_von_name']) : '' ?></span>
        <div class="spacer"></div>
        <a class="btn btn-sm btn-ghost" href="/berichte/<?= $id ?>/pdf" target="_blank" rel="noopener" title="zeigt den zuletzt gespeicherten Stand">PDF-Vorschau</a>
        <a class="btn btn-sm btn-ghost" href="/berichte?art=inbetriebnahme">Alle Protokolle</a>
    </div>

    <div class="bericht-leiste">
        <nav class="abschnittsleiste" aria-label="Abschnitte des Protokolls">
            <?php foreach ($namen as $k => $n): ?>
                <?php [$sk, $st] = $k === 'abschluss' ? ['', ''] : $stand($abschnitte[$k] ?? ['offen' => 0, 'mangel' => 0]); ?>
                <a href="#abschnitt-<?= $k ?>" data-abschnitt-link="<?= $k ?>"><span><?= View::e($n) ?></span><?php if ($k !== 'abschluss'): ?>
                    <span class="stand <?= $sk ?>" data-stand="<?= $k ?>" title="<?= $sk === 'ok' ? 'vollständig' : ($sk === 'mangel' ? 'Mangel' : 'offen') ?>"><?= View::e($st) ?></span><?php endif; ?></a>
            <?php endforeach; ?>
        </nav>
        <span class="speicherstand ok" role="status" aria-live="polite" data-speicherstand><span class="speicher-wort">gespeichert</span> <?= View::e(Zeit::anzeige((string) ($b['updated_at'] ?? $b['created_at']), 'H:i')) ?></span>
    </div>
    <div class="speicher-meldung" data-speicher-meldung hidden>
        <span data-speicher-text></span>
        <button class="btn btn-sm" type="button" data-erneut hidden>Erneut senden</button>
        <a class="btn btn-sm btn-primary" href="/login?next=<?= rawurlencode('/berichte/' . $id) ?>" data-anmelden hidden>Neu anmelden</a>
        <button class="btn btn-sm btn-primary" type="button" data-neu-laden hidden>Neu laden</button>
    </div>
    <div class="notice warn lokal-leiste" data-lokal-leiste hidden>
        <span>Eingaben von <strong data-lokal-zeit></strong> auf diesem Gerät, die noch nicht gespeichert sind.</span>
        <span class="btn-row"><button class="btn btn-sm btn-primary" type="button" data-lokal-uebernehmen>Übernehmen</button>
            <button class="btn btn-sm" type="button" data-lokal-verwerfen>Verwerfen</button></span>
    </div>
    <div class="notice" data-hinweise hidden></div>
    <?php if ((int) $b['fassung'] > 1): ?>
        <p class="notice warn" data-feld-ziel="korrektur_grund" tabindex="-1">Korrektur (Fassung <?= (int) $b['fassung'] ?>)<?= $vorgaenger !== null
            ? ' zu <a href="/berichte/' . (int) $vorgaenger['id'] . '">' . View::e((string) $vorgaenger['nummer']) . '</a>' : '' ?> – Grund: <?= View::e((string) $b['korrektur_grund']) ?>.
            Bis Prüfer und Kunde diese Fassung unterschrieben haben, gilt die vorige.</p>
    <?php endif; ?>

    <?= View::partial('inbetriebnahme/_kopf', $teil) ?>

    <section class="bericht-abschnitt aggregate" id="abschnitt-aggregate" data-abschnitt="aggregate">
        <div class="card">
            <div class="card-head"><h2>Stromerzeugungsaggregate <span class="muted">(<?= $anzahl ?>)</span></h2></div>
            <div class="card-body">
                <h3>Prüfgeräte</h3>
                <div data-feld-ziel="messung.geraete" tabindex="-1">
                    <?php if ($optionen === []): ?>
                        <p class="small muted mb0">Noch kein Prüfgerät hinterlegt. <?= View::can('berichte.manage') ? '<a href="/berichte/pruefgeraete?neu=1">Prüfgerät anlegen</a>' : '' ?></p>
                    <?php else: ?>
                        <?= Felder::chips('messung.geraete', $inhalt['messung']['geraete'], $optionen, $zusatz) ?>
                        <p class="help mb0"><a href="/berichte/pruefgeraete">Prüfgeräte verwalten</a> · Messgeräte nach DIN EN 61557 (VDE 0413) – für alle Aggregate dieses Protokolls</p>
                    <?php endif; ?>
                </div>
                <?php if ($anzahl === 0): ?>
                    <p class="notice warn mt mb0" data-feld-ziel="aggregate" tabindex="-1">Noch kein Generator im Protokoll – „+ Generator hinzufügen“.</p>
                <?php endif; ?>
            </div>
        </div>
        <?php foreach ($inhalt['aggregate'] as $nr => $a): ?>
            <?= View::partial('inbetriebnahme/_aggregat', [
                'a' => $a, 'bw' => $bewertung['aggregate'][(string) $a['z']] ?? null, 'hinweise' => $hinweise[(string) $a['z']] ?? [],
                'vorschlag' => $netzVorschlaege[(string) $a['z']] ?? null, 'nr' => $nr + 1,
            ]) ?>
        <?php endforeach; ?>
        <div class="aggregat-neu">
            <a class="btn btn-primary" href="/berichte/inbetriebnahme/neu?zu=<?= $id ?>" data-aggregat-neu>+ Generator hinzufügen</a>
            <span class="small muted">Speichert vorher. Höchstens 20 Generatoren je Protokoll.</span>
        </div>
    </section>

    <?= View::partial('inbetriebnahme/_ergebnis', $teil) ?>
    <?= View::partial('inbetriebnahme/_abschluss', $teil) ?>
</div>
