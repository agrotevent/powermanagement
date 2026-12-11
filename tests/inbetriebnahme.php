<?php
declare(strict_types=1);

/**
 * Inbetriebnahmeprotokolle „Stromerzeuger“ (Service-Ebene, eigene Instanz):
 * Migration 021 (auch die MySQL-Form durch Lesen), Katalog, Schema
 * (bereinigen nur über z, normal), Grenzwerte (jede Regel an der Grenze),
 * Auswahl (jede ID einzeln, eine Meldung), Vorbelegung (jedes Feld, nie
 * Messwerte, kein Tank), Speichern, Abschluss-Prüfung, Einfrieren und
 * Nummer (gemeinsamer Zähler, Striche in beide Richtungen), Kundenmodus,
 * Korrektur (Art aus dem Inhalt), Integrität (Art im Inhalt maßgeblich),
 * festgehaltene Grenzwerte, Sichtbarkeit, Aufbewahrung,
 * Wartung, Kommandozeile und Lösch-Haken. Das Layout des PDF prüft
 * tests/inbetriebnahme-pdf.php.
 */

require __DIR__ . '/hilfen/instanz.php';
inEigenerInstanz(__FILE__, ['app' => ['timezone' => 'Europe/Berlin']]);
require __DIR__ . '/hilfen/pruefung.php';

use App\Berichte\BerichtPdf;
use App\Berichte\BerichtSchema;
use App\Berichte\BerichtService;
use App\Berichte\Einstellungen;
use App\Berichte\Grenzwerte;
use App\Berichte\InbetriebnahmeGrenzwerte;
use App\Berichte\InbetriebnahmeKatalog;
use App\Berichte\InbetriebnahmeSchema;
use App\Berichte\InbetriebnahmeService;
use App\Berichte\InbetriebnahmeVorbelegung;
use App\Berichte\Kanon;
use App\Berichte\Katalog;
use App\Services\AnlagenService;
use App\Services\BenutzerService;
use App\Services\InventarService;
use App\Services\LeitungService;
use App\Services\SchutzService;
use App\Services\SiteService;
use App\Support\Database;
use App\Support\Zeit;

/** Wie gleich(), aber streng: '100' ist nicht '100.0'. */
function genau(mixed $ist, mixed $soll, string $text): void
{
    pruefe($ist === $soll, $text . ' (ist: ' . var_export($ist, true) . ', soll: ' . var_export($soll, true) . ')');
}

AnlagenService::grundbestand();
$typ = [];
foreach (AnlagenService::steckertypen() as $t) {
    $typ[(string) $t['schluessel']] = (int) $t['id'];
}
$kennung = 'pm-ib-' . bin2hex(random_bytes(3));
$kennwort = 'Pruefung-' . bin2hex(random_bytes(6));
$heute = (new DateTimeImmutable('now', Zeit::zone()))->format('Y-m-d');
$wurzel = dirname(__DIR__);

/** Ein Aggregat mit Werten für die Bewertung. */
$agg = static function (array $aend = []): array {
    $a = InbetriebnahmeSchema::aggregatLeer();
    $a['daten']['spannung'] = '400';
    $a['daten']['phasen'] = '3';
    $a['netz']['form'] = 'TN-S';
    return array_replace_recursive($a, $aend);
};
$p = ['version' => '1', 'u_hinweis' => '0.05', 'u_mangel' => '0.10', 'u_last' => '0.10', 'f_hinweis' => '0.02', 'f_mangel' => '0.10', 'f_last' => '0.02',
    'riso' => ['250' => '1.0', '500' => '1.0', '1000' => '1.0'], 'rcd' => ['i_min' => '0.5', 'i_max' => '1.0', 'ta_max' => '300', 'ta_s_min' => '130', 'ta_s_max' => '500'],
    'ul' => '50', 'erde_generator' => '50', 'rpe_hinweis' => '1.0', 'quelle' => InbetriebnahmeGrenzwerte::QUELLE];
/** Bewertung eines Aggregats: [auto, Codes]. */
$bewerte = static function (array $a) use ($p): array {
    $b = InbetriebnahmeGrenzwerte::aggregat($a, $p);
    return [$b['auto'], array_column($b['meldungen'], 'stufe', 'code')];
};
$mw = static fn (string $w, string $op = ''): array => ['op' => $op, 'w' => $w];

