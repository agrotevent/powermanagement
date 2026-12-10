<?php
declare(strict_types=1);

namespace App\Berichte;

use App\Auth\Auth;
use App\Auth\Zugriff;
use App\Geraetepruefung\Prueflinge;
use App\Services\AnlagenService;
use App\Services\InventarService;
use App\Services\SchutzService;
use App\Support\Database;

/**
 * Was die App über einen Generator schon weiß, steht beim Anlegen im
 * Inbetriebnahmeprotokoll: Stammdaten aus der Anlage (art = 'generator')
 * bzw. dem Inventarstück und seinem Katalog-Typ, das oberste RCD, Kopf aus
 * Standort und Aufbau. Alles geht durch InbetriebnahmeSchema::normal().
 *
 * **Nie vorbelegt:** Mess- und Ablesewerte, Netzform, Prüfpunkte, Ergebnis,
 * Baujahr und Wirkleistung (kW aus kVA wäre erfunden). Kein Tank: nur die
 * Stammdaten des Generators (Kraftstoffart, eingebauter Tankinhalt); den
 * Kraftstoffstand trägt der Prüfer von Hand ein – nie aus Tank, Tanksensor,
 * TankRechnung oder InfluxDB.
 *
 * Jede ID aus der Anfrage prüft auswahl() einzeln; jede fremde ergibt
 * dieselbe Meldung.
 */
final class InbetriebnahmeVorbelegung
{
    public const FREMD = 'Einer der gewählten Generatoren gehört nicht hierher.';

    public const VON_HAND_HOECHSTENS = 5;

    /** Felder aus den Eigenschaften (AnlagenService::FELDER['generator']). */
    private const EIGENSCHAFTEN = ['kraftstoff', 'tank_l', 'verbrauch_l_h', 'steuerung', 'schallpegel'];

    /**
     * Die gewählten Generatoren prüfen und vorbelegen.
     *
     * - objekte[]: Ganzzahl > 0, vorhanden, kein Katalog-Typ, art 'generator',
     *   auf diesem Standort (nie ohne), sichtbar; ohne Standort keine Anlagen.
     * - inventar[]: Ganzzahl > 0, vorhanden, art 'generator', nur mit
     *   „Datenquellen ansehen“.
     *
     * Doppelte IDs zählen einmal; eine Anlage mit ihrem eingesetzten
     * Generator-Stück ergibt ein Aggregat (quelle 'beide'). Was schon im
     * Protokoll steht ($schonDa: objekte, inventar, anzahl), wird übergangen.
     *
     * @param list<mixed> $objekte
     * @param list<mixed> $inventar
     * @param array{objekte?:list<int>,inventar?:list<int>,anzahl?:int} $schonDa
     * @return array{ok:bool,status?:int,message?:string,aggregate?:list<array>,hinweise?:list<string>}
     */
    public static function auswahl(?int $siteId, array $objekte, array $inventar, int $vonHand, array $schonDa = []): array
    {
        $nein = ['ok' => false, 'status' => 403, 'message' => self::FREMD];
        $objektIds = self::ids($objekte);
        $inventarIds = self::ids($inventar);
        if ($objektIds === null || $inventarIds === null) {
            return $nein;
        }
        $schonObjekte = array_map('intval', $schonDa['objekte'] ?? []);
        $schonInventar = array_map('intval', $schonDa['inventar'] ?? []);
        $hinweise = [];

        $anlagen = [];
        foreach ($objektIds as $id) {
            $o = $siteId !== null ? AnlagenService::find($id) : null;
            if ($o === null || (int) $o['ist_vorlage'] === 1 || $o['art'] !== 'generator' || $o['site_id'] === null || (int) $o['site_id'] !== $siteId
                || !Zugriff::siehtObjekt($o)) {
                return $nein;
            }
            $anlagen[] = $o;
        }
        if ($inventarIds !== [] && !Auth::can('datenquellen.view')) {
            return $nein;
        }
        $stuecke = [];
        foreach ($inventarIds as $id) {
            $i = InventarService::find($id);
            if ($i === null || $i['art'] !== 'generator') {
                return $nein;
            }
            $stuecke[$id] = $i;
        }

        $aggregate = [];
        $verbraucht = [];
        foreach ($anlagen as $o) {
            $stueck = null;
            foreach (InventarService::einsaetzeAnObjekt((int) $o['id']) as $e) {
                if ($e['inventar_art'] === 'generator') {
                    $stueck = $stuecke[(int) $e['inventar_id']] ?? InventarService::find((int) $e['inventar_id']);
                    break;
                }
            }
            if (in_array((int) $o['id'], $schonObjekte, true) || ($stueck !== null && in_array((int) $stueck['id'], $schonInventar, true))) {
                $hinweise[] = '„' . $o['name'] . '“ steht schon im Protokoll.';
                if ($stueck !== null) {
                    $verbraucht[(int) $stueck['id']] = true;
                }
                continue;
            }
            if ($stueck !== null) {
                $verbraucht[(int) $stueck['id']] = true;
            }
            $aggregate[] = self::ausAnlage($o, $stueck);
        }
        foreach ($stuecke as $id => $i) {
            if (isset($verbraucht[$id])) {
                continue;
            }
            if (in_array($id, $schonInventar, true)) {
                $hinweise[] = $i['kennung'] . ' steht schon im Protokoll.';
                continue;
            }
            $aggregate[] = self::ausInventar($i);
        }
        for ($n = 0; $n < max(0, min(self::VON_HAND_HOECHSTENS, $vonHand)); $n++) {
            $aggregate[] = InbetriebnahmeSchema::normal(['quelle' => 'hand'] + InbetriebnahmeSchema::aggregatLeer());
        }
        if ($aggregate === []) {
            return ['ok' => false, 'status' => 422, 'message' => $hinweise !== [] ? implode(' ', $hinweise) : 'Bitte mindestens einen Generator wählen.'];
        }
        if ((int) ($schonDa['anzahl'] ?? 0) + count($aggregate) > InbetriebnahmeSchema::MAX_AGGREGATE) {
            return ['ok' => false, 'status' => 422, 'message' => 'Höchstens ' . InbetriebnahmeSchema::MAX_AGGREGATE . ' Generatoren je Protokoll.'];
        }
        return ['ok' => true, 'aggregate' => $aggregate, 'hinweise' => $hinweise];
    }

