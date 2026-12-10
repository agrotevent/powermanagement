<?php
declare(strict_types=1);

namespace App\Berichte;

use App\Pdf\Schreiber;
use App\Pdf\Tabelle;
use App\Support\Zeit;

/**
 * Das PDF eines Inbetriebnahmeprotokolls „Stromerzeuger“: Blatt 1 mit Kopf,
 * Übersicht der Aggregate, Messgeräten, Mängeln, Ergebnis und
 * Unterschriften, danach je Aggregat eine Seite (Stammdaten, Netz und
 * Schutzmaßnahme, Prüfpunkte, Messwerte mit Grenzwert und Bewertung,
 * Probelauf), am Ende die angewandten Grenzwerte und der Prüfnachweis. Fuß
 * auf jeder Seite: Firmendaten, Nummer, Prüfsumme, „Blatt x von y“.
 *
 * Gebaut nur mit App\Pdf\Schreiber und Tabelle (beide unverändert); die
 * Hilfen für Zeilen, Abschnitte und Unterschriften sind aus BerichtPdf
 * kopiert, damit sich dessen Bytes nie mit diesem Layout ändern. Gelesen
 * wird nur der Inhalt (eingefroren mit seinen festen Kopien bzw. die
 * Vorschau mit den Kopien wie beim Einfrieren) und die Unterschriften –
 * ohne Uhr und Zufall: zweimal erzeugt, dieselben Bytes.
 */
final class InbetriebnahmePdf
{
    /** Kennung dieses Erzeugers – bei jeder Änderung, die die Bytes ändert, hochzählen. */
    public const ERZEUGER = 'pm-ib-pdf-1';

    private const LINKS = 15.0;
    private const RECHTS = 195.0;
    private const BREITE = 180.0;
    private const OBEN = 41.0;
    private const UNTEN = 268.0;
    private const FUSS = 272.0;
    private const LABEL = 45.0;
    private const POLSTER_X = 1.2;
    private const POLSTER_Y = 0.7;
    private const PT = 8.0;

    private const HOCH = ['1' => '¹', '2' => '²', '3' => '³', '4' => '⁴', '5' => '⁵', '6' => '⁶', '7' => '⁷', '8' => '⁸', '9' => '⁹'];

    private Schreiber $pdf;
    /** @var array<string,mixed> vollständiger Inhalt */
    private array $i;
    private float $y = 0.0;
    private string $abschnitt = '';
    /** Zeile unter dem Seitenkopf („Aggregat 2 von 3: …“), leer auf Blatt 1 */
    private string $seitenZeile = '';

    /**
     * @param array<string,mixed> $bericht Zeile aus BerichtService::find() mit dekodiertem Inhalt
     * @param array<string,array<string,mixed>> $unterschriften je Rolle (BerichtService::unterschriften)
     */
    private function __construct(private array $bericht, private array $unterschriften, private bool $vorschau)
    {
        $this->i = InbetriebnahmeSchema::vollstaendig(is_array($bericht['inhalt'] ?? null) ? $bericht['inhalt'] : []);
        if (!is_array($this->i['bewertung'] ?? null)) {
            $this->i['bewertung'] = InbetriebnahmeGrenzwerte::alle($this->i);
        }
    }

    /** Die Bytes des PDF. $vorschau: mit Wasserzeichen, für alles vor dem Abschluss. */
    public static function erzeugen(array $bericht, array $unterschriften, bool $vorschau): string
    {
        return (new self($bericht, $unterschriften, $vorschau))->bauen();
    }

    /** Dateiname ohne Kundennamen – wie beim Übergabebericht nur aus der Nummer. */
    public static function dateiname(array $bericht): string
    {
        return BerichtPdf::dateiname($bericht);
    }

    private function bauen(): string
    {
        $firma = $this->firma();
        $this->pdf = new Schreiber([
            'Title'   => 'Inbetriebnahmeprotokoll ' . $this->nummer(),
            'Author'  => $firma['name'],
            'Subject' => 'Inbetriebnahmeprotokoll Stromerzeuger' . ((int) ($this->bericht['fassung'] ?? 1) > 1 ? ' – Korrektur (Fassung ' . (int) $this->bericht['fassung'] . ')' : '')
                . ($this->vorschau ? ' – Vorschau' : ''),
        ]);
        if ($this->vorschau) {
            $this->pdf->wasserzeichen($this->wasserzeichenText());
        }
        $this->blatt1();
        $aggregate = $this->i['aggregate'];
        foreach ($aggregate as $n => $a) {
            $this->aggregatSeite($n + 1, count($aggregate), $a);
        }
        $this->seitenZeile = $aggregate === [] ? '' : 'Prüfnachweis';
        $this->grenzwerteUndNachweis();
        $this->prueferzeile();

        $gesamt = $this->pdf->seitenzahl();
        for ($s = 0; $s < $gesamt; $s++) {
            $this->pdf->aufSeite($s);
            $this->fuss($s + 1, $gesamt);
        }
        return $this->pdf->ausgabe($this->erzeugtAm(), $this->dokumentId());
    }

    // ================================================================ Blatt 1

    private function blatt1(): void
    {
        $this->seitenZeile = '';
        $this->neueSeite();
        $kopf = $this->i['kopf'];
        $vg = $this->vorgaenger();
        if ((int) ($this->bericht['fassung'] ?? 1) > 1) {
            $text = 'Korrektur (Fassung ' . (int) $this->bericht['fassung'] . ')';
            if ($vg !== null) {
                $text .= ' – ersetzt Fassung ' . $vg['fassung'] . ($vg['abgeschlossen_am'] !== '' ? ' vom ' . Zeit::anzeige((string) $vg['abgeschlossen_am'], 'd.m.Y') : '')
                    . ' (' . $vg['nummer'] . ')' . ($vg['inhalt_hash'] !== '' ? ', Prüfsumme ' . self::kurz((string) $vg['inhalt_hash']) : '');
            }
            $grund = (string) ($vg['grund'] ?? ($this->bericht['korrektur_grund'] ?? ''));
            $this->zeile([['b' => self::BREITE, 'grau' => 0.95, 'teile' => [['t' => $text, 'fett' => true], ['t' => 'Grund: ' . ($grund !== '' ? $grund : '–')]]]]);
            $this->y += 2;
        }

        // ---------------------------------------------- Kopftabelle
        $kunde = $kopf['kunde'];
        $firma = $this->firma();
        $pruefer = is_array($kopf['pruefer'] ?? null) ? $kopf['pruefer'] : [];
        $this->kopfZeile('Veranstaltung / Zeitraum', [['t' => (string) $kopf['veranstaltung'], 'fett' => true], ['t' => (string) $kopf['zeitraum']]]);
        $this->kopfZeile('Auftragnehmer', [['t' => $firma['name'], 'fett' => true], ['t' => self::einzeilig($firma['anschrift'])]]);
        $this->kopfZeile('Kunde', [
            ['t' => (string) $kunde['firma'], 'fett' => true], ['t' => (string) $kunde['anschrift']],
            ['t' => $kunde['kundennummer'] !== '' ? 'Kundennummer ' . $kunde['kundennummer'] : ''],
        ], 'Ansprechpartner / Projektleiter', [
            ['t' => (string) $kunde['ansprechpartner']],
            ['t' => self::verbinden([(string) $kunde['telefon'], (string) $kunde['email']])],
            ['t' => $kopf['projektleiter_kunde'] !== '' && $kopf['projektleiter_kunde'] !== $kunde['ansprechpartner'] ? 'Projektleiter: ' . $kopf['projektleiter_kunde'] : ''],
        ]);
        $this->kopfZeile('Prüfer', [['t' => (string) ($pruefer['name'] ?? ''), 'fett' => true], ['t' => (string) ($pruefer['qualifikation'] ?? '')]]);
        $bereitschaft = (string) ($this->i['texte']['bereitschaft'] ?? $kopf['bereitschaft']);
        if ((string) $kopf['anlagenverantwortlicher'] !== '' || $bereitschaft !== '') {
            $this->kopfZeile('Anlagenverantwortlicher', [['t' => (string) $kopf['anlagenverantwortlicher']]], 'Bereitschaft', [['t' => $bereitschaft]]);
        }
        $this->kopfZeile('Einsatzort', [['t' => (string) $kopf['einsatzort']]]);
        $this->kopfZeile('Prüfung nach', [['t' => $this->normenText()]]);
        $this->kopfZeile('Grund der Prüfung', [['t' => (string) ($this->labels('gruende', InbetriebnahmeKatalog::gruende())[$this->i['grundlage']['grund']] ?? '')]],
            'Prüfdatum', [['t' => self::datum((string) $kopf['pruefdatum']) . ($kopf['ort'] !== '' ? ' · ' . $kopf['ort'] : ''), 'fett' => true]]);
        $this->y += 2.2;

        $this->uebersicht();
        [$label, $geraete] = $this->messgeraete();
        $this->abschnitt('Messung');
        $this->kopfZeile($label, $geraete !== [] ? array_map(static fn (string $g): array => ['t' => $g], $geraete) : [['t' => '–']]);
        $this->abschnittEnde();
        $this->bemerkungenUndMaengel();
        $this->ergebnis();
        $this->unterschriften();
    }

