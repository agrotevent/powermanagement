<?php
declare(strict_types=1);

/**
 * PDF der Inbetriebnahmeprotokolle (InbetriebnahmePdf), geprüft mit
 * poppler (pdfinfo, pdffonts, pdftotext, pdfimages): A4, Titel, zwei
 * eingebettete Teilschriften, keine Bilder, Texte (Kopf, Übersicht,
 * Stammdaten, Prüfpunkte, Messwerte mit Komma, Grenzwerte, Ergebnis,
 * Unterschriften, Prüfnachweis), Bewertung je Messwert (ohne Grenzwert
 * „nicht bewertet“, Erdung im IT-System „entfällt“), „abweichend bewertet“
 * nur gegen die Bewertung, Fuß mit Kurz-Prüfsumme und „Blatt x von
 * y“, Tabellenkopf wiederholt, dieselben Bytes, /ID aus dem inhalt_hash,
 * keine Kundendaten in Metadaten und Dateiname; Vorschau, ohne Kunde,
 * Korrektur, 20 Aggregate, kein .notdef. Schreibt nichts in die
 * Datenbank; ohne poppler-utils übersprungen.
 */

require __DIR__ . '/hilfen/pruefung.php';

use App\Berichte\BerichtPdf;
use App\Berichte\Einstellungen;
use App\Berichte\InbetriebnahmeGrenzwerte;
use App\Berichte\InbetriebnahmeKatalog;
use App\Berichte\InbetriebnahmePdf;
use App\Berichte\InbetriebnahmeSchema;
use App\Support\Programm;
use App\Support\Zeit;

$werkzeug = [];
foreach (['pdfinfo', 'pdffonts', 'pdftotext', 'pdfimages'] as $name) {
    $pfad = Programm::finden($name, ['-v']) ?? (is_file('/usr/bin/' . $name) ? '/usr/bin/' . $name : null);
    if ($pfad === null) {
        uebersprungen('inbetriebnahme-pdf', $name . ' (poppler-utils) fehlt');
    }
    $werkzeug[$name] = $pfad;
}

