<?php
declare(strict_types=1);

/**
 * Inbetriebnahmeprotokolle „Stromerzeuger“ (Service-Ebene, eigene Instanz):
 * Migration 021 (auch die MySQL-Form durch Lesen), Katalog, Schema
 * (bereinigen nur über z, normal), Grenzwerte (jede Regel an der Grenze),
 * Auswahl (jede ID einzeln, eine Meldung), Vorbelegung (jedes Feld, nie
 * Messwerte, kein Tank), Speichern, Abschluss-Prüfung, Einfrieren und
 * Nummer (gemeinsamer Zähler), Kundenmodus, Korrektur, Integrität (Art im
 * Inhalt maßgeblich), Sichtbarkeit und Kundenbereich, Aufbewahrung,
 * Wartung, Kommandozeile und Lösch-Haken. Das Layout des PDF prüft
 * tests/inbetriebnahme-pdf.php.
 */

require __DIR__ . '/hilfen/instanz.php';
inEigenerInstanz(__FILE__, ['app' => ['timezone' => 'Europe/Berlin']]);
require __DIR__ . '/hilfen/pruefung.php';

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
} finally {
    alsBenutzer(null);
}

ende('inbetriebnahme');
