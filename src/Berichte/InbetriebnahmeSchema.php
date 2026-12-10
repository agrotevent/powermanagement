<?php
declare(strict_types=1);

namespace App\Berichte;

use App\Services\SchutzService;
use App\Support\Zeit;

/**
 * Aufbau und Bereinigung des Inhalts eines Inbetriebnahmeprotokolls
 * „Stromerzeuger“ (berichte.art = 'inbetriebnahme').
 *
 * Wie beim Übergabebericht (BerichtSchema) schickt der Browser den ganzen
 * Inhalt als ein JSON-Feld; durch kommt nur, was hier beschrieben ist –
 * alles als Text (Zahlen als Dezimaltext), Listen und Objekte (Kanon).
 * Die Typen sind die Mini-Sprache aus BerichtSchema (z:N, t:N, zahl,
 * ganz:N, datum, b, e:…, w), die Felder filtert BerichtSchema::felder().
 *
 * Ein Aggregat entsteht und geht nie im Autosave: bereinigen() findet die
 * Aggregate nur über ihren Schlüssel „z“ im gespeicherten Stand, in dessen
 * Reihenfolge. Ein unbekanntes z wird übergangen, ein fehlendes bleibt, wie
 * es gespeichert war. Die Server-Felder (z, objekt_id, inventar_id, quelle)
 * kommen immer aus dem gespeicherten Aggregat – eine fremde ID aus der
 * Anfrage kommt so nie ins Protokoll. Neue Aggregate legt nur
 * BerichtService::aggregateHinzufuegen() an, jede Vorbelegung geht vorher
 * durch normal().
 */
final class InbetriebnahmeSchema
{
    public const MAX_AGGREGATE = 20;
    public const MAX_BYTES = 524288;
    public const MAX_GERAETE = 10;
    public const MAX_MAENGEL = 100;

    /** Schlüssel eines Aggregats: ein Buchstabe vorweg, damit er nie als Zahl gelesen wird. */
    public const ZEILE = '/^[a-z][a-z0-9]{5,15}$/';

    /** Je Aggregat: nur vom Server, nie aus dem Browser. */
    public const SERVER_FELDER = ['z', 'objekt_id', 'inventar_id', 'quelle'];

    public const QUELLEN = ['anlage', 'inventar', 'beide', 'hand'];

    /**
     * Vorgabe „Nächste Prüfung“: ein Aggregat wird an jedem neuen Aufstellort
     * vor der Inbetriebnahme geprüft; dazu die Wiederholungsprüfung.
     */
    public const NAECHSTE = 'vor jeder Inbetriebnahme an einem neuen Aufstellort; Wiederholungsprüfung nach DGUV Vorschrift 3';

    /** Messwertfelder je Aggregat (je {op, w}). */
    public const MESSWERTE = ['u12', 'u23', 'u31', 'u1n', 'u2n', 'u3n', 'f', 'riso', 'rpe', 'erdung', 'idelta', 'ta', 'ub', 'u_last', 'f_last'];

    private static ?array $muster = null;

    public static function leer(): array
    {
        return [
            'art'     => 'inbetriebnahme',
            'schema'  => '1',
            'katalog' => (string) InbetriebnahmeKatalog::VERSION,
            'kopf'    => [
                'veranstaltung' => '', 'zeitraum' => '', 'auftrag_nr' => '', 'projekt_nr' => '',
                'pruefdatum' => self::heute(), 'ort' => '', 'einsatzort' => '', 'qualifikation' => '',
                'projektleiter_kunde' => '', 'anlagenverantwortlicher' => '', 'bereitschaft' => '',
                'kunde' => ['firma' => '', 'anschrift' => '', 'kundennummer' => '', 'ansprechpartner' => '', 'telefon' => '', 'email' => '', 'quelle' => 'freitext'],
            ],
            'grundlage'   => ['normen' => [], 'sonstige' => '', 'grund' => ''],
            'aggregate'   => [],
            'messung'     => ['geraete' => []],
            'maengel'     => [],
            'bemerkungen' => '',
            'ergebnis'    => ['betriebsbereit' => '', 'maengelfrei' => '', 'instand_bis' => '', 'einweisung_an' => '', 'naechste' => self::NAECHSTE],
            'abschluss'   => ['warnungen_bestaetigt' => []],
            'grenzwerte'  => [],
        ];
    }