    /** Übersicht der Aggregate – der Kopf wiederholt sich auf jeder Seite. */
    private function uebersicht(): void
    {
        $this->abschnitt('Übersicht der Stromerzeugungsaggregate', 'Einzelheiten je Aggregat auf den folgenden Blättern', 14.0);
        $sp = [
            ['titel' => ['Nr'], 'breite' => 8.0, 'ausrichtung' => 'mitte'],
            ['titel' => ['Bezeichnung / Kennung'], 'breite' => 46.0],
            ['titel' => ['Hersteller, Typ / Seriennummer'], 'breite' => 50.0],
            ['titel' => ['kVA'], 'breite' => 14.0, 'ausrichtung' => 'mitte'],
            ['titel' => ['Netzform'], 'breite' => 22.0, 'ausrichtung' => 'mitte'],
            ['titel' => [''], 'breite' => 7.0, 'ausrichtung' => 'mitte'],
            ['titel' => ['Ergebnis'], 'breite' => 33.0],
        ];
        $tabelle = new Tabelle($this->pdf, self::LINKS, $this->y, $sp, [], function (): float {
            $this->neueSeite();
            return $this->y;
        }, self::UNTEN);
        $tabelle->kopf();
        foreach ($this->i['aggregate'] as $n => $a) {
            $d = $a['daten'];
            [$symbol, $wort] = $this->ergebnis1((string) ($this->bewertungVon($a)['auto'] ?? ''), (string) $a['pruefer']);
            $tabelle->zeile([
                (string) ($n + 1),
                ['teile' => [['t' => (string) $d['bezeichnung'], 'fett' => true], ['t' => (string) $d['kennung'], 'pt' => 6.8]]],
                ['teile' => [['t' => self::verbinden([(string) $d['hersteller'], (string) $d['typ']], ' ')], ['t' => (string) $d['seriennummer'] !== '' ? 'SN ' . $d['seriennummer'] : '', 'pt' => 6.8]]],
                Felder::komma((string) $d['leistung_kva']),
                (string) $a['netz']['form'] === 'schutztrennung' ? 'Schutztrennung' : (string) $a['netz']['form'],
                ['symbol' => $symbol],
                $wort,
            ]);
        }
        if ($this->i['aggregate'] === []) {
            $tabelle->zeile(['', ['teile' => [['t' => 'Kein Aggregat eingetragen.', 'grau' => 0.4]]]]);
        }
        $this->y = $tabelle->y() + 1.5;
        $this->abschnittEnde();
    }

    private function bemerkungenUndMaengel(): void
    {
        $maengel = array_values(array_filter($this->i['maengel'], static fn ($m): bool => is_array($m) && trim((string) ($m['text'] ?? '')) !== ''));
        if ($maengel === [] && trim((string) $this->i['bemerkungen']) === '') {
            return;
        }
        $this->abschnitt('Bemerkungen und Mängel');
        $nrNachZ = [];
        foreach ($this->i['aggregate'] as $n => $a) {
            $nrNachZ[(string) $a['z']] = $n + 1;
        }
        foreach ($maengel as $n => $m) {
            $zusatz = self::verbinden([
                isset($nrNachZ[(string) ($m['aggregat'] ?? '')]) ? 'Aggregat ' . $nrNachZ[(string) $m['aggregat']] : '',
                ($m['frist'] ?? '') !== '' ? 'Frist ' . self::datum((string) $m['frist']) : '',
                ($m['behoben'] ?? '') !== '' ? 'behoben ' . self::datum((string) $m['behoben']) : '',
            ]);
            $this->kopfZeile('Mangel ' . ($n + 1), [['t' => (string) $m['text']], ['t' => $zusatz, 'pt' => 7.5, 'grau' => 0.3]]);
        }
        if (trim((string) $this->i['bemerkungen']) !== '') {
            $this->kopfZeile('Bemerkungen', [['t' => (string) $this->i['bemerkungen']]]);
        }
        $this->abschnittEnde();
    }

    private function ergebnis(): void
    {
        $e = $this->i['ergebnis'];
        $this->abschnitt('Prüfergebnis', '', 30.0);
        $this->janeinZeile('Die Stromerzeugungsaggregate sind betriebsbereit und können in Betrieb genommen werden', (string) $e['betriebsbereit']);
        $this->janeinZeile('Mängelfrei', (string) $e['maengelfrei']);
        if ((string) $e['instand_bis'] !== '') {
            $this->zeile([['b' => self::BREITE, 'teile' => [['t' => 'Die Mängel sind bis zum ' . self::datum((string) $e['instand_bis']) . ' zu beheben.', 'fett' => true]]]]);
        }
        $this->kopfZeile('Einweisung erfolgt an', [['t' => (string) $e['einweisung_an'] !== '' ? (string) $e['einweisung_an'] : '–']]);
        $this->kopfZeile('Nächste Prüfung', [['t' => (string) $e['naechste'] !== '' ? (string) $e['naechste'] : '–']]);
        $this->abschnittEnde();
    }

