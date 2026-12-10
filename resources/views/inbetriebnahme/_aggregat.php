<?php
/**
 * Ein Stromerzeugungsaggregat im Formular. Pfade sind relativ zum Aggregat
 * („daten.typ“, „w.u12.w“); bericht-inbetriebnahme.js setzt `z` und
 * `abgeleitet` aus den Attributen dazu. Messwerte, Netzform und Prüfpunkte
 * sind nie vorbelegt; die Netzform der letzten Inbetriebnahme kommt nur als
 * Vorschlag (Knopf).
 *
 * @var array $a Aggregat (vollständig)
 * @var ?array $bw Bewertung des Servers für dieses Aggregat
 * @var array<string,list<string>> $hinweise Hinweise je Prüfpunkt
 * @var ?array $vorschlag Netzform der letzten Inbetriebnahme
 * @var int $nr laufende Nummer (ab 1)
 */
use App\Berichte\Felder;
use App\Berichte\Grenzwerte;
use App\Berichte\InbetriebnahmeKatalog;
use App\Services\SchutzService;
use App\Support\View;

$z = (string) $a['z'];
$o = ['z' => $z];
$d = $a['daten'];
$n = $a['netz'];
$w = $a['w'];
$abg = array_values(array_filter(is_array($a['abgeleitet'] ?? null) ? $a['abgeleitet'] : [], 'is_string'));
$marke = match ((string) $a['quelle']) {
    'inventar' => 'aus Inventar',
    'anlage', 'beide' => 'aus Anlage',
    default => '',
};
$von = static fn (string $pfad): string|false => in_array($pfad, $abg, true) && $marke !== '' ? $marke : false;
$grenzen = is_array($bw['grenzen'] ?? null) ? $bw['grenzen'] : [];
$erdBw = is_array($bw['erdung'] ?? null) ? $bw['erdung'] : ['auto' => '', 'grenze' => null, 'bezug' => ''];
[$klasse, $text] = Felder::bewertung((string) ($bw['auto'] ?? ''), (string) $a['pruefer']);
$titel = trim((string) $d['bezeichnung']) !== '' ? (string) $d['bezeichnung'] : 'Aggregat ' . $nr;
$namen = InbetriebnahmeKatalog::messwerte();
$k = static fn (?string $v): string => $v === null || $v === '' ? '' : Grenzwerte::komma((float) $v);
/** Wie grenzeText() in bericht-inbetriebnahme.js. */
$grenzeText = static function (string $feld) use ($grenzen, $k): string {
    $bereich = static fn (string $min, string $max, string $einheit): string => ($grenzen[$min] ?? null) !== null && ($grenzen[$max] ?? null) !== null
        ? $k($grenzen[$min]) . ' … ' . $k($grenzen[$max]) . ' ' . $einheit : '';
    return match ($feld) {
        'u'     => $bereich('u_min', 'u_max', 'V'),
        'uln'   => $bereich('uln_min', 'uln_max', 'V'),
        'f'     => $bereich('f_min', 'f_max', 'Hz'),
        default => Felder::grenzeText($feld, $grenzen),
    };
};
$mw = static fn (string $feld, string $grenze = '', string $label = '') => Felder::messwert('w.' . $feld, (array) $w[$feld], $label !== '' ? $label : $namen[$feld][0],
    $namen[$feld][1], $o + ($grenze !== '' ? ['grenze' => $grenze, 'grenzeText' => $grenzeText($grenze)] : []));