    /**
     * Kopf, Prüfgrundlage, Messgeräte, Grenzwerte und Ergebnis für ein neues
     * Protokoll.
     *
     * @return array{kopf:array,grundlage:array,messung:array,grenzwerte:array,ergebnis:array}
     */
    public static function kopf(?array $site, ?array $aufbau): array
    {
        $leer = InbetriebnahmeSchema::leer();
        $kopf = $leer['kopf'];
        $user = Auth::user() ?? [];
        $kopf['veranstaltung'] = mb_substr((string) ($aufbau['name'] ?? ''), 0, 255);
        $kopf['zeitraum'] = $aufbau !== null ? mb_substr(Vorbelegung::zeitraum($aufbau), 0, 255) : '';
        $kopf['ort'] = Vorbelegung::ort($site);
        $kopf['qualifikation'] = mb_substr(trim((string) ($user['pruefer_qualifikation'] ?? '')), 0, 120);
        $kopf['bereitschaft'] = Einstellungen::wert('berichte.bereitschaft');
        if ($site !== null) {
            $kopf['einsatzort'] = mb_substr(trim($site['name'] . "\n" . trim((string) ($site['address'] ?? ''))), 0, 1000);
        }
        $normen = array_values(array_filter(array_map('trim', explode(',', Einstellungen::wert('inbetriebnahme.normen'))),
            static fn (string $n): bool => isset(InbetriebnahmeKatalog::normen()[$n])));
        return [
            'kopf'       => $kopf,
            'grundlage'  => ['normen' => $normen, 'sonstige' => '', 'grund' => $aufbau !== null ? 'erstinbetriebnahme' : ''],
            'messung'    => ['geraete' => Vorbelegung::letzteGeraete((string) $kopf['pruefdatum'])],
            'grenzwerte' => InbetriebnahmeGrenzwerte::parameter(),
            'ergebnis'   => $leer['ergebnis'],
        ];
    }