    /**
     * Unterschriften wie im Übergabebericht: Kasten „Übergabe an den Kunden“
     * mit den Bestätigungen (Erhalt, Einweisung, Übernahme), darunter Prüfer
     * und Kunde.
     */
    private function unterschriften(): void
    {
        $breite = 88.0;
        $innen = $breite - 4.0;
        $flaeche = 22.0;
        $p = $this->unterschriften['pruefer'] ?? null;
        $k = $this->unterschriften['kunde'] ?? null;
        $texte = is_array($this->i['texte'] ?? null) ? $this->i['texte'] : [];
        $ohne = $k !== null && (string) $k['art'] !== 'gezeichnet';
        $wann = static fn (array $u): string => 'Ort, Datum: ' . self::verbinden([(string) $u['ort'], Zeit::anzeige((string) $u['unterschrieben_am'])], ', ');
        $leer = ['t' => 'Ort, Datum:', 'pt' => 7.5, 'grau' => 0.4];

        $kopf = [];
        $haken = [];
        $nachHaken = [];
        if (!$ohne) {
            $kopf = $this->zeilen(array_merge([['t' => 'Übergabe an den Kunden', 'pt' => 8.5, 'fett' => true]],
                ($texte['kunde'] ?? '') !== '' ? [['t' => (string) $texte['kunde'], 'pt' => 6.8, 'grau' => 0.3]] : []), self::BREITE - 4.0);
            $gewaehlt = $k !== null ? array_map('strval', (array) ($k['angaben']['bestaetigungen'] ?? [])) : [];
            $katalog = InbetriebnahmeKatalog::bestaetigungen();
            foreach (Katalog::inReihenfolge($this->labels('bestaetigungen', array_map(static fn (array $b): string => $b['text'], $katalog)), $katalog) as $schluessel => $text) {
                $label = match ((string) $schluessel) {
                    'eingewiesen' => (string) ($texte['einweisung'] ?? $text),
                    'uebernommen' => (string) $text . ((string) $this->i['kopf']['zeitraum'] !== '' ? ' für ' . $this->i['kopf']['zeitraum'] : ''),
                    default       => (string) $text,
                };
                $haken[] = ['an' => in_array((string) $schluessel, $gewaehlt, true), 'zeilen' => $this->zeilen([['t' => $label, 'pt' => 7.2]], self::BREITE - 10.0)];
            }
            if ($k !== null) {
                $vorbehalte = trim((string) ($k['angaben']['vorbehalte'] ?? ''));
                $nachHaken = $this->zeilen([['t' => 'Vorbehalte des Kunden: ' . ($vorbehalte !== '' ? $vorbehalte : 'keine'), 'pt' => 7.2]], self::BREITE - 4.0);
            }
        }
        $hakenH = static fn (array $h): float => max(3.8, Tabelle::zeilenhoehe(7.2) * count($h['zeilen']) + 0.7);
        $hBest = $kopf === [] ? 0.0 : 1.5 + $this->hoehe($kopf) + 0.8 + array_sum(array_map($hakenH, $haken)) + $this->hoehe($nachHaken) + 1.5;

        $kaesten = [
            [$this->zeilen([['t' => 'Prüfer', 'pt' => 9.0, 'fett' => true], $p !== null ? ['t' => $wann($p), 'pt' => 7.5] : $leer], $innen),
                $p['striche'] ?? null, true,
                $this->zeilen($p !== null ? [['t' => (string) $p['name'], 'pt' => 8.0, 'fett' => true], ['t' => (string) $p['funktion'], 'pt' => 7.5]]
                    : [['t' => 'Unterschrift, Name, Qualifikation', 'pt' => 7.0, 'grau' => 0.4]], $innen)],
        ];
        if ($ohne) {
            $kaesten[] = [$this->zeilen([['t' => 'Kunde', 'pt' => 9.0, 'fett' => true],
                ['t' => 'Ohne Unterschrift des Kunden: ' . self::verbinden([BerichtService::OHNE_KUNDE[(string) $k['art']] ?? (string) $k['art'],
                    (string) ($k['angaben']['grund'] ?? '')], ' – '), 'pt' => 8.0, 'fett' => true],
                ['t' => 'eingetragen ' . Zeit::anzeige((string) $k['unterschrieben_am']), 'pt' => 7.0, 'grau' => 0.35]], $innen), null, false, []];
        } else {
            $kaesten[] = [$this->zeilen([['t' => 'Kunde (Übergabe-/Dokumentbestätigung)', 'pt' => 9.0, 'fett' => true], $k !== null ? ['t' => $wann($k), 'pt' => 7.5] : $leer], $innen),
                $k['striche'] ?? null, true,
                $this->zeilen($k !== null ? [['t' => (string) $k['name'], 'pt' => 8.0, 'fett' => true], ['t' => (string) $k['funktion'], 'pt' => 7.5]]
                    : [['t' => 'Unterschrift, Name, Funktion', 'pt' => 7.0, 'grau' => 0.4]], $innen)];
        }
        $hBox = 0.0;
        foreach ($kaesten as [$vor, , $mitFlaeche, $nach]) {
            $hBox = max($hBox, 2.0 + $this->hoehe($vor) + ($mitFlaeche ? 1.0 + $flaeche + 1.5 : 0.0) + $this->hoehe($nach) + 2.0);
        }
        $this->platz($hBest + ($hBest > 0 ? 2.0 : 0.0) + $hBox);

        if ($hBest > 0) {
            $y0 = $this->y;
            $this->pdf->rechteck(self::LINKS, $y0, self::BREITE, $hBest);
            $y = $this->schreiben($kopf, self::LINKS + 2.0, $y0 + 1.5) + 0.8;
            foreach ($haken as $h) {
                $this->pdf->kaestchen(self::LINKS + 2.0, $y + 0.3, $h['an'] ? 'io' : '', 3.0);
                $this->schreiben($h['zeilen'], self::LINKS + 7.0, $y);
                $y += $hakenH($h);
            }
            $this->schreiben($nachHaken, self::LINKS + 2.0, $y);
            $this->y = $y0 + $hBest + 2.0;
        }
        $y0 = $this->y;
        foreach ($kaesten as $n => [$vor, $striche, $mitFlaeche, $nach]) {
            $x = self::LINKS + $n * ($breite + 4.0);
            $this->pdf->rechteck($x, $y0, $breite, $hBox);
            $y = $this->schreiben($vor, $x + 2.0, $y0 + 2.0);
            if ($mitFlaeche) {
                $y += 1.0;
                if (is_array($striche)) {
                    $this->pdf->unterschrift($striche, $x + 2.0, $y, 80.0, $flaeche);
                }
                $y += $flaeche;
                $this->pdf->linie($x + 2.0, $y + 0.5, $x + $breite - 2.0, $y + 0.5, 0.2);
                $y += 1.5;
            }
            $this->schreiben($nach, $x + 2.0, $y);
        }
        $this->y = $y0 + $hBox + 3.0;
    }

    // ================================================================ je Aggregat

    private function aggregatSeite(int $nr, int $von, array $a): void
    {
        $d = $a['daten'];
        $this->seitenZeile = 'Aggregat ' . $nr . ' von ' . $von . ': ' . self::verbinden([(string) $d['bezeichnung'], (string) $d['kennung']]);
        $this->abschnitt = '';
        $this->neueSeite();

        // ---------------------------------------------- Stammdaten
        $this->abschnitt('Stammdaten');
        $this->kopfZeile('Bezeichnung', [['t' => (string) $d['bezeichnung'], 'fett' => true]], 'Kennung', [['t' => (string) $d['kennung']]]);
        $this->kopfZeile('Hersteller / Typ', [['t' => self::verbinden([(string) $d['hersteller'], (string) $d['typ']], ' ')]],
            'Seriennummer', [['t' => (string) $d['seriennummer']]]);
        $this->kopfZeile('Leistung', [['t' => self::verbinden([
            (string) $d['leistung_kva'] !== '' ? Felder::komma((string) $d['leistung_kva']) . ' kVA' : '',
            (string) $d['leistung_kw'] !== '' ? Felder::komma((string) $d['leistung_kw']) . ' kW' : '',
            (string) $d['spannung'] !== '' ? Felder::komma((string) $d['spannung']) . ' V' : '',
            (string) $d['frequenz'] !== '' ? Felder::komma((string) $d['frequenz']) . ' Hz' : '',
            (string) $d['phasen'] === '1' ? 'einphasig' : 'dreiphasig',
            (string) $d['nennstrom'] !== '' ? 'Nennstrom ' . Felder::komma((string) $d['nennstrom']) . ' A' : '',
        ])]]);
        $this->kopfZeile('Kraftstoff / Tank', [['t' => self::verbinden([
            (string) $d['kraftstoff'],
            (string) $d['tank_l'] !== '' ? 'eingebauter Tank ' . Felder::komma((string) $d['tank_l']) . ' l' : '',
            (string) $d['verbrauch_l_h'] !== '' ? 'Verbrauch ' . Felder::komma((string) $d['verbrauch_l_h']) . ' l/h' : '',
        ])]]);
        $this->kopfZeile('Steuerung', [['t' => (string) $d['steuerung']]], 'Baujahr', [['t' => (string) $d['baujahr']]]);
        if ((string) $d['schallpegel'] !== '') {
            $this->kopfZeile('Schallleistungspegel', [['t' => Felder::komma((string) $d['schallpegel']) . ' dB(A)']]);
        }
        $this->kopfZeile('Aufstellort', [['t' => (string) $d['aufstellort']]]);
        if ((string) $d['anschluesse'] !== '') {
            $this->kopfZeile('Anschlüsse', [['t' => (string) $d['anschluesse']]]);
        }
        $this->abschnittEnde();

        // ---------------------------------------------- Netz und Schutzmaßnahme
        $netz = $a['netz'];
        $rcd = $netz['rcd'];
        $this->abschnitt('Netz und Schutzmaßnahme');
        $this->kopfZeile('Netzform', [['t' => (string) ($this->labels('netzformen', InbetriebnahmeKatalog::netzformen())[(string) $netz['form']] ?? (string) $netz['form']), 'fett' => true]],
            'Erder', [['t' => (string) $netz['erder']]]);
        $this->kopfZeile('RCD am Aggregat', [['t' => (string) $rcd['idn'] !== '' ? self::verbinden([
            (string) $rcd['bez'], (string) $rcd['in'] !== '' ? Felder::komma((string) $rcd['in']) . ' A' : '', Felder::komma((string) $rcd['idn']) . ' mA',
            (string) $rcd['typ'] !== '' ? 'Typ ' . $rcd['typ'] : '', (string) $rcd['s'] === '1' ? 'selektiv' : '',
        ]) : 'keiner']]);
        if ((string) $netz['form'] === 'IT' || (string) $netz['imd_ran'] !== '') {
            $this->kopfZeile('Isolationsüberwachung', [['t' => (string) $netz['imd_ran'] !== '' ? 'Ansprechwert ' . Felder::komma((string) $netz['imd_ran']) . ' kΩ' : '–']]);
        }
        $this->abschnittEnde();

        // ---------------------------------------------- Prüfpunkte
        $bemerkungen = [];
        $this->punkte($a, 'besichtigung', 'Besichtigung', InbetriebnahmeKatalog::besichtigung(), $bemerkungen);
        $this->punkte($a, 'erprobung', 'Erprobung', InbetriebnahmeKatalog::erprobung(), $bemerkungen);
        if ($bemerkungen !== []) {
            $this->zeile([['b' => self::BREITE, 'teile' => array_map(static fn (string $b): array => ['t' => $b, 'pt' => 7.5], $bemerkungen)]]);
        }
        $this->platz(4);
        $this->legende(self::LINKS, $this->y + 3.0, [['haken', 'in Ordnung'], ['kreuz', 'nicht in Ordnung'], ['', 'entf. = entfällt'], ['', 'leer = nicht geprüft']]);
        $this->y += 5.4;

        // ---------------------------------------------- Messwerte
        $this->messwerte($a);

        // ---------------------------------------------- Probelauf, Ablesewerte, Bewertung
        $w = $a['w'];
        $this->abschnitt('Probelauf und Ablesewerte');
        $this->kopfZeile('Probelauf unter Last', [['t' => self::verbinden([
            (string) $w['last_kw'] !== '' ? 'Last ' . Felder::komma((string) $w['last_kw']) . ' kW' : '',
            (string) $w['probelauf_min'] !== '' ? 'Dauer ' . $w['probelauf_min'] . ' min' : '',
        ]) ?: '–']]);
        $this->kopfZeile('Ablesewerte', [['t' => self::verbinden([
            (string) $w['bh'] !== '' ? 'Betriebsstunden ' . Felder::komma((string) $w['bh']) . ' h' : '',
            (string) $w['kraftstoff_stand'] !== '' ? 'Kraftstoff bei Übergabe: ' . $w['kraftstoff_stand'] : '',
        ]) ?: '–']]);
        $this->abschnittEnde();

        $bw = $this->bewertungVon($a);
        [, $wort] = $this->ergebnis1((string) ($bw['auto'] ?? ''), (string) $a['pruefer']);
        $this->abschnitt('Bewertung');
        $teile = [['t' => $wort, 'fett' => true]];
        if ((string) $a['pruefer'] !== 'auto') {
            $teile[] = ['t' => 'vom Prüfer ' . (self::abweichend((string) ($bw['auto'] ?? ''), (string) $a['pruefer']) ? 'abweichend ' : '') . 'bewertet: '
                . ((string) $a['pruefer'] === 'io' ? 'in Ordnung' : 'nicht in Ordnung') . ((string) $a['begruendung'] !== '' ? ' – ' . $a['begruendung'] : '')];
        }
        foreach ((array) ($bw['meldungen'] ?? []) as $m) {
            $teile[] = ['t' => '· ' . (string) ($m['text'] ?? ''), 'pt' => 7.2, 'grau' => ($m['stufe'] ?? '') === 'info' ? 0.35 : 0.0];
        }
        $this->kopfZeile('Ergebnis', $teile);
        if (trim((string) $a['bem']) !== '') {
            $this->kopfZeile('Bemerkung', [['t' => (string) $a['bem']]]);
        }
        $this->abschnittEnde();
    }

