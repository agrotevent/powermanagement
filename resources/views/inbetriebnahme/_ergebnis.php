<?php
/**
 * Ergebnis eines Inbetriebnahmeprotokolls: betriebsbereit, mängelfrei,
 * Frist, Einweisung, nächste Prüfung, Mängel (je Zeile relativ, mit dem
 * Aggregat als `z`) und Bemerkungen. Das Ergebnis wählt der Prüfer – die
 * Seite schlägt nur vor.
 */
use App\Berichte\Felder;
use App\Support\View;

$e = $inhalt['ergebnis'];
$jaNein = ['ja' => 'Ja', 'nein' => 'Nein'];
$zeilen = [];
foreach ($inhalt['aggregate'] as $nr => $a) {
    $zeilen[] = ['z' => (string) $a['z'], 'text' => ($nr + 1) . ' · ' . (trim((string) $a['daten']['bezeichnung']) !== '' ? (string) $a['daten']['bezeichnung'] : 'Aggregat ' . ($nr + 1))];
}
/** Eine Zeile der Mängelliste; $m = null ist die Vorlage für neue. */
$mangel = static function (?array $m, string $schluessel) use ($zeilen): string {
    $m ??= ['text' => '', 'aggregat' => '', 'frist' => '', 'behoben' => ''];
    $o = ['z' => $schluessel];
    $id = Felder::id('aggregat', $schluessel);
    $wahl = '<div class="field"><label for="' . View::e($id) . '">Aggregat</label>'
        . '<select id="' . View::e($id) . '" data-feld="aggregat" data-aggregat-wahl><option value="">–</option>';
    foreach ($zeilen as $z) {
        $wahl .= '<option value="' . View::e($z['z']) . '"' . ($z['z'] === (string) $m['aggregat'] ? ' selected' : '') . '>' . View::e(mb_strimwidth($z['text'], 0, 48, '…')) . '</option>';
    }
    $wahl .= '</select></div>';
    return '<div class="mangel" data-mangel>'
        . Felder::text('text', (string) $m['text'], 'Mangel', $o + ['mehrzeilig' => true, 'zeilen' => 2, 'max' => 1000, 'klasse' => 'breit'])
        . '<div class="feld-raster">' . $wahl
        . Felder::text('frist', (string) $m['frist'], 'Frist', $o + ['typ' => 'date'])
        . Felder::text('behoben', (string) $m['behoben'], 'Behoben am', $o + ['typ' => 'date'])
        . '</div><button class="btn btn-sm btn-ghost" type="button" data-mangel-entfernen>Mangel entfernen</button></div>';
};
?>
<section class="card bericht-abschnitt" id="abschnitt-ergebnis" data-abschnitt="ergebnis">
    <div class="card-head"><h2>Ergebnis</h2></div>
    <div class="card-body">
        <p class="vorschlag" data-vorschlag role="status"></p>
        <div class="field" data-feld-ziel="ergebnis.betriebsbereit" tabindex="-1">
            <span class="form-label">Die Stromerzeugungsaggregate sind betriebsbereit und dürfen in Betrieb genommen werden</span>
            <?= Felder::dreiwahl('ergebnis.betriebsbereit', (string) $e['betriebsbereit'], $jaNein, ['label' => 'Betriebsbereit', 'klasse' => 'janein']) ?>
        </div>
        <div class="feld-raster">
            <div class="field" data-feld-ziel="ergebnis.maengelfrei" tabindex="-1"><span class="form-label">Mängelfrei</span>
                <?= Felder::dreiwahl('ergebnis.maengelfrei', (string) $e['maengelfrei'], $jaNein, ['label' => 'Mängelfrei', 'klasse' => 'janein']) ?></div>
            <div data-feld-ziel="ergebnis.instand_bis" tabindex="-1">
                <?= Felder::text('ergebnis.instand_bis', (string) $e['instand_bis'], 'Instand zu setzen bis', ['typ' => 'date']) ?></div>
            <?= Felder::text('ergebnis.einweisung_an', (string) $e['einweisung_an'], 'Eingewiesen wurde', ['max' => 190, 'platzhalter' => 'Name der eingewiesenen Person']) ?>
            <?= Felder::text('ergebnis.naechste', (string) $e['naechste'], 'Nächste Prüfung', ['max' => 255, 'klasse' => 'breit']) ?>
        </div>

        <div class="kreise-kopf mt">
            <h3 class="mb0">Mängel</h3>
            <div class="spacer"></div>
            <button class="btn btn-sm" type="button" data-maengel-fuellen title="Je n.i.O.-Punkt und je Aggregat mit Mangel eine Zeile, die noch fehlt">Aus den Befunden füllen</button>
            <button class="btn btn-sm" type="button" data-mangel-neu>+ Mangel</button>
        </div>
        <div class="maengel" data-maengel>
            <?php foreach ($inhalt['maengel'] as $i => $m): ?><?= $mangel($m, 'm' . $i) ?><?php endforeach; ?>
        </div>
        <template id="mangel-vorlage"><?= $mangel(null, Felder::VORLAGE) ?></template>

        <?= Felder::text('bemerkungen', (string) $inhalt['bemerkungen'], 'Bemerkungen', ['mehrzeilig' => true, 'zeilen' => 4, 'max' => 4000]) ?>
    </div>
</section>