try {
    // ================================================== Migration 021
    genau(Database::scalar("SELECT name FROM migrations WHERE name = '021_inbetriebnahme.sql'"), '021_inbetriebnahme.sql', 'Migration 021 angewandt');
    $spalten = array_column(Database::select('PRAGMA table_info(berichte)'), null, 'name');
    pruefe(isset($spalten['art']) && (int) $spalten['art']['notnull'] === 1 && trim((string) $spalten['art']['dflt_value'], "'") === 'uebergabe',
        'berichte.art: NOT NULL, Vorgabe uebergabe');
    $indizes = array_column(Database::select("SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'bericht_aggregate'"), 'sql', 'name');
    pruefe(isset($indizes['idx_bericht_aggregate'], $indizes['idx_bericht_aggregate_objekt'], $indizes['idx_bericht_aggregate_inventar'], $indizes['idx_bericht_aggregate_o'],
        $indizes['idx_bericht_aggregate_i']) && str_contains((string) $indizes['idx_bericht_aggregate'], 'UNIQUE'), 'bericht_aggregate mit allen Indizes');
    $sql = (string) file_get_contents($wurzel . '/database/migrations/021_inbetriebnahme.sql');
    pruefe(!preg_match('/^\s*--.*;--split/m', $sql), 'MySQL-Form: kein ;--split in Kommentaren');
    preg_match_all('/\{\{([A-Z]+)\}\}/', $sql, $platzhalter);
    genau(array_values(array_diff(array_unique($platzhalter[1]), ['PK', 'ENGINE'])), [], 'MySQL-Form: nur {{PK}} und {{ENGINE}}');
    pruefe(stripos($sql, 'FOREIGN KEY') === false && stripos($sql, 'REFERENCES') === false && stripos($sql, 'AUTOINCREMENT') === false && stripos($sql, 'DROP') === false,
        'MySQL-Form: keine Fremdschlüssel, kein AUTOINCREMENT, kein DROP');
    pruefe(preg_match('/CREATE TABLE bericht_aggregate \([^;]*\)\{\{ENGINE\}\}/s', $sql) === 1, 'MySQL-Form: Tabelle mit {{ENGINE}}');
    $typen = ['bericht_id' => 'INT', 'z' => 'VARCHAR(16)', 'objekt_id' => 'INT', 'inventar_id' => 'INT'];
    preg_match_all('/INDEX \w+ ON bericht_aggregate \(([^)]+)\)/', $sql, $ix);
    $zuLang = [];
    foreach ($ix[1] as $liste) {
        foreach (array_map('trim', explode(',', $liste)) as $s) {
            $t = $typen[$s] ?? '?';
            if (preg_match('/^VARCHAR\((\d+)\)/', $t, $l) === 1 ? (int) $l[1] > 190 : $t !== 'INT') {
                $zuLang[] = $s;
            }
        }
    }
    pruefe(count($ix[1]) === 5 && $zuLang === [], 'MySQL-Form: fünf Indizes, indizierte Spalten nur INT oder VARCHAR bis 190');

    // ================================================== Katalog
    $kurzB = array_keys(array_filter(InbetriebnahmeKatalog::besichtigung(), static fn (array $x): bool => $x['kurz']));
    $kurzE = array_keys(array_filter(InbetriebnahmeKatalog::erprobung(), static fn (array $x): bool => $x['kurz']));
    genau([count($kurzB), count($kurzE)], [10, 7], 'Kurzliste: 10 Punkte Besichtigung (mit Sternpunkt), 7 Erprobung');
    pruefe(in_array('sternpunkt', $kurzB, true) && !in_array('typenschild', $kurzB, true) && !in_array('ueberwachung', $kurzE, true), 'Sternpunkt in der Kurzliste, Typenschild und Überwachung optional');
    genau(array_keys(InbetriebnahmeKatalog::bestaetigungen()), array_keys(Katalog::bestaetigungen()), 'Bestätigungen mit denselben Schlüsseln wie im Übergabebericht');
    genau(array_column(InbetriebnahmeKatalog::bestaetigungen(), 'pflicht'), array_column(Katalog::bestaetigungen(), 'pflicht'), '… und derselben Pflicht');
    genau(Einstellungen::wert('inbetriebnahme.normen'), 'dguv-i-203-032,0100-551,0100-600,dguv-v3', 'Vorgabe der Normen');
    genau(array_keys(InbetriebnahmeKatalog::netzformen()), ['TN-S', 'TN-C-S', 'TT', 'IT', 'schutztrennung'], 'Netzformen ohne TN-C');
    pruefe(str_contains(InbetriebnahmeKatalog::netzformen()['schutztrennung'], 'ungeerdetem Schutzpotentialausgleich'), 'Schutztrennung: mehrere Verbraucher mit ungeerdetem Potentialausgleich');

    // ================================================== Schema
    $leer = InbetriebnahmeSchema::leer();
    pruefe($leer['art'] === 'inbetriebnahme' && $leer['aggregate'] === [] && $leer['ergebnis']['naechste'] === InbetriebnahmeSchema::NAECHSTE
        && mb_strlen(InbetriebnahmeSchema::NAECHSTE) <= 255, 'leer(): Art, keine Aggregate, nächste Prüfung als Konstante');
    $a0 = InbetriebnahmeSchema::aggregatLeer();
    pruefe(preg_match(InbetriebnahmeSchema::ZEILE, $a0['z']) === 1 && $a0['quelle'] === 'hand' && $a0['netz']['form'] === '' && $a0['punkte'] === ['besichtigung' => [], 'erprobung' => []],
        'aggregatLeer(): neuer Schlüssel, von Hand, Netzform leer');
    Kanon::json(InbetriebnahmeSchema::vollstaendig($leer + ['aggregate' => [$a0]]));
    pruefe(true, 'Kanon::json des leeren Inhalts wirft nicht');
    $n = InbetriebnahmeSchema::normal(['z' => 'kaputt!', 'objekt_id' => '17', 'inventar_id' => 'x', 'quelle' => 'boese',
        'daten' => ['leistung_kva' => 100.0, 'tank_l' => 240.0, 'verbrauch_l_h' => 18.5, 'schallpegel' => 95, 'nennstrom' => null, 'spannung' => '', 'baujahr' => '20199',
            'bezeichnung' => "Aggregat\n1\u{202E}", 'phasen' => 1],
        'w' => ['u12' => ['op' => '', 'w' => '0,42']], 'abgeleitet' => ['daten.leistung_kva', 'daten.nennstrom', 'daten.fremd', 'daten.leistung_kva']]);
    genau([$n['daten']['leistung_kva'], $n['daten']['tank_l'], $n['daten']['verbrauch_l_h'], $n['daten']['schallpegel'], $n['daten']['nennstrom'], $n['daten']['spannung'],
        $n['daten']['baujahr'], $n['daten']['bezeichnung'], $n['daten']['phasen']], ['100', '240', '18.5', '95', '', '', '', 'Aggregat 1', '1'],
        'normal(): float und int als Dezimaltext, NULL und leer bleiben leer (nie „0“), Baujahr höchstens 4 Ziffern, Steuerzeichen weg');
    pruefe(preg_match(InbetriebnahmeSchema::ZEILE, $n['z']) === 1 && $n['z'] !== 'kaputt!' && $n['objekt_id'] === '17' && $n['inventar_id'] === '' && $n['quelle'] === 'hand',
        'normal(): Schlüssel, IDs und Quelle geprüft');
    genau($n['abgeleitet'], ['daten.leistung_kva'], 'normal(): abgeleitet nur, was nicht leer ist');
    genau($n['w']['u12'], ['op' => '', 'w' => '0.42'], 'normal(): Messwert mit Komma als Dezimaltext');
    Kanon::json($n);
    pruefe(true, 'Kanon::json einer Vorbelegung wirft nicht (kein Gleitkomma)');

    $alt = $leer;
    $altA = InbetriebnahmeSchema::normal(['z' => 'aalt0001', 'objekt_id' => '17', 'inventar_id' => '23', 'quelle' => 'beide',
        'daten' => ['bezeichnung' => 'G1', 'typ' => 'SG 60'], 'abgeleitet' => ['daten.bezeichnung', 'daten.typ']]);
    $altB = InbetriebnahmeSchema::normal(['z' => 'aalt0002', 'quelle' => 'hand', 'daten' => ['bezeichnung' => 'G2']]);
    $alt['aggregate'] = [$altA, $altB];
    $alt['grenzwerte'] = $p;
    $alt['kopf']['qualifikation'] = 'Elektrofachkraft';
    $roh = ['art' => 'uebergabe', 'schema' => '9', 'grenzwerte' => ['u_mangel' => '0.5'], 'kopf' => ['qualifikation' => 'Gott', 'pruefdatum' => '', 'kunde' => ['quelle' => 'rental']],
        'aggregate' => [
            ['z' => 'aneu0001', 'daten' => ['bezeichnung' => 'eingeschmuggelt']],
            ['z' => 'aalt0001', 'objekt_id' => '999', 'inventar_id' => '998', 'quelle' => 'hand', 'daten' => ['bezeichnung' => 'G1', 'typ' => 'SG 80'],
                'netz' => ['form' => 'IT', 'rcd' => ['typ' => 'Z']], 'punkte' => ['besichtigung' => ['zustand' => 'io', 'fremd' => 'io'], 'erprobung' => ['imd' => 'nein']],
                'punkt_bemerkung' => ['zustand' => 'Kratzer', 'fremd' => 'x'], 'pruefer' => 'io', 'abgeleitet' => ['daten.bezeichnung', 'daten.typ', 'daten.hersteller']],
        ],
        'maengel' => [['text' => 'Wanne fehlt', 'aggregat' => 'aalt0001'], ['text' => 'fremd', 'aggregat' => 'aneu0001'], ['text' => '', 'frist' => '', 'behoben' => '']],
        'rm' => '412'];
    $b = InbetriebnahmeSchema::bereinigen($roh, $alt);
    $i = $b['inhalt'];
    genau([$i['art'], $i['schema'], $i['grenzwerte'], $i['kopf']['qualifikation'], $i['kopf']['kunde']['quelle']], ['inbetriebnahme', '1', $p, 'Elektrofachkraft', 'freitext'],
        'bereinigen: Art, Schema, Grenzwerte und Qualifikation nur vom Server, Kundenquelle nur freitext|bericht');
    genau(array_column($i['aggregate'], 'z'), ['aalt0001', 'aalt0002'], 'bereinigen: unbekanntes z legt nichts an, fehlendes bleibt, gespeicherte Reihenfolge');
    $g1 = $i['aggregate'][0];
    genau([$g1['objekt_id'], $g1['inventar_id'], $g1['quelle']], ['17', '23', 'beide'], 'bereinigen: Server-Felder aus dem gespeicherten Aggregat, fremde IDs wirkungslos');
    genau([$g1['daten']['typ'], $g1['abgeleitet']], ['SG 80', ['daten.bezeichnung']], 'bereinigen: geänderter Wert verliert „aus Anlage“, neue Marke nie aus dem Browser');
    genau([$g1['netz']['form'], $g1['netz']['rcd']['typ'], $g1['punkte'], $g1['punkt_bemerkung'], $g1['pruefer']],
        ['IT', '', ['besichtigung' => ['zustand' => 'io'], 'erprobung' => []], ['zustand' => 'Kratzer'], 'io'], 'bereinigen: Auswahl, Prüfpunkte und Bemerkungen nur aus dem Katalog');
    genau(Kanon::json($i['aggregate'][1]), Kanon::json($altB), 'bereinigen: das fehlende Aggregat bleibt, wie es gespeichert war');
    genau($i['maengel'], [['text' => 'Wanne fehlt', 'aggregat' => 'aalt0001', 'frist' => '', 'behoben' => ''], ['text' => 'fremd', 'aggregat' => '', 'frist' => '', 'behoben' => '']],
        'bereinigen: Mangel an einem unbekannten Aggregat ohne Bezug, leere Mängel fallen weg');
    pruefe(count($b['hinweise']) === 2 && str_contains(implode(' ', $b['hinweise']), '+ Generator hinzufügen'), 'bereinigen: Hinweise zu unbekanntem und fehlendem Aggregat');
    genau($i['kopf']['pruefdatum'], $leer['kopf']['pruefdatum'], 'bereinigen: leeres Prüfdatum → gespeichertes');
    genau(InbetriebnahmeSchema::listenfelder($i + ['kopf' => ['einsatzort' => "Nordwiese\nStraße 1"] + $i['kopf']])['titel'], 'G1, G2', 'Listenfelder: Titel aus den Bezeichnungen');

    // ================================================== Grenzwerte
    genau(InbetriebnahmeGrenzwerte::parameter()['version'], '1', 'Parameter, Fassung 1');
    genau($bewerte($agg())[0], '', 'ohne Werte: auto leer');
    $voll = static fn (array $w = [], array $aend = []): array => $agg(array_replace_recursive(['w' => array_replace([
        'u12' => ['op' => '', 'w' => '400'], 'u23' => ['op' => '', 'w' => '400'], 'u31' => ['op' => '', 'w' => '400'],
        'f' => ['op' => '', 'w' => '50'], 'drehfeld' => 'rechts', 'riso' => ['op' => '>', 'w' => '550'], 'riso_u' => '500',
        'erdung' => ['op' => '', 'w' => '12.4']], $w)], $aend));
    genau($bewerte($voll()), ['hinweis', ['rcd_nachgeschaltet' => 'hinweis']], 'TN-S ohne RCD am Aggregat: Hinweis „Zusatzschutz nachgeschaltet“');
    foreach ([['420', 'ok'], ['420.1', 'hinweis'], ['380', 'ok'], ['379.9', 'hinweis'], ['440', 'hinweis'], ['440.1', 'mangel'], ['360', 'hinweis'], ['359.9', 'mangel']] as [$u, $soll]) {
        $codes = $bewerte($voll(['u12' => $mw($u)]))[1];
        genau($codes['u_u12'] ?? 'ok', $soll, 'U L1-L2 ' . $u . ' V bei 400 V: ' . $soll);
    }
    $ein = static fn (string $u, array $w = []): array => $agg(['daten' => ['phasen' => '1', 'spannung' => '230'],
        'w' => array_replace(['u1n' => ['op' => '', 'w' => $u], 'f' => ['op' => '', 'w' => '50'], 'riso' => ['op' => '>', 'w' => '550'], 'riso_u' => '500'], $w)]);
    foreach ([['241.5', 'ok'], ['241.6', 'hinweis'], ['253', 'hinweis'], ['253.1', 'mangel'], ['207', 'hinweis'], ['206.9', 'mangel']] as [$u, $soll]) {
        genau($bewerte($ein($u))[1]['u_u1n'] ?? 'ok', $soll, 'einphasig: U L1-N ' . $u . ' V bei 230 V: ' . $soll);
    }
    pruefe(!isset($bewerte($ein('230'))[1]['fehlt_u12']) && !isset($bewerte($ein('230'))[1]['fehlt_drehfeld']), 'einphasig: weder U L-L noch Drehfeld Pflicht');
    genau($bewerte($ein('', ['u1n' => $mw('')]))[1]['fehlt_u1n'] ?? null, 'fehlt', 'einphasig: U L1-N Pflicht');
    genau($bewerte($voll(['u1n' => $mw('231')]))[1]['u_u1n'] ?? 'ok', 'ok', 'dreiphasig: U L1-N gegen U/√3 (231 V bei 400 V)');
    genau($bewerte($voll(['u1n' => $mw('245')]))[1]['u_u1n'] ?? 'ok', 'hinweis', 'dreiphasig: U L1-N 245 V über 5 % von 230,9 V');
    foreach ([['51', 'ok'], ['51.1', 'hinweis'], ['52', 'hinweis'], ['55', 'hinweis'], ['55.1', 'mangel'], ['60', 'mangel'], ['49', 'ok'], ['48.9', 'hinweis']] as [$f, $soll]) {
        genau($bewerte($voll(['f' => $mw($f)]))[1]['f'] ?? 'ok', $soll, 'f ' . $f . ' Hz im Leerlauf: ' . $soll);
    }
    pruefe(str_contains(implode(' ', array_column(InbetriebnahmeGrenzwerte::aggregat($voll(['f' => $mw('52')]), $p)['meldungen'], 'text')), 'Statik des Reglers'), 'f-Hinweis nennt die Statik');
    genau([$bewerte($voll(['u_last' => $mw('361')]))[1]['u_last'] ?? 'ok', $bewerte($voll(['u_last' => $mw('300')]))[1]['u_last'] ?? 'ok',
        $bewerte($voll(['f_last' => $mw('49')]))[1]['f_last'] ?? 'ok', $bewerte($voll(['f_last' => $mw('48.9')]))[1]['f_last'] ?? 'ok'],
        ['ok', 'hinweis', 'ok', 'hinweis'], 'unter Last: außerhalb ±10 % bzw. ±2 % nur ein Hinweis, nie ein Mangel');
    $lastText = static fn (array $w): array => array_column(array_values(array_filter(InbetriebnahmeGrenzwerte::aggregat($voll($w), $p)['meldungen'],
        static fn (array $m): bool => in_array($m['code'], ['u_last', 'f_last'], true))), 'text', 'stufe');
    genau([$lastText(['u_last' => $mw('300')]), $lastText(['u_last' => $mw('450', '>')]), $lastText(['u_last' => $mw('400', '>')]), $lastText(['f_last' => $mw('50', '<')]),
        $lastText(['u_last' => $mw('400', '<')])],
        [['hinweis' => 'Spannung unter Last 300 V außerhalb 400 V ± 10 %.'], ['hinweis' => 'Spannung unter Last > 450 V außerhalb 400 V ± 10 %.'],
            ['hinweis' => 'Spannung unter Last > 400 V – ob innerhalb 400 V ± 10 %, bitte selbst prüfen.'],
            ['hinweis' => 'Frequenz unter Last < 50 Hz – ob innerhalb 50 Hz ± 2 %, bitte selbst prüfen.'],
            ['hinweis' => 'Spannung unter Last < 400 V – ob innerhalb 400 V ± 10 %, bitte selbst prüfen.']],
        'unter Last mit Operator: „außerhalb“ nur, wenn es feststeht – sonst „bitte selbst prüfen“ (mit Operator)');
    genau($bewerte($voll(['drehfeld' => 'links']))[1]['drehfeld'] ?? null, 'mangel', 'Linksdrehfeld: Mangel');
    genau($bewerte($voll(['drehfeld' => '']))[1]['fehlt_drehfeld'] ?? null, 'fehlt', 'dreiphasig: Drehfeld Pflicht');
    genau([$bewerte($voll(['riso' => $mw('1.0')]))[1]['riso_klein'] ?? 'ok', $bewerte($voll(['riso' => $mw('0.99')]))[1]['riso_klein'] ?? 'ok',
        $bewerte($voll(['riso' => $mw('0.5', '>')]))[1]['riso_unklar'] ?? 'ok', $bewerte($voll(['riso' => $mw('0.5', '<')]))[1]['riso_klein'] ?? 'ok',
        $bewerte($voll(['riso' => $mw('2'), 'riso_u' => '']))[1]['riso_u_fehlt'] ?? 'ok', $bewerte($voll(['riso' => $mw('0.9'), 'riso_u' => '250']))[1]['riso_klein'] ?? 'ok'],
        ['ok', 'mangel', 'manuell', 'mangel', 'fehlt', 'mangel'], 'R_iso: 1,0 MΩ ok, darunter Mangel, „> 0,5“ selbst bewerten, „< 0,5“ Mangel, ohne Messspannung fehlt, 250 V ebenfalls 1 MΩ');
    genau([$bewerte($voll(['riso' => $mw('')]))[1]['fehlt_riso'] ?? null, $bewerte($voll(['riso' => $mw(''), 'riso_grund' => 'Elektronik nicht trennbar']))[1]['riso_grund'] ?? null],
        ['fehlt', 'info'], 'R_iso leer: fehlt – mit Grund nur eine Info');
    genau([$bewerte($voll(['rpe' => $mw('1.0')]))[1]['rpe_hoch'] ?? 'ok', $bewerte($voll(['rpe' => $mw('1.01')]))[1]['rpe_hoch'] ?? 'ok'], ['ok', 'hinweis'], 'R_PE über 1 Ω: Hinweis');
    $erd = static fn (array $a) => InbetriebnahmeGrenzwerte::aggregat($a, $p)['erdung'];
    genau([$erd($voll(['erdung' => $mw('50')]))['auto'], $erd($voll(['erdung' => $mw('50.1')]))['auto'], $erd($voll(['erdung' => $mw('50.1')]))['basis']],
        ['ok', 'mangel', 'generator'], 'Erdung TN: bis 50 Ω (Generator im TN-System), darüber Mangel');
    $tt = static fn (string $w, string $idn = '30') => $erd($voll(['erdung' => $mw($w)], ['netz' => ['form' => 'TT', 'rcd' => ['idn' => $idn]]]));
    genau([$tt('1666')['auto'], $tt('1667')['auto'], $tt('100')['basis'], $tt('100', '')['auto']], ['ok', 'mangel', 'tt', 'manuell'], 'Erdung TT: R_A · IΔn ≤ U_L, ohne RCD nicht berechenbar');
    genau([$erd($voll(['erdung' => $mw('500')], ['netz' => ['form' => 'IT']]))['auto'], $erd($voll(['erdung' => $mw('500'), 'erdung_basis' => 'generator'], ['netz' => ['form' => 'schutztrennung']]))['basis'],
        $erd($voll(['erdung' => $mw('9'), 'erdung_basis' => 'eigen', 'erdung_grenze' => '10']))['auto'], $erd($voll(['erdung' => $mw('11'), 'erdung_basis' => 'eigen', 'erdung_grenze' => '10']))['auto']],
        ['entf', 'keine', 'ok', 'mangel'], 'Erdung IT ohne Bewertung, Schutztrennung immer „keine“, eigener Grenzwert');
    $rcdA = static fn (array $w, string $s = '0') => $bewerte($voll($w, ['netz' => ['rcd' => ['idn' => '30', 's' => $s]]]))[1];
    genau([$rcdA(['idelta' => $mw('15.1'), 'ta' => $mw('300'), 'ub' => $mw('50')]), $rcdA(['idelta' => $mw('15'), 'ta' => $mw('20')])['idelta'] ?? 'ok',
        $rcdA(['idelta' => $mw('30.1'), 'ta' => $mw('20')])['idelta'] ?? 'ok', $rcdA(['idelta' => $mw('20'), 'ta' => $mw('300.1')])['ta'] ?? 'ok',
        $rcdA(['idelta' => $mw('20'), 'ta' => $mw('20'), 'ub' => $mw('50.1')])['ub'] ?? 'ok', $rcdA([])['rcd_fehlt'] ?? 'ok'],
        [[], 'mangel', 'mangel', 'mangel', 'mangel', 'fehlt'], 'RCD am Aggregat: 0,5·IΔn < IΔ ≤ IΔn, t_A ≤ 300 ms, U_B ≤ U_L; ohne Werte fehlt');
    genau([$rcdA(['idelta' => $mw('20'), 'ta' => $mw('130')], '1')['ta'] ?? 'ok', $rcdA(['idelta' => $mw('20'), 'ta' => $mw('129')], '1')['ta'] ?? 'ok',
        $rcdA(['idelta' => $mw('20'), 'ta' => $mw('500')], '1')['ta'] ?? 'ok', $rcdA(['idelta' => $mw('20'), 'ta' => $mw('501')], '1')['ta'] ?? 'ok'],
        ['ok', 'mangel', 'ok', 'mangel'], 'selektiver RCD: t_A 130–500 ms');
    genau([$rcdA(['idelta' => $mw('20'), 'ta' => $mw('40', '<')]), $rcdA(['idelta' => $mw('20'), 'ta' => $mw('300', '<')]), $rcdA(['idelta' => $mw('20'), 'ta' => $mw('301', '<')])['ta_unklar'] ?? 'ok',
        $rcdA(['idelta' => $mw('20'), 'ta' => $mw('40', '>')])['ta_unklar'] ?? 'ok', $rcdA(['idelta' => $mw('20'), 'ta' => $mw('100', '<')], '1')['ta'] ?? 'ok',
        $rcdA(['idelta' => $mw('20'), 'ta' => $mw('200', '<')], '1')['ta_unklar'] ?? 'ok'],
        [[], [], 'manuell', 'manuell', 'mangel', 'manuell'],
        't_A „< 40“ und „< 300“ ohne Untergrenze: ok; „< 301“ und „> 40“: selbst bewerten; selektiv „< 100“ Mangel, „< 200“ selbst bewerten');
    $it = $bewerte($voll([], ['netz' => ['form' => 'IT']]))[1];
    genau([$it['it'] ?? null, $it['imd_ran'] ?? null, isset($it['rcd_nachgeschaltet']), $bewerte($voll([], ['netz' => ['form' => 'IT', 'imd_ran' => '100']]))[1]['imd_ran'] ?? 'ok'],
        ['info', 'hinweis', false, 'ok'], 'IT: Info, ohne Ansprechwert der Isolationsüberwachung ein Hinweis');
    genau($bewerte($voll([], ['netz' => ['form' => 'schutztrennung']]))[1]['schutztrennung'] ?? null, 'info', 'Schutztrennung: Info');
    genau($bewerte($voll(['f' => $mw('')]))[1]['fehlt_f'] ?? null, 'fehlt', 'f ist Pflicht');
    genau($bewerte($voll(['u23' => $mw('')]))[1]['fehlt_u23'] ?? null, 'fehlt', 'dreiphasig: alle drei U L-L Pflicht');
    genau($bewerte($voll(['u12' => $mw('abc')]))[1]['unlesbar_u12'] ?? null, 'fehlt', 'keine Zahl: fehlt');
    genau($bewerte($voll([], ['daten' => ['spannung' => '']]))[1]['u_nenn'] ?? null, 'fehlt', 'ohne Nennspannung: nicht bewertbar');
    genau(Grenzwerte::stufe([['stufe' => 'hinweis'], ['stufe' => 'mangel'], ['stufe' => 'info']], 'ok'), 'mangel', 'Stufen wie im Übergabebericht');

    // ================================================== Vorbelegung und Auswahl
    $benutzer = [];
    $rollen = [];
    $konto = static function (string $name, string $rolle, array $daten = []) use ($kennung, $kennwort, &$benutzer): int {
        $id = BenutzerService::anlegen($kennung . '-' . $name, $kennwort, $rolle, false);
        if ($daten !== []) {
            Database::update('users', $id, $daten);
        }
        $benutzer[$name] = $id;
        return $id;
    };
    $konto('admin', 'admin', ['full_name' => 'Ada Admin', 'pruefer_qualifikation' => 'Elektrofachkraft']);
    $konto('technik', 'technik', ['full_name' => 'Tom Technik', 'pruefer_qualifikation' => 'Elektrofachkraft für Veranstaltungstechnik']);
    $ohneDq = (int) BenutzerService::rolleSpeichern(null, $kennung . ' ohne Datenquellen', '', ['berichte.view', 'berichte.manage', 'anlagen.view'])['id'];
    $rollen[] = $ohneDq;
    $konto('planer', (string) Database::scalar('SELECT role_key FROM roles WHERE id = ?', [$ohneDq]));
    alsBenutzer($benutzer['admin']);

    $site = SiteService::saveSite(null, ['name' => 'Nordwiese ' . $kennung, 'address' => 'Am Feld 3, 12345 Musterstadt']);
    $etage = SiteService::saveFloor(null, ['site_id' => $site, 'name' => 'Wiese']);
    $fremdSite = SiteService::saveSite(null, ['name' => 'Fremd ' . $kennung]);
    $fremdEtage = SiteService::saveFloor(null, ['site_id' => $fremdSite, 'name' => 'Halle']);
    BenutzerService::freigabeSpeichern(['subject_type' => 'user', 'subject_id' => $benutzer['technik'], 'ziel_art' => 'site', 'ziel_id' => $site, 'darf_bearbeiten' => 1]);
    BenutzerService::freigabeSpeichern(['subject_type' => 'user', 'subject_id' => $benutzer['planer'], 'ziel_art' => 'site', 'ziel_id' => $site, 'darf_bearbeiten' => 1]);
    // Dieselbe Rolle wie technik, am Standort aber nur sehen.
    $konto('seher', 'technik', ['full_name' => 'Sina Seher', 'pruefer_qualifikation' => 'Elektrofachkraft']);
    BenutzerService::freigabeSpeichern(['subject_type' => 'user', 'subject_id' => $benutzer['seher'], 'ziel_art' => 'site', 'ziel_id' => $site, 'darf_bearbeiten' => 0]);

    $genTyp = (int) AnlagenService::speichern(null, ['art' => 'generator', 'name' => $kennung . ' SG 60', 'modell' => 'SG 60', 'hersteller' => 'Musterwerk',
        'nennleistung_kva' => 60, 'nennstrom_a' => 87, 'spannung_v' => 400, 'phasen' => 3, 'ist_vorlage' => 1, 'ohne_anschluesse' => true,
        'eigenschaften' => ['kraftstoff' => 'HVO', 'tank_l' => 240, 'verbrauch_l_h' => '12,5', 'steuerung' => 'DSE 7320', 'schallpegel' => 95]])['id'];
    AnlagenService::anzahlSetzen($genTyp, ['abgang' => [$typ['cee63'] => 1, $typ['cee32'] => 1, $typ['schuko'] => 2]]);
    SchutzService::vorschlagen($genTyp);
    $gen = (int) AnlagenService::speichern(null, ['art' => 'generator', 'name' => $kennung . ' Aggregat 1', 'floor_id' => $etage, 'kennung' => 'G-100-07',
        'hersteller' => 'Muster', 'modell' => 'MG 100', 'seriennummer' => '', 'nennleistung_kva' => 100.0, 'nennstrom_a' => null, 'spannung_v' => 400, 'phasen' => 3,
        'ohne_anschluesse' => true, 'eigenschaften' => ['kraftstoff' => 'Diesel', 'tank_l' => 400, 'verbrauch_l_h' => 22.5]])['id'];
    AnlagenService::anzahlSetzen($gen, ['abgang' => [$typ['cee63'] => 1, $typ['cee32'] => 2]]);
    SchutzService::vorschlagen($gen);
    $gen2 = (int) AnlagenService::speichern(null, ['art' => 'generator', 'name' => $kennung . ' Aggregat 2', 'floor_id' => $etage, 'ohne_anschluesse' => true])['id'];
    $vert = (int) AnlagenService::speichern(null, ['art' => 'verteilung', 'name' => $kennung . ' Verteilung', 'floor_id' => $etage, 'ohne_anschluesse' => true])['id'];
    $tank = (int) AnlagenService::speichern(null, ['art' => 'tank', 'name' => $kennung . ' Tank-GEHEIM', 'floor_id' => $etage, 'eigenschaften' => ['inhalt_l' => '3000']])['id'];
    $schlauch = LeitungService::speichern(null, ['art' => 'kraftstoff', 'floor_id' => $etage, 'name' => $kennung . ' Schlauch', 'von_objekt_id' => $tank,
        'zu_objekt_id' => $gen, 'punkte' => [[10, 10], [20, 20]]]);
    pruefe($schlauch['ok'], 'Kraftstoffschlauch Tank → Aggregat 1');
    $fremdGen = (int) AnlagenService::speichern(null, ['art' => 'generator', 'name' => $kennung . ' fremd', 'floor_id' => $fremdEtage, 'ohne_anschluesse' => true])['id'];
    $unsichtbar = $fremdGen;
    $stueck = (int) InventarService::speichern(null, ['art' => 'generator', 'kennung' => $kennung . '-G60', 'vorlage_id' => $genTyp, 'seriennummer' => 'SN-G60'])['id'];
    $stueck2 = (int) InventarService::speichern(null, ['art' => 'generator', 'kennung' => $kennung . '-G61', 'name' => 'Reserve', 'seriennummer' => 'SN-G61'])['id'];
    $tanksensor = (int) InventarService::speichern(null, ['art' => 'tanksensor', 'kennung' => $kennung . '-TS', 'eigenschaften' => ['prinzip' => 'hydrostatisch', 'feld' => 'u',
        'signal' => '4-20mA-wandler', 'u_bei_4ma' => '2', 'u_bei_20ma' => '10', 'bereich_bis' => '2', 'bereich_einheit' => 'mWS'],
        'messgeraete' => [['geraet' => $kennung . '-uni', 'kanal' => 'voltmeter:100', 'stelle' => 'fuellstand']]])['id'];
    $verteilerStueck = (int) InventarService::speichern(null, ['art' => 'verteilung', 'kennung' => $kennung . '-PD'])['id'];
    pruefe(InventarService::einsetzen($stueck2, $gen2, null, false)['ok'], 'Generator-Stück in Aggregat 2 eingesetzt');

    $alle = static fn (array $e): bool => $e['ok'] ?? false;
    $fremd = static fn (array $e): bool => !($e['ok'] ?? true) && ($e['status'] ?? 0) === 403 && ($e['message'] ?? '') === InbetriebnahmeVorbelegung::FREMD;
    pruefe($fremd(InbetriebnahmeVorbelegung::auswahl($site, [$fremdGen], [], 0)), 'Anlage eines fremden Standorts: dieselbe Meldung');
    pruefe($fremd(InbetriebnahmeVorbelegung::auswahl($site, [$vert], [], 0)), 'Verteilung: dieselbe Meldung');
    pruefe($fremd(InbetriebnahmeVorbelegung::auswahl($site, [$tank], [], 0)), 'Tank: dieselbe Meldung');
    pruefe($fremd(InbetriebnahmeVorbelegung::auswahl($site, [$genTyp], [], 0)), 'Katalog-Typ: dieselbe Meldung');
    pruefe($fremd(InbetriebnahmeVorbelegung::auswahl($site, [$tanksensor === 0 ? -1 : 'x'], [], 0)), 'keine Ganzzahl: dieselbe Meldung');
    pruefe($fremd(InbetriebnahmeVorbelegung::auswahl($site, [], [$tanksensor], 0)), 'Tanksensor aus dem Inventar: dieselbe Meldung');
    pruefe($fremd(InbetriebnahmeVorbelegung::auswahl($site, [], [$verteilerStueck], 0)), 'Verteiler aus dem Inventar: dieselbe Meldung');
    pruefe($fremd(InbetriebnahmeVorbelegung::auswahl($site, [], [999999999], 0)), 'unbekanntes Inventarstück: dieselbe Meldung');
    pruefe($fremd(InbetriebnahmeVorbelegung::auswahl(null, [$gen], [], 0)), 'ohne Standort keine Anlagen');
    alsBenutzer($benutzer['technik']);
    pruefe($fremd(InbetriebnahmeVorbelegung::auswahl($fremdSite, [$unsichtbar], [], 0)), 'unsichtbare Anlage: dieselbe Meldung');
    alsBenutzer($benutzer['planer']);
    pruefe($fremd(InbetriebnahmeVorbelegung::auswahl($site, [], [$stueck], 0)), 'Inventar ohne „Datenquellen ansehen“: dieselbe Meldung');
    pruefe($alle(InbetriebnahmeVorbelegung::auswahl($site, [$gen], [], 0)), 'Anlage ohne „Datenquellen ansehen“ geht');
    alsBenutzer($benutzer['admin']);
    $e = InbetriebnahmeVorbelegung::auswahl($site, [$gen, (string) $gen, $gen2], [$stueck, $stueck2, $stueck], 1);
    pruefe($alle($e) && count($e['aggregate']) === 4, 'doppelte IDs zählen einmal; Anlage mit eingesetztem Stück ein Aggregat; eins von Hand (' . count($e['aggregate'] ?? []) . ')');
    $quellen = array_column($e['aggregate'], 'quelle');
    genau($quellen, ['anlage', 'beide', 'inventar', 'hand'], 'Quellen: Anlage, Anlage mit Stück, Inventar, von Hand');
    genau([$e['aggregate'][1]['objekt_id'], $e['aggregate'][1]['inventar_id']], [(string) $gen2, (string) $stueck2], 'Anlage mit Stück: beide IDs');
    genau(InbetriebnahmeVorbelegung::auswahl($site, [$gen2], [], 0)['aggregate'][0]['inventar_id'] ?? null, (string) $stueck2, 'Anlage gewählt: der Server setzt das Stück dazu');
    $e0 = InbetriebnahmeVorbelegung::auswahl($site, [], [], 0);
    pruefe(!$e0['ok'] && $e0['status'] === 422, 'kein Generator gewählt: abgelehnt');
    $max = InbetriebnahmeVorbelegung::auswahl($site, [$gen], [], 1, ['anzahl' => InbetriebnahmeSchema::MAX_AGGREGATE - 1]);
    pruefe(!$max['ok'] && $max['status'] === 422 && str_contains($max['message'], (string) InbetriebnahmeSchema::MAX_AGGREGATE), 'höchstens ' . InbetriebnahmeSchema::MAX_AGGREGATE . ' Generatoren');
    genau(count(InbetriebnahmeVorbelegung::auswahl($site, [], [], 9)['aggregate']), InbetriebnahmeVorbelegung::VON_HAND_HOECHSTENS, 'von Hand höchstens fünf auf einmal');
    $schon = InbetriebnahmeVorbelegung::auswahl($site, [$gen, $gen2], [], 0, ['objekte' => [$gen], 'inventar' => [$stueck2], 'anzahl' => 2]);
    pruefe(!$schon['ok'] && str_contains($schon['message'], 'schon im Protokoll'), 'was schon im Protokoll steht, wird übergangen');

    // Jedes Feld aus der Anlage
    $ausAnlage = $e['aggregate'][0];
    $d = $ausAnlage['daten'];
    genau([$d['bezeichnung'], $d['kennung'], $d['hersteller'], $d['typ'], $d['seriennummer'], $d['leistung_kva'], $d['nennstrom'], $d['spannung'], $d['phasen'], $d['frequenz'],
        $d['kraftstoff'], $d['tank_l'], $d['verbrauch_l_h'], $d['aufstellort'], $d['anschluesse']],
        [$kennung . ' Aggregat 1', 'G-100-07', 'Muster', 'MG 100', '', '100', '', '400', '3', '50', 'Diesel', '400', '22.5', 'Nordwiese ' . $kennung . ' · Wiese',
            AnlagenService::kurzform($gen)], 'aus der Anlage: jedes Feld, NULL bleibt leer (nie „0“), float und int als Dezimaltext');
    genau([$d['baujahr'], $d['leistung_kw']], ['', ''], 'nie vorbelegt: Baujahr und Wirkleistung');
    $nieWerte = true;
    foreach (InbetriebnahmeSchema::MESSWERTE as $feld) {
        $nieWerte = $nieWerte && $ausAnlage['w'][$feld] === ['op' => '', 'w' => ''];
    }
    pruefe($nieWerte && $ausAnlage['w']['drehfeld'] === '' && $ausAnlage['w']['bh'] === '' && $ausAnlage['w']['kraftstoff_stand'] === '' && $ausAnlage['netz']['form'] === ''
        && $ausAnlage['punkte'] === ['besichtigung' => [], 'erprobung' => []] && $ausAnlage['pruefer'] === 'auto', 'nie vorbelegt: Messwerte, Ablesewerte, Kraftstoffstand, Netzform, Prüfpunkte');
    genau($ausAnlage['w']['riso_u'], '500', 'Messspannung R_iso aus berichte.riso_u');
    pruefe(in_array('daten.kennung', $ausAnlage['abgeleitet'], true) && in_array('daten.frequenz', $ausAnlage['abgeleitet'], true) && !in_array('daten.seriennummer', $ausAnlage['abgeleitet'], true)
        && !in_array('daten.nennstrom', $ausAnlage['abgeleitet'], true), 'abgeleitet: jeder vorbelegte, nicht leere Pfad');
    $oben = array_values(array_filter(SchutzService::liste($gen), static fn (array $s): bool => in_array($s['art'], ['rcd', 'rcbo'], true)));
    usort($oben, static fn (array $x, array $y): int => (int) $x['tiefe'] <=> (int) $y['tiefe']);
    if ($oben !== []) {
        genau([$ausAnlage['netz']['rcd']['bez'], $ausAnlage['netz']['rcd']['idn']], [mb_substr((string) $oben[0]['bezeichnung'], 0, 32), (string) (int) $oben[0]['fehlerstrom_ma']],
            'oberstes RCD aus SchutzService::liste()');
    }
    // Jedes Feld aus dem Inventar (mit Katalog-Typ, float- und int-Eigenschaften)
    $ausInv = $e['aggregate'][2]['daten'];
    genau([$ausInv['bezeichnung'], $ausInv['kennung'], $ausInv['hersteller'], $ausInv['typ'], $ausInv['seriennummer'], $ausInv['leistung_kva'], $ausInv['nennstrom'],
        $ausInv['spannung'], $ausInv['phasen'], $ausInv['kraftstoff'], $ausInv['tank_l'], $ausInv['verbrauch_l_h'], $ausInv['steuerung'], $ausInv['schallpegel'], $ausInv['aufstellort'],
        $ausInv['anschluesse']],
        ['Generator ' . $kennung . '-G60', $kennung . '-G60', 'Musterwerk', 'SG 60', 'SN-G60', '60', '87', '400', '3', 'HVO', '240', '12.5', 'DSE 7320', '95', '', AnlagenService::kurzform($genTyp)],
        'aus dem Inventar: jedes Feld aus Stück und Katalog-Typ, Aufstellort nur bei einem Einsatz');
    $beide = $e['aggregate'][1]['daten'];
    genau([$beide['bezeichnung'], $beide['kennung'], $beide['seriennummer']], [$kennung . ' Aggregat 2', $kennung . '-G61', 'SN-G61'],
        'Anlage mit Stück: die Anlage geht vor (Kennung vom Einsetzen), fehlende Felder aus dem Stück');
    $json = Kanon::json($e['aggregate']);
    pruefe(!str_contains($json, 'Tank-GEHEIM') && !str_contains($json, '"' . $tank . '"') && !str_contains($json, '3000'), 'kein Tank im Inhalt (weder Name noch ID noch Inhalt)');
    $kopfV = InbetriebnahmeVorbelegung::kopf(SiteService::find($site), null);
    genau([$kopfV['kopf']['ort'], $kopfV['kopf']['einsatzort'], $kopfV['kopf']['qualifikation'], $kopfV['grundlage']['grund'], $kopfV['grundlage']['normen'],
        $kopfV['ergebnis']['naechste'], $kopfV['grenzwerte']['version']],
        ['Musterstadt', 'Nordwiese ' . $kennung . "\nAm Feld 3, 12345 Musterstadt", 'Elektrofachkraft', '', ['dguv-i-203-032', '0100-551', '0100-600', 'dguv-v3'],
            InbetriebnahmeSchema::NAECHSTE, '1'], 'Kopf: Ort aus der Anschrift, Einsatzort, Qualifikation, ohne Aufbau kein Grund, Normen, nächste Prüfung, Grenzwerte');

    // ================================================== Anlegen
    $anfrage = static fn (): string => bin2hex(random_bytes(16));
    $version = static fn (int $id): int => (int) BerichtService::find($id)['version'];
    $speichern = static function (int $id, array $inhalt, string $rm = '') use ($version): array {
        return BerichtService::speichern($id, $version($id), json_encode($inhalt, JSON_UNESCAPED_UNICODE), $rm);
    };
    $zeilen = static fn (int $id): array => Database::select('SELECT z, objekt_id, inventar_id FROM bericht_aggregate WHERE bericht_id = ? ORDER BY id', [$id]);
    $geraet = (int) \App\Berichte\Pruefgeraete::speichern(null, ['fabrikat' => $kennung . ' Fluke', 'typ' => '1664 FC', 'seriennummer' => 'DEMO-1',
        'kalibriert_bis' => (new DateTimeImmutable('+1 year', Zeit::zone()))->format('Y-m-d'), 'aktiv' => 1])['id'];
    Einstellungen::speichern(['firma.name' => 'Muster Eventstrom GmbH', 'berichte.ort' => 'Musterstadt']);

    alsBenutzer($benutzer['technik']);
    $fremdAufbau = (int) \App\Services\AufbauService::starten($fremdSite, $kennung . ' fremd')['id'];
    $e = BerichtService::inbetriebnahmeAnlegen($site, $fremdAufbau, [$gen], [], 0);
    pruefe(!$e['ok'] && $e['status'] === 403 && Database::scalar("SELECT COUNT(*) FROM berichte WHERE art = 'inbetriebnahme'") == 0, 'fremder Aufbau: abgelehnt, nichts angelegt');
    $e = BerichtService::inbetriebnahmeAnlegen($fremdSite, null, [], [], 1);
    pruefe(!$e['ok'] && $e['status'] === 403, 'ohne Freigabe am Standort: abgelehnt');
    alsBenutzer($benutzer['seher']);
    pruefe(\App\Auth\Zugriff::siehtStandort($site) && !\App\Auth\Zugriff::darfStandortAendern($site), 'Konto „seher“: sieht den Standort, ohne „bearbeiten“');
    $e = BerichtService::inbetriebnahmeAnlegen($site, null, [$gen], [], 1);
    pruefe(!$e['ok'] && $e['status'] === 403 && Database::scalar("SELECT COUNT(*) FROM berichte WHERE art = 'inbetriebnahme'") == 0,
        'nur sehen am Standort (ohne „bearbeiten“): abgelehnt, nichts angelegt');
    alsBenutzer($benutzer['technik']);
    $e = BerichtService::inbetriebnahmeAnlegen($site, null, [$vert], [], 0);
    pruefe(!$e['ok'] && $e['message'] === InbetriebnahmeVorbelegung::FREMD && Database::scalar("SELECT COUNT(*) FROM berichte WHERE art = 'inbetriebnahme'") == 0,
        'fremde ID: dieselbe Meldung, nichts angelegt');
    $aufbau = (int) \App\Services\AufbauService::starten($site, $kennung . ' Sommerfest')['id'];
    $e = BerichtService::inbetriebnahmeAnlegen(null, $aufbau, [$gen], [$stueck], 0);
    pruefe($e['ok'], 'mit Aufbau angelegt (Standort aus dem Aufbau): ' . $e['message']);
    $ib = (int) $e['id'];
    $b = BerichtService::find($ib);
    genau([$b['art'], BerichtService::art($b), $b['status'], $b['site_id'], $b['aufbau_id'], $b['inhalt']['art'], count($b['inhalt']['aggregate'])],
        ['inbetriebnahme', 'inbetriebnahme', 'entwurf', $site, $aufbau, 'inbetriebnahme', 2], 'Spalte und Inhalt mit Art, zwei Aggregate');
    genau([$b['inhalt']['kopf']['veranstaltung'], $b['inhalt']['grundlage']['grund'], $b['inhalt']['grenzwerte']['version'], $b['inhalt']['messung']['geraete']],
        [$kennung . ' Sommerfest', 'erstinbetriebnahme', '1', []], 'Kopf aus dem Aufbau, Grund Inbetriebnahme, Grenzwerte festgehalten');
    $z1 = (string) $b['inhalt']['aggregate'][0]['z'];
    $z2 = (string) $b['inhalt']['aggregate'][1]['z'];
    genau(array_map(static fn (array $r): array => [$r['z'], $r['objekt_id'] !== null ? (int) $r['objekt_id'] : null, $r['inventar_id'] !== null ? (int) $r['inventar_id'] : null], $zeilen($ib)),
        [[$z1, $gen, null], [$z2, null, $stueck]], 'bericht_aggregate folgt dem Inhalt');
    alsBenutzer($benutzer['seher']);
    $vorherVersion = $version($ib);
    $hinzu = BerichtService::aggregateHinzufuegen($ib, $vorherVersion, [$gen2], [], 1);
    $weg = BerichtService::aggregatEntfernen($ib, $vorherVersion, $z2);
    // Einen Entwurf sieht nur, wer am Standort „bearbeiten“ hat (sichtbar()) – für alle anderen gibt es ihn nicht.
    pruefe(!BerichtService::sichtbar(BerichtService::find($ib)) && $hinzu['status'] === 404 && $weg['status'] === 404 && count($zeilen($ib)) === 2
        && count(BerichtService::find($ib)['inhalt']['aggregate']) === 2 && $version($ib) === $vorherVersion,
        'nur sehen: den Entwurf gibt es nicht (404), Generatoren hinzufügen und entfernen abgelehnt, bericht_aggregate und Inhalt unverändert');
    alsBenutzer($benutzer['technik']);
    genau([$b['titel'], $b['standort_name']], [$kennung . ' Aggregat 1, Generator ' . $kennung . '-G60', 'Nordwiese ' . $kennung], 'Listenfelder: Titel aus den Generatoren, Standort');
    genau(Database::scalar("SELECT details FROM bericht_ereignisse WHERE bericht_id = ? AND ereignis = 'angelegt'", [$ib]), '{"aggregate":2,"art":"inbetriebnahme","aufbau":true}',
        'Ereignis „angelegt“ mit Art und Zahl der Aggregate');
    pruefe(str_contains((string) Database::scalar("SELECT details FROM audit_log WHERE action = 'bericht.create' AND target_id = ?", [(string) $ib]), '"art":"inbetriebnahme"'), 'Audit mit Art');
    pruefe(!BerichtService::inbetriebnahmeAnlegen($site, null, [], [], 0)['ok'], 'ohne Aggregat: abgelehnt');
    genau(BerichtService::kreiseVorbelegen($ib, $version($ib), [$gen])['status'], 422, 'Zeilen ergänzen gibt es nur im Übergabebericht');
    $leerIb = (int) BerichtService::inbetriebnahmeAnlegen(null, null, [], [], 1)['id'];
    genau([BerichtService::find($leerIb)['site_id'], BerichtService::find($leerIb)['inhalt']['aggregate'][0]['quelle']], [null, 'hand'], 'ohne Standort: von Hand');

    // ================================================== Speichern
    $inhalt = BerichtService::find($ib)['inhalt'];
    $inhalt['kopf']['kunde']['firma'] = $kennung . ' Kunde GmbH';
    $inhalt['aggregate'][0]['objekt_id'] = (string) $fremdGen;
    $inhalt['aggregate'][0]['inventar_id'] = (string) $stueck2;
    $inhalt['aggregate'][0]['quelle'] = 'hand';
    $inhalt['aggregate'][0]['netz']['form'] = 'TN-S';
    $inhalt['aggregate'][] = ['z' => 'aneu1234', 'objekt_id' => (string) $gen2, 'daten' => ['bezeichnung' => 'eingeschmuggelt']];
    $inhalt['messung']['geraete'] = [(string) $geraet, '999999'];
    $r = $speichern($ib, $inhalt, '412');
    $b = BerichtService::find($ib);
    pruefe($r['ok'] && $r['status'] === 200 && isset($r['bewertung']['aggregate'][$z1], $r['abschnitte']['aggregate']), 'gespeichert, Antwort mit Bewertung und Abschnitten');
    genau([$b['inhalt']['aggregate'][0]['objekt_id'], $b['inhalt']['aggregate'][0]['inventar_id'], $b['inhalt']['aggregate'][0]['quelle'], count($b['inhalt']['aggregate'])],
        [(string) $gen, '', 'anlage', 2], 'fremde objekt_id, inventar_id und quelle wirkungslos, unbekanntes z legt nichts an');
    genau([$b['rm_projekt_id'], $b['inhalt']['messung']['geraete'], $b['kunde_name'], count($zeilen($ib))], ['', [(string) $geraet], $kennung . ' Kunde GmbH', 2],
        'Vorgangs-Parameter ignoriert, nur aktive Prüfgeräte, bericht_aggregate unverändert');
    pruefe(in_array('Ein Prüfgerät ist nicht (mehr) aktiv und wurde aus dem Bericht genommen.', $r['hinweise'], true), 'Hinweis zum unbekannten Prüfgerät');
    $ohne = $b['inhalt'];
    $ohne['aggregate'] = [$ohne['aggregate'][1]];
    $r = $speichern($ib, $ohne);
    pruefe($r['ok'] && count(BerichtService::find($ib)['inhalt']['aggregate']) === 2 && str_contains(implode(' ', $r['hinweise']), 'fehlte'), 'fehlendes Aggregat bleibt (Hinweis)');
    $alteVersion = $version($ib) - 1;
    genau(BerichtService::speichern($ib, $alteVersion, json_encode($ohne))['status'], 200, 'derselbe Inhalt mit altem Stand vom selben Konto: 200 (verlorene Antwort)');
    $anders = $ohne;
    $anders['bemerkungen'] = 'anders';
    genau(BerichtService::speichern($ib, $alteVersion, json_encode($anders))['status'], 409, 'anderer Inhalt mit altem Stand: 409');
    genau(BerichtService::speichern($ib, $version($ib), str_repeat(' ', InbetriebnahmeSchema::MAX_BYTES + 1))['status'], 422, 'zu groß: 422');
    $abgel = BerichtService::find($ib)['inhalt'];
    $vorherAbg = $abgel['aggregate'][0]['abgeleitet'];
    $abgel['aggregate'][0]['abgeleitet'] = array_values(array_diff($vorherAbg, ['daten.kennung']));
    $abgel['aggregate'][0]['abgeleitet'][] = 'daten.baujahr';
    $speichern($ib, $abgel);
    $nachAbg = BerichtService::find($ib)['inhalt']['aggregate'][0]['abgeleitet'];
    pruefe(!in_array('daten.kennung', $nachAbg, true) && !in_array('daten.baujahr', $nachAbg, true) && in_array('daten.typ', $nachAbg, true), '„aus Anlage“ lässt sich nur entfernen');

    // ================================================== Generatoren hinzufügen und entfernen
    $v = $version($ib);
    genau(BerichtService::aggregateHinzufuegen($ib, $v - 1, [$gen2], [], 0)['status'], 409, 'Hinzufügen mit altem Stand: 409');
    $r = BerichtService::aggregateHinzufuegen($ib, $v, [$gen2, $gen], [$stueck], 1);
    pruefe($r['ok'] && $r['version'] === $v + 1 && str_contains(implode(' ', $r['hinweise']), 'schon im Protokoll'), 'hinzugefügt, was schon da ist übergangen: ' . $r['message']);
    $b = BerichtService::find($ib);
    genau([count($b['inhalt']['aggregate']), count($zeilen($ib)), $b['inhalt']['aggregate'][2]['quelle'], $b['inhalt']['aggregate'][3]['quelle']], [4, 4, 'beide', 'hand'],
        'Aggregat 2 mit Stück und eins von Hand – Inhalt und bericht_aggregate');
    genau(BerichtService::aggregateHinzufuegen($ib, $version($ib), [$vert], [], 0)['message'], InbetriebnahmeVorbelegung::FREMD, 'Hinzufügen mit fremder ID: dieselbe Meldung');
    $leerUb = (int) BerichtService::anlegen($site, null, [])['id'];
    genau(BerichtService::aggregateHinzufuegen($leerUb, $version($leerUb), [$gen2], [], 0)['status'], 404, 'Generatoren nur im Inbetriebnahmeprotokoll');
    $z4 = (string) $b['inhalt']['aggregate'][3]['z'];
    $mit = $b['inhalt'];
    $mit['maengel'] = [['text' => 'Bindemittel fehlt', 'aggregat' => $z4, 'frist' => '', 'behoben' => '']];
    $speichern($ib, $mit);
    genau(BerichtService::aggregatEntfernen($ib, $version($ib), 'aunbekannt')['status'], 404, 'unbekanntes Aggregat: 404');
    genau(BerichtService::aggregatEntfernen($ib, $version($ib) - 1, $z4)['status'], 409, 'Entfernen mit altem Stand: 409');
    $r = BerichtService::aggregatEntfernen($ib, $version($ib), $z4);
    $b = BerichtService::find($ib);
    pruefe($r['ok'] && count($b['inhalt']['aggregate']) === 3 && count($zeilen($ib)) === 3 && $b['inhalt']['maengel'][0]['aggregat'] === ''
        && Database::scalar("SELECT COUNT(*) FROM bericht_ereignisse WHERE bericht_id = ? AND ereignis IN ('aggregat_hinzugefuegt', 'aggregat_entfernt')", [$ib]) == 3,
        'entfernt: Inhalt, bericht_aggregate, Mangel ohne Bezug, Ereignisse');
    alsBenutzer($benutzer['planer']);
    pruefe(BerichtService::find($ib) !== null && BerichtService::aggregateHinzufuegen($ib, $version($ib), [], [$stueck2], 0)['message'] === InbetriebnahmeVorbelegung::FREMD,
        'Inventar ohne „Datenquellen ansehen“ auch beim Hinzufügen abgelehnt');
    alsBenutzer($benutzer['technik']);
    BerichtService::aggregatEntfernen($ib, $version($ib), (string) $b['inhalt']['aggregate'][2]['z']);

    // ================================================== Abschluss-Prüfung
    $codes = static fn (array $l): array => array_column($l, 'feld');
    $pr = BerichtService::abschlussPruefen(BerichtService::find($ib));
    $felder = $codes($pr['fehler']);
    pruefe(in_array('aggregate.' . $z1 . '.w', $felder, true) && in_array('aggregate.' . $z2 . '.netz.form', $felder, true) && in_array('ergebnis.betriebsbereit', $felder, true),
        'Fehler: noch nichts gemessen, Netzform fehlt, Ergebnis fehlt');
    $ok = BerichtService::find($ib)['inhalt'];
    $kurz = static function (): array {
        $p = ['besichtigung' => [], 'erprobung' => []];
        foreach (['besichtigung' => InbetriebnahmeKatalog::besichtigung(), 'erprobung' => InbetriebnahmeKatalog::erprobung()] as $teil => $kat) {
            foreach ($kat as $s => $x) {
                if ($x['kurz']) {
                    $p[$teil][$s] = 'io';
                }
            }
        }
        return $p;
    };
    $werte = ['u12' => $mw('401'), 'u23' => $mw('399'), 'u31' => $mw('400'), 'u1n' => $mw('231'), 'u2n' => $mw(''), 'u3n' => $mw(''), 'f' => $mw('50.2'),
        'drehfeld' => 'rechts', 'riso' => $mw('550', '>'), 'riso_u' => '500', 'rpe' => $mw('0.2'), 'erdung' => $mw('12.4'), 'erdung_methode' => 'Zangenmessung',
        'last_kw' => '40', 'probelauf_min' => '30', 'u_last' => $mw('395'), 'f_last' => $mw('49.8'), 'bh' => '1234.5', 'kraftstoff_stand' => 'voll'];
    foreach ($ok['aggregate'] as $k => $a) {
        $ok['aggregate'][$k]['netz']['form'] = 'TN-S';
        $ok['aggregate'][$k]['netz']['rcd'] = ['bez' => 'F1', 'in' => '125', 'typ' => 'A', 'idn' => '30', 's' => '0'];
        $ok['aggregate'][$k]['w'] = array_replace($a['w'], $werte, ['idelta' => $mw('21'), 'ta' => $mw('24'), 'ub' => $mw('1.2')]);
        $ok['aggregate'][$k]['punkte'] = $kurz();
        $ok['aggregate'][$k]['daten']['hersteller'] = $a['daten']['hersteller'] !== '' ? $a['daten']['hersteller'] : 'Musterwerk';
    }
    $ok['ergebnis']['betriebsbereit'] = 'ja';
    $ok['ergebnis']['maengelfrei'] = 'nein';
    $ok['maengel'] = [];
    $ok['kopf']['ort'] = 'Musterstadt';
    $r = $speichern($ib, $ok);
    $pr = BerichtService::abschlussPruefen(BerichtService::find($ib));
    genau($pr['fehler'], [], 'vollständig: keine Fehler');
    $warn = array_column($pr['warnungen'], 'code');
    sort($warn);
    genau($warn, ['seriennummer:' . $z1], 'Warnung: Seriennummer fehlt an Aggregat 1');
    $fall = static function (callable $aend) use ($ib, $ok, $speichern, $codes): array {
        $i = $ok;
        $aend($i);
        $speichern($ib, $i);
        $pr = BerichtService::abschlussPruefen(BerichtService::find($ib));
        return [$codes($pr['fehler']), array_column($pr['warnungen'], 'code'), $pr];
    };
    [$f] = $fall(static function (array &$i): void { $i['kopf']['kunde']['firma'] = ''; $i['kopf']['ort'] = ''; $i['kopf']['einsatzort'] = ''; $i['grundlage']['grund'] = '';
        $i['grundlage']['normen'] = []; });
    genau(array_values(array_intersect($f, ['kopf.kunde.firma', 'kopf.ort', 'kopf.einsatzort', 'grundlage.grund', 'grundlage.normen'])),
        ['kopf.kunde.firma', 'kopf.ort', 'kopf.einsatzort', 'grundlage.normen', 'grundlage.grund'], 'Fehler: Kunde, Ort, Einsatzort, Grundlage, Grund');
    [$f] = $fall(static function (array &$i) use ($heute): void { $i['kopf']['pruefdatum'] = '1999-01-01'; });
    pruefe(in_array('kopf.pruefdatum', $f, true), 'Fehler: Prüfdatum unplausibel');
    [, $w] = $fall(static function (array &$i): void { $i['kopf']['pruefdatum'] = (new DateTimeImmutable('+3 days', Zeit::zone()))->format('Y-m-d'); });
    pruefe(in_array('pruefdatum_zukunft', $w, true), 'Warnung: Prüfdatum in der Zukunft');
    [, $w] = $fall(static function (array &$i): void { $i['kopf']['pruefdatum'] = (new DateTimeImmutable('-40 days', Zeit::zone()))->format('Y-m-d'); });
    pruefe(in_array('pruefdatum_alt', $w, true), 'Warnung: Prüfdatum über 30 Tage alt');
    [$f] = $fall(static function (array &$i): void { $i['aggregate'][0]['daten']['bezeichnung'] = ''; $i['aggregate'][1]['daten']['typ'] = ''; });
    pruefe(in_array('aggregate.' . $z1 . '.daten.bezeichnung', $f, true) && in_array('aggregate.' . $z2 . '.daten.typ', $f, true), 'Fehler: Bezeichnung, Typ');
    [$f, , $pr] = $fall(static function (array &$i): void { $i['aggregate'][0]['w']['f'] = ['op' => '', 'w' => '']; });
    pruefe(in_array('aggregate.' . $z1 . '.w', $f, true) && str_contains(implode(' ', array_column($pr['fehler'], 'text')), 'f fehlt'), 'Fehler: der erste fehlende Wert');
    [$f] = $fall(static function (array &$i): void { $i['aggregate'][0]['w']['riso'] = ['op' => '>', 'w' => '0.5']; });
    pruefe(in_array('aggregate.' . $z1 . '.pruefer', $f, true), 'Fehler: „selbst bewerten“ ohne Wahl');
    // In der Leiste offen, solange der Prüfer nicht gewählt hat – wie der Abschluss und der Vorschlag (prueferWert()).
    foreach (['auto' => ['offen' => 1, 'mangel' => 0], 'io' => ['offen' => 0, 'mangel' => 0], 'nio' => ['offen' => 0, 'mangel' => 1]] as $wahl => $soll) {
        [$f] = $fall(static function (array &$i) use ($wahl): void { $i['aggregate'][0]['w']['riso'] = ['op' => '>', 'w' => '0.5']; $i['aggregate'][0]['pruefer'] = $wahl;
            $i['aggregate'][0]['begruendung'] = $wahl === 'io' ? 'mit zweitem Gerät nachgemessen' : ''; });
        genau([in_array('aggregate.' . $z1 . '.pruefer', $f, true), BerichtService::abschnitte(BerichtService::find($ib)['inhalt'])['aggregate']], [$wahl === 'auto', $soll],
            'Abschnitt Aggregate: „selbst bewerten“ mit Wahl „' . $wahl . '“ – offen nur ohne Wahl, wie der Abschluss');
    }
    [$f] = $fall(static function (array &$i): void { $i['aggregate'][0]['w']['riso'] = ['op' => '', 'w' => '0.5']; $i['aggregate'][0]['pruefer'] = 'io'; });
    pruefe(in_array('aggregate.' . $z1 . '.begruendung', $f, true) && in_array('ergebnis.betriebsbereit', $f, true) === false, 'Fehler: abweichend bewertet ohne Begründung');
    [$f] = $fall(static function (array &$i): void { $i['aggregate'][0]['w']['riso'] = ['op' => '', 'w' => '0.5']; });
    pruefe(in_array('ergebnis.betriebsbereit', $f, true), 'Fehler: „ja“ trotz Mangel');
    // Ein Mangel (U L1-L2 500 V) bestimmt die Stufe, die Wahl i.O. mit Begründung zählt ihn nicht – fehlende Werte bleiben trotzdem ein Fehler.
    [$f, , $pr] = $fall(static function (array &$i): void { $i['aggregate'][0]['w']['u12'] = ['op' => '', 'w' => '500']; $i['aggregate'][0]['w']['u23'] = ['op' => '', 'w' => ''];
        $i['aggregate'][0]['w']['f'] = ['op' => '', 'w' => '']; $i['aggregate'][0]['pruefer'] = 'io'; $i['aggregate'][0]['begruendung'] = 'Messfehler'; });
    $texte = array_column($pr['fehler'], 'text', 'feld');
    pruefe(in_array('aggregate.' . $z1 . '.w', $f, true) && str_contains((string) ($texte['aggregate.' . $z1 . '.w'] ?? ''), 'f fehlt')
        && !in_array('ergebnis.betriebsbereit', $f, true), 'Fehler: der erste fehlende Wert auch neben einem Mangel (i.O. ersetzt keinen fehlenden Wert)');
    genau(BerichtService::abschnitte(BerichtService::find($ib)['inhalt'])['aggregate'], ['offen' => 1, 'mangel' => 1],
        'Abschnitt Aggregate: das Aggregat mit Mangel und fehlendem Wert zählt auch als offen (wie der Abschluss)');
    [$f] = $fall(static function (array &$i): void { $i['aggregate'][0]['punkte']['besichtigung']['abgas'] = 'nio'; });
    pruefe(in_array('ergebnis.betriebsbereit', $f, true), 'Fehler: „ja“ trotz n.i.O. (Prüfpunkt zählt als Mangel)');
    [$f] = $fall(static function (array &$i): void { unset($i['aggregate'][1]['punkte']['erprobung']['not_aus']); });
    pruefe(in_array('punkte', $f, true), 'Fehler: „ja“ mit unbeantworteter Kurzliste');
    [$f, $w] = $fall(static function (array &$i): void { unset($i['aggregate'][1]['punkte']['erprobung']['not_aus']); $i['ergebnis']['betriebsbereit'] = 'nein'; });
    pruefe(in_array('ergebnis.instand_bis', $f, true) && in_array('punkte_offen', $w, true), 'Fehler: „nein“ ohne Frist und Mängel; Warnung: Kurzliste offen');
    [$f] = $fall(static function (array &$i): void { $i['ergebnis']['maengelfrei'] = 'ja'; $i['maengel'] = [['text' => 'Wanne', 'aggregat' => '', 'frist' => '', 'behoben' => '']]; });
    pruefe(in_array('ergebnis.maengelfrei', $f, true), 'Fehler: „mängelfrei: ja“ widerspricht den Mängeln');
    [$f] = $fall(static function (array &$i): void { $i['messung']['geraete'] = []; });
    pruefe(in_array('messung.geraete', $f, true), 'Fehler: Messwerte ohne Prüfgerät');
    genau(BerichtService::abschnitte(BerichtService::find($ib)['inhalt'])['aggregate'], ['offen' => 1, 'mangel' => 0], 'Abschnitt Aggregate: Messwerte ohne Prüfgerät zählen als offen');
    [$f] = $fall(static function (array &$i): void { $i['aggregate'][0]['netz']['form'] = 'IT'; $i['aggregate'][0]['punkte']['erprobung']['imd'] = 'entf'; });
    pruefe(in_array('aggregate.' . $z1 . '.punkte.erprobung.imd', $f, true), 'Fehler: IT ohne Antwort bei der Isolationsüberwachung');
    [, $w] = $fall(static function (array &$i): void { $i['aggregate'][0]['netz']['rcd'] = ['bez' => '', 'in' => '', 'typ' => '', 'idn' => '', 's' => '0'];
        $i['aggregate'][0]['w']['erdung'] = ['op' => '', 'w' => '']; $i['aggregate'][1]['w']['last_kw'] = ''; });
    pruefe(in_array('erdung_fehlt:' . $z1, $w, true) && in_array('hinweise', $w, true) && in_array('probelauf:' . $z2, $w, true),
        'Warnungen: Erdung fehlt (TN), Hinweise, Probelauf ohne Last');
    Database::update('pruefgeraete', $geraet, ['kalibriert_bis' => '2020-01-01']);
    [, $w] = $fall(static function (array &$i): void {});
    pruefe(in_array('kalibrierung:' . $geraet, $w, true), 'Warnung: Kalibrierung abgelaufen');
    Database::update('pruefgeraete', $geraet, ['kalibriert_bis' => (new DateTimeImmutable('+1 year', Zeit::zone()))->format('Y-m-d')]);
    InventarService::speichern($stueck, ['art' => 'generator', 'kennung' => $kennung . '-G60', 'vorlage_id' => $genTyp, 'seriennummer' => 'SN-G60', 'defekt' => 1]);
    [, $w] = $fall(static function (array &$i): void {});
    pruefe(in_array('defekt:' . $z2, $w, true), 'Warnung: Stück als defekt markiert');
    InventarService::speichern($stueck, ['art' => 'generator', 'kennung' => $kennung . '-G60', 'vorlage_id' => $genTyp, 'seriennummer' => 'SN-G60', 'defekt' => 0]);
    alsBenutzer($benutzer['planer']);
    pruefe(in_array('kopf.qualifikation', $codes(BerichtService::abschlussPruefen(BerichtService::find($ib))['fehler']), true), 'Fehler: keine Qualifikation');
    alsBenutzer($benutzer['technik']);
    // Eine spätere Einstellung ändert ein angelegtes Protokoll nicht (§17.2.6): die Parameter stehen seit dem Anlegen in inhalt.grenzwerte.
    genau(Einstellungen::speichern(['berichte.erde_generator' => '10'])['ok'] ?? false, true, 'Erdung „Generator im TN-System“ jetzt auf 10 Ω gestellt');
    $ok['aggregate'][0]['w']['erdung'] = $mw('30');
    $speichern($ib, $ok);
    $bIb = BerichtService::find($ib);
    $erdIb = BerichtService::bewertung($bIb, $bIb['inhalt'])['aggregate'][$z1]['erdung'];
    genau([InbetriebnahmeGrenzwerte::parameter()['erde_generator'], $bIb['inhalt']['grenzwerte']['erde_generator'], $erdIb['auto'], $erdIb['grenze']], ['10', '50', 'ok', '50'],
        'spätere Einstellung (10 Ω): das angelegte Protokoll bewertet 30 Ω weiter gegen die festgehaltenen 50 Ω');
    genau(BerichtService::abschnitte(BerichtService::find($ib)['inhalt']), ['kopf' => ['offen' => 0, 'mangel' => 0], 'aggregate' => ['offen' => 0, 'mangel' => 0],
        'ergebnis' => ['offen' => 0, 'mangel' => 0]], 'Abschnitte: Kopf, Aggregate, Ergebnis ohne Offenes');

    // ================================================== Einfrieren und Nummer
    $jahr = (int) substr($heute, 0, 4);
    $ubVorher = (int) BerichtService::anlegen($site, null, [])['id'];
    $vorherMax = (int) Database::scalar('SELECT COALESCE(MAX(laufnr), 0) FROM berichte WHERE jahr = ?', [$jahr]);
    $unterschrift = ['striche' => unterschriftStriche(), 'name' => 'Tom Technik', 'ort' => 'Musterstadt', 'anfrage' => $anfrage(), 'warnungen' => ['seriennummer:' . $z1]];
    alsBenutzer($benutzer['planer']);
    genau(BerichtService::prueferUnterschreiben($ib, $version($ib), $unterschrift)['status'], 403, 'ohne Prüfer-Recht: 403');
    alsBenutzer($benutzer['technik']);
    genau(BerichtService::prueferUnterschreiben($ib, $version($ib), ['name' => 'Jemand Anders'] + $unterschrift)['status'], 422, 'Name passt nicht zum Konto: 422');
    $r = BerichtService::prueferUnterschreiben($ib, $version($ib), $unterschrift);
    pruefe($r['ok'], 'als Prüfer unterschrieben: ' . $r['message']);
    $b = BerichtService::find($ib);
    $nummer = sprintf('IB-%d-%04d', $jahr, $vorherMax + 1);
    genau([$b['nummer'], $b['status'], $b['inhalt']['nummer'], $b['inhalt']['art'], (int) $b['laufnr']], [$nummer, 'geprueft', $nummer, 'inbetriebnahme', $vorherMax + 1],
        'Nummer IB-<Jahr>-<laufend>, Art im Inhalt');
    genau($b['inhalt_hash'], Kanon::hash($b['inhalt']), 'inhalt_hash = Kanon-Hash des eingefrorenen Inhalts');
    foreach (['nummer', 'fassung', 'auftragnehmer', 'messgeraete', 'labels', 'texte', 'bewertung'] as $k) {
        pruefe(isset($b['inhalt'][$k]), 'feste Kopie: ' . $k);
    }
    genau([$b['inhalt']['auftragnehmer']['name'], $b['inhalt']['labels']['bestaetigungen']['erhalten'], $b['inhalt']['labels']['netzformen']['IT'] ?? '',
        $b['inhalt']['kopf']['pruefer']['name'], $b['inhalt']['kopf']['pruefer']['konto'], isset($b['inhalt']['kopf']['rental']), isset($b['inhalt']['kopf']['eventworx'])],
        ['Muster Eventstrom GmbH', 'Protokoll erhalten', 'IT (mit Isolationsüberwachung)', 'Tom Technik', 'Tom Technik', false, false],
        'feste Kopien: Firma, Labels des eigenen Katalogs, Prüfer mit Konto, kein Verweis auf einen Vorgang');
    pruefe(str_contains($b['inhalt']['texte']['einweisung'], 'Betanken nur im Stillstand') && $b['inhalt']['texte']['kunde'] === Einstellungen::wert('inbetriebnahme.text_kunde'),
        'Texte aus inbetriebnahme.*');
    pruefe(isset($b['inhalt']['bewertung']['aggregate'][$z1]) && $b['inhalt']['bewertung']['aggregate'][$z1]['auto'] === 'ok', 'Bewertung eingefroren');
    genau([$b['inhalt']['grenzwerte']['erde_generator'], $b['inhalt']['bewertung']['aggregate'][$z1]['erdung']['grenze'], $b['inhalt']['bewertung']['aggregate'][$z1]['erdung']['auto']],
        ['50', '50', 'ok'], 'eingefroren mit den Parametern vom Anlegen (Erdung gegen 50 Ω, nicht gegen die spätere Einstellung)');
    Einstellungen::speichern(['berichte.erde_generator' => '50']);
    $zeile = Database::first("SELECT * FROM bericht_unterschriften WHERE bericht_id = ? AND rolle = 'pruefer'", [$ib]);
    $ketteFn = new ReflectionMethod(BerichtService::class, 'kette');
    genau($zeile['kette_hash'], $ketteFn->invoke(null, $zeile, $nummer, 1), 'Kette mit unverändertem Tag (PM-UB-1)');
    genau(BerichtService::integritaet($ib)['befunde'], [], 'Integrität nach der Prüfer-Unterschrift');
    $wieder = BerichtService::prueferUnterschreiben($ib, $version($ib), $unterschrift);
    pruefe($wieder['ok'] && !empty($wieder['wiederholt']) && (int) $wieder['unterschrift'] === (int) $zeile['id'], 'dieselbe Anfrage noch einmal: dieselbe Unterschrift');
    $ibStriche = (string) Database::scalar("SELECT striche FROM bericht_unterschriften WHERE bericht_id = ? AND rolle = 'pruefer'", [$ib]);
    $ubInhalt = BerichtService::find($ubVorher)['inhalt'];
    // Übergabebericht im selben Jahr: der Zähler ist gemeinsam.
    Database::update('berichte', $ubVorher, ['inhalt' => Kanon::json(array_replace_recursive($ubInhalt, ['kopf' => ['kunde' => ['firma' => 'K'], 'anlage' => ['bezeichnung' => 'A',
        'aufstellort' => 'B']], 'netz' => ['form' => 'TN-S'], 'grundlage' => ['grund' => 'aufbau'], 'ergebnis' => ['entspricht' => 'nein', 'instand_bis' => $heute],
        'bemerkungen' => 'Sichtprüfung'])), 'pruefdatum' => $heute]);
    $warnUb = array_column(BerichtService::abschlussPruefen(BerichtService::find($ubVorher))['warnungen'], 'code');
    genau(BerichtService::abschlussPruefen(BerichtService::find($ubVorher))['fehler'], [], 'der Übergabebericht ist vollständig (sonst prüfte die nächste Zeile nichts)');
    // Dieselben Striche unter einem Übergabebericht: abgelehnt (Unterschrift::stricheBekannt) – mit allem anderen ginge er durch (die Zeile danach).
    $ubDoppelt = BerichtService::prueferUnterschreiben($ubVorher, $version($ubVorher), ['striche' => $ibStriche, 'name' => 'Tom Technik', 'ort' => 'Musterstadt',
        'anfrage' => $anfrage(), 'warnungen' => $warnUb]);
    pruefe(!$ubDoppelt['ok'] && $ubDoppelt['status'] === 422 && str_contains((string) $ubDoppelt['message'], 'gibt es schon') && BerichtService::find($ubVorher)['status'] === 'entwurf',
        'Striche eines Inbetriebnahmeprotokolls unter einem Übergabebericht: 422 „gibt es schon“, bleibt Entwurf – ' . ($ubDoppelt['message'] ?? ''));
    $ru = BerichtService::prueferUnterschreiben($ubVorher, $version($ubVorher), ['striche' => unterschriftStriche(), 'name' => 'Tom Technik', 'ort' => 'Musterstadt',
        'anfrage' => $anfrage(), 'warnungen' => $warnUb]);
    pruefe($ru['ok'] && BerichtService::find($ubVorher)['nummer'] === sprintf('UB-%d-%04d', $jahr, $vorherMax + 2), 'Übergabebericht danach: UB-…-' . sprintf('%04d', $vorherMax + 2)
        . ' (gemeinsamer Zähler) – ' . ($ru['message'] ?? ''));
    genau((int) Database::scalar('SELECT laufnr FROM bericht_nummern WHERE jahr = ?', [$jahr]), $vorherMax + 2, 'bericht_nummern zählt für beide Arten');

    // ================================================== Kundenmodus und Abschluss
    $kundenmodus = \App\Berichte\Kundenmodus::class;
    pruefe($kundenmodus::erlaubt('GET', '/berichte/' . $ib . '/kunde', $ib) && $kundenmodus::erlaubt('GET', '/berichte/' . $ib . '/pdf', $ib)
        && !$kundenmodus::erlaubt('POST', '/berichte/' . $ib . '/aggregate', $ib) && !$kundenmodus::erlaubt('GET', '/berichte/inbetriebnahme/neu', $ib),
        'Kundenmodus: nur Kundenseite und PDF offen, nicht Generatoren hinzufügen');
    $vorschau = BerichtService::pdf(BerichtService::find($ib));
    pruefe(!$vorschau['gespeichert'] && str_starts_with($vorschau['bytes'], '%PDF') && $vorschau['name'] === $nummer . '.pdf', 'Vorschau nach der Prüfer-Unterschrift: nicht gespeichert');
    $r = BerichtService::kundenmodusStarten($ib);
    pruefe($r['ok'], 'Kundenmodus gestartet');
    $kunde = ['striche' => unterschriftStriche(), 'name' => 'Kim Kunde', 'funktion' => 'Produktion', 'ort' => 'Musterstadt', 'anfrage' => $anfrage(),
        'inhalt_hash' => (string) BerichtService::find($ib)['inhalt_hash']];
    $r = BerichtService::kundeUnterschreiben($ib, $kunde + ['bestaetigungen' => ['eingewiesen']]);
    pruefe(!$r['ok'] && $r['status'] === 422 && str_contains($r['message'], 'Protokoll erhalten'), '„Protokoll erhalten“ ist Pflicht (Text aus dem eigenen Katalog)');
    $r = BerichtService::kundeUnterschreiben($ib, $kunde + ['bestaetigungen' => ['erhalten', 'uebernommen', 'fremd']]);
    pruefe($r['ok'], 'Kunde unterschreibt: ' . $r['message']);
    $kundenmodus::beenden();
    $b = BerichtService::find($ib);
    $pdfZeile = Database::first('SELECT * FROM bericht_pdf WHERE bericht_id = ?', [$ib]);
    genau([$b['status'], $pdfZeile['erzeuger'] ?? null], ['abgeschlossen', \App\Berichte\InbetriebnahmePdf::ERZEUGER], 'abgeschlossen, PDF mit Erzeuger pm-ib-pdf-1');
    genau(json_decode((string) Database::scalar("SELECT angaben FROM bericht_unterschriften WHERE bericht_id = ? AND rolle = 'kunde'", [$ib]), true)['bestaetigungen'],
        ['erhalten', 'uebernommen'], 'nur bekannte Bestätigungen');
    $pdfBytes = BerichtService::pdf($b)['bytes'];
    genau(BerichtService::integritaet($ib, true), ['ok' => true, 'eingefroren' => true, 'befunde' => [], 'hinweise' => []], 'Integrität mit Neuerzeugung: dieselben Bytes, Siegel stimmt');
    pruefe(str_contains(BerichtPdf::dateiname($b), $nummer) && !str_contains(BerichtPdf::dateiname($b), 'Kunde'), 'Dateiname nur aus der Nummer');
    genau(BerichtService::speichern($ib, $version($ib), json_encode($ok))['status'], 423, 'nach der Unterschrift: speichern 423');
    genau(BerichtService::aggregateHinzufuegen($ib, $version($ib), [$gen2], [], 0)['status'], 423, 'nach der Unterschrift: Generatoren hinzufügen 423');
    genau(BerichtService::aggregatEntfernen($ib, $version($ib), $z1)['status'], 423, 'nach der Unterschrift: entfernen 423');

    // ================================================== Integrität: maßgeblich ist die Art im Inhalt
    Database::execute("UPDATE berichte SET art = 'uebergabe' WHERE id = ?", [$ib]);
    $i = BerichtService::integritaet($ib, true);
    pruefe(!$i['ok'] && count($i['befunde']) === 1 && str_contains($i['befunde'][0], 'Art des Protokolls passt nicht') && $i['hinweise'] === [],
        'Spalte per SQL auf uebergabe: Befund „Art passt nicht“, neu erzeugt trotzdem mit InbetriebnahmePdf (byte-gleich)');
    pruefe(BerichtService::istInbetriebnahme(BerichtService::find($ib)), 'angezeigt bleibt es ein Inbetriebnahmeprotokoll (inhalt.art)');
    Database::execute("UPDATE berichte SET art = 'inbetriebnahme' WHERE id = ?", [$ib]);
    $rohInhalt = (string) Database::scalar('SELECT inhalt FROM berichte WHERE id = ?', [$ib]);
    $anders = json_decode($rohInhalt, true);
    $anders['aggregate'][0]['w']['f']['w'] = '50';
    Database::execute('UPDATE berichte SET inhalt = ? WHERE id = ?', [Kanon::json($anders), $ib]);
    pruefe(str_contains(implode(' ', BerichtService::integritaet($ib)['befunde']), 'Inhalt verändert'), 'Inhalt verändert: Befund');
    Database::execute('UPDATE berichte SET inhalt = ? WHERE id = ?', [$rohInhalt, $ib]);
    Database::execute("UPDATE bericht_pdf SET erzeuger = 'pm-ib-pdf-0' WHERE bericht_id = ?", [$ib]);
    $i = BerichtService::integritaet($ib, true);
    pruefe(str_contains(implode(' ', $i['befunde']), 'Siegel ungültig'), 'anderer Erzeuger ohne neues Siegel: Siegel ungültig');
    Database::execute('UPDATE bericht_pdf SET erzeuger = ? WHERE bericht_id = ?', [\App\Berichte\InbetriebnahmePdf::ERZEUGER, $ib]);
    genau(BerichtService::integritaet($ib, true)['ok'], true, 'wiederhergestellt');
    $ubIntegritaet = BerichtService::integritaet($ubVorher);
    Database::execute("UPDATE berichte SET art = 'inbetriebnahme' WHERE id = ?", [$ubVorher]);
    pruefe(str_contains(implode(' ', BerichtService::integritaet($ubVorher)['befunde']), 'Art des Protokolls passt nicht') && $ubIntegritaet['ok'],
        'Übergabebericht per SQL auf inbetriebnahme: Befund');
    Database::execute("UPDATE berichte SET art = 'uebergabe' WHERE id = ?", [$ubVorher]);

    // ================================================== Korrektur
    // Die Spalte art des Vorgängers per SQL verfälscht (dort nur ein Befund): die Korrektur nimmt die Art aus dem eingefrorenen Inhalt.
    Database::execute("UPDATE berichte SET art = 'uebergabe' WHERE id = ?", [$ib]);
    $r = BerichtService::korrektur($ib, 'Seriennummer nachgetragen');
    Database::execute("UPDATE berichte SET art = 'inbetriebnahme' WHERE id = ?", [$ib]);
    $k1 = (int) ($r['id'] ?? 0);
    $kb = BerichtService::find($k1);
    pruefe($r['ok'] && $kb['art'] === 'inbetriebnahme' && BerichtService::art($kb) === 'inbetriebnahme' && $kb['inhalt']['art'] === 'inbetriebnahme' && $kb['fassung'] === 2
        && !isset($kb['inhalt']['labels'], $kb['inhalt']['kopf']['pruefer']), 'Korrektur behält die Art – aus dem Inhalt, auch bei verfälschter Spalte des Vorgängers –, Inhalt ohne feste Kopien');
    genau(array_column($zeilen($k1), 'z'), array_column($zeilen($ib), 'z'), 'Korrektur: bericht_aggregate kopiert');
    $korr = $kb['inhalt'];
    $korr['aggregate'][0]['daten']['seriennummer'] = 'SN-NEU';
    $speichern($k1, $korr);
    $nachKorr = BerichtService::find($k1)['inhalt']['aggregate'] ?? [];
    genau([count($nachKorr), $nachKorr[0]['daten']['seriennummer'] ?? null], [count($kb['inhalt']['aggregate']), 'SN-NEU'], 'Korrektur gespeichert: die Aggregate bleiben (Schema der Art)');
    pruefe(count($nachKorr) > 0, '… und es sind welche da');
    $r = BerichtService::prueferUnterschreiben($k1, $version($k1), ['striche' => unterschriftStriche(), 'name' => 'Tom Technik', 'ort' => 'Musterstadt', 'anfrage' => $anfrage(),
        'warnungen' => array_column(BerichtService::abschlussPruefen(BerichtService::find($k1))['warnungen'], 'code')]);
    pruefe($r['ok'] && BerichtService::find($k1)['nummer'] === $nummer . '-K1', 'Korrektur unterschrieben: ' . $nummer . '-K1 – ' . $r['message']);
    pruefe(BerichtService::ohneKunde($k1, 'abwesend', 'Kunde schon abgereist')['ok'] && BerichtService::find($ib)['status'] === 'ersetzt'
        && BerichtService::integritaet($k1, true)['ok'], 'ohne Kunde abgeschlossen: Vorgänger ersetzt, Integrität ok');

    // ================================================== Zurückziehen, Verwerfen, Löschen
    $z = BerichtService::inbetriebnahmeAnlegen($site, null, [$gen], [], 0);
    $zid = (int) $z['id'];
    $zi = BerichtService::find($zid)['inhalt'];
    $zi = array_replace_recursive($zi, ['kopf' => ['kunde' => ['firma' => 'K'], 'ort' => 'Musterstadt'], 'grundlage' => ['grund' => 'umsetzen'],
        'ergebnis' => ['betriebsbereit' => 'nein', 'instand_bis' => $heute],
        'messung' => ['geraete' => [(string) $geraet]]]);
    $zi['aggregate'][0] = array_replace_recursive($zi['aggregate'][0], ['netz' => ['form' => 'IT', 'imd_ran' => '100'], 'w' => $werte, 'punkte' => ['erprobung' => ['imd' => 'io']],
        'daten' => ['seriennummer' => 'SN']]);
    $speichern($zid, $zi);
    $warnZ = array_column(BerichtService::abschlussPruefen(BerichtService::find($zid))['warnungen'], 'code');
    // Umgekehrt: die Striche des eben unterschriebenen Übergabeberichts unter einem Inbetriebnahmeprotokoll – abgelehnt; mit neuen geht es (die Zeile danach).
    $ubStriche = (string) Database::scalar("SELECT striche FROM bericht_unterschriften WHERE bericht_id = ? AND rolle = 'pruefer'", [$ubVorher]);
    $zDoppelt = BerichtService::prueferUnterschreiben($zid, $version($zid), ['striche' => $ubStriche, 'name' => 'Tom Technik', 'ort' => 'Musterstadt', 'anfrage' => $anfrage(),
        'warnungen' => $warnZ]);
    pruefe($ubStriche !== '' && !$zDoppelt['ok'] && $zDoppelt['status'] === 422 && str_contains((string) $zDoppelt['message'], 'gibt es schon')
        && BerichtService::find($zid)['status'] === 'entwurf', 'Striche eines Übergabeberichts unter einem Inbetriebnahmeprotokoll: 422 „gibt es schon“, bleibt Entwurf – '
        . ($zDoppelt['message'] ?? ''));
    $rz = BerichtService::prueferUnterschreiben($zid, $version($zid), ['striche' => unterschriftStriche(), 'name' => 'Tom Technik', 'ort' => 'Musterstadt', 'anfrage' => $anfrage(),
        'warnungen' => $warnZ]);
    pruefe($rz['ok'], 'zweites Protokoll unterschrieben: ' . $rz['message'] . ' ' . json_encode($rz['fehler'] ?? [], JSON_UNESCAPED_UNICODE));
    pruefe(BerichtService::zurueckziehen($zid, 'Netzform falsch')['ok'] && BerichtService::find($zid)['status'] === 'entwurf'
        && BerichtService::find($zid)['inhalt']['art'] === 'inbetriebnahme' && !isset(BerichtService::find($zid)['inhalt']['labels']), 'zurückgezogen: Entwurf mit Art, ohne feste Kopien');
    pruefe(BerichtService::verwerfen($zid, 'doppelt')['ok'] && count($zeilen($zid)) === 1, 'verworfen (Nummer bleibt erklärt), bericht_aggregate bleibt');
    pruefe(BerichtService::loeschen($leerIb)['ok'] && $zeilen($leerIb) === [] && BerichtService::find($leerIb) === null, 'Entwurf ohne Nummer gelöscht – samt bericht_aggregate');

    // ================================================== Sichtbarkeit
    $ohneSite = (int) BerichtService::inbetriebnahmeAnlegen(null, null, [], [$stueck], 0)['id'];
    alsBenutzer($benutzer['planer']);
    pruefe(BerichtService::find($ohneSite) !== null && !BerichtService::sichtbar(BerichtService::find($ohneSite)), 'ohne Standort: nur der Ersteller (oder wer alles sieht)');
    pruefe(BerichtService::sichtbar(BerichtService::find($k1)), 'am Standort mit „bearbeiten“ sichtbar');
    alsBenutzer($benutzer['technik']);
    pruefe(BerichtService::sichtbar(BerichtService::find($ohneSite)), 'der Ersteller sieht es');
    $liste = BerichtService::liste(['art' => 'inbetriebnahme']);
    pruefe($liste !== [] && array_filter($liste, static fn (array $x): bool => $x['art'] !== 'inbetriebnahme') === [] && in_array($k1, array_column($liste, 'id'), true),
        'Liste filtert nach Art');
    pruefe(!in_array($k1, array_column(BerichtService::liste(['art' => 'uebergabe']), 'id'), true), '… und ohne Inbetriebnahmen');

    // ================================================== Aufbewahrung und Wartung
    Database::update('berichte', $ib, ['aufbewahren_bis' => '2000-12-31']);
    Database::update('berichte', $k1, ['aufbewahren_bis' => '2000-12-31']);
    Database::update('berichte', $ohneSite, ['updated_at' => gmdate('c', time() - 200 * 86400)]);
    $meld = BerichtService::wartungHinweise();
    pruefe(count(preg_grep('/^2 Inbetriebnahmeprotokolle über der Aufbewahrungsfrist \(bin\/power berichte:aufbewahrung\)\.$/u', $meld)) === 1
        && count(preg_grep('/^1 Entwurf eines Inbetriebnahmeprotokolls seit 180 Tagen unverändert\.$/u', $meld)) === 1
        && preg_grep('/Übergabeberichte? über der Aufbewahrungsfrist/u', $meld) === [], 'Wartung: Inbetriebnahmeprotokolle getrennt gemeldet: ' . implode(' | ', $meld));
    pruefe(in_array($ib, array_column(BerichtService::faellig(), 'id'), true) && in_array($k1, array_column(BerichtService::faellig(), 'id'), true), 'fällig: die ganze Familie');

    // ================================================== Kommandozeile
    $cli = static function (string ...$argumente) use ($wurzel): array {
        $p = proc_open(array_merge([PHP_BINARY, $wurzel . '/bin/power'], $argumente), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
        $aus = stream_get_contents($rohre[1]) . stream_get_contents($rohre[2]);
        fclose($rohre[1]);
        fclose($rohre[2]);
        return [proc_close($p), (string) $aus];
    };
    [$code, $aus] = $cli('berichte:pruefen', $nummer, '--pdf');
    pruefe($code === 0 && str_contains($aus, 'OK') && str_contains($aus, $nummer . ' (Fassung 1, ersetzt)') && !str_contains($aus, 'Kim Kunde'), 'CLI berichte:pruefen IB-… --pdf: OK');
    $ziel = sys_get_temp_dir() . '/' . $kennung . '-ib.pdf';
    [$code] = $cli('berichte:pdf', $nummer, $ziel);
    pruefe($code === 0 && is_file($ziel) && file_get_contents($ziel) === $pdfBytes, 'CLI berichte:pdf IB-…: die gespeicherten Bytes');
    @unlink($ziel);
    [$code, $aus] = $cli('berichte:aufbewahrung');
    pruefe($code === 0 && str_contains($aus, $nummer) && BerichtService::find($ib) !== null, 'CLI berichte:aufbewahrung zeigt Inbetriebnahmeprotokolle, löscht nichts');
    [$code, $aus] = $cli('hilfe');
    pruefe($code === 0 && str_contains($aus, 'Protokolle (UB/IB) nachrechnen') && str_contains($aus, 'Protokolle (UB/IB) über der Aufbewahrungsfrist')
        && str_contains($aus, 'abgeschlossenen Protokolls (UB/IB)'), 'CLI hilfe: die Befehle der Protokolle gelten für beide Arten (UB/IB)');
    [$code, $aus] = $cli('berichte:pdf', 'IB-1999-9999', sys_get_temp_dir() . '/' . $kennung . '-nie.pdf');
    pruefe($code === 1 && str_contains($aus, 'Ein Protokoll mit dieser Nummer gibt es nicht.') && !is_file(sys_get_temp_dir() . '/' . $kennung . '-nie.pdf'),
        'CLI berichte:pdf mit unbekannter Nummer: Fehler ohne Datei');
    $vorher = count(BerichtService::faellig());
    $geloescht = BerichtService::aufbewahrungLoeschen($ib);
    pruefe(count($geloescht) === 2 && BerichtService::find($ib) === null && BerichtService::find($k1) === null && $zeilen($ib) === [] && $zeilen($k1) === []
        && count(BerichtService::faellig()) === $vorher - 2, 'nach der Frist: die ganze Familie gelöscht, samt bericht_aggregate');

    // ================================================== Lösch-Haken
    $lh = (int) BerichtService::inbetriebnahmeAnlegen($site, null, [$gen2], [$stueck], 0)['id'];
    genau(count($zeilen($lh)), 2, 'Protokoll mit Anlage (samt Stück) und Inventarstück');
    InventarService::beenden((int) InventarService::aktuellerEinsatz($stueck2)['id']);
    pruefe(InventarService::loeschen($stueck2)['ok'], 'Inventarstück gelöscht');
    pruefe(AnlagenService::loeschen($gen2)['ok'] ?? true, 'Anlage gelöscht');
    $nachher = $zeilen($lh);
    genau([count($nachher), $nachher[0]['objekt_id'], $nachher[0]['inventar_id']], [2, null, null], 'Anlage und Stück gelöscht: objekt_id und inventar_id NULL, die Zeile bleibt');
    BerichtService::inbetriebnahmeAnlegen($site, null, [], [], 1);
    SiteService::deleteSite($site);
    pruefe(BerichtService::find($lh) === null && $zeilen($lh) === [], 'Standort gelöscht: Entwurf ohne Nummer weg, samt bericht_aggregate');
} finally {
    alsBenutzer(null);
}

ende('inbetriebnahme');