    /**
     * Prüfpunkte eines Aggregats in zwei Spalten: die Kurzliste und alles,
     * was beantwortet ist oder eine Bemerkung hat.
     *
     * @param array<string,array{text:string,kurz:bool,quelle:string}> $katalog
     * @param list<string> $bemerkungen gesammelte Bemerkungen mit Marke
     */
    private function punkte(array $a, string $teil, string $titel, array $katalog, array &$bemerkungen): void
    {
        $antworten = (array) ($a['punkte'][$teil] ?? []);
        $texte = $this->labels($teil, array_map(static fn (array $p): string => $p['text'], $katalog));
        $liste = [];
        foreach (array_keys(Katalog::inReihenfolge($texte + $antworten, $katalog)) as $schluessel) {
            $schluessel = (string) $schluessel;
            $antwort = (string) ($antworten[$schluessel] ?? '');
            $bem = (string) ($a['punkt_bemerkung'][$schluessel] ?? '');
            if (!($katalog[$schluessel]['kurz'] ?? false) && $antwort === '' && $bem === '') {
                continue;
            }
            $text = (string) ($texte[$schluessel] ?? InbetriebnahmeKatalog::punktText($schluessel));
            if ($bem !== '') {
                $marke = self::hoch(count($bemerkungen) + 1);
                $bemerkungen[] = $marke . ' ' . $text . ': ' . $bem;
                $text .= ' ' . $marke;
            }
            $liste[] = ['zustand' => $antwort, 'text' => $text];
        }
        $this->abschnitt($titel, 'Angabe je Punkt: in Ordnung, nicht in Ordnung, entfällt – leer: nicht geprüft');
        foreach (array_chunk($liste, 2) as $paar) {
            $zellen = [];
            foreach ([0, 1] as $n) {
                $p = $paar[$n] ?? null;
                if ($p === null) {
                    $zellen[] = ['b' => self::BREITE / 2, 'teile' => []];
                    continue;
                }
                $zustand = $p['zustand'];
                $zellen[] = ['b' => self::BREITE / 2, 'einzug' => 5.4, 'teile' => [['t' => $p['text'], 'pt' => 7.8]], 'min' => 5.0,
                    'zeichne' => function (float $x, float $y) use ($zustand): void {
                        $this->pdf->kaestchen($x + 1.2, $y + 0.6, $zustand, 3.8);
                    }];
            }
            $this->zeile($zellen);
        }
        $this->abschnittEnde();
    }