$zustand = ['io' => 'i.O.', 'nio' => 'n.i.O.', 'entf' => 'entf.'];
$punkt = static function (string $teil, string $schluessel, array $p) use ($a, $hinweise, $zustand, $o): string {
    $wert = (string) ($a['punkte'][$teil][$schluessel] ?? '');
    $bem = (string) ($a['punkt_bemerkung'][$schluessel] ?? '');
    $offen = $wert === 'nio' || $bem !== '';
    $html = '<div class="punkt" data-punkt="' . View::e($schluessel) . '">'
        . '<div class="punkt-text"><span>' . View::e($p['text']) . '</span> <span class="punkt-quelle">' . View::e($p['quelle']) . '</span>';
    foreach ($hinweise[$schluessel] ?? [] as $h) {
        $html .= '<div class="punkt-hinweis">' . View::e($h) . '</div>';
    }
    return $html . '</div>'
        . Felder::dreiwahl('punkte.' . $teil . '.' . $schluessel, $wert, $zustand, $o + ['label' => $p['text'], 'kurz' => $p['kurz']])
        . '<button type="button" class="btn btn-sm btn-ghost punkt-bem-knopf" data-bemerkung-auf' . ($offen ? ' hidden' : '') . '>+ Bemerkung</button>'
        . '<div class="punkt-bemerkung" data-punkt-bemerkung' . ($offen ? '' : ' hidden') . '>'
        . Felder::text('punkt_bemerkung.' . $schluessel, $bem, 'Bemerkung', $o + ['max' => 500, 'platzhalter' => $wert === 'nio' ? 'Was ist nicht in Ordnung?' : ''])
        . '</div></div>';
};
$teile = ['besichtigung' => ['Besichtigung', InbetriebnahmeKatalog::besichtigung()], 'erprobung' => ['Erprobung', InbetriebnahmeKatalog::erprobung()]];
$einphasig = (string) $d['phasen'] === '1';
$lnOffen = $einphasig || (string) $w['u1n']['w'] !== '' || (string) $w['u2n']['w'] !== '' || (string) $w['u3n']['w'] !== '';
[$ek, $et] = Felder::bewertung((string) $erdBw['auto']);
?>
<details class="card aggregat stufe-<?= View::e($klasse) ?>" id="aggregat-<?= View::e($z) ?>" data-aggregat="<?= View::e($z) ?>"
    data-abgeleitet="<?= View::e(implode(' ', $abg)) ?>" data-stufe="<?= View::e((string) ($bw['auto'] ?? '')) ?>" data-feld-ziel="aggregate.<?= View::e($z) ?>" open>
    <summary class="aggregat-kopf">
        <span class="aggregat-nr"><?= $nr ?></span>
        <span class="aggregat-titel"><strong data-aggregat-titel><?= View::e($titel) ?></strong>
            <span class="small muted"><?= View::e(implode(' · ', array_filter([(string) $d['kennung'], trim($d['hersteller'] . ' ' . $d['typ']),
                $marke !== '' ? $marke : 'von Hand']))) ?></span></span>
        <span class="bewertung <?= View::e($klasse) ?>" data-bewertung><?= View::e($text) ?></span>
    </summary>
    <div class="card-body aggregat-inhalt">
        <h3>Stammdaten</h3>
        <div class="feld-raster">
            <?= Felder::text('daten.bezeichnung', (string) $d['bezeichnung'], 'Bezeichnung', $o + ['max' => 190, 'abgeleitet' => $von('daten.bezeichnung')]) ?>
            <?= Felder::text('daten.kennung', (string) $d['kennung'], 'Kennung / Inventar-Nr.', $o + ['max' => 64, 'abgeleitet' => $von('daten.kennung')]) ?>
            <?= Felder::text('daten.hersteller', (string) $d['hersteller'], 'Hersteller', $o + ['max' => 190, 'abgeleitet' => $von('daten.hersteller')]) ?>
            <?= Felder::text('daten.typ', (string) $d['typ'], 'Typ', $o + ['max' => 190, 'abgeleitet' => $von('daten.typ')]) ?>
            <?= Felder::text('daten.seriennummer', (string) $d['seriennummer'], 'Seriennummer', $o + ['max' => 190, 'abgeleitet' => $von('daten.seriennummer')]) ?>
            <?= Felder::text('daten.baujahr', (string) $d['baujahr'], 'Baujahr', $o + ['max' => 4, 'zahl' => true, 'abgeleitet' => $von('daten.baujahr')]) ?>
            <?= Felder::text('daten.leistung_kva', (string) $d['leistung_kva'], 'Leistung', $o + ['zahl' => true, 'einheit' => 'kVA', 'abgeleitet' => $von('daten.leistung_kva')]) ?>
            <?= Felder::text('daten.leistung_kw', (string) $d['leistung_kw'], 'Wirkleistung', $o + ['zahl' => true, 'einheit' => 'kW', 'abgeleitet' => $von('daten.leistung_kw')]) ?>
            <?= Felder::text('daten.spannung', (string) $d['spannung'], 'Nennspannung', $o + ['zahl' => true, 'einheit' => 'V', 'abgeleitet' => $von('daten.spannung')]) ?>
            <?= Felder::text('daten.frequenz', (string) $d['frequenz'], 'Nennfrequenz', $o + ['zahl' => true, 'einheit' => 'Hz', 'abgeleitet' => $von('daten.frequenz')]) ?>
            <?= Felder::auswahl('daten.phasen', (string) $d['phasen'], 'Phasen', ['3' => 'Drehstrom (3 Phasen)', '1' => 'Wechselstrom (1 Phase)'], $o + ['abgeleitet' => $von('daten.phasen')]) ?>
            <?= Felder::text('daten.nennstrom', (string) $d['nennstrom'], 'Nennstrom', $o + ['zahl' => true, 'einheit' => 'A', 'abgeleitet' => $von('daten.nennstrom')]) ?>
            <?= Felder::text('daten.kraftstoff', (string) $d['kraftstoff'], 'Kraftstoff', $o + ['max' => 32, 'platzhalter' => 'z. B. Diesel, HVO', 'abgeleitet' => $von('daten.kraftstoff')]) ?>
            <?= Felder::text('daten.tank_l', (string) $d['tank_l'], 'Tankinhalt', $o + ['zahl' => true, 'einheit' => 'l', 'abgeleitet' => $von('daten.tank_l')]) ?>
            <?= Felder::text('daten.verbrauch_l_h', (string) $d['verbrauch_l_h'], 'Verbrauch', $o + ['zahl' => true, 'einheit' => 'l/h', 'abgeleitet' => $von('daten.verbrauch_l_h')]) ?>
            <?= Felder::text('daten.steuerung', (string) $d['steuerung'], 'Steuerung', $o + ['max' => 120, 'abgeleitet' => $von('daten.steuerung')]) ?>
            <?= Felder::text('daten.schallpegel', (string) $d['schallpegel'], 'Schallleistungspegel', $o + ['zahl' => true, 'einheit' => 'dB(A)', 'abgeleitet' => $von('daten.schallpegel')]) ?>
            <?= Felder::text('daten.anschluesse', (string) $d['anschluesse'], 'Anschlüsse', $o + ['max' => 255, 'platzhalter' => 'z. B. Powerlock 400 A, CEE 125 A', 'abgeleitet' => $von('daten.anschluesse')]) ?>
            <?= Felder::text('daten.aufstellort', (string) $d['aufstellort'], 'Aufstellort', $o + ['mehrzeilig' => true, 'zeilen' => 2, 'max' => 500, 'klasse' => 'breit', 'abgeleitet' => $von('daten.aufstellort')]) ?>
        </div>

        <h3 class="mt">Netz und Schutzmaßnahme</h3>
        <div class="field" data-feld-ziel="netz.form" tabindex="-1">
            <span class="form-label">Netzform am Aggregat</span>
            <?= Felder::dreiwahl('netz.form', (string) $n['form'], ['TN-S' => 'TN-S', 'TN-C-S' => 'TN-C-S', 'TT' => 'TT', 'IT' => 'IT', 'schutztrennung' => 'Schutztrennung'],
                $o + ['label' => 'Netzform am Aggregat', 'klasse' => 'netzform']) ?>
            <?php if ($vorschlag !== null && (string) $n['form'] === ''): ?>
                <button type="button" class="chip vorschlag" data-setzen="netz.form" data-wert="<?= View::e($vorschlag['form']) ?>">
                    wie bei der letzten Inbetriebnahme<?= $vorschlag['nummer'] !== '' ? ' (' . View::e($vorschlag['nummer']) . ')' : '' ?>: <?= View::e(InbetriebnahmeKatalog::netzformen()[$vorschlag['form']] ?? $vorschlag['form']) ?></button>
            <?php endif; ?>
            <div class="help">Keine Vorgabe – die Netzform wählt der Prüfer. IT nur mit Isolationsüberwachung; Schutztrennung ohne Erder, mehrere Verbraucher nur mit
                ungeerdetem Schutzpotentialausgleich.</div>
        </div>
        <div class="feld-raster">
            <?= Felder::text('netz.erder', (string) $n['erder'], 'Erder', $o + ['max' => 120, 'platzhalter' => 'z. B. Staberder, Fundamenterder']) ?>
            <?= Felder::text('netz.imd_ran', (string) $n['imd_ran'], 'Ansprechwert Isolationsüberwachung (IT)', $o + ['zahl' => true, 'einheit' => 'kΩ']) ?>
            <?= Felder::text('netz.rcd.bez', (string) $n['rcd']['bez'], 'RCD am Aggregat', $o + ['max' => 32, 'platzhalter' => 'z. B. F1', 'abgeleitet' => $von('netz.rcd.bez')]) ?>
            <?= Felder::text('netz.rcd.in', (string) $n['rcd']['in'], 'RCD Nennstrom', $o + ['zahl' => true, 'einheit' => 'A', 'abgeleitet' => $von('netz.rcd.in')]) ?>
            <?= Felder::auswahl('netz.rcd.typ', (string) $n['rcd']['typ'], 'RCD Typ', array_combine(SchutzService::RCD_TYPEN, array_map(static fn (string $t): string => $t === '' ? '–' : $t, SchutzService::RCD_TYPEN)),
                $o + ['abgeleitet' => $von('netz.rcd.typ')]) ?>
            <?= Felder::text('netz.rcd.idn', (string) $n['rcd']['idn'], 'RCD IΔn', $o + ['zahl' => true, 'einheit' => 'mA', 'abgeleitet' => $von('netz.rcd.idn')]) ?>
            <div class="field"><span class="form-label">Selektiv</span>
                <?= Felder::haken('netz.rcd.s', (string) $n['rcd']['s'] === '1', 'Typ S (selektiv)', $o) ?></div>
        </div>
        <?php foreach (array_merge($hinweise['rcd'] ?? [], $hinweise['imd'] ?? []) as $h): ?>
            <p class="small text-warn mb0">! <?= View::e($h) ?></p>
        <?php endforeach; ?>

        <div class="aggregat-zeile">
            <h3 class="mt">Besichtigung und Erprobung</h3>
            <button type="button" class="btn btn-sm" data-kurzliste-io data-frage="Alle noch nicht beantworteten Punkte der Kurzliste dieses Aggregats auf i.O. setzen?">Übrige Kurzliste auf i.O.</button>
        </div>
        <?php foreach ($teile as $teil => [$name, $katalog]): ?>
            <?php
            $kurz = array_filter($katalog, static fn (array $p): bool => $p['kurz']);
            $weitere = array_diff_key($katalog, $kurz);
            $beantwortet = array_intersect_key($a['punkte'][$teil] ?? [], $weitere) !== [] || array_intersect_key($hinweise, $weitere) !== [];
            ?>
            <h4 class="aggregat-teil"><?= View::e($name) ?></h4>
            <div class="punkte" data-feld-ziel="punkte.<?= $teil ?>">
                <?php foreach ($kurz as $s => $p): ?><?= $punkt($teil, $s, $p) ?><?php endforeach; ?>
            </div>
            <details class="weitere-punkte"<?= $beantwortet ? ' open' : '' ?>>
                <summary>Weitere Prüfpunkte (<?= count($weitere) ?>)</summary>
                <div class="punkte"><?php foreach ($weitere as $s => $p): ?><?= $punkt($teil, $s, $p) ?><?php endforeach; ?></div>
            </details>
        <?php endforeach; ?>

        <h3 class="mt">Messung</h3>
        <p class="small muted">Werte vom Prüfgerät – die App belegt keinen Messwert vor. „&gt;“ und „&lt;“ am Feld heißen über bzw. unter dem Messbereich.</p>
        <h4 class="aggregat-teil">Leerlauf</h4>
        <div class="aggregat-werte" data-feld-ziel="w" tabindex="-1">
            <?php if (!$einphasig): ?>
                <?= $mw('u12', 'u') ?><?= $mw('u23', 'u') ?><?= $mw('u31', 'u') ?>
            <?php endif; ?>
            <?= $mw('f', 'f', 'Frequenz f') ?>
            <?= Felder::auswahl('w.drehfeld', (string) $w['drehfeld'], 'Drehfeld', ['' => '–', 'rechts' => 'rechts', 'links' => 'links'], $o) ?>
        </div>
        <?php if ($einphasig): ?>
            <div class="aggregat-werte"><?= $mw('u1n', 'u') ?></div>
        <?php else: ?>
            <details class="weitere-punkte"<?= $lnOffen ? ' open' : '' ?>>
                <summary>Spannungen L–N</summary>
                <div class="aggregat-werte"><?= $mw('u1n', 'uln') ?><?= $mw('u2n', 'uln') ?><?= $mw('u3n', 'uln') ?></div>
            </details>
        <?php endif; ?>

        <h4 class="aggregat-teil">Isolation und Schutzleiter</h4>
        <div class="aggregat-werte">
            <?= Felder::auswahl('w.riso_u', (string) $w['riso_u'], 'Messspannung R_iso', ['' => '–', '250' => '250 V', '500' => '500 V', '1000' => '1000 V'], $o) ?>
            <?= $mw('riso', 'riso') ?>
            <?= $mw('rpe', 'rpe') ?>
        </div>
        <?= Felder::text('w.riso_grund', (string) $w['riso_grund'], 'R_iso nicht gemessen, weil …', $o + ['max' => 255, 'platzhalter' => 'z. B. Elektronik nicht trennbar']) ?>

        <h4 class="aggregat-teil">Erdung</h4>
        <div class="feld-raster">
            <?= $mw('erdung') ?>
            <?= Felder::text('w.erdung_methode', (string) $w['erdung_methode'], 'Messverfahren', $o + ['max' => 120, 'platzhalter' => 'z. B. Zangenmessung']) ?>
            <?= Felder::auswahl('w.erdung_basis', (string) $w['erdung_basis'], 'Bewerten nach', [
                '' => 'automatisch (Netzform)', 'generator' => 'Generator im TN-System', 'tt' => 'TT-System (R_A · IΔn ≤ U_L)',
                'eigen' => 'eigener Grenzwert', 'keine' => 'ohne Grenzwert'], $o) ?>
            <?= Felder::text('w.erdung_grenze', (string) $w['erdung_grenze'], 'Eigener Grenzwert', $o + ['zahl' => true, 'einheit' => 'Ω']) ?>
        </div>
        <div class="bewertung-zeile" data-bewertung-erdung>
            <span class="bewertung <?= $ek ?>" data-bewertung><?= View::e($et) ?></span>
            <span class="small muted" data-erdung-bezug><?= View::e((($erdBw['grenze'] ?? null) !== null ? 'Grenzwert ≤ ' . Grenzwerte::komma((float) $erdBw['grenze']) . ' Ω · ' : '') . (string) ($erdBw['bezug'] ?? '')) ?></span>
        </div>

        <h4 class="aggregat-teil">RCD am Aggregat</h4>
        <div class="aggregat-werte"><?= $mw('idelta', 'idelta') ?><?= $mw('ta', 'ta') ?><?= $mw('ub', 'ub') ?></div>

        <h4 class="aggregat-teil">Probelauf und Ablesewerte</h4>
        <div class="feld-raster">
            <?= Felder::text('w.last_kw', (string) $w['last_kw'], 'Last', $o + ['zahl' => true, 'einheit' => 'kW']) ?>
            <?= Felder::text('w.probelauf_min', (string) $w['probelauf_min'], 'Dauer', $o + ['zahl' => true, 'einheit' => 'min', 'max' => 3]) ?>
        </div>
        <div class="aggregat-werte"><?= $mw('u_last') ?><?= $mw('f_last') ?></div>
        <div class="feld-raster">
            <?= Felder::text('w.bh', (string) $w['bh'], 'Betriebsstunden', $o + ['zahl' => true, 'einheit' => 'h']) ?>
            <?= Felder::text('w.kraftstoff_stand', (string) $w['kraftstoff_stand'], 'Kraftstoff bei Übergabe', $o + ['max' => 32, 'platzhalter' => 'z. B. voll, 3/4, 80 %']) ?>
        </div>

        <h3 class="mt">Bewertung</h3>
        <div class="bewertung-zeile" data-bewertung-aggregat>
            <span class="bewertung <?= View::e($klasse) ?>" data-bewertung><?= View::e($text) ?></span>
            <ul class="meldungen" data-meldungen>
                <?php foreach ((array) ($bw['meldungen'] ?? []) as $me): ?><li class="<?= View::e($me['stufe']) ?>"><?= View::e($me['text']) ?></li><?php endforeach; ?>
            </ul>
        </div>
        <div class="field" data-feld-ziel="pruefer" tabindex="-1">
            <span class="form-label">Bewertung durch den Prüfer</span>
            <?= Felder::dreiwahl('pruefer', (string) $a['pruefer'], ['auto' => 'automatisch', 'io' => 'i.O.', 'nio' => 'n.i.O.'], $o + ['fest' => true, 'label' => 'Bewertung durch den Prüfer']) ?>
        </div>
        <div class="feld-raster">
            <?= Felder::text('begruendung', (string) $a['begruendung'], 'Begründung (bei Abweichung von der Automatik)', $o + ['max' => 500, 'klasse' => 'breit']) ?>
            <?= Felder::text('bem', (string) $a['bem'], 'Bemerkung', $o + ['mehrzeilig' => true, 'zeilen' => 2, 'max' => 1000, 'klasse' => 'breit']) ?>
        </div>
        <div class="btn-row aggregat-aktionen">
            <button class="btn btn-sm btn-ghost" type="button" data-aggregat-entfernen
                data-confirm="<?= View::e('„' . $titel . '“ aus dem Protokoll entfernen? Alle Eingaben zu diesem Aggregat gehen verloren.') ?>">Aggregat entfernen</button>
        </div>
    </div>
</details>