    /** Ein leeres Aggregat („von Hand“) mit neuem Schlüssel. */
    public static function aggregatLeer(): array
    {
        $w = [];
        foreach (self::MESSWERTE as $feld) {
            $w[$feld] = ['op' => '', 'w' => ''];
        }
        $w += ['drehfeld' => '', 'riso_u' => '500', 'riso_grund' => '', 'erdung_methode' => '', 'erdung_basis' => '', 'erdung_grenze' => '',
            'last_kw' => '', 'probelauf_min' => '', 'bh' => '', 'kraftstoff_stand' => ''];
        ksort($w);
        return [
            'z' => self::neueZeile(), 'objekt_id' => '', 'inventar_id' => '', 'quelle' => 'hand',
            'daten' => [
                'bezeichnung' => '', 'kennung' => '', 'hersteller' => '', 'typ' => '', 'seriennummer' => '', 'baujahr' => '',
                'leistung_kva' => '', 'leistung_kw' => '', 'spannung' => '400', 'frequenz' => '50', 'phasen' => '3', 'nennstrom' => '',
                'kraftstoff' => '', 'tank_l' => '', 'verbrauch_l_h' => '', 'steuerung' => '', 'schallpegel' => '', 'aufstellort' => '', 'anschluesse' => '',
            ],
            'netz'   => ['form' => '', 'erder' => '', 'rcd' => ['bez' => '', 'in' => '', 'typ' => '', 'idn' => '', 's' => '0'], 'imd_ran' => ''],
            'punkte' => ['besichtigung' => [], 'erprobung' => []],
            'punkt_bemerkung' => [],
            'w'      => $w,
            'pruefer' => 'auto', 'begruendung' => '', 'bem' => '',
            'abgeleitet' => [],
        ];
    }

    public static function neueZeile(): string
    {
        return 'a' . bin2hex(random_bytes(4));
    }

    /**
     * Der gespeicherte Inhalt mit allen Schlüsseln des Schemas – für Anzeige,
     * Bewertung und zum Einfrieren. Listen bleiben, wie sie sind; was nur ein
     * eingefrorenes Protokoll hat (labels, texte, bewertung …), bleibt stehen.
     */
    public static function vollstaendig(array $inhalt): array
    {
        $voll = array_replace_recursive(self::leer(), $inhalt);
        $voll['maengel'] = is_array($inhalt['maengel'] ?? null) ? array_values($inhalt['maengel']) : [];
        $voll['grundlage']['normen'] = is_array($inhalt['grundlage']['normen'] ?? null) ? array_values($inhalt['grundlage']['normen']) : [];
        $voll['messung']['geraete'] = is_array($inhalt['messung']['geraete'] ?? null) ? array_values(array_map('strval', $inhalt['messung']['geraete'])) : [];
        $voll['abschluss']['warnungen_bestaetigt'] = is_array($inhalt['abschluss']['warnungen_bestaetigt'] ?? null)
            ? array_values($inhalt['abschluss']['warnungen_bestaetigt']) : [];
        $voll['aggregate'] = [];
        foreach (is_array($inhalt['aggregate'] ?? null) ? array_values($inhalt['aggregate']) : [] as $a) {
            if (!is_array($a)) {
                continue;
            }
            $leer = self::aggregatLeer();
            $leer['z'] = '';
            $agg = array_replace_recursive($leer, $a);
            $agg['punkte'] = ['besichtigung' => (array) ($a['punkte']['besichtigung'] ?? []), 'erprobung' => (array) ($a['punkte']['erprobung'] ?? [])];
            $agg['punkt_bemerkung'] = (array) ($a['punkt_bemerkung'] ?? []);
            $agg['abgeleitet'] = is_array($a['abgeleitet'] ?? null) ? array_values($a['abgeleitet']) : [];
            $voll['aggregate'][] = $agg;
        }
        return $voll;
    }