    /** Messwerte eines Aggregats: Messgröße | Messwert | Grenzwert | Bewertung – mit Komma. */
    private function messwerte(array $a): void
    {
        $w = $a['w'];
        $bw = $this->bewertungVon($a);
        $g = (array) ($bw['grenzen'] ?? []);
        $erd = (array) ($bw['erdung'] ?? []);
        $einphasig = (string) $a['daten']['phasen'] === '1';
        $namen = InbetriebnahmeKatalog::messwerte();
        $k = static fn (?string $v): string => $v === null || $v === '' ? '' : Grenzwerte::komma((float) $v);
        $bereich = static fn (string $min, string $max, string $einheit) => ($g[$min] ?? null) !== null && ($g[$max] ?? null) !== null
            ? $k($g[$min]) . ' … ' . $k($g[$max]) . ' ' . $einheit : '';

        $zeilen = [];
        foreach ($einphasig ? ['u1n'] : ['u12', 'u23', 'u31', 'u1n', 'u2n', 'u3n'] as $feld) {
            $ln = in_array($feld, ['u1n', 'u2n', 'u3n'], true) && !$einphasig;
            if ($ln && (string) $w[$feld]['w'] === '') {
                continue;
            }
            $zeilen[] = [$namen[$feld][0], self::wert($w[$feld], 'V'), $ln ? $bereich('uln_min', 'uln_max', 'V') : $bereich('u_min', 'u_max', 'V'),
                ['u_' . $feld, 'fehlt_' . $feld, 'unlesbar_' . $feld, 'u_nenn'], isset($g[$ln ? 'uln_min' : 'u_min'])];
        }
        $zeilen[] = [$namen['f'][0] . ' (Leerlauf)', self::wert($w['f'], 'Hz'), $bereich('f_min', 'f_max', 'Hz'), ['f', 'fehlt_f', 'unlesbar_f'], true];
        if (!$einphasig || (string) $w['drehfeld'] !== '') {
            $zeilen[] = ['Drehfeld', (string) $w['drehfeld'] !== '' ? (string) $w['drehfeld'] : '', 'rechts', ['drehfeld', 'fehlt_drehfeld'], true];
        }
        $riso = (string) $w['riso']['w'] !== '' ? self::wert($w['riso'], 'MΩ') . ((string) $w['riso_u'] !== '' ? ' bei ' . $w['riso_u'] . ' V' : '')
            : ((string) $w['riso_grund'] !== '' ? 'nicht gemessen: ' . $w['riso_grund'] : '');
        $zeilen[] = [$namen['riso'][0], $riso, ($g['riso_min'] ?? null) !== null ? '≥ ' . $k($g['riso_min']) . ' MΩ' : '',
            ['riso_klein', 'riso_unklar', 'riso_u_fehlt', 'fehlt_riso', 'unlesbar_riso'], isset($g['riso_min'])];
        if ((string) $w['rpe']['w'] !== '') {
            $zeilen[] = [$namen['rpe'][0], self::wert($w['rpe'], 'Ω'), ($g['rpe_max'] ?? null) !== null ? 'Hinweis über ' . $k($g['rpe_max']) . ' Ω' : '', ['rpe_hoch', 'unlesbar_rpe'],
                isset($g['rpe_max'])];
        }
        $erdText = (string) $w['erdung']['w'] !== '' ? self::wert($w['erdung'], 'Ω') . ((string) $w['erdung_methode'] !== '' ? ' (' . $w['erdung_methode'] . ')' : '') : '';
        $zeilen[] = [$namen['erdung'][0], $erdText, (($erd['grenze'] ?? null) !== null ? '≤ ' . $k((string) $erd['grenze']) . ' Ω · ' : '') . (string) ($erd['bezug'] ?? ''),
            ['erdung_hoch', 'erdung_unklar', 'erdung_manuell', 'erdung_unlesbar', 'erdung_bezug'], ($erd['auto'] ?? '') === 'ok', ($erd['auto'] ?? '') === 'entf'];
        if ((string) $a['netz']['rcd']['idn'] !== '' || (string) $w['idelta']['w'] !== '' || (string) $w['ta']['w'] !== '') {
            $zeilen[] = [$namen['idelta'][0], self::wert($w['idelta'], 'mA'), ($g['idelta_max'] ?? null) !== null ? '> ' . $k($g['idelta_min'] ?? null) . ' … ≤ ' . $k($g['idelta_max']) . ' mA' : '',
                ['idelta', 'idelta_unklar', 'rcd_fehlt', 'unlesbar_idelta'], isset($g['idelta_max'])];
            $zeilen[] = [$namen['ta'][0], self::wert($w['ta'], 'ms'), ($g['ta_max'] ?? null) !== null
                ? (($g['ta_min'] ?? null) !== null ? $k($g['ta_min']) . ' … ' . $k($g['ta_max']) . ' ms' : '≤ ' . $k($g['ta_max']) . ' ms') : '', ['ta', 'ta_unklar', 'unlesbar_ta'],
                isset($g['ta_max'])];
            $zeilen[] = [$namen['ub'][0], self::wert($w['ub'], 'V'), ($g['ub_max'] ?? null) !== null ? '≤ ' . $k($g['ub_max']) . ' V' : '', ['ub', 'ub_unklar', 'unlesbar_ub'],
                isset($g['ub_max'])];
        }
        if ((string) $w['u_last']['w'] !== '') {
            $zeilen[] = [$namen['u_last'][0], self::wert($w['u_last'], 'V'), '± ' . Grenzwerte::komma(self::prozent($this->p('u_last'))) . ' %', ['u_last', 'unlesbar_u_last'],
                isset($g['u_min'])];
        }
        if ((string) $w['f_last']['w'] !== '') {
            $zeilen[] = [$namen['f_last'][0], self::wert($w['f_last'], 'Hz'), '± ' . Grenzwerte::komma(self::prozent($this->p('f_last'))) . ' %', ['f_last', 'unlesbar_f_last'], true];
        }

        $this->abschnitt('Messwerte', 'Messung des Prüfers mit kalibriertem Messgerät', 14.0);
        $sp = [
            ['titel' => ['Messgröße'], 'breite' => 52.0],
            ['titel' => ['Messwert'], 'breite' => 40.0],
            ['titel' => ['Grenzwert'], 'breite' => 50.0],
            ['titel' => [''], 'breite' => 7.0, 'ausrichtung' => 'mitte'],
            ['titel' => ['Bewertung'], 'breite' => 31.0],
        ];
        $tabelle = new Tabelle($this->pdf, self::LINKS, $this->y, $sp, [], function (): float {
            $this->neueSeite();
            return $this->y;
        }, self::UNTEN);
        $tabelle->kopf();
        $meldungen = (array) ($bw['meldungen'] ?? []);
        // Ohne Meldung ist ein Wert nur „in Ordnung“, wenn er gegen einen Grenzwert lief – sonst „nicht bewertet“
        // (etwa IΔ ohne IΔn am Aggregat) bzw. „entfällt“ (Erdung im IT-System).
        foreach ($zeilen as $zeile) {
            [$name, $wert, $grenze, $codes, $bewertet] = $zeile;
            $entfaellt = $zeile[5] ?? false;
            $stufe = '';
            foreach ($meldungen as $m) {
                if (in_array((string) ($m['code'] ?? ''), $codes, true) && (Grenzwerte::STUFEN[(string) $m['stufe']] ?? 0) > (Grenzwerte::STUFEN[$stufe] ?? 0)) {
                    $stufe = (string) $m['stufe'];
                }
            }
            if ($stufe === '' && $wert !== '' && !str_starts_with($wert, 'nicht gemessen')) {
                $stufe = $bewertet ? 'ok' : ($entfaellt ? 'entf' : 'ohne');
            }
            [$symbol, $wort] = match ($stufe) {
                'ok'      => ['haken', 'in Ordnung'],
                'hinweis' => ['', '! Hinweis'],
                'mangel'  => ['kreuz', 'Mangel'],
                'fehlt'   => ['', '… fehlt'],
                'manuell' => ['', '? vom Prüfer zu bewerten'],
                'entf'    => ['', 'entfällt'],
                'ohne'    => ['', 'nicht bewertet'],
                default   => ['', ''],
            };
            $tabelle->zeile([$name, $wert !== '' ? $wert : '–', $grenze, ['symbol' => $symbol], $wort]);
        }
        $this->y = $tabelle->y() + 1.5;
        $this->abschnittEnde();
    }

    // ================================================================ Schluss

