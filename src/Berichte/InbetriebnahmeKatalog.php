<?php
declare(strict_types=1);

namespace App\Berichte;

/**
 * Was ein Inbetriebnahmeprotokoll „Stromerzeuger“ je Aggregat abfragt:
 * Prüfpunkte der Besichtigung und Erprobung, Normen, Gründe, Netzformen,
 * Messgrößen und die Bestätigungen des Kunden.
 *
 * Die Schlüssel bleiben stabil – sie stehen in jedem Protokoll. Die Texte
 * dürfen sich ändern; beim Einfrieren kopiert das Protokoll sie (`labels`).
 * Ändert sich der Inhalt fachlich, steigt VERSION.
 *
 * `kurz` = Kurzliste (beim Abschluss Pflicht für „betriebsbereit: ja“),
 * die übrigen Punkte sind aufklappbar. Die Bestätigungen haben dieselben
 * Schlüssel wie im Übergabebericht (Kundenmodus, bericht-kunde.js).
 *
 * Die Grenzwerte (InbetriebnahmeGrenzwerte) sind Vorgaben – die
 * verantwortliche Elektrofachkraft bestätigt sie vor der Einführung; keine
 * Rechtsberatung.
 */
final class InbetriebnahmeKatalog
{
    public const VERSION = 1;

    /** @return array<string, array{text:string, kurz:bool, quelle:string}> */
    public static function besichtigung(): array
    {
        return [
            'zustand'               => ['text' => 'Aggregat ohne sichtbare Schäden (Gehäuse, Türen, Schalldämmung, Steckvorrichtungen, Leitungen)', 'kurz' => true, 'quelle' => 'DGUV V3'],
            'aufstellung'           => ['text' => 'Standsicher, gegen Wegrollen gesichert; Abstände zu Gebäuden, brennbaren Stoffen und Verkehrswegen; gegen Unbefugte gesichert', 'kurz' => true, 'quelle' => 'DGUV I 203-032'],
            'abgas'                 => ['text' => 'Abgase ins Freie, nicht zu Fluchtwegen, Lüftungsöffnungen, Zelten oder Publikum; Abgasanlage dicht', 'kurz' => true, 'quelle' => 'DGUV I 203-032'],
            'kraftstoff_dicht'      => ['text' => 'Kraftstoffanlage dicht (Tank, Leitungen, Kupplungen)', 'kurz' => true, 'quelle' => 'Hersteller'],
            'auffangwanne'          => ['text' => 'Leckageschutz: doppelwandiger Tank oder Auffangwanne, Bindemittel vorhanden', 'kurz' => true, 'quelle' => 'AwSV'],
            'pe_anschluss'          => ['text' => 'Schutzleiter- und Potentialausgleichsanschluss vorhanden und angeschlossen', 'kurz' => true, 'quelle' => 'DIN VDE 0100-551'],
            'sternpunkt'            => ['text' => 'Sternpunktbehandlung passt zur Netzform (TN: N-PE-Brücke gesetzt; IT und Schutztrennung: offen)', 'kurz' => true, 'quelle' => 'DIN VDE 0100-551, Hersteller'],
            'steckvorrichtungen'    => ['text' => 'Anschlüsse im Freien mind. IP44, Abdeckungen vollständig, Zugentlastung', 'kurz' => true, 'quelle' => 'DIN VDE 0100-551/-711'],
            'wiederholungspruefung' => ['text' => 'Wiederholungsprüfung (DGUV Vorschrift 3) des Aggregats gültig', 'kurz' => true, 'quelle' => 'DGUV V3 § 5'],
            'feuerloescher'         => ['text' => 'Geeigneter, geprüfter Feuerlöscher in der Nähe', 'kurz' => true, 'quelle' => 'ASR A2.2'],
            'typenschild'           => ['text' => 'Typenschild lesbar; Typ, Seriennummer, Leistung stimmen', 'kurz' => false, 'quelle' => 'DIN EN ISO 8528-13'],
            'kennzeichnung'         => ['text' => 'Warn- und Hinweisschilder', 'kurz' => false, 'quelle' => 'DIN EN ISO 8528-13'],
            'betriebsstoffe'        => ['text' => 'Motoröl, Kühlmittel, Kraftstoff geprüft bzw. aufgefüllt', 'kurz' => false, 'quelle' => 'Hersteller'],
            'batterie'              => ['text' => 'Starterbatterie geladen, Anschlüsse fest', 'kurz' => false, 'quelle' => 'Hersteller'],
            'unterlagen'            => ['text' => 'Betriebsanleitung und Schaltplan am Aggregat', 'kurz' => false, 'quelle' => 'BetrSichV'],
            'leitungen'             => ['text' => 'Angeschlossene Leitungen geeignet (z. B. H07RN-F) und geschützt verlegt', 'kurz' => false, 'quelle' => 'DIN VDE 0100-711'],
            'schutzeinstellung'     => ['text' => 'Schutzorgane und Einstellwerte passend (begrenzter Kurzschlussstrom: Abschaltung über RCD bzw. IMD)', 'kurz' => false, 'quelle' => 'DIN VDE 0100-551'],
        ];
    }