    /**
     * Rohen Inhalt aus dem Browser auf das Schema bringen.
     *
     * @param array $roh wie aus json_decode(…, true)
     * @param array $alt der gespeicherte Stand (Quelle der Server-Felder und der Aggregate)
     * @return array{inhalt:array, hinweise:list<string>}
     */
    public static function bereinigen(array $roh, array $alt): array
    {
        $hinweise = [];
        $m = self::muster();
        $alt = self::vollstaendig($alt);

        $inhalt = [
            'art'       => 'inbetriebnahme',
            'schema'    => (string) $alt['schema'],
            'katalog'   => (string) $alt['katalog'],
            'kopf'      => BerichtSchema::felder($m['kopf'], $roh['kopf'] ?? null),
            'grundlage' => [
                'normen'   => BerichtSchema::schluesselListe($roh['grundlage']['normen'] ?? null, array_keys(InbetriebnahmeKatalog::normen()), 20),
                'sonstige' => BerichtSchema::zeile($roh['grundlage']['sonstige'] ?? '', 255),
                'grund'    => BerichtSchema::felder(['grund' => $m['grund']], $roh['grundlage'] ?? null)['grund'],
            ],
            'aggregate'   => [],
            'messung'     => ['geraete' => BerichtSchema::idListe($roh['messung']['geraete'] ?? null, self::MAX_GERAETE)],
            'maengel'     => [],
            'bemerkungen' => BerichtSchema::text($roh['bemerkungen'] ?? '', 4000),
            'ergebnis'    => BerichtSchema::felder($m['ergebnis'], $roh['ergebnis'] ?? null),
            'abschluss'   => ['warnungen_bestaetigt' => BerichtSchema::codes($roh['abschluss']['warnungen_bestaetigt'] ?? null)],
            'grenzwerte'  => is_array($alt['grenzwerte']) ? $alt['grenzwerte'] : [],
        ];

        // Kopf: Qualifikation kommt aus dem Konto, das Prüfdatum ist Pflicht.
        $inhalt['kopf']['qualifikation'] = (string) $alt['kopf']['qualifikation'];
        if ($inhalt['kopf']['pruefdatum'] === '') {
            $inhalt['kopf']['pruefdatum'] = (string) $alt['kopf']['pruefdatum'] !== '' ? (string) $alt['kopf']['pruefdatum'] : self::heute();
        }

        // ---------------------------------------------- Aggregate: nur über z, in der gespeicherten Reihenfolge
        $rohNachZ = [];
        $unbekannt = 0;
        $altZ = [];
        foreach ($alt['aggregate'] as $a) {
            $altZ[(string) $a['z']] = true;
        }
        foreach (is_array($roh['aggregate'] ?? null) ? array_values($roh['aggregate']) : [] as $ra) {
            $z = is_array($ra) && is_string($ra['z'] ?? null) ? $ra['z'] : '';
            if (!isset($altZ[$z])) {
                $unbekannt++;
                continue;
            }
            $rohNachZ[$z] ??= $ra;
        }
        if ($unbekannt > 0) {
            $hinweise[] = 'Ein Generator wird nur über „+ Generator hinzufügen“ angelegt – ' . $unbekannt . ' unbekannte(r) Eintrag/Einträge übergangen.';
        }
        $fehlt = 0;
        foreach ($alt['aggregate'] as $vorher) {
            $z = (string) $vorher['z'];
            if (!isset($rohNachZ[$z])) {
                $fehlt++;
                $inhalt['aggregate'][] = $vorher;
                continue;
            }
            $agg = self::aggregatFelder($rohNachZ[$z]);
            foreach (self::SERVER_FELDER as $feld) {
                $agg[$feld] = (string) ($vorher[$feld] ?? '');
            }
            $agg['abgeleitet'] = BerichtSchema::abgeleitet($rohNachZ[$z], $agg, $vorher);
            $inhalt['aggregate'][] = self::ordnen($agg);
        }
        if ($fehlt > 0) {
            $hinweise[] = $fehlt . ' Generator(en) fehlte(n) in der Anfrage und bleiben, wie gespeichert – entfernt wird nur über „Aggregat entfernen“.';
        }

        // ---------------------------------------------- Mängel
        $zSet = [];
        foreach ($inhalt['aggregate'] as $a) {
            $zSet[(string) $a['z']] = true;
        }
        $rohMaengel = is_array($roh['maengel'] ?? null) ? array_values($roh['maengel']) : [];
        foreach (array_slice($rohMaengel, 0, self::MAX_MAENGEL) as $rm) {
            if (!is_array($rm)) {
                continue;
            }
            $mangel = BerichtSchema::felder($m['mangel'], $rm);
            if (!isset($zSet[$mangel['aggregat']])) {
                $mangel['aggregat'] = '';
            }
            if ($mangel['text'] !== '' || $mangel['frist'] !== '' || $mangel['behoben'] !== '') {
                $inhalt['maengel'][] = $mangel;
            }
        }
        return ['inhalt' => $inhalt, 'hinweise' => $hinweise];
    }