    /** Kasten „Angewandte Grenzwerte und Prüfnachweis“ aus inhalt.grenzwerte und den Unterschriften. */
    private function grenzwerteUndNachweis(): void
    {
        $p = is_array($this->i['grenzwerte'] ?? null) && $this->i['grenzwerte'] !== [] ? $this->i['grenzwerte'] : InbetriebnahmeGrenzwerte::parameter();
        $k = static fn (mixed $v): string => is_string($v) && $v !== '' ? Felder::komma($v) : '–';
        $proz = fn (string $s): string => Grenzwerte::komma(self::prozent($this->p($s)));
        $riso = [];
        foreach ((array) ($p['riso'] ?? []) as $u => $min) {
            $riso[] = '≥ ' . $k($min) . ' MΩ bei ' . $u . ' V';
        }
        $rcd = (array) ($p['rcd'] ?? []);
        $grenzen = [
            'Spannung im Leerlauf: Abweichung vom Nennwert über ' . $proz('u_hinweis') . ' % Hinweis, über ' . $proz('u_mangel') . ' % Mangel (L-N gegen U/√3).',
            'Frequenz im Leerlauf: über ' . $proz('f_hinweis') . ' % Hinweis (Statik des Reglers), über ' . $proz('f_mangel') . ' % Mangel. Unter Last: U ± '
                . $proz('u_last') . ' %, f ± ' . $proz('f_last') . ' % (nur Hinweis).',
            'Isolationswiderstand: ' . implode(', ', $riso) . ' Messspannung.',
            'RCD am Aggregat: ' . $k($rcd['i_min'] ?? '') . ' · IΔn < IΔ ≤ ' . $k($rcd['i_max'] ?? '') . ' · IΔn; tA ≤ ' . $k($rcd['ta_max'] ?? '') . ' ms (selektiv '
                . $k($rcd['ta_s_min'] ?? '') . '–' . $k($rcd['ta_s_max'] ?? '') . ' ms); Berührungsspannung UB ≤ UL = ' . $k($p['ul'] ?? '') . ' V. Ohne RCD am Aggregat (TN/TT): Zusatzschutz nachgeschaltet.',
            'Schutzleiterwiderstand: Hinweis über ' . $k($p['rpe_hinweis'] ?? '') . ' Ω.',
            'Erdung: Generator im TN-System ≤ ' . $k($p['erde_generator'] ?? '') . ' Ω; TT: R_A · IΔn ≤ U_L; IT und Schutztrennung ohne Grenzwert.',
            'Quellen: ' . (string) ($p['quelle'] ?? InbetriebnahmeGrenzwerte::QUELLE) . ' (Grenzwerte Fassung ' . (string) ($p['version'] ?? '1') . ').',
        ];
        $teileG = array_map(static fn (string $t): array => ['t' => $t, 'pt' => 6.5], $grenzen);

        $nachweis = [];
        $hash = (string) ($this->bericht['inhalt_hash'] ?? '');
        if ($hash !== '') {
            $nachweis[] = 'Prüfsumme des eingefrorenen Inhalts (SHA-256): ' . $hash;
            foreach (['pruefer' => 'Prüfer', 'kunde' => 'Kunde'] as $rolle => $wer) {
                $u = $this->unterschriften[$rolle] ?? null;
                if ($u === null) {
                    continue;
                }
                $am = (string) $u['unterschrieben_am'];
                $nachweis[] = 'Siegel ' . $wer . ((string) $u['art'] !== 'gezeichnet' ? ' (ohne Unterschrift)' : '') . ': ' . substr((string) $u['siegel'], 0, 16)
                    . ' · ' . Zeit::anzeige($am, 'Y-m-d H:i:s') . ' Ortszeit (' . (Zeit::ts($am) !== null ? gmdate('Y-m-d H:i:s', (int) Zeit::ts($am)) : '–') . ' UTC)'
                    . ' · Schlüssel ' . preg_replace('/[^0-9a-f]/', '', (string) $u['schluessel_id']) . ' · ' . $this->konto($rolle, $u);
            }
            $nachweis[] = 'Nummer ' . $this->nummer() . ', Fassung ' . (int) ($this->bericht['fassung'] ?? 1) . '. Inhalt, Unterschriften (nur als Linienzug) und Siegel sind gespeichert und lassen sich nachrechnen.';
        } else {
            $nachweis[] = 'Vorschau – der Inhalt ist noch nicht eingefroren und hat keine Prüfsumme.';
        }
        $vg = $this->vorgaenger();
        if ($vg !== null) {
            $nachweis[] = 'Ersetzt ' . $vg['nummer'] . ', Fassung ' . $vg['fassung'] . ($vg['abgeschlossen_am'] !== '' ? ' vom ' . Zeit::anzeige((string) $vg['abgeschlossen_am'], 'd.m.Y') : '')
                . ', Prüfsumme ' . ($vg['inhalt_hash'] !== '' ? $vg['inhalt_hash'] : '–') . ', Grund: ' . $vg['grund'];
        }
        $teileN = array_map(static fn (string $t): array => ['t' => $t, 'pt' => 6.5], $nachweis);

        $this->abschnitt('Angewandte Grenzwerte und Prüfnachweis');
        $this->zeile([['b' => self::BREITE, 'teile' => $teileG]]);
        $this->zeile([['b' => self::BREITE, 'teile' => $teileN]]);
        $this->abschnittEnde();
    }

    /** Am Ende: Prüfer, Ort, Datum und dieselbe Unterschrift. */
    private function prueferzeile(): void
    {
        $p = $this->unterschriften['pruefer'] ?? null;
        $pruefer = is_array($this->i['kopf']['pruefer'] ?? null) ? $this->i['kopf']['pruefer'] : [];
        $h = 24.0;
        $this->platz($h);
        $y0 = $this->y;
        $this->pdf->rechteck(self::LINKS, $y0, self::BREITE, $h);
        $this->pdf->text(self::LINKS + 2, $y0 + 4.5, 'Prüfer', 9.0, true);
        $name = (string) ($p['name'] ?? ($pruefer['name'] ?? ''));
        $this->pdf->text(self::LINKS + 2, $y0 + 9.5, $name !== '' ? $name : '–', 8.5);
        $quali = $this->zeilen([['t' => (string) ($p['funktion'] ?? ($pruefer['qualifikation'] ?? '')), 'pt' => 7.5]], 70.0);
        $this->schreiben(array_slice($quali, 0, 2), self::LINKS + 2, $y0 + 10.8);
        $this->pdf->text(self::LINKS + 2, $y0 + 20.5, 'Ort, Datum: ' . ($p !== null ? self::verbinden([(string) $p['ort'], Zeit::anzeige((string) $p['unterschrieben_am'])], ', ') : ''),
            7.5, false, $p !== null ? 0.0 : 0.4);
        $x = self::LINKS + 95.0;
        if ($p !== null) {
            $this->pdf->unterschrift((array) $p['striche'], $x, $y0 + 1.5, 80.0, 17.0);
        }
        $this->pdf->linie($x, $y0 + 19.0, self::RECHTS - 2, $y0 + 19.0, 0.2);
        $this->pdf->text($x, $y0 + 22.2, 'Unterschrift', 6.5, false, 0.4);
        $this->y = $y0 + $h + 2;
    }

    // ================================================================ Seiten

    private function neueSeite(): void
    {
        $this->pdf->seite();
        $firma = $this->firma();
        $korrektur = (int) ($this->bericht['fassung'] ?? 1) > 1 ? 'Korrektur (Fassung ' . (int) $this->bericht['fassung'] . ')' : '';
        $this->pdf->text(self::LINKS, 22, 'Inbetriebnahme', 18, true);
        $this->pdf->text(self::LINKS, 29, 'Stromerzeugungsaggregate', 14, true);
        if ($korrektur !== '') {
            $this->pdf->text(self::LINKS, 34.5, $korrektur, 9.5, true);
        }
        if ($firma['name'] !== '') {
            $pt = 12.0;
            while ($pt > 8.0 && $this->pdf->breite($firma['name'], $pt, true) > 95.0) {
                $pt -= 0.5;
            }
            $this->pdf->textRechts(self::RECHTS, 20.5, $this->pdf->umbruch($firma['name'], 95.0, $pt, true)[0], $pt, true);
        }
        $y = 25.0;
        foreach (array_slice($this->pdf->umbruch($firma['zusatz'], 95.0, 7.5), 0, 2) as $z) {
            if ($z !== '') {
                $this->pdf->textRechts(self::RECHTS, $y, $z, 7.5);
                $y += 3.3;
            }
        }
        $nr = self::verbinden([
            'Prüfprotokoll Nr. ' . $this->nummer(),
            'Fassung ' . (int) ($this->bericht['fassung'] ?? 1),
            (string) $this->i['kopf']['auftrag_nr'] !== '' ? 'Auftrag ' . $this->i['kopf']['auftrag_nr'] : '',
            (string) $this->i['kopf']['projekt_nr'] !== '' ? 'Projekt ' . $this->i['kopf']['projekt_nr'] : '',
        ]);
        $this->pdf->textRechts(self::RECHTS, 34.0, $this->pdf->umbruch($nr, 120.0, 8.0)[0], 8.0);
        $this->pdf->linie(self::LINKS, 36.5, self::RECHTS, 36.5, 0.4);
        $this->y = self::OBEN;
        if ($this->seitenZeile !== '') {
            $zeilen = $this->zeilen([['t' => $this->seitenZeile, 'pt' => 10.0, 'fett' => true]], self::BREITE);
            $this->y = $this->schreiben(array_slice($zeilen, 0, 2), self::LINKS, $this->y - 1.5) + 1.5;
        }
    }

    /** Fuß: Linie, vier Spalten Firmendaten, Nummer, Prüfsumme, Blatt. */
    private function fuss(int $blatt, int $gesamt): void
    {
        $firma = $this->firma();
        $this->pdf->linie(self::LINKS, self::FUSS, self::RECHTS, self::FUSS, 0.3);
        $spalten = [
            array_merge($firma['name'] !== '' ? [['t' => $firma['name'], 'pt' => 6.5, 'fett' => true]] : [],
                $this->ohneErsteZeile($firma['anschrift'], $firma['name'])),
            [['t' => $firma['kontakt'], 'pt' => 6.5]],
            [['t' => $firma['bank'], 'pt' => 6.5]],
            [['t' => $firma['register'], 'pt' => 6.5]],
        ];
        foreach ($spalten as $n => $teile) {
            $zeilen = array_slice(array_values(array_filter($this->zeilen($teile, 43.0), static fn (array $z): bool => $z['t'] !== '')), 0, 5);
            $this->schreiben($zeilen, self::LINKS + 45.0 * $n, self::FUSS + 1.0);
        }
        $hash = (string) ($this->bericht['inhalt_hash'] ?? '');
        $links = self::verbinden([
            $this->nummer(),
            'Fassung ' . (int) ($this->bericht['fassung'] ?? 1),
            $hash !== '' ? 'Prüfsumme ' . self::kurz($hash) : '',
            $this->vorschau ? $this->wasserzeichenText() : '',
        ]);
        $this->pdf->text(self::LINKS, 291.5, $links, 6.0, false, 0.25);
        $this->pdf->textRechts(self::RECHTS, 291.5, 'Blatt ' . $blatt . ' von ' . $gesamt, 6.0, false, 0.25);
    }