    /** @return array<string, array{text:string, kurz:bool, quelle:string}> */
    public static function erprobung(): array
    {
        return [
            'start_stopp'      => ['text' => 'Start und Stopp (Hand, ggf. Fernstart/Automatik)', 'kurz' => true, 'quelle' => 'Hersteller'],
            'not_aus'          => ['text' => 'Not-Aus schaltet ab; Wiederanlauf erst nach Entriegeln', 'kurz' => true, 'quelle' => 'DIN EN ISO 8528-13'],
            'hauptschalter'    => ['text' => 'Hauptschalter/Leistungsschalter schaltet und trennt', 'kurz' => true, 'quelle' => 'DIN VDE 0100-551'],
            'rcd'              => ['text' => 'RCD am Aggregat: Prüftaste und Auslösung (sonst „entf.“)', 'kurz' => true, 'quelle' => 'DIN VDE 0100-600 6.4.3.7'],
            'imd'              => ['text' => 'Isolationsüberwachung (IT): Prüftaste, Meldung bzw. Abschaltung (sonst „entf.“)', 'kurz' => true, 'quelle' => 'DIN VDE 0100-410'],
            'drehfeld'         => ['text' => 'Rechtsdrehfeld an den Drehstrom-Abgängen', 'kurz' => true, 'quelle' => 'DIN VDE 0100-600 6.4.3.9'],
            'probelauf'        => ['text' => 'Probelauf unter Last: ruhiger Lauf, U und f stabil, keine Leckage', 'kurz' => true, 'quelle' => 'DIN ISO 8528-5'],
            'ueberwachung'     => ['text' => 'Überwachungen der Steuerung ohne Störmeldung', 'kurz' => false, 'quelle' => 'Hersteller'],
            'anzeigen'         => ['text' => 'Anzeigen (U, f, I, Betriebsstunden, Füllstand) plausibel', 'kurz' => false, 'quelle' => 'Hersteller'],
            'fernueberwachung' => ['text' => 'Fernüberwachung erreichbar', 'kurz' => false, 'quelle' => 'Hersteller'],
            'synchron'         => ['text' => 'Parallel- bzw. Synchronbetrieb: Synchronisation und Lastverteilung', 'kurz' => false, 'quelle' => 'DIN ISO 8528-5'],
        ];
    }