    /**
     * Ein Aggregat aus einer Anlage – mit ihrem eingesetzten Generator-Stück
     * (quelle 'beide'): die Anlage geht vor, fehlende Felder kommen aus dem
     * Stück.
     */
    public static function ausAnlage(array $o, ?array $stueck = null): array
    {
        $daten = [
            'bezeichnung'  => (string) $o['name'],
            'kennung'      => (string) ($o['kennung'] ?? ''),
            'hersteller'   => (string) ($o['hersteller'] ?? ''),
            'typ'          => (string) ($o['modell'] ?? ''),
            'seriennummer' => (string) ($o['seriennummer'] ?? ''),
            'leistung_kva' => self::num($o['nennleistung_kva'] ?? null),
            'nennstrom'    => self::num($o['nennstrom_a'] ?? null),
            'spannung'     => self::num($o['spannung_v'] ?? null),
            'phasen'       => self::num($o['phasen'] ?? null),
            'frequenz'     => '50',
            'aufstellort'  => self::ortText($o),
            'anschluesse'  => AnlagenService::kurzform((int) $o['id']),
        ];
        $eig = is_array($o['eigenschaften'] ?? null) ? $o['eigenschaften'] : [];
        foreach (self::EIGENSCHAFTEN as $feld) {
            $daten[$feld] = self::num($eig[$feld] ?? null);
        }
        $rcd = self::obersterRcd((int) $o['id']);
        if ($stueck !== null) {
            $ausStueck = self::datenAusInventar($stueck);
            foreach ($ausStueck['daten'] as $feld => $wert) {
                if (($daten[$feld] ?? null) === null || ($daten[$feld] ?? null) === '') {
                    $daten[$feld] = $wert;
                }
            }
            $rcd ??= $ausStueck['rcd'];
        }
        return self::aggregat($daten, $rcd, [
            'objekt_id' => (string) (int) $o['id'], 'inventar_id' => $stueck !== null ? (string) (int) $stueck['id'] : '',
            'quelle' => $stueck !== null ? 'beide' : 'anlage',
        ]);
    }

    /** Ein Aggregat aus einem Inventarstück (mit seinem Katalog-Typ). */
    public static function ausInventar(array $i): array
    {
        $aus = self::datenAusInventar($i);
        return self::aggregat($aus['daten'], $aus['rcd'], ['objekt_id' => '', 'inventar_id' => (string) (int) $i['id'], 'quelle' => 'inventar']);
    }

    /**
     * Hinweise an den Prüfpunkten je Aggregat – nur zum Anzeigen, nicht
     * eingefroren; gesetzt wird damit nichts. Kein Hinweis auf einen Tank.
     *
     * @return array<string,array<string,list<string>>> z → Prüfpunkt → Hinweise
     */
    public static function hinweise(array $inhalt): array
    {
        $out = [];
        foreach (is_array($inhalt['aggregate'] ?? null) ? $inhalt['aggregate'] : [] as $a) {
            $z = (string) ($a['z'] ?? '');
            if ($z === '') {
                continue;
            }
            $h = [];
            $oid = (int) ($a['objekt_id'] ?? 0);
            $iid = (int) ($a['inventar_id'] ?? 0);
            $o = $oid > 0 ? AnlagenService::find($oid) : null;
            if ($o !== null && ($o['status'] ?? '') === 'defekt') {
                $h['zustand'][] = '„' . $o['name'] . '“ ist als defekt markiert.';
            }
            $rcds = [];
            if ($o !== null) {
                $rcds = self::rcds((int) $o['id']);
            }
            $i = $iid > 0 ? InventarService::find($iid) : null;
            if ($i !== null) {
                if ((int) $i['defekt'] === 1) {
                    $h['zustand'][] = 'Inventar ' . $i['kennung'] . ' ist als defekt markiert.';
                }
                if (Auth::can('geraetepruefung.view')) {
                    $pruefling = Prueflinge::fuerInventar((int) $i['id']);
                    if ($pruefling !== null && in_array($pruefling['faelligkeit']['code'] ?? '', ['abgelaufen', 'laeuft_ab'], true)) {
                        $h['wiederholungspruefung'][] = 'DGUV V3 (' . $i['kennung'] . '): ' . $pruefling['faelligkeit']['text'] . '.';
                    }
                }
                $e = $i['einsatz'] ?? null;
                if ($e !== null && (int) $e['objekt_id'] !== $oid) {
                    $anlage = AnlagenService::find((int) $e['objekt_id']);
                    $name = $anlage !== null && Zugriff::siehtObjekt($anlage) ? '„' . $anlage['name'] . '“' : 'einer nicht freigegebenen Anlage';
                    $h['aufstellung'][] = 'Laut Plan steckt ' . $i['kennung'] . ' in ' . $name . '.';
                }
                if ($o === null && !empty($i['vorlage_id'])) {
                    $rcds = self::rcds((int) $i['vorlage_id']);
                }
            }
            if (count($rcds) > 1) {
                $h['rcd'][] = 'Weitere RCD am Aggregat (' . implode(', ', array_map(static fn (array $s): string => trim((string) $s['bezeichnung']) !== ''
                    ? trim((string) $s['bezeichnung']) : (string) $s['text'], array_slice($rcds, 1))) . ') – im Übergabebericht je Abgang messen.';
            }
            if ((string) ($a['netz']['form'] ?? '') === 'IT' && trim((string) ($a['netz']['imd_ran'] ?? '')) === '') {
                $h['imd'][] = 'IT-System: den Ansprechwert der Isolationsüberwachung eintragen.';
            }
            if ($h !== []) {
                $out[$z] = array_map(static fn (array $l): array => array_values(array_unique($l)), $h);
            }
        }
        return $out;
    }