    // ================================================================ Bausteine (aus BerichtPdf kopiert)

    /** Platz für $mm – sonst eine neue Seite (mit Abschnittskopf „Fortsetzung“). */
    private function platz(float $mm): void
    {
        if ($this->y + $mm <= self::UNTEN) {
            return;
        }
        $this->neueSeite();
        if ($this->abschnitt !== '') {
            $this->abschnittsKopf($this->abschnitt . ' (Fortsetzung)', '');
        }
    }

    private function abschnitt(string $titel, string $zusatz = '', float $zusammen = 7.0): void
    {
        $this->abschnitt = '';
        $this->platz(5.0 + $zusammen);
        $this->abschnitt = $titel;
        $this->abschnittsKopf($titel, $zusatz);
    }

    private function abschnittsKopf(string $titel, string $zusatz): void
    {
        $this->pdf->rechteck(self::LINKS, $this->y, self::BREITE, 5.0, 0.86);
        $this->pdf->text(self::LINKS + self::POLSTER_X, $this->y + 3.6, $titel, 9.0, true);
        if ($zusatz !== '') {
            $this->pdf->text(self::LINKS + self::POLSTER_X + $this->pdf->breite($titel, 9.0, true) + 2.0, $this->y + 3.6, $zusatz, 6.5, false, 0.3);
        }
        $this->y += 5.0;
    }

    private function abschnittEnde(): void
    {
        $this->abschnitt = '';
        $this->y += 2.2;
    }

    /** @param list<array<string,mixed>> $zellen */
    private function zeile(array $zellen, float $min = 4.8): void
    {
        $inhalt = [];
        $h = $min;
        foreach ($zellen as $n => $z) {
            $einzug = (float) ($z['einzug'] ?? 0.0);
            $inhalt[$n] = $this->zeilen((array) ($z['teile'] ?? []), (float) $z['b'] - 2 * self::POLSTER_X - $einzug);
            $h = max($h, $this->hoehe($inhalt[$n]) + 2 * self::POLSTER_Y, (float) ($z['min'] ?? 0.0));
        }
        $this->platz($h);
        $x = self::LINKS;
        foreach ($zellen as $n => $z) {
            $b = (float) $z['b'];
            $this->pdf->rechteck($x, $this->y, $b, $h, isset($z['grau']) ? (float) $z['grau'] : null);
            $this->schreiben($inhalt[$n], $x + self::POLSTER_X + (float) ($z['einzug'] ?? 0.0), $this->y + self::POLSTER_Y);
            if (isset($z['zeichne']) && is_callable($z['zeichne'])) {
                ($z['zeichne'])($x, $this->y, $b, $h);
            }
            $x += $b;
        }
        $this->y += $h;
    }

    private function kopfZeile(string $label, array $teile, ?string $label2 = null, array $teile2 = []): void
    {
        $teile = array_values(array_filter($teile, static fn (array $t): bool => trim((string) $t['t']) !== ''));
        if ($teile === []) {
            $teile = [['t' => '–', 'grau' => 0.4]];
        }
        $l = ['b' => self::LABEL, 'grau' => 0.95, 'teile' => [['t' => $label, 'pt' => 7.2, 'fett' => true]]];
        if ($label2 === null) {
            $zellen = [$l, ['b' => self::BREITE - self::LABEL, 'teile' => $teile]];
        } else {
            $teile2 = array_values(array_filter($teile2, static fn (array $t): bool => trim((string) $t['t']) !== ''));
            $zellen = [$l, ['b' => 47.0, 'teile' => $teile], ['b' => 30.0, 'grau' => 0.95, 'teile' => [['t' => $label2, 'pt' => 7.2, 'fett' => true]]],
                ['b' => self::BREITE - self::LABEL - 47.0 - 30.0, 'teile' => $teile2 !== [] ? $teile2 : [['t' => '–', 'grau' => 0.4]]]];
        }
        $this->zeile($zellen);
    }

    private function janeinZeile(string $frage, string $wert): void
    {
        $this->zeile([
            ['b' => self::BREITE - 40.0, 'teile' => [['t' => $frage . ':']]],
            ['b' => 40.0, 'teile' => [], 'zeichne' => function (float $x, float $y, float $b, float $h) use ($wert): void {
                foreach (['ja' => 'Ja', 'nein' => 'Nein'] as $w => $text) {
                    $this->pdf->kaestchen($x + 3.0, $y + ($h - 3.4) / 2, $wert === $w ? 'x' : '', 3.4);
                    $this->pdf->text($x + 7.6, $y + $h / 2 + 1.1, $text, self::PT, $wert === $w);
                    $x += 19.0;
                }
            }],
        ]);
    }

    /**
     * @param list<array{t:string,pt?:float,fett?:bool,grau?:float}> $teile
     * @return list<array{t:string,pt:float,fett:bool,grau:float}>
     */
    private function zeilen(array $teile, float $breite): array
    {
        $out = [];
        foreach ($teile as $t) {
            $text = (string) ($t['t'] ?? '');
            if (trim($text) === '') {
                continue;
            }
            $pt = (float) ($t['pt'] ?? self::PT);
            $fett = (bool) ($t['fett'] ?? false);
            foreach ($this->pdf->umbruch($text, max(5.0, $breite), $pt, $fett) as $z) {
                $out[] = ['t' => $z, 'pt' => $pt, 'fett' => $fett, 'grau' => (float) ($t['grau'] ?? 0.0)];
            }
        }
        return $out;
    }

    private function hoehe(array $zeilen): float
    {
        $h = 0.0;
        foreach ($zeilen as $z) {
            $h += Tabelle::zeilenhoehe($z['pt']);
        }
        return $h;
    }

    private function schreiben(array $zeilen, float $x, float $y): float
    {
        foreach ($zeilen as $z) {
            $h = Tabelle::zeilenhoehe($z['pt']);
            $this->pdf->text($x, $y + $h * 0.78, $z['t'], $z['pt'], $z['fett'], $z['grau']);
            $y += $h;
        }
        return $y;
    }

    /** @param list<array{0:string,1:string}> $eintraege */
    private function legende(float $x, float $grundlinie, array $eintraege, float $pt = 6.5): void
    {
        foreach ($eintraege as $n => [$symbol, $text]) {
            if ($n > 0) {
                $this->pdf->text($x, $grundlinie, '·', $pt, false, 0.3);
                $x += $this->pdf->breite('· ', $pt);
            }
            if ($symbol !== '') {
                $this->pdf->kaestchen($x, $grundlinie - 2.3, $symbol === 'haken' ? 'io' : 'nio', 2.6);
                $x += 3.4;
            }
            $this->pdf->text($x, $grundlinie, $text, $pt, false, 0.3);
            $x += $this->pdf->breite($text . ' ', $pt);
        }
    }

    // ================================================================ Texte

    /** @return array{name:string,zusatz:string,anschrift:string,kontakt:string,bank:string,register:string} */
    private function firma(): array
    {
        $f = is_array($this->i['auftragnehmer'] ?? null) ? $this->i['auftragnehmer'] : [];
        $out = [];
        foreach (['name', 'zusatz', 'anschrift', 'kontakt', 'bank', 'register'] as $feld) {
            $out[$feld] = trim((string) ($f[$feld] ?? ''));
        }
        return $out;
    }

    private function ohneErsteZeile(string $anschrift, string $name): array
    {
        $zeilen = preg_split('/\R/u', $anschrift) ?: [];
        if ($zeilen !== [] && trim((string) $zeilen[0]) === $name) {
            array_shift($zeilen);
        }
        return [['t' => implode("\n", $zeilen), 'pt' => 6.5]];
    }