    /** @return array<string,string> Schlüssel → Text */
    public static function normen(): array
    {
        return [
            'dguv-i-203-032' => 'DGUV Information 203-032 (Auswahl und Betrieb von Stromerzeugern auf Bau- und Montagestellen)',
            '0100-551'       => 'DIN VDE 0100-551 (Niederspannungs-Stromerzeugungseinrichtungen)',
            '0100-600'       => 'DIN VDE 0100-600 (Erstprüfung)',
            '0100-711'       => 'DIN VDE 0100-711 (Ausstellungen, Shows, Stände)',
            '0100-740'       => 'DIN VDE 0100-740 (Vergnügungseinrichtungen, Märkte, Zirkusse)',
            '0100-704'       => 'DIN VDE 0100-704 (Baustellen)',
            'iso-8528-13'    => 'DIN EN ISO 8528-13 (Stromerzeugungsaggregate – Sicherheit)',
            '0105-100'       => 'DIN VDE 0105-100 (Betrieb elektrischer Anlagen)',
            'dguv-v3'        => 'DGUV Vorschrift 3',
            'betrsichv'      => 'BetrSichV (Prüfung vor Inbetriebnahme, TRBS 1201)',
        ];
    }

    /** @return array<string,string> */
    public static function gruende(): array
    {
        return [
            'erstinbetriebnahme' => 'Inbetriebnahme am Einsatzort',
            'umsetzen'           => 'nach Transport oder Umsetzen',
            'uebergabe'          => 'Übergabe an Mieter/Betreiber',
            'instandsetzung'     => 'nach Instandsetzung',
            'wiederholung'       => 'wiederkehrende Kontrolle',
        ];
    }

    /** @return array<string,string> Netzform am Aggregat – nie vorbelegt */
    public static function netzformen(): array
    {
        return [
            'TN-S'           => 'TN-S',
            'TN-C-S'         => 'TN-C-S',
            'TT'             => 'TT',
            'IT'             => 'IT (mit Isolationsüberwachung)',
            'schutztrennung' => 'Schutztrennung – ohne Erder; mehrere Verbraucher nur mit ungeerdetem Schutzpotentialausgleich',
        ];
    }

    /** @return array<string,array{text:string,pflicht:bool}> Häkchen des Kunden – Schlüssel wie im Übergabebericht */
    public static function bestaetigungen(): array
    {
        return [
            'erhalten'    => ['text' => 'Protokoll erhalten', 'pflicht' => true],
            'eingewiesen' => ['text' => 'Einweisung erhalten', 'pflicht' => false],
            'uebernommen' => ['text' => 'Stromerzeuger übernommen', 'pflicht' => false],
        ];
    }

    /**
     * Messgrößen je Aggregat: Feld → [Bezeichnung, Einheit]. Nie vorbelegt.
     *
     * @return array<string,array{0:string,1:string}>
     */
    public static function messwerte(): array
    {
        return [
            'u12'    => ['U L1-L2', 'V'],
            'u23'    => ['U L2-L3', 'V'],
            'u31'    => ['U L3-L1', 'V'],
            'u1n'    => ['U L1-N', 'V'],
            'u2n'    => ['U L2-N', 'V'],
            'u3n'    => ['U L3-N', 'V'],
            'f'      => ['Frequenz f', 'Hz'],
            'riso'   => ['Isolationswiderstand R_iso', 'MΩ'],
            'rpe'    => ['Schutzleiterwiderstand R_PE', 'Ω'],
            'erdung' => ['Erdungswiderstand R_E', 'Ω'],
            'idelta' => ['Auslösestrom IΔ', 'mA'],
            'ta'     => ['Auslösezeit t_A', 'ms'],
            'ub'     => ['Berührungsspannung U_B', 'V'],
            'u_last' => ['U L-L unter Last', 'V'],
            'f_last' => ['f unter Last', 'Hz'],
        ];
    }

    /** Text eines Prüfpunkts (Besichtigung oder Erprobung) – für Meldungen. */
    public static function punktText(string $schluessel): string
    {
        return self::besichtigung()[$schluessel]['text'] ?? self::erprobung()[$schluessel]['text'] ?? $schluessel;
    }
}