    /**
     * Netzform der letzten abgeschlossenen, sichtbaren Inbetriebnahme dieses
     * Generators (Anlage oder Inventarstück) – nur als Vorschlag, gesetzt
     * wird sie nie.
     *
     * @return array{form:string,nummer:string,pruefdatum:string}|null
     */
    public static function netzVorschlag(array $aggregat): ?array
    {
        $oid = (int) ($aggregat['objekt_id'] ?? 0);
        $iid = (int) ($aggregat['inventar_id'] ?? 0);
        if ($oid <= 0 && $iid <= 0) {
            return null;
        }
        $rows = Database::select(
            "SELECT ba.z, b.id, b.art, b.nummer, b.fassung, b.status, b.site_id, b.standort_entfernt, b.erstellt_von, b.pruefdatum, b.inhalt
             FROM bericht_aggregate ba JOIN berichte b ON b.id = ba.bericht_id
             WHERE b.status = 'abgeschlossen' AND b.art = 'inbetriebnahme' AND (ba.objekt_id = ? OR ba.inventar_id = ?)
             ORDER BY b.abgeschlossen_am DESC, b.id DESC LIMIT 20",
            [$oid > 0 ? $oid : -1, $iid > 0 ? $iid : -1]
        );
        foreach ($rows as $r) {
            $kopf = $r;
            unset($kopf['inhalt']);
            foreach (['id', 'erstellt_von', 'standort_entfernt'] as $s) {
                $kopf[$s] = (int) $kopf[$s];
            }
            $kopf['site_id'] = $kopf['site_id'] !== null ? (int) $kopf['site_id'] : null;
            if (!BerichtService::sichtbar($kopf)) {
                continue;
            }
            $inhalt = json_decode((string) $r['inhalt'], true) ?: [];
            foreach (is_array($inhalt['aggregate'] ?? null) ? $inhalt['aggregate'] : [] as $a) {
                if ((string) ($a['z'] ?? '') === (string) $r['z'] && (string) ($a['netz']['form'] ?? '') !== '') {
                    return ['form' => (string) $a['netz']['form'], 'nummer' => (string) $r['nummer'], 'pruefdatum' => (string) $r['pruefdatum']];
                }
            }
        }
        return null;
    }