    private function konto(string $rolle, array $u): string
    {
        $pruefer = is_array($this->i['kopf']['pruefer'] ?? null) ? $this->i['kopf']['pruefer'] : [];
        $name = $rolle === 'pruefer' && (string) ($pruefer['konto'] ?? '') !== '' ? (string) $pruefer['konto'] : (string) ($u['username'] ?? '');
        $id = (string) ($u['user_id'] ?? '');
        return ($rolle === 'pruefer' ? 'Konto ' : 'am Gerät von Konto ') . self::einzeilig($name !== '' ? $name : '–') . ($id !== '' ? ' (#' . (int) $id . ')' : '');
    }

    /** @return array{nummer:string,fassung:string,inhalt_hash:string,abgeschlossen_am:string,grund:string}|null */
    private function vorgaenger(): ?array
    {
        $v = $this->i['vorgaenger'] ?? null;
        if (!is_array($v)) {
            return null;
        }
        $out = [];
        foreach (['nummer', 'fassung', 'inhalt_hash', 'abgeschlossen_am', 'grund'] as $feld) {
            $out[$feld] = (string) ($v[$feld] ?? '');
        }
        return $out;
    }

    private function nummer(): string
    {
        $nummer = (string) ($this->bericht['nummer'] ?? '');
        return $nummer !== '' ? $nummer : 'Entwurf #' . (int) ($this->bericht['id'] ?? 0);
    }

    private function normenText(): string
    {
        $normen = $this->labels('normen', InbetriebnahmeKatalog::normen());
        $liste = array_map(static fn ($n): string => (string) ($normen[$n] ?? $n), (array) $this->i['grundlage']['normen']);
        if ((string) $this->i['grundlage']['sonstige'] !== '') {
            $liste[] = (string) $this->i['grundlage']['sonstige'];
        }
        return $liste !== [] ? implode(', ', $liste) : '–';
    }

    /** @return array{0:string,1:list<string>} [Beschriftung, Geräte] */
    private function messgeraete(): array
    {
        $geraete = array_values(array_filter(is_array($this->i['messgeraete'] ?? null) ? $this->i['messgeraete'] : [], 'is_array'));
        $normen = array_values(array_unique(array_filter(array_map(static fn ($g): string => trim((string) ($g['norm'] ?? '')), $geraete))));
        $gemeinsam = count($normen) === 1 && count(array_filter($geraete, static fn ($g): bool => trim((string) ($g['norm'] ?? '')) === '')) === 0 ? $normen[0] : '';
        $liste = [];
        foreach ($geraete as $g) {
            $liste[] = trim((string) ($g['fabrikat'] ?? '') . ' ' . (string) ($g['typ'] ?? ''))
                . ((string) ($g['seriennummer'] ?? '') !== '' ? ', Nr. ' . $g['seriennummer'] : '')
                . ((string) ($g['kalibriert_bis'] ?? '') !== '' ? ', kalibriert bis ' . self::datum((string) $g['kalibriert_bis']) : '')
                . ($gemeinsam === '' && trim((string) ($g['norm'] ?? '')) !== '' ? ' (' . $g['norm'] . ')' : '');
        }
        return [$gemeinsam !== '' ? 'Messgeräte nach ' . $gemeinsam : 'Messgeräte', $liste];
    }

    /** Die Bewertung eines Aggregats aus dem eingefrorenen (bzw. gerechneten) Inhalt. */
    private function bewertungVon(array $a): array
    {
        return (array) ($this->i['bewertung']['aggregate'][(string) $a['z']] ?? []);
    }

    /** @return array{0:string,1:string} [Symbol, Wort] – immer ein Wort, nie nur ein Zeichen */
    private function ergebnis1(string $auto, string $pruefer): array
    {
        $abweichend = self::abweichend($auto, $pruefer) ? ' (abweichend bewertet)' : '';
        if ($pruefer === 'io') {
            return ['haken', $abweichend !== '' ? 'in Ordnung' . $abweichend : ($auto === 'hinweis' ? 'in Ordnung, mit Hinweis' : 'in Ordnung')];
        }
        if ($pruefer === 'nio') {
            return ['kreuz', 'nicht in Ordnung' . $abweichend];
        }
        return match ($auto) {
            'ok'      => ['haken', 'in Ordnung'],
            'hinweis' => ['haken', 'in Ordnung, mit Hinweis'],
            'mangel'  => ['kreuz', 'Mangel'],
            'fehlt'   => ['', '… Wert fehlt'],
            'manuell' => ['', '? vom Prüfer zu bewerten'],
            default   => ['', 'nicht gemessen'],
        };
    }

    /**
     * Widerspricht die Wahl des Prüfers der automatischen Bewertung? i.O. bei
     * „mangel“ oder „manuell“ (§8: dann mit Begründung), n.i.O. bei „ok“ oder
     * „hinweis“ – nur dann steht „abweichend bewertet“ im PDF.
     */
    private static function abweichend(string $auto, string $pruefer): bool
    {
        return ($pruefer === 'io' && in_array($auto, ['mangel', 'manuell'], true)) || ($pruefer === 'nio' && in_array($auto, ['ok', 'hinweis'], true));
    }

    /** Ein Parameter der Grenzwerte als Text. */
    private function p(string $schluessel): string
    {
        $p = is_array($this->i['grenzwerte'] ?? null) ? $this->i['grenzwerte'] : [];
        return (string) ($p[$schluessel] ?? '');
    }

    private function labels(string $teil, array $ersatz): array
    {
        $l = $this->i['labels'][$teil] ?? null;
        return is_array($l) && $l !== [] ? $l + $ersatz : $ersatz;
    }

    private function wasserzeichenText(): string
    {
        return match ((string) ($this->bericht['status'] ?? '')) {
            'geprueft'  => 'VORSCHAU – Kundenbestätigung fehlt',
            'verworfen' => 'VERWORFEN – nicht gültig',
            default     => 'VORSCHAU – nicht abgeschlossen',
        };
    }

    private function erzeugtAm(): string
    {
        $b = $this->bericht;
        $kandidaten = $this->vorschau
            ? [$b['eingefroren_am'] ?? null, $b['updated_at'] ?? null, $b['created_at'] ?? null]
            : [$b['abgeschlossen_am'] ?? null, $b['eingefroren_am'] ?? null, $b['updated_at'] ?? null];
        foreach ($kandidaten as $k) {
            if (is_string($k) && $k !== '' && strtotime($k) !== false) {
                return $k;
            }
        }
        return '2000-01-01T00:00:00+00:00';
    }

    private function dokumentId(): string
    {
        $hash = (string) ($this->bericht['inhalt_hash'] ?? '');
        if (preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
            try {
                $hash = Kanon::hash($this->i);
            } catch (\Throwable) {
                $hash = hash('sha256', (string) json_encode($this->i));
            }
        }
        return substr($hash, 0, 32);
    }

    // ================================================================ kleine Hilfen

    /** Messwert mit Operator und Einheit: „> 550 MΩ“, „0,42 Ω“ – leer bleibt leer. */
    private static function wert(array $w, string $einheit): string
    {
        $v = trim((string) ($w['w'] ?? ''));
        if ($v === '') {
            return '';
        }
        $op = (string) ($w['op'] ?? '');
        return ($op === '<' || $op === '>' ? $op . ' ' : '') . Felder::komma($v) . ' ' . $einheit;
    }

    /** Dezimaltext eines Anteils („0.05“) als Prozentzahl. */
    private static function prozent(string $anteil): float
    {
        return round((Grenzwerte::zahl($anteil) ?? 0.0) * 100, 4);
    }

    private static function datum(string $d): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) === 1 ? $m[3] . '.' . $m[2] . '.' . $m[1] : ($d !== '' ? $d : '–');
    }

    private static function kurz(string $hash): string
    {
        return implode(' ', str_split(substr($hash, 0, 16), 4));
    }

    private static function hoch(int $n): string
    {
        return $n <= 9 ? self::HOCH[(string) $n] : '(' . $n . ')';
    }

    private static function verbinden(array $teile, string $mit = ' · '): string
    {
        return implode($mit, array_filter(array_map(static fn ($t): string => trim((string) $t), $teile), static fn (string $t): bool => $t !== ''));
    }

    private static function einzeilig(string $text): string
    {
        return self::verbinden(preg_split('/\R/u', $text) ?: [], ', ');
    }
}