    /**
     * Derselbe Feldfilter für ein Aggregat aus der Vorbelegung (ohne
     * gespeicherten Stand): float und int werden Dezimaltext, NULL und ''
     * bleiben leer. Die Server-Felder bleiben, wie der Server sie setzt;
     * `abgeleitet` behält nur Pfade, die danach nicht leer sind.
     */
    public static function normal(array $aggregat): array
    {
        $agg = self::aggregatFelder($aggregat);
        $agg['z'] = preg_match(self::ZEILE, (string) ($aggregat['z'] ?? '')) === 1 ? (string) $aggregat['z'] : self::neueZeile();
        foreach (['objekt_id', 'inventar_id'] as $feld) {
            $wert = $aggregat[$feld] ?? '';
            $agg[$feld] = (is_int($wert) || (is_string($wert) && ctype_digit($wert))) && (int) $wert > 0 ? (string) (int) $wert : '';
        }
        $agg['quelle'] = in_array($aggregat['quelle'] ?? '', self::QUELLEN, true) ? (string) $aggregat['quelle'] : 'hand';
        $pfade = [];
        foreach (is_array($aggregat['abgeleitet'] ?? null) ? $aggregat['abgeleitet'] : [] as $pfad) {
            $wert = is_string($pfad) ? BerichtSchema::anPfad($agg, $pfad) : null;
            if (is_string($wert) && $wert !== '' && !in_array($pfad, $pfade, true)) {
                $pfade[] = $pfad;
            }
        }
        $agg['abgeleitet'] = $pfade;
        return self::ordnen($agg);
    }

    /**
     * Die Spalten der Liste aus dem Inhalt (standort_name ersetzt
     * BerichtService durch den Namen des Standorts, wenn es einen gibt).
     *
     * @return array{titel:string,veranstaltung:string,kunde_name:string,pruefdatum:string,standort_name:string}
     */
    public static function listenfelder(array $inhalt): array
    {
        $kopf = is_array($inhalt['kopf'] ?? null) ? $inhalt['kopf'] : [];
        $ersteZeile = static fn (mixed $t, int $n): string => mb_substr(trim(explode("\n", (string) $t)[0]), 0, $n);
        $namen = [];
        foreach (is_array($inhalt['aggregate'] ?? null) ? $inhalt['aggregate'] : [] as $a) {
            $name = trim((string) ($a['daten']['bezeichnung'] ?? ''));
            if ($name !== '') {
                $namen[] = $name;
            }
        }
        $datum = (string) ($kopf['pruefdatum'] ?? '');
        return [
            'titel'         => $ersteZeile(implode(', ', $namen), 255),
            'veranstaltung' => $ersteZeile($kopf['veranstaltung'] ?? '', 255),
            'kunde_name'    => $ersteZeile($kopf['kunde']['firma'] ?? '', 255),
            'pruefdatum'    => preg_match('/^\d{4}-\d{2}-\d{2}$/', $datum) === 1 ? $datum : self::heute(),
            'standort_name' => $ersteZeile($kopf['einsatzort'] ?? '', 190),
        ];
    }

    // ------------------------------------------------------------ intern

    /** Die Felder eines Aggregats (ohne Server-Felder), gefiltert nach dem Muster. */
    private static function aggregatFelder(mixed $roh): array
    {
        $roh = is_array($roh) ? $roh : [];
        $m = self::muster();
        $agg = [
            'daten'  => BerichtSchema::felder($m['daten'], $roh['daten'] ?? null),
            'netz'   => BerichtSchema::felder($m['netz'], $roh['netz'] ?? null),
            'punkte' => [
                'besichtigung' => BerichtSchema::punkte($roh['punkte']['besichtigung'] ?? null, InbetriebnahmeKatalog::besichtigung()),
                'erprobung'    => BerichtSchema::punkte($roh['punkte']['erprobung'] ?? null, InbetriebnahmeKatalog::erprobung()),
            ],
            'punkt_bemerkung' => [],
            'w'      => BerichtSchema::felder($m['w'], $roh['w'] ?? null),
        ] + BerichtSchema::felder($m['bewertung'], $roh);
        $punktSchluessel = array_merge(array_keys(InbetriebnahmeKatalog::besichtigung()), array_keys(InbetriebnahmeKatalog::erprobung()));
        if (is_array($roh['punkt_bemerkung'] ?? null)) {
            foreach ($roh['punkt_bemerkung'] as $schluessel => $text) {
                $schluessel = (string) $schluessel;
                $text = BerichtSchema::text($text, 500);
                if ($text !== '' && in_array($schluessel, $punktSchluessel, true)) {
                    $agg['punkt_bemerkung'][$schluessel] = $text;
                }
            }
        }
        return $agg;
    }