    /**
     * Die letzte abgeschlossene, sichtbare Inbetriebnahme je Anlage und je
     * Inventarstück – eine Abfrage für alle Kacheln der Auswahl.
     *
     * @param list<int> $objektIds
     * @param list<int> $inventarIds
     * @return array{objekte:array<int,array{id:int,nummer:string,pruefdatum:string}>,inventar:array<int,array{id:int,nummer:string,pruefdatum:string}>}
     */
    public static function letzteJe(array $objektIds, array $inventarIds): array
    {
        $out = ['objekte' => [], 'inventar' => []];
        $objektIds = array_values(array_unique(array_filter(array_map('intval', $objektIds), static fn (int $i): bool => $i > 0)));
        $inventarIds = array_values(array_unique(array_filter(array_map('intval', $inventarIds), static fn (int $i): bool => $i > 0)));
        if ($objektIds === [] && $inventarIds === []) {
            return $out;
        }
        $bedingung = [];
        $werte = [];
        foreach (array_chunk($objektIds, 400) as $teil) {
            $bedingung[] = 'ba.objekt_id IN (' . implode(',', array_fill(0, count($teil), '?')) . ')';
            array_push($werte, ...$teil);
        }
        foreach (array_chunk($inventarIds, 400) as $teil) {
            $bedingung[] = 'ba.inventar_id IN (' . implode(',', array_fill(0, count($teil), '?')) . ')';
            array_push($werte, ...$teil);
        }
        $sichtbar = [];
        foreach (Database::select(
            "SELECT ba.objekt_id, ba.inventar_id, b.id, b.art, b.nummer, b.fassung, b.status, b.site_id, b.standort_entfernt, b.erstellt_von, b.pruefdatum
             FROM bericht_aggregate ba JOIN berichte b ON b.id = ba.bericht_id
             WHERE b.status = 'abgeschlossen' AND b.art = 'inbetriebnahme' AND (" . implode(' OR ', $bedingung) . ')
             ORDER BY b.abgeschlossen_am DESC, b.id DESC LIMIT 5000',
            $werte
        ) as $r) {
            $bid = (int) $r['id'];
            if (!isset($sichtbar[$bid])) {
                $kopf = ['id' => $bid, 'art' => 'inbetriebnahme', 'status' => (string) $r['status'], 'site_id' => $r['site_id'] !== null ? (int) $r['site_id'] : null,
                    'standort_entfernt' => (int) $r['standort_entfernt'], 'erstellt_von' => (int) $r['erstellt_von'], 'pruefdatum' => (string) $r['pruefdatum']];
                $sichtbar[$bid] = BerichtService::sichtbar($kopf);
            }
            if (!$sichtbar[$bid]) {
                continue;
            }
            $eintrag = ['id' => $bid, 'nummer' => (string) $r['nummer'], 'pruefdatum' => (string) $r['pruefdatum']];
            if ($r['objekt_id'] !== null && in_array((int) $r['objekt_id'], $objektIds, true)) {
                $out['objekte'][(int) $r['objekt_id']] ??= $eintrag;
            }
            if ($r['inventar_id'] !== null && in_array((int) $r['inventar_id'], $inventarIds, true)) {
                $out['inventar'][(int) $r['inventar_id']] ??= $eintrag;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ intern

    /**
     * IDs aus der Anfrage: jede eine Ganzzahl > 0, doppelte einmal – sonst null.
     *
     * @return list<int>|null
     */
    private static function ids(array $roh): ?array
    {
        $out = [];
        foreach ($roh as $w) {
            if (!(is_int($w) || (is_string($w) && preg_match('/^[1-9]\d{0,9}$/', $w) === 1)) || (int) $w <= 0) {
                return null;
            }
            $out[(int) $w] = true;
        }
        return array_keys($out);
    }

    /** @return array{daten:array<string,mixed>,rcd:?array} Stammdaten aus einem Stück und seinem Katalog-Typ */
    private static function datenAusInventar(array $i): array
    {
        $typ = !empty($i['vorlage_id']) ? AnlagenService::find((int) $i['vorlage_id']) : null;
        $name = trim((string) ($i['name'] ?? ''));
        $daten = [
            'bezeichnung'  => $name !== '' ? $name : 'Generator ' . $i['kennung'],
            'kennung'      => (string) $i['kennung'],
            'hersteller'   => (string) ($typ['hersteller'] ?? ''),
            'typ'          => $typ !== null ? (trim((string) $typ['modell']) !== '' ? (string) $typ['modell'] : (string) $typ['name']) : '',
            'seriennummer' => (string) ($i['seriennummer'] ?? ''),
            'leistung_kva' => self::num($typ['nennleistung_kva'] ?? null),
            'nennstrom'    => self::num($typ['nennstrom_a'] ?? null),
            'spannung'     => $typ !== null ? self::num($typ['spannung_v'] ?? null) : null,
            'phasen'       => $typ !== null ? self::num($typ['phasen'] ?? null) : null,
            'frequenz'     => '50',
            'aufstellort'  => '',
            'anschluesse'  => $typ !== null ? AnlagenService::kurzform((int) $typ['id']) : '',
        ];
        $eig = $typ !== null && is_array($typ['eigenschaften'] ?? null) ? $typ['eigenschaften'] : [];
        foreach (self::EIGENSCHAFTEN as $feld) {
            $daten[$feld] = self::num($eig[$feld] ?? null);
        }
        // Wo das Stück steht, nur bei einem Einsatz an einer Anlage, die der Benutzer sieht.
        $e = $i['einsatz'] ?? null;
        if ($e !== null) {
            $anlage = AnlagenService::find((int) $e['objekt_id']);
            if ($anlage !== null && Zugriff::siehtObjekt($anlage)) {
                $daten['aufstellort'] = self::ortText($anlage);
            }
        }
        return ['daten' => $daten, 'rcd' => $typ !== null ? self::obersterRcd((int) $typ['id']) : null];
    }

    /** Ein Aggregat aus Stammdaten und RCD – durch den Schemafilter; jeder vorbelegte, nicht leere Pfad kommt nach `abgeleitet`. */
    private static function aggregat(array $daten, ?array $rcd, array $server): array
    {
        $a = InbetriebnahmeSchema::aggregatLeer();
        $abgeleitet = [];
        foreach ($daten as $feld => $wert) {
            if ($wert === null || $wert === '' || !array_key_exists($feld, $a['daten'])) {
                continue;
            }
            $a['daten'][$feld] = $wert;
            $abgeleitet[] = 'daten.' . $feld;
        }
        if ($rcd !== null) {
            foreach ($rcd as $feld => $wert) {
                if ($wert === null || $wert === '') {
                    continue;
                }
                $a['netz']['rcd'][$feld] = $wert;
                if ($feld !== 's') {
                    $abgeleitet[] = 'netz.rcd.' . $feld;
                }
            }
        }
        $a['w']['riso_u'] = Einstellungen::wert('berichte.riso_u');
        $a['abgeleitet'] = $abgeleitet;
        return InbetriebnahmeSchema::normal($server + $a);
    }

    /** Das oberste RCD/RCBO (kleinste Tiefe, erstes in der Reihenfolge des Baums) – oder null. */
    private static function obersterRcd(int $objektId): ?array
    {
        $s = self::rcds($objektId)[0] ?? null;
        if ($s === null) {
            return null;
        }
        return [
            'bez' => mb_substr(trim((string) $s['bezeichnung']), 0, 32),
            'in'  => self::num($s['nennstrom_a'] ?? null),
            'typ' => in_array((string) $s['rcd_typ'], SchutzService::RCD_TYPEN, true) ? (string) $s['rcd_typ'] : '',
            'idn' => self::num($s['fehlerstrom_ma'] ?? null),
            's'   => '0',
        ];
    }

    /** @return list<array<string,mixed>> RCD und RCBO einer Anlage, die obersten zuerst */
    private static function rcds(int $objektId): array
    {
        $rcds = array_values(array_filter(SchutzService::liste($objektId), static fn (array $s): bool => in_array((string) $s['art'], ['rcd', 'rcbo'], true)));
        usort($rcds, static fn (array $x, array $y): int => (int) $x['tiefe'] <=> (int) $y['tiefe']);
        return $rcds;
    }

    /** „<Standort> · <Etage>“ */
    private static function ortText(array $o): string
    {
        return implode(' · ', array_filter([trim((string) ($o['site_name'] ?? '')), trim((string) ($o['floor_name'] ?? ''))], static fn (string $t): bool => $t !== ''));
    }

    /** Zahl aus der Datenbank oder den Eigenschaften: NULL und '' bleiben null, Text wird Zahl (SQLite liefert Text). */
    private static function num(mixed $wert): int|float|string|null
    {
        if ($wert === null || $wert === '') {
            return null;
        }
        if (is_string($wert) && is_numeric($wert)) {
            return str_contains($wert, '.') || str_contains($wert, 'e') || str_contains($wert, 'E') ? (float) $wert : (int) $wert;
        }
        return is_int($wert) || is_float($wert) || is_string($wert) ? $wert : null;
    }
}