$tmp = sys_get_temp_dir() . '/pm-ib-pdf-' . bin2hex(random_bytes(3));
mkdir($tmp, 0700);
$dateien = [];
$lauf = static function (array $befehl): array {
    $p = proc_open($befehl, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
    if (!is_resource($p)) {
        return ['', 'nicht gestartet', 127];
    }
    $aus = (string) stream_get_contents($rohre[1]);
    $fehler = (string) stream_get_contents($rohre[2]);
    fclose($rohre[1]);
    fclose($rohre[2]);
    return [$aus, $fehler, proc_close($p)];
};
$ablegen = static function (string $name, string $bytes) use ($tmp, &$dateien): string {
    $pfad = $tmp . '/' . $name;
    file_put_contents($pfad, $bytes);
    $dateien[] = $pfad;
    return $pfad;
};
$text = static function (string $pfad, ?int $seite = null, array $bereich = []) use ($lauf, $werkzeug): array {
    $befehl = [$werkzeug['pdftotext'], '-enc', 'UTF-8'];
    if ($seite !== null) {
        array_push($befehl, '-f', (string) $seite, '-l', (string) $seite);
    }
    foreach ($bereich as $k => $v) {
        $befehl[] = '-' . $k;
        if ($v !== '') {   // '' = Schalter ohne Wert (-layout)
            $befehl[] = (string) $v;
        }
    }
    array_push($befehl, $pfad, '-');
    [$aus, $fehler, $rc] = $lauf($befehl);
    return [$aus, trim($fehler), $rc];
};
/** Die Zeilen (mit -layout), die mit $anfang beginnen – je Zeile der Tabelle eine. */
$zeilenMit = static function (string $pfad, string $anfang) use ($text): array {
    [$aus] = $text($pfad, null, ['layout' => '']);
    return array_values(array_map('trim', array_filter(explode("\n", $aus), static fn (string $z): bool => str_starts_with(ltrim($z), $anfang))));
};
$seitenzahl = static function (string $pfad) use ($lauf, $werkzeug): int {
    [$aus] = $lauf([$werkzeug['pdfinfo'], $pfad]);
    return preg_match('/^Pages:\s+(\d+)/m', $aus, $m) === 1 ? (int) $m[1] : 0;
};
$striche = static function (int $versatz): array {
    $s = [];
    for ($zug = 0; $zug < 3; $zug++) {
        $linie = [];
        for ($x = 800; $x <= 9200; $x += 300) {
            $linie[] = [$x, (int) (5000 + 2500 * sin(($x + $versatz) / 700) - $zug * 900)];
        }
        $s[] = $linie;
    }
    return $s;
};

/** Ein eingefrorenes Muster-Protokoll wie nach InbetriebnahmeService::einfrieren(). */
$muster = static function (int $anzahl, array $aend = []) use ($striche): array {
    $i = InbetriebnahmeSchema::leer();
    $i['kopf'] = array_replace($i['kopf'], ['veranstaltung' => 'Sommerfest Müller & Söhne – Bühne Süd', 'zeitraum' => '14.–16.08.2026', 'auftrag_nr' => 'AU-1042',
        'pruefdatum' => '2026-08-14', 'ort' => 'Musterstadt', 'einsatzort' => "Nordwiese\nAm Feld 3, 12345 Musterstadt", 'anlagenverantwortlicher' => 'Arne Anlage',
        'bereitschaft' => '0170 1234567', 'qualifikation' => 'Elektrofachkraft für Veranstaltungstechnik']);
    $i['kopf']['kunde'] = ['firma' => 'Muster <script>(a)\\b GmbH', 'anschrift' => "Äußere Straße 12\n12345 Musterstadt", 'kundennummer' => 'K-77',
        'ansprechpartner' => 'Erika Musterfrau', 'telefon' => '0123 456789', 'email' => 'erika@example.org', 'quelle' => 'freitext'];
    $i['kopf']['pruefer'] = ['user_id' => '3', 'name' => 'Tom Technik', 'qualifikation' => 'Elektrofachkraft für Veranstaltungstechnik', 'konto' => 'Tom Technik'];
    $i['grundlage'] = ['normen' => ['dguv-i-203-032', '0100-551', '0100-600', 'dguv-v3'], 'sonstige' => '', 'grund' => 'erstinbetriebnahme'];
    $i['grenzwerte'] = InbetriebnahmeGrenzwerte::parameter();
    $i['grenzwerte']['ul'] = '50';
    $i['grenzwerte']['erde_generator'] = '50';
    $i['grenzwerte']['rpe_hinweis'] = '1.0';
    for ($n = 1; $n <= $anzahl; $n++) {
        $a = InbetriebnahmeSchema::aggregatLeer();
        $a['z'] = sprintf('a%07d', $n);
        $a['quelle'] = 'anlage';
        $a['objekt_id'] = (string) (100 + $n);
        $a['daten'] = array_replace($a['daten'], ['bezeichnung' => 'Aggregat ' . $n, 'kennung' => 'G-100-' . sprintf('%02d', $n), 'hersteller' => 'Muster',
            'typ' => 'MG 100', 'seriennummer' => 'SN-' . $n, 'baujahr' => '2019', 'leistung_kva' => '100', 'leistung_kw' => '80', 'nennstrom' => '144',
            'kraftstoff' => 'Diesel', 'tank_l' => '400', 'verbrauch_l_h' => '22.5', 'steuerung' => 'DSE 7320', 'schallpegel' => '95',
            'aufstellort' => 'Nordwiese · Wiese', 'anschluesse' => '1× CEE 63 A, 2× CEE 32 A']);
        $a['netz'] = ['form' => $n === 2 ? 'IT' : 'TN-S', 'erder' => 'Staberder', 'rcd' => $n === 2 ? ['bez' => '', 'in' => '', 'typ' => '', 'idn' => '', 's' => '0']
            : ['bez' => 'F1', 'in' => '125', 'typ' => 'A', 'idn' => '30', 's' => '0'], 'imd_ran' => $n === 2 ? '100' : ''];
        foreach (['besichtigung' => InbetriebnahmeKatalog::besichtigung(), 'erprobung' => InbetriebnahmeKatalog::erprobung()] as $teil => $kat) {
            foreach ($kat as $s => $p) {
                if ($p['kurz']) {
                    $a['punkte'][$teil][$s] = 'io';
                }
            }
        }
        $a['punkte']['besichtigung']['auffangwanne'] = 'nio';
        $a['punkte']['erprobung']['rcd'] = $n === 2 ? 'entf' : 'io';
        $a['punkt_bemerkung']['auffangwanne'] = 'Bindemittel fehlt 😀';
        $a['w'] = array_replace($a['w'], ['u12' => ['op' => '', 'w' => '401'], 'u23' => ['op' => '', 'w' => '399.5'], 'u31' => ['op' => '', 'w' => '400'],
            'u1n' => ['op' => '', 'w' => '230.9'], 'f' => ['op' => '', 'w' => '50.2'], 'drehfeld' => 'rechts', 'riso' => ['op' => '>', 'w' => '550'], 'riso_u' => '500',
            'rpe' => ['op' => '', 'w' => '0.21'], 'erdung' => ['op' => '', 'w' => '12.4'], 'erdung_methode' => 'Zangenmessung',
            'idelta' => ['op' => '', 'w' => $n === 2 ? '' : '21'], 'ta' => ['op' => '', 'w' => $n === 2 ? '' : '24'], 'ub' => ['op' => '', 'w' => $n === 2 ? '' : '1.2'],
            'last_kw' => '40', 'probelauf_min' => '30', 'u_last' => ['op' => '', 'w' => '395'], 'f_last' => ['op' => '', 'w' => '49.8'], 'bh' => '1234.5', 'kraftstoff_stand' => 'voll']);
        if ($n === 1) {
            $a['pruefer'] = 'io';
            $a['begruendung'] = 'Wanne nachgerüstet';
            $a['bem'] = 'Abgas Richtung Wald';
        }
        $i['aggregate'][] = $a;
    }
    $i['messung']['geraete'] = ['1'];
    $i['maengel'] = [['text' => 'Bindemittel an Aggregat 1 fehlt', 'aggregat' => 'a0000001', 'frist' => '2026-08-14', 'behoben' => '2026-08-14']];
    $i['bemerkungen'] = 'Ω Δ ≤ ≥ µ ² – „Anführung“';
    $i['ergebnis'] = ['betriebsbereit' => 'ja', 'maengelfrei' => 'nein', 'instand_bis' => '', 'einweisung_an' => 'Erika Musterfrau', 'naechste' => InbetriebnahmeSchema::NAECHSTE];
    $i['auftragnehmer'] = ['name' => 'Muster Eventstrom GmbH', 'zusatz' => 'Mobile Stromversorgung', 'anschrift' => "Muster Eventstrom GmbH\nMusterstraße 1\n12345 Musterstadt",
        'kontakt' => "Tel. 0123 4567-0\ninfo@example.org", 'bank' => "Musterbank\nIBAN DE00 0000 0000 0000 0000 00", 'register' => "Amtsgericht Musterstadt HRB 0000"];
    $i['messgeraete'] = [['id' => '1', 'fabrikat' => 'Fluke', 'typ' => '1664 FC', 'seriennummer' => 'DEMO-0001', 'norm' => 'DIN EN 61557 (VDE 0413)', 'kalibriert_bis' => '2027-03-31']];
    $t = static fn (array $p): string => $p['text'];
    $i['labels'] = ['besichtigung' => array_map($t, InbetriebnahmeKatalog::besichtigung()), 'erprobung' => array_map($t, InbetriebnahmeKatalog::erprobung()),
        'normen' => InbetriebnahmeKatalog::normen(), 'gruende' => InbetriebnahmeKatalog::gruende(), 'netzformen' => InbetriebnahmeKatalog::netzformen(),
        'bestaetigungen' => array_map($t, InbetriebnahmeKatalog::bestaetigungen())];
    $i['texte'] = ['kunde' => Einstellungen::VORGABEN['inbetriebnahme.text_kunde'], 'datenschutz' => '', 'bereitschaft' => '0170 1234567',
        'einweisung' => str_replace('{telefon}', '0170 1234567', Einstellungen::VORGABEN['inbetriebnahme.text_einweisung'])];
    $i['nummer'] = 'IB-2026-0043';
    $i['fassung'] = '1';
    $i = array_replace_recursive($i, $aend);
    $i['bewertung'] = InbetriebnahmeGrenzwerte::alle($i);
    $bericht = ['id' => 43, 'art' => 'inbetriebnahme', 'nummer' => 'IB-2026-0043', 'fassung' => 1, 'status' => 'abgeschlossen', 'inhalt' => $i,
        'inhalt_hash' => hash('sha256', 'ib-muster'), 'abgeschlossen_am' => '2026-08-14T10:20:00+00:00', 'eingefroren_am' => '2026-08-14T10:02:00+00:00', 'korrektur_grund' => ''];
    $unterschriften = [
        'pruefer' => ['rolle' => 'pruefer', 'art' => 'gezeichnet', 'name' => 'Tom Technik', 'funktion' => 'Elektrofachkraft für Veranstaltungstechnik', 'ort' => 'Musterstadt',
            'striche' => $striche(0), 'angaben' => [], 'unterschrieben_am' => '2026-08-14T10:02:00+00:00', 'siegel' => hash('sha256', 'siegel-p'),
            'schluessel_id' => 'ab12cd34', 'username' => 'technik', 'user_id' => '3'],
        'kunde' => ['rolle' => 'kunde', 'art' => 'gezeichnet', 'name' => 'Kim Kunde', 'funktion' => 'Produktionsleitung', 'ort' => 'Musterstadt', 'striche' => $striche(900),
            'angaben' => ['bestaetigungen' => ['erhalten', 'eingewiesen'], 'vorbehalte' => 'Wanne folgt.'], 'unterschrieben_am' => '2026-08-14T10:20:00+00:00',
            'siegel' => hash('sha256', 'siegel-k'), 'schluessel_id' => 'ab12cd34', 'username' => 'technik', 'user_id' => '3'],
    ];
    return [$bericht, $unterschriften];
};

try {
    gleich(InbetriebnahmePdf::ERZEUGER, 'pm-ib-pdf-1', 'eigener Erzeuger');
    pruefe(InbetriebnahmePdf::ERZEUGER !== BerichtPdf::ERZEUGER, 'Erzeuger verschieden vom Übergabebericht');
    [$bericht, $unterschriften] = $muster(2);
    $t0 = hrtime(true);
    $pdf = InbetriebnahmePdf::erzeugen($bericht, $unterschriften, false);
    $dauer = (hrtime(true) - $t0) / 1e6;
    $datei = $ablegen('muster.pdf', $pdf);
    pruefe(str_starts_with($pdf, '%PDF-1.4') && str_ends_with($pdf, "%%EOF\n"), 'Kopf %PDF- und Ende %%EOF');
    pruefe($dauer < 3000, sprintf('erzeugt in %.0f ms', $dauer));
    gleich(InbetriebnahmePdf::erzeugen($bericht, $unterschriften, false), $pdf, 'zweimal erzeugt: dieselben Bytes');
    pruefe(InbetriebnahmePdf::erzeugen(['abgeschlossen_am' => '2026-08-15T10:20:00+00:00'] + $bericht, $unterschriften, false) !== $pdf, 'anderes Abschlussdatum: andere Bytes');
    pruefe(str_contains($pdf, '/ID [<' . substr($bericht['inhalt_hash'], 0, 32) . '>') && str_contains($pdf, '/CreationDate (D:20260814102000Z)'), 'ID aus dem inhalt_hash, CreationDate = Abschluss');
    pruefe(!str_contains($pdf, 'Kim Kunde') && !str_contains($pdf, 'Muster <'), 'keine Klartexte im Datenstrom');
    gleich([InbetriebnahmePdf::dateiname($bericht), InbetriebnahmePdf::dateiname(['id' => 7, 'nummer' => null])], ['IB-2026-0043.pdf', 'Entwurf-7.pdf'], 'Dateiname nur aus der Nummer');

    [$info, $fehler, $rc] = $lauf([$werkzeug['pdfinfo'], $datei]);
    pruefe($rc === 0 && $fehler === '', 'pdfinfo ohne Fehler ' . $fehler);
    $seiten = $seitenzahl($datei);
    pruefe($seiten >= 3, 'mindestens 3 Seiten: Blatt 1 und je Aggregat eine (' . $seiten . ')');
    pruefe(preg_match('/^Title:\s+Inbetriebnahmeprotokoll IB-2026-0043$/mu', $info) === 1, 'Titel „Inbetriebnahmeprotokoll IB-…“');
    pruefe(!str_contains($info, 'Muster <script>') && !str_contains($info, 'Kim Kunde') && !str_contains($info, 'Erika'), 'keine Kundendaten in den Metadaten');
    [$groessen] = $lauf([$werkzeug['pdfinfo'], '-f', '1', '-l', (string) $seiten, $datei]);
    gleich(preg_match_all('/^Page\s+\d+ size:\s+595\.276 x 841\.89 pts/m', $groessen), $seiten, 'jede Seite A4 hoch');
    [$schriften, , $rc] = $lauf([$werkzeug['pdffonts'], $datei]);
    $zeilenSchrift = array_values(array_filter(array_slice(explode("\n", trim($schriften)), 2)));
    pruefe($rc === 0 && count($zeilenSchrift) === 2, 'pdffonts: zwei Schriften (normal, fett)');
    foreach ($zeilenSchrift as $z) {
        pruefe(preg_match('/^[A-Z]{6}\+LiberationSans\S*\s+CID TrueType\s+Identity-H\s+yes\s+yes\s+yes\s/', $z) === 1, 'eingebettet, Teilmenge, Unicode: ' . $z);
    }
    [$bilder] = $lauf([$werkzeug['pdfimages'], '-list', $datei]);
    gleich(count(array_filter(explode("\n", trim($bilder)))), 2, 'pdfimages: keine Bilder');

    [$alles, $fehler, $rc] = $text($datei);
    pruefe($rc === 0 && $fehler === '', 'pdftotext ohne Fehler ' . $fehler);
    $flach = (string) preg_replace('/\s+/u', ' ', $alles);
    foreach (['Inbetriebnahme', 'Stromerzeugungsaggregate', 'Prüfprotokoll Nr. IB-2026-0043', 'Übersicht der Stromerzeugungsaggregate', 'Aggregat 1 von 2: Aggregat 1 · G-100-01',
        'Aggregat 2 von 2', 'Muster MG 100', 'SN SN-1', 'Muster <script>(a)\\b GmbH', 'Sommerfest Müller & Söhne – Bühne Süd', 'Erika Musterfrau', 'Arne Anlage',
        'DGUV Information 203-032', 'Inbetriebnahme am Einsatzort', '100 kVA · 80 kW · 400 V · 50 Hz · dreiphasig · Nennstrom 144 A', 'eingebauter Tank 400 l',
        'Verbrauch 22,5 l/h', 'DSE 7320', '95 dB(A)', 'IT (mit Isolationsüberwachung)', 'Ansprechwert 100 kΩ', 'F1 · 125 A · 30 mA · Typ A',
        'Sternpunktbehandlung passt zur Netzform', 'Leckageschutz', 'Bindemittel fehlt ?', 'Messgröße', 'U L1-L2', '401 V', '399,5 V', '380 … 420 V', '230,9 V',
        '50,2 Hz', '49 … 51 Hz', '> 550 MΩ bei 500 V', '≥ 1 MΩ', '12,4 Ω (Zangenmessung)', '≤ 50 Ω', 'Last 40 kW · Dauer 30 min', 'Betriebsstunden 1234,5 h',
        'Kraftstoff bei Übergabe: voll', 'vom Prüfer bewertet: in Ordnung – Wanne nachgerüstet', 'Abgas Richtung Wald',
        'Die Stromerzeugungsaggregate sind betriebsbereit und können in Betrieb genommen werden', 'Einweisung erfolgt an', InbetriebnahmeSchema::NAECHSTE,
        'Übergabe an den Kunden', 'Protokoll erhalten', 'Betanken nur im Stillstand', 'Kim Kunde', 'Vorbehalte des Kunden: Wanne folgt.',
        'Messgeräte nach DIN EN 61557 (VDE 0413)', 'Fluke 1664 FC, Nr. DEMO-0001, kalibriert bis 31.03.2027', 'Bindemittel an Aggregat 1 fehlt', 'Aggregat 1 · Frist 14.08.2026',
        'Angewandte Grenzwerte und Prüfnachweis', 'Statik des Reglers', 'Prüfsumme des eingefrorenen Inhalts (SHA-256): ' . $bericht['inhalt_hash'],
        'Konto Tom Technik (#3)', 'Ort, Datum: Musterstadt, ' . Zeit::anzeige('2026-08-14T10:20:00+00:00'), 'Ω Δ ≤ ≥ µ ² – „Anführung“', 'Blatt ' . $seiten . ' von ' . $seiten] as $soll) {
        pruefe(str_contains($flach, $soll), 'Text: ' . $soll);
    }
    pruefe(!str_contains($alles, '😀'), 'Emoji wird „?“');
    // Aggregat 1: i.O. gewählt, die Bewertung sagt auch ok – keine Abweichung. Erdung im IT-System (Aggregat 2): ohne Grenzwert, „entfällt“.
    pruefe(!str_contains($flach, 'abweichend'), 'Wahl des Prüfers wie die Bewertung: nirgends „abweichend bewertet“');
    $erdZeilen = $zeilenMit($datei, 'Erdungswiderstand R_E');
    pruefe(count($erdZeilen) === 2 && str_ends_with($erdZeilen[0], 'in Ordnung') && str_contains($erdZeilen[1], 'ohne Grenzwert') && str_ends_with($erdZeilen[1], 'entfällt'),
        'Erdung: TN-S gegen 50 Ω „in Ordnung“, IT ohne Grenzwert „entfällt“ – ' . implode(' | ', $erdZeilen));
    for ($p = 1; $p <= $seiten; $p++) {
        [$fuss] = $text($datei, $p, ['x' => 0, 'y' => 768, 'W' => 596, 'H' => 74]);
        pruefe(str_contains($fuss, 'Muster Eventstrom GmbH') && str_contains($fuss, 'Blatt ' . $p . ' von ' . $seiten)
            && str_contains($fuss, 'Prüfsumme ' . implode(' ', str_split(substr($bericht['inhalt_hash'], 0, 16), 4))), 'Seite ' . $p . ': Fuß mit Firma, Prüfsumme und Blatt');
    }
    // Kein .notdef
    $null = 0;
    if (preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $stroeme) > 0) {
        foreach ($stroeme[1] as $roh) {
            $inhalt = @gzuncompress($roh);
            if (!is_string($inhalt) || !str_contains($inhalt, ' Tj')) {
                continue;
            }
            preg_match_all('/<([0-9A-F]+)> Tj/', $inhalt, $hex);
            foreach ($hex[1] as $h) {
                foreach (str_split($h, 4) as $g) {
                    $null += $g === '0000' ? 1 : 0;
                }
            }
        }
    }
    gleich($null, 0, 'kein Zeichen als .notdef');

    // ================================================== Bewertung je Messwert, abweichend bewertet
    // Aggregat 1: U L1-L2 460 V (Mangel), der Prüfer wählt i.O.; Aggregat 2 (IT): RCD-Werte ohne Grenzwert, der Prüfer wählt n.i.O. bei „ok“.
    [$abw, $abwU] = $muster(2, ['aggregate' => [
        0 => ['w' => ['u12' => ['op' => '', 'w' => '460']]],
        1 => ['pruefer' => 'nio', 'netz' => ['rcd' => ['idn' => '30']], 'w' => ['idelta' => ['op' => '', 'w' => '200'], 'ta' => ['op' => '', 'w' => '900'], 'ub' => ['op' => '', 'w' => '80']]],
    ]]);
    gleich([$abw['inhalt']['bewertung']['aggregate']['a0000001']['auto'], $abw['inhalt']['bewertung']['aggregate']['a0000002']['auto']], ['mangel', 'ok'],
        'Muster: Aggregat 1 Mangel, Aggregat 2 ok (IT – kein Grenzwert für die RCD-Werte)');
    $abwDatei = $ablegen('abweichend.pdf', InbetriebnahmePdf::erzeugen($abw, $abwU, false));
    [$abwText] = $text($abwDatei);
    $abwFlach = (string) preg_replace('/\s+/u', ' ', $abwText);
    pruefe(str_contains($abwFlach, 'in Ordnung (abweichend bewertet)') && str_contains($abwFlach, 'vom Prüfer abweichend bewertet: in Ordnung – Wanne nachgerüstet')
        && str_contains($abwFlach, 'nicht in Ordnung (abweichend bewertet)') && str_contains($abwFlach, 'vom Prüfer abweichend bewertet: nicht in Ordnung'),
        'Wahl gegen die Bewertung (i.O. bei Mangel, n.i.O. bei ok): „abweichend bewertet“ in Übersicht und Bewertung');
    $ohneGrenze = array_merge($zeilenMit($abwDatei, 'Auslösestrom IΔ'), $zeilenMit($abwDatei, 'Auslösezeit t_A'), $zeilenMit($abwDatei, 'Berührungsspannung U_B'));
    $amIt = array_values(array_filter($ohneGrenze, static fn (string $z): bool => str_contains($z, '200 mA') || str_contains($z, '900 ms') || str_contains($z, '80 V')));
    pruefe(count($amIt) === 3 && array_filter($amIt, static fn (string $z): bool => !str_ends_with($z, 'nicht bewertet')) === [],
        'IΔ, t_A und U_B ohne Grenzwert (IT): „nicht bewertet“, nie „in Ordnung“ – ' . implode(' | ', $amIt));
    $u12 = $zeilenMit($abwDatei, 'U L1-L2');
    pruefe(count($u12) === 2 && str_ends_with($u12[0], 'Mangel') && str_ends_with($u12[1], 'in Ordnung'), 'U L1-L2: 460 V Mangel, 401 V in Ordnung');

    // ================================================== Vorschau, ohne Kunde, Korrektur
    $entwurf = $bericht;
    $entwurf['status'] = 'entwurf';
    $entwurf['nummer'] = null;
    $entwurf['inhalt_hash'] = null;
    $entwurf['abgeschlossen_am'] = null;
    $entwurf['eingefroren_am'] = null;
    $entwurf['updated_at'] = '2026-08-14T09:00:00+00:00';
    unset($entwurf['inhalt']['kopf']['pruefer']);
    $ePdf = InbetriebnahmePdf::erzeugen($entwurf, [], true);
    [$eText] = $text($ablegen('entwurf.pdf', $ePdf));
    pruefe(str_contains($eText, 'VORSCHAU – nicht abgeschlossen') && str_contains($eText, 'Entwurf #43') && str_contains($eText, 'noch nicht eingefroren')
        && !str_contains($eText, 'Prüfsumme des eingefrorenen'), 'Vorschau eines Entwurfs: Wasserzeichen, „Entwurf #43“, keine Prüfsumme');
    gleich(InbetriebnahmePdf::erzeugen($entwurf, [], true), $ePdf, 'Vorschau reproduzierbar');
    $vorschau = $bericht;
    $vorschau['status'] = 'geprueft';
    $vorschau['abgeschlossen_am'] = null;
    [$vText] = $text($ablegen('vorschau.pdf', InbetriebnahmePdf::erzeugen($vorschau, ['pruefer' => $unterschriften['pruefer']], true)));
    pruefe(str_contains($vText, 'VORSCHAU – Kundenbestätigung fehlt') && str_contains($vText, 'Unterschrift, Name, Funktion') && !str_contains($vText, 'Kim Kunde'),
        'Vorschau nach der Prüfer-Unterschrift: leerer Kundenblock');
    foreach (['abwesend' => 'Kunde nicht anwesend', 'verweigert' => 'Unterschrift verweigert'] as $art => $wort) {
        $ohne = $unterschriften;
        $ohne['kunde'] = ['art' => $art, 'name' => '', 'funktion' => '', 'ort' => '', 'striche' => [], 'angaben' => ['grund' => 'Kunde auf der Bühne'],
            'unterschrieben_am' => '2026-08-14T10:20:00+00:00', 'siegel' => hash('sha256', 'siegel-o'), 'schluessel_id' => 'ab12cd34', 'username' => 'technik'];
        [$oText] = $text($ablegen('ohne-' . $art . '.pdf', InbetriebnahmePdf::erzeugen($bericht, $ohne, false)));
        $oText = (string) preg_replace('/\s+/u', ' ', $oText);
        pruefe(str_contains($oText, 'Ohne Unterschrift des Kunden: ' . $wort . ' – Kunde auf der Bühne') && str_contains($oText, 'Siegel Kunde (ohne Unterschrift)')
            && !str_contains($oText, 'Übergabe an den Kunden'), 'ohne Kunde (' . $art . '): Grund statt Unterschrift');
    }
    [$korr, $korrU] = $muster(1, ['vorgaenger' => ['nummer' => 'IB-2026-0043', 'fassung' => '1', 'inhalt_hash' => hash('sha256', 'alt'),
        'abgeschlossen_am' => '2026-08-14T10:20:00+00:00', 'grund' => 'Seriennummer berichtigt'], 'nummer' => 'IB-2026-0043-K1', 'fassung' => '2']);
    $korr['nummer'] = 'IB-2026-0043-K1';
    $korr['fassung'] = 2;
    [$kText] = $text($ablegen('korrektur.pdf', InbetriebnahmePdf::erzeugen($korr, $korrU, false)));
    $kText = (string) preg_replace('/\s+/u', ' ', $kText);
    pruefe(str_contains($kText, 'Korrektur (Fassung 2)') && str_contains($kText, 'ersetzt Fassung 1 vom 14.08.2026 (IB-2026-0043)')
        && str_contains($kText, 'Grund: Seriennummer berichtigt') && str_contains($kText, 'IB-2026-0043-K1'), 'Korrektur: Titelzusatz und „ersetzt Fassung 1 vom …“');

    // ================================================== 20 Aggregate
    [$viel, $vielU] = $muster(InbetriebnahmeSchema::MAX_AGGREGATE);
    $t0 = hrtime(true);
    $vielPdf = InbetriebnahmePdf::erzeugen($viel, $vielU, false);
    $dauer = (hrtime(true) - $t0) / 1e6;
    $vielDatei = $ablegen('viel.pdf', $vielPdf);
    $vielSeiten = $seitenzahl($vielDatei);
    [$vText, $vFehler] = $text($vielDatei);
    pruefe($vielSeiten > InbetriebnahmeSchema::MAX_AGGREGATE && $vFehler === '' && str_contains($vText, 'Aggregat 20 von 20') && str_contains($vText, 'Blatt ' . $vielSeiten . ' von ' . $vielSeiten),
        '20 Aggregate: ' . $vielSeiten . ' Seiten, lesbar');
    pruefe($dauer < 10000, sprintf('20 Aggregate in %.0f ms', $dauer));
    $mitKopf = 0;
    $uebersichtSeiten = 0;
    for ($p = 1; $p <= 3; $p++) {
        [$s] = $text($vielDatei, $p);
        if (preg_match('/^\s*Aggregat (1\d|20)\s*$/m', $s) === 1 && !str_contains($s, 'von 20:')) {
            $uebersichtSeiten++;
            $mitKopf += str_contains($s, 'Bezeichnung / Kennung') ? 1 : 0;
        }
    }
    pruefe($uebersichtSeiten >= 1 && $mitKopf === $uebersichtSeiten, 'Übersicht: Tabellenkopf auf jeder Seite der Übersicht (' . $mitKopf . '/' . $uebersichtSeiten . ')');
} finally {
    foreach ($dateien as $d) {
        if (is_file($d)) {
            unlink($d);
        }
    }
    if (is_dir($tmp)) {
        rmdir($tmp);
    }
}

ende('inbetriebnahme-pdf');
