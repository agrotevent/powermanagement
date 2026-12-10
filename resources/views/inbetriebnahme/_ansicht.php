<?php
/**
 * Leseansicht eines Inbetriebnahmeprotokolls aus seinem Inhalt – für
 * eingefrorene Protokolle, für alle, die einen Entwurf nur sehen, im
 * Kundenmodus und im Kundenbereich. Texte der Prüfpunkte, Normen, Gründe
 * und Netzformen aus den festen Kopien (`labels`), sonst aus dem Katalog.
 * Nur Generatordaten – kein Tank, keine Kreise.
 *
 * @var array $inhalt vollständig (InbetriebnahmeSchema::vollstaendig)
 * @var array $bewertung {aggregate: {z: …}}
 * @var ?array $unterschriften je Rolle – ohne: kein Block
 * @var ?bool $fuerKunde Kundenbereich: nur, was auch im PDF steht – kein Benutzername des Personals
 */
use App\Berichte\Felder;
use App\Berichte\Grenzwerte;
use App\Berichte\InbetriebnahmeKatalog;
use App\Support\View;

$kopf = $inhalt['kopf'];
$labels = is_array($inhalt['labels'] ?? null) ? $inhalt['labels'] : [];
$normen = (array) ($labels['normen'] ?? InbetriebnahmeKatalog::normen());
$gruende = (array) ($labels['gruende'] ?? InbetriebnahmeKatalog::gruende());
$netzformen = (array) ($labels['netzformen'] ?? InbetriebnahmeKatalog::netzformen());
$katalog = ['besichtigung' => InbetriebnahmeKatalog::besichtigung(), 'erprobung' => InbetriebnahmeKatalog::erprobung()];
$punktText = static fn (string $teil, string $s): string => (string) ($labels[$teil][$s] ?? ($katalog[$teil][$s]['text'] ?? $s));
$zustand = ['io' => '✓ i.O.', 'nio' => '✗ n.i.O.', 'entf' => 'entf.'];
$datum = static fn (string $d): string => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) === 1 ? $m[3] . '.' . $m[2] . '.' . $m[1] : $d;
$wert = static function (array $w, string $einheit = ''): string {
    $v = (string) ($w['w'] ?? '');
    return $v === '' ? '' : trim(($w['op'] ?? '') . ' ' . Felder::komma($v) . ($einheit !== '' ? ' ' . $einheit : ''));
};
$zahl = static fn (string $v, string $einheit): string => $v === '' ? '' : Felder::komma($v) . ' ' . $einheit;
$jaNein = ['ja' => 'Ja', 'nein' => 'Nein', '' => '–'];
$zeile = static fn (string $t): string => nl2br(View::e($t !== '' ? $t : '–'));
$namen = InbetriebnahmeKatalog::messwerte();
$k = static fn (?string $v): string => $v === null || $v === '' ? '' : Grenzwerte::komma((float) $v);
$titelVon = static fn (array $a, int $nr): string => trim((string) $a['daten']['bezeichnung']) !== '' ? (string) $a['daten']['bezeichnung'] : 'Aggregat ' . $nr;
$aggNr = [];
foreach ($inhalt['aggregate'] as $i => $a) {
    $aggNr[(string) $a['z']] = $i + 1;
}
?>
<div class="bericht-ansicht">
    <div class="card">
        <div class="card-head"><h2>Kopf</h2></div>
        <div class="card-body">
            <dl class="kv">
                <dt>Veranstaltung</dt><dd><?= $zeile(trim($kopf['veranstaltung'] . ($kopf['zeitraum'] !== '' ? "\n" . $kopf['zeitraum'] : ''))) ?></dd>
                <dt>Auftrag / Projekt</dt><dd><?= View::e(trim($kopf['auftrag_nr'] . ($kopf['projekt_nr'] !== '' ? ' / ' . $kopf['projekt_nr'] : '')) ?: '–') ?></dd>
                <dt>Kunde</dt><dd><?= $zeile(trim($kopf['kunde']['firma'] . "\n" . $kopf['kunde']['anschrift'])) ?></dd>
                <dt>Ansprechpartner</dt><dd><?= $zeile(trim(implode("\n", array_filter([$kopf['kunde']['ansprechpartner'], $kopf['kunde']['telefon'], $kopf['kunde']['email']])))) ?></dd>
                <dt>Projektleiter Kunde</dt><dd><?= $zeile($kopf['projektleiter_kunde']) ?></dd>
                <dt>Anlagenverantwortlicher</dt><dd><?= $zeile($kopf['anlagenverantwortlicher']) ?></dd>
                <?php if ($kopf['bereitschaft'] !== ''): ?><dt>Bereitschaft</dt><dd><?= View::e($kopf['bereitschaft']) ?></dd><?php endif; ?>
                <?php if (is_array($kopf['pruefer'] ?? null)): ?>
                    <dt>Prüfer</dt><dd><?= View::e(trim(($kopf['pruefer']['name'] ?? '') . ' · ' . ($kopf['pruefer']['qualifikation'] ?? ''), ' ·')) ?></dd>
                <?php endif; ?>
                <dt>Einsatzort</dt><dd><?= $zeile((string) $kopf['einsatzort']) ?></dd>
                <dt>Prüfung nach</dt><dd><?= View::e(implode(', ', array_merge(array_map(static fn ($n) => (string) ($normen[$n] ?? $n), $inhalt['grundlage']['normen']),
                    $inhalt['grundlage']['sonstige'] !== '' ? [$inhalt['grundlage']['sonstige']] : [])) ?: '–') ?></dd>
                <dt>Grund</dt><dd><?= View::e((string) ($gruende[$inhalt['grundlage']['grund']] ?? '–')) ?></dd>
                <dt>Prüfdatum</dt><dd><?= View::e($datum((string) $kopf['pruefdatum'])) ?><?= $kopf['ort'] !== '' ? ' · ' . View::e($kopf['ort']) : '' ?></dd>
            </dl>
        </div>
    </div>

    <div class="card">
        <div class="card-head"><h2>Stromerzeugungsaggregate</h2><span class="hint"><?= count($inhalt['aggregate']) ?></span></div>
        <?php if (is_array($inhalt['messgeraete'] ?? null) && $inhalt['messgeraete'] !== []): ?>
            <div class="card-body tight small">Messgeräte: <?= View::e(implode('; ', array_map(static fn (array $g): string => trim($g['fabrikat'] . ' ' . $g['typ'])
                . ($g['seriennummer'] !== '' ? ', Nr. ' . $g['seriennummer'] : '') . ($g['kalibriert_bis'] !== '' ? ', kalibriert bis ' . $datum($g['kalibriert_bis']) : '')
                . ($g['norm'] !== '' ? ' (' . $g['norm'] . ')' : ''), $inhalt['messgeraete']))) ?></div>
        <?php endif; ?>
        <div class="table-wrap">
            <table class="tabelle-karten">
                <thead><tr><th>Nr.</th><th>Aggregat</th><th>Typ / Seriennummer</th><th class="num">Leistung</th><th>Netzform</th><th>Bewertung</th></tr></thead>
                <tbody>
                <?php if ($inhalt['aggregate'] === []): ?><tr><td colspan="6" class="muted">Kein Aggregat.</td></tr><?php endif; ?>
                <?php foreach ($inhalt['aggregate'] as $i => $a): ?>
                    <?php $bw = $bewertung['aggregate'][(string) $a['z']] ?? null; [$kl, $tx] = Felder::bewertung((string) ($bw['auto'] ?? ''), (string) $a['pruefer']); ?>
                    <tr>
                        <td data-label="Nr."><?= $i + 1 ?></td>
                        <td data-label="Aggregat"><a href="#ansicht-<?= View::e((string) $a['z']) ?>"><?= View::e($titelVon($a, $i + 1)) ?></a>
                            <?= (string) $a['daten']['kennung'] !== '' ? '<div class="small muted">' . View::e((string) $a['daten']['kennung']) . '</div>' : '' ?></td>
                        <td data-label="Typ / Seriennummer"><?= View::e(trim($a['daten']['hersteller'] . ' ' . $a['daten']['typ']) ?: '–') ?>
                            <?= (string) $a['daten']['seriennummer'] !== '' ? '<div class="small muted">SN ' . View::e((string) $a['daten']['seriennummer']) . '</div>' : '' ?></td>
                        <td data-label="Leistung" class="num"><?= View::e($zahl((string) $a['daten']['leistung_kva'], 'kVA') ?: '–') ?></td>
                        <td data-label="Netzform"><?= View::e((string) $a['netz']['form'] !== '' ? (string) $a['netz']['form'] : '–') ?></td>
                        <td data-label="Bewertung"><span class="bewertung <?= View::e($kl) ?>"><?= View::e($tx) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php foreach ($inhalt['aggregate'] as $i => $a): ?>
        <?php
        $d = $a['daten'];
        $w = $a['w'];
        $bw = $bewertung['aggregate'][(string) $a['z']] ?? null;
        [$kl, $tx] = Felder::bewertung((string) ($bw['auto'] ?? ''), (string) $a['pruefer']);
        $g = (array) ($bw['grenzen'] ?? []);
        $erd = (array) ($bw['erdung'] ?? []);
        $bereich = static fn (string $min, string $max, string $einheit): string => ($g[$min] ?? null) !== null && ($g[$max] ?? null) !== null
            ? $k($g[$min]) . ' … ' . $k($g[$max]) . ' ' . $einheit : '';
        $einphasig = (string) $d['phasen'] === '1';
        $zeilen = [];
        foreach ($einphasig ? ['u1n'] : ['u12', 'u23', 'u31', 'u1n', 'u2n', 'u3n'] as $feld) {
            $ln = in_array($feld, ['u1n', 'u2n', 'u3n'], true) && !$einphasig;
            if ($ln && (string) $w[$feld]['w'] === '') {
                continue;
            }
            $zeilen[] = [$namen[$feld][0], $wert((array) $w[$feld], 'V'), $ln ? $bereich('uln_min', 'uln_max', 'V') : $bereich('u_min', 'u_max', 'V')];
        }
        $zeilen[] = ['Frequenz f (Leerlauf)', $wert((array) $w['f'], 'Hz'), $bereich('f_min', 'f_max', 'Hz')];
        if (!$einphasig || (string) $w['drehfeld'] !== '') {
            $zeilen[] = ['Drehfeld', (string) $w['drehfeld'], 'rechts'];
        }
        $zeilen[] = [$namen['riso'][0], (string) $w['riso']['w'] !== '' ? $wert((array) $w['riso'], 'MΩ') . ((string) $w['riso_u'] !== '' ? ' bei ' . $w['riso_u'] . ' V' : '')
            : ((string) $w['riso_grund'] !== '' ? 'nicht gemessen: ' . $w['riso_grund'] : ''), ($g['riso_min'] ?? null) !== null ? '≥ ' . $k($g['riso_min']) . ' MΩ' : ''];
        if ((string) $w['rpe']['w'] !== '') {
            $zeilen[] = [$namen['rpe'][0], $wert((array) $w['rpe'], 'Ω'), ($g['rpe_max'] ?? null) !== null ? 'Hinweis über ' . $k($g['rpe_max']) . ' Ω' : ''];
        }
        $zeilen[] = [$namen['erdung'][0], (string) $w['erdung']['w'] !== '' ? $wert((array) $w['erdung'], 'Ω') . ((string) $w['erdung_methode'] !== '' ? ' (' . $w['erdung_methode'] . ')' : '') : '',
            (($erd['grenze'] ?? null) !== null ? '≤ ' . $k((string) $erd['grenze']) . ' Ω · ' : '') . (string) ($erd['bezug'] ?? '')];
        if ((string) $a['netz']['rcd']['idn'] !== '' || (string) $w['idelta']['w'] !== '' || (string) $w['ta']['w'] !== '') {
            $zeilen[] = [$namen['idelta'][0], $wert((array) $w['idelta'], 'mA'), Felder::grenzeText('idelta', $g)];
            $zeilen[] = [$namen['ta'][0], $wert((array) $w['ta'], 'ms'), Felder::grenzeText('ta', $g)];
            $zeilen[] = [$namen['ub'][0], $wert((array) $w['ub'], 'V'), Felder::grenzeText('ub', $g)];
        }
        if ((string) $w['u_last']['w'] !== '') {
            $zeilen[] = [$namen['u_last'][0], $wert((array) $w['u_last'], 'V'), ''];
        }
        if ((string) $w['f_last']['w'] !== '') {
            $zeilen[] = [$namen['f_last'][0], $wert((array) $w['f_last'], 'Hz'), ''];
        }
        $rcd = $a['netz']['rcd'];
        ?>
        <div class="card aggregat-ansicht" id="ansicht-<?= View::e((string) $a['z']) ?>">
            <div class="card-head"><h2>Aggregat <?= $i + 1 ?> von <?= count($inhalt['aggregate']) ?>: <?= View::e($titelVon($a, $i + 1)) ?></h2><div class="spacer"></div>
                <span class="bewertung <?= View::e($kl) ?>"><?= View::e($tx) ?></span></div>
            <div class="card-body">
                <dl class="kv">
                    <dt>Kennung</dt><dd><?= View::e((string) $d['kennung'] ?: '–') ?></dd>
                    <dt>Hersteller / Typ</dt><dd><?= View::e(trim($d['hersteller'] . ' ' . $d['typ']) ?: '–') ?></dd>
                    <dt>Seriennummer</dt><dd><?= View::e((string) $d['seriennummer'] ?: '–') ?><?= (string) $d['baujahr'] !== '' ? ' · Baujahr ' . View::e((string) $d['baujahr']) : '' ?></dd>
                    <dt>Leistung</dt><dd><?= View::e(implode(' · ', array_filter([$zahl((string) $d['leistung_kva'], 'kVA'), $zahl((string) $d['leistung_kw'], 'kW'),
                        $zahl((string) $d['spannung'], 'V'), $zahl((string) $d['frequenz'], 'Hz'), (string) $d['phasen'] === '1' ? '1 Phase' : '3 Phasen', $zahl((string) $d['nennstrom'], 'A')])) ?: '–') ?></dd>
                    <dt>Kraftstoff</dt><dd><?= View::e(implode(' · ', array_filter([(string) $d['kraftstoff'], $zahl((string) $d['tank_l'], 'l'), $zahl((string) $d['verbrauch_l_h'], 'l/h')])) ?: '–') ?></dd>
                    <?php if ((string) $d['steuerung'] !== '' || (string) $d['schallpegel'] !== ''): ?>
                        <dt>Steuerung / Schall</dt><dd><?= View::e(implode(' · ', array_filter([(string) $d['steuerung'], $zahl((string) $d['schallpegel'], 'dB(A)')]))) ?></dd>
                    <?php endif; ?>
                    <?php if ((string) $d['anschluesse'] !== ''): ?><dt>Anschlüsse</dt><dd><?= View::e((string) $d['anschluesse']) ?></dd><?php endif; ?>
                    <dt>Aufstellort</dt><dd><?= $zeile((string) $d['aufstellort']) ?></dd>
                    <dt>Netz und Schutz</dt><dd><?= View::e(implode(' · ', array_filter([
                        (string) ($netzformen[$a['netz']['form']] ?? $a['netz']['form']), (string) $a['netz']['erder'] !== '' ? 'Erder: ' . $a['netz']['erder'] : '',
                        (string) $rcd['idn'] !== '' ? trim('RCD ' . $rcd['bez'] . ' ' . ($rcd['in'] !== '' ? Felder::komma((string) $rcd['in']) . ' A/' : '') . Felder::komma((string) $rcd['idn']) . ' mA'
                            . ($rcd['typ'] !== '' ? ' Typ ' . $rcd['typ'] : '') . ($rcd['s'] === '1' ? ' S' : '')) : '',
                        (string) $a['netz']['imd_ran'] !== '' ? 'IMD ' . Felder::komma((string) $a['netz']['imd_ran']) . ' kΩ' : '',
                    ])) ?: '–') ?></dd>
                </dl>

                <div class="grid grid-2 mt">
                    <?php foreach (['besichtigung' => 'Besichtigung', 'erprobung' => 'Erprobung'] as $teil => $name): ?>
                        <div>
                            <h3><?= $name ?></h3>
                            <?php $antworten = array_intersect_key(array_replace(array_fill_keys(array_keys($katalog[$teil]), null), (array) ($a['punkte'][$teil] ?? [])),
                                (array) ($a['punkte'][$teil] ?? [])); ?>
                            <?php if ($antworten === []): ?><p class="muted small mb0">Nichts eingetragen.</p><?php endif; ?>
                            <ul class="liste-schlicht">
                                <?php foreach ($antworten as $s => $zw): ?>
                                    <li><span class="bewertung <?= $zw === 'io' ? 'ok' : ($zw === 'nio' ? 'mangel' : 'entf') ?>"><?= View::e($zustand[$zw] ?? (string) $zw) ?></span>
                                        <?= View::e($punktText($teil, (string) $s)) ?>
                                        <?php if (($a['punkt_bemerkung'][$s] ?? '') !== ''): ?><div class="small muted"><?= View::e((string) $a['punkt_bemerkung'][$s]) ?></div><?php endif; ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="table-wrap">
                <table class="tabelle-karten">
                    <thead><tr><th>Messgröße</th><th class="num">Messwert</th><th>Grenzwert</th></tr></thead>
                    <tbody>
                    <?php foreach ($zeilen as [$name, $mess, $grenze]): ?>
                        <tr><td data-label="Messgröße"><?= View::e($name) ?></td><td data-label="Messwert" class="num"><?= View::e($mess !== '' ? $mess : '–') ?></td>
                            <td data-label="Grenzwert" class="small"><?= View::e($grenze !== '' ? $grenze : '–') ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="card-body">
                <?php if ((string) $w['last_kw'] !== '' || (string) $w['probelauf_min'] !== '' || (string) $w['bh'] !== '' || (string) $w['kraftstoff_stand'] !== ''): ?>
                    <p class="small mb0"><strong>Probelauf und Ablesewerte:</strong> <?= View::e(implode(' · ', array_filter([
                        $zahl((string) $w['last_kw'], 'kW'), (string) $w['probelauf_min'] !== '' ? $w['probelauf_min'] . ' min' : '',
                        (string) $w['bh'] !== '' ? 'Betriebsstunden ' . Felder::komma((string) $w['bh']) . ' h' : '',
                        (string) $w['kraftstoff_stand'] !== '' ? 'Kraftstoff bei Übergabe: ' . $w['kraftstoff_stand'] : '']))) ?></p>
                <?php endif; ?>
                <?php if ((array) ($bw['meldungen'] ?? []) !== []): ?>
                    <ul class="meldungen">
                        <?php foreach ((array) $bw['meldungen'] as $me): ?><li class="<?= View::e((string) $me['stufe']) ?>"><?= View::e((string) $me['text']) ?></li><?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if ((string) $a['begruendung'] !== ''): ?><p class="small muted mb0">Abweichend bewertet: <?= View::e((string) $a['begruendung']) ?></p><?php endif; ?>
                <?php if ((string) $a['bem'] !== ''): ?><p class="small mb0"><?= nl2br(View::e((string) $a['bem'])) ?></p><?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>

    <div class="card">
        <div class="card-head"><h2>Ergebnis</h2></div>
        <div class="card-body">
            <dl class="kv">
                <dt>Betriebsbereit</dt><dd><?= View::e($jaNein[$inhalt['ergebnis']['betriebsbereit']] ?? '–') ?></dd>
                <dt>Mängelfrei</dt><dd><?= View::e($jaNein[$inhalt['ergebnis']['maengelfrei']] ?? '–') ?></dd>
                <?php if ($inhalt['ergebnis']['instand_bis'] !== ''): ?><dt>Instand zu setzen bis</dt><dd><?= View::e($datum($inhalt['ergebnis']['instand_bis'])) ?></dd><?php endif; ?>
                <?php if ($inhalt['ergebnis']['einweisung_an'] !== ''): ?><dt>Eingewiesen</dt><dd><?= View::e($inhalt['ergebnis']['einweisung_an']) ?></dd><?php endif; ?>
                <dt>Nächste Prüfung</dt><dd><?= View::e($inhalt['ergebnis']['naechste'] ?: '–') ?></dd>
            </dl>
            <?php if (($inhalt['texte']['einweisung'] ?? '') !== ''): ?><p class="small muted"><?= View::e((string) $inhalt['texte']['einweisung']) ?></p><?php endif; ?>
            <?php if ($inhalt['maengel'] !== []): ?>
                <h3 class="mt">Mängel</h3>
                <ul class="liste-schlicht">
                    <?php foreach ($inhalt['maengel'] as $m): ?>
                        <li><?= nl2br(View::e((string) $m['text'])) ?><div class="small muted"><?= View::e(implode(' · ', array_filter([
                            ($m['aggregat'] ?? '') !== '' && isset($aggNr[(string) $m['aggregat']]) ? 'Aggregat ' . $aggNr[(string) $m['aggregat']] : '',
                            ($m['frist'] ?? '') !== '' ? 'Frist ' . $datum((string) $m['frist']) : '', ($m['behoben'] ?? '') !== '' ? 'behoben ' . $datum((string) $m['behoben']) : '']))) ?></div></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php if ($inhalt['bemerkungen'] !== ''): ?><h3 class="mt">Bemerkungen</h3><p><?= nl2br(View::e((string) $inhalt['bemerkungen'])) ?></p><?php endif; ?>
        </div>
    </div>

    <?php if (isset($unterschriften) && is_array($unterschriften) && ($unterschriften !== [] || (string) ($bericht['status'] ?? 'entwurf') !== 'entwurf')): ?>
        <?= View::partial('berichte/_unterschriften', ['bericht' => $bericht ?? [], 'inhalt' => $inhalt, 'unterschriften' => $unterschriften,
            'fuerKunde' => !empty($fuerKunde)]) ?>
    <?php endif; ?>
</div>