    /** Reihenfolge der Schlüssel wie in aggregatLeer() – nur der Lesbarkeit halber. */
    private static function ordnen(array $agg): array
    {
        $out = [];
        foreach (array_keys(self::aggregatLeer()) as $schluessel) {
            $out[$schluessel] = $agg[$schluessel] ?? '';
        }
        return $out;
    }

    /** Typen wie in BerichtSchema: z:N, t:N, zahl, ganz:N, datum, b, e:a|b (erster = Vorgabe), w Messwert. */
    private static function muster(): array
    {
        if (self::$muster !== null) {
            return self::$muster;
        }
        $ja = 'e:|ja|nein';
        $w = [];
        foreach (self::MESSWERTE as $feld) {
            $w[$feld] = 'w';
        }
        return self::$muster = [
            'kopf' => [
                'veranstaltung' => 'z:255', 'zeitraum' => 'z:255', 'auftrag_nr' => 'z:64', 'projekt_nr' => 'z:64', 'pruefdatum' => 'datum',
                'ort' => 'z:120', 'einsatzort' => 't:1000', 'qualifikation' => 'z:120',
                'projektleiter_kunde' => 'z:190', 'anlagenverantwortlicher' => 'z:190', 'bereitschaft' => 'z:120',
                'kunde' => ['firma' => 'z:255', 'anschrift' => 't:1000', 'kundennummer' => 'z:64', 'ansprechpartner' => 'z:190',
                    'telefon' => 'z:64', 'email' => 'z:190', 'quelle' => 'e:freitext|bericht'],
            ],
            'grund' => 'e:|' . implode('|', array_keys(InbetriebnahmeKatalog::gruende())),
            'daten' => [
                'bezeichnung' => 'z:190', 'kennung' => 'z:64', 'hersteller' => 'z:190', 'typ' => 'z:190', 'seriennummer' => 'z:190', 'baujahr' => 'ganz:4',
                'leistung_kva' => 'zahl', 'leistung_kw' => 'zahl', 'spannung' => 'zahl', 'frequenz' => 'zahl', 'phasen' => 'e:3|1', 'nennstrom' => 'zahl',
                'kraftstoff' => 'z:32', 'tank_l' => 'zahl', 'verbrauch_l_h' => 'zahl', 'steuerung' => 'z:120', 'schallpegel' => 'zahl',
                'aufstellort' => 't:500', 'anschluesse' => 'z:255',
            ],
            'netz' => [
                'form' => 'e:|' . implode('|', array_keys(InbetriebnahmeKatalog::netzformen())), 'erder' => 'z:120',
                'rcd'  => ['bez' => 'z:32', 'in' => 'zahl', 'typ' => 'e:' . implode('|', SchutzService::RCD_TYPEN), 'idn' => 'zahl', 's' => 'b'],
                'imd_ran' => 'zahl',
            ],
            'w' => $w + [
                'drehfeld' => 'e:|rechts|links', 'riso_u' => 'e:|250|500|1000', 'riso_grund' => 'z:255',
                'erdung_methode' => 'z:120', 'erdung_basis' => 'e:|generator|tt|eigen|keine', 'erdung_grenze' => 'zahl',
                'last_kw' => 'zahl', 'probelauf_min' => 'ganz:3', 'bh' => 'zahl', 'kraftstoff_stand' => 'z:32',
            ],
            'bewertung' => ['pruefer' => 'e:auto|io|nio', 'begruendung' => 'z:500', 'bem' => 't:1000'],
            'ergebnis'  => ['betriebsbereit' => $ja, 'maengelfrei' => $ja, 'instand_bis' => 'datum', 'einweisung_an' => 'z:190', 'naechste' => 'z:255'],
            'mangel'    => ['text' => 't:1000', 'aggregat' => 'z:16', 'frist' => 'datum', 'behoben' => 'datum'],
        ];
    }

    private static function heute(): string
    {
        return (new \DateTimeImmutable('now', Zeit::zone()))->format('Y-m-d');
    }
}
