<?php
declare(strict_types=1);

namespace App\Berichte;

use App\Auth\Auth;
use App\Services\AnlagenService;
use App\Services\InventarService;
use App\Support\Database;
use App\Support\Zeit;

/**
 * Fachliches des Inbetriebnahmeprotokolls „Stromerzeuger“ – nur lesen und
 * rechnen: Abschluss-Prüfung, Stand der Abschnitte, die festen Kopien beim
 * Einfrieren und die letzte Inbetriebnahme an Anlage und Inventarstück.
 *
 * **Schreibt nie.** Alle Schreibwege (Anlegen, Speichern, Generatoren
 * hinzufügen und entfernen, Unterschriften, Korrektur …) stehen in
 * BerichtService, mit denselben Schutzbedingungen wie beim
 * Übergabebericht.
 */
final class InbetriebnahmeService
{
    /**
     * Was vor der Prüfer-Unterschrift fehlt (Fehler) und was der Prüfer
     * bestätigen muss (Warnungen) – gleiche Form wie
     * BerichtService::abschlussPruefen(). Pfade im Aggregat:
     * „aggregate.<z>.daten.bezeichnung“.
     *
     * @return array{fehler:list<array{feld:string,text:string}>, warnungen:list<array{code:string,text:string,bestaetigt:bool}>}
     */
    public static function abschlussPruefen(array $b): array
    {
        $i = InbetriebnahmeSchema::vollstaendig($b['inhalt']);
        $fehler = [];
        $warnungen = [];
        $f = static function (string $feld, string $text) use (&$fehler): void {
            $fehler[] = ['feld' => $feld, 'text' => $text];
        };
        $bestaetigt = $i['abschluss']['warnungen_bestaetigt'];
        $w = static function (string $code, string $text) use (&$warnungen, $bestaetigt): void {
            $warnungen[] = ['code' => $code, 'text' => $text, 'bestaetigt' => in_array($code, $bestaetigt, true)];
        };
        $leer = static fn (mixed $v): bool => trim((string) $v) === '';
        $kopf = $i['kopf'];

        if ($leer($kopf['kunde']['firma'])) {
            $f('kopf.kunde.firma', 'Kunde (Firma oder Name) fehlt.');
        }
        if (Einstellungen::wert('firma.name') === '') {
            $f('firma', 'Firmendaten fehlen – bitte in den Systemeinstellungen eintragen.');
        }
        if ($leer($kopf['pruefdatum'])) {
            $f('kopf.pruefdatum', 'Prüfdatum fehlt.');
        } else {
            // Das Prüfdatum bestimmt Nummer und Jahr – wie im Übergabebericht.
            $pd = (string) $kopf['pruefdatum'];
            $heute = new \DateTimeImmutable('today', Zeit::zone());
            $tag = preg_match('/^(\d{4})-\d{2}-\d{2}$/', $pd, $pm) === 1 ? \DateTimeImmutable::createFromFormat('!Y-m-d', $pd, Zeit::zone()) : false;
            if ($tag === false || (int) $pm[1] < 2000 || (int) $pm[1] > (int) $heute->format('Y') + 1) {
                $f('kopf.pruefdatum', 'Prüfdatum unplausibel (' . $pd . ') – bitte das Jahr prüfen.');
            } elseif ($tag > $heute) {
                $w('pruefdatum_zukunft', 'Das Prüfdatum ' . $tag->format('d.m.Y') . ' liegt in der Zukunft.');
            } elseif ($tag < $heute->modify('-30 days')) {
                $w('pruefdatum_alt', 'Das Prüfdatum ' . $tag->format('d.m.Y') . ' liegt mehr als 30 Tage zurück.');
            }
        }
        if ($leer($kopf['ort'])) {
            $f('kopf.ort', 'Ort der Prüfung fehlt.');
        }
        if ($leer($kopf['einsatzort'])) {
            $f('kopf.einsatzort', 'Einsatzort fehlt.');
        }
        if ($i['grundlage']['normen'] === [] && $leer($i['grundlage']['sonstige'])) {
            $f('grundlage.normen', 'Prüfgrundlage fehlt.');
        }
        if ($leer($i['grundlage']['grund'])) {
            $f('grundlage.grund', 'Grund der Prüfung fehlt.');
        }
        if (trim((string) (Auth::user()['pruefer_qualifikation'] ?? '')) === '') {
            $f('kopf.qualifikation', 'Für dieses Konto ist keine Prüfer-Qualifikation hinterlegt (Benutzerverwaltung).');
        }
        if ((int) ($b['fassung'] ?? 1) > 1 && $leer($b['korrektur_grund'] ?? '')) {
            $f('korrektur_grund', 'Grund der Korrektur fehlt.');
        }

        // ---------------------------------------------- Aggregate
        $bewertung = InbetriebnahmeGrenzwerte::alle($i);
        $mangel = 0;
        $nio = 0;
        $hinweis = 0;
        $gemessen = false;
        if ($i['aggregate'] === []) {
            $f('aggregate', 'Kein Generator im Protokoll – „+ Generator hinzufügen“.');
        }
        foreach ($i['aggregate'] as $nr => $a) {
            $z = (string) $a['z'];
            $p = 'aggregate.' . $z;
            $name = 'Aggregat ' . ($nr + 1) . (trim((string) $a['daten']['bezeichnung']) !== '' ? ' (' . trim((string) $a['daten']['bezeichnung']) . ')' : '');
            $bw = $bewertung['aggregate'][$z] ?? ['auto' => '', 'meldungen' => [], 'erdung' => []];
            $auto = (string) $bw['auto'];
            $pruefer = (string) $a['pruefer'];
            if ($leer($a['daten']['bezeichnung'])) {
                $f($p . '.daten.bezeichnung', 'Aggregat ' . ($nr + 1) . ': Bezeichnung fehlt.');
            }
            if ($leer($a['daten']['hersteller']) || $leer($a['daten']['typ'])) {
                $f($p . '.daten.' . ($leer($a['daten']['hersteller']) ? 'hersteller' : 'typ'), $name . ': Hersteller und Typ angeben.');
            }
            if ($leer($a['netz']['form'])) {
                $f($p . '.netz.form', $name . ': Netzform fehlt.');
            }
            if ($auto === '') {
                $f($p . '.w', $name . ': noch nichts gemessen.');
            } else {
                $gemessen = true;
                // Der erste „fehlt“-Wert ist immer ein Fehler – auch wenn ein Mangel die Stufe bestimmt: eine Wahl
                // des Prüfers (i.O.) bewertet gemessene Werte und ersetzt keine fehlenden.
                $erste = array_values(array_filter($bw['meldungen'], static fn (array $m): bool => $m['stufe'] === 'fehlt'))[0]['text'] ?? null;
                if ($erste !== null) {
                    $f($p . '.w', $name . ': ' . $erste);
                }
            }
            if ($pruefer === 'io' && in_array($auto, ['mangel', 'manuell'], true) && $leer($a['begruendung'])) {
                $f($p . '.begruendung', $name . ': abweichende Bewertung bitte begründen.');
            }
            if ($auto === 'manuell' && $pruefer === 'auto') {
                $f($p . '.pruefer', $name . ': bitte selbst bewerten (i.O. oder n.i.O.).');
            }
            if ((string) $a['netz']['form'] === 'IT' && !in_array((string) ($a['punkte']['erprobung']['imd'] ?? ''), ['io', 'nio'], true)) {
                $f($p . '.punkte.erprobung.imd', $name . ': IT-System – die Isolationsüberwachung erproben (i.O. oder n.i.O.).');
            }
            if ($pruefer === 'nio' || ($pruefer === 'auto' && $auto === 'mangel')) {
                $mangel++;
            }
            if ($auto === 'hinweis') {
                $hinweis++;
            }
            foreach (['besichtigung', 'erprobung'] as $teil) {
                $nio += count(array_filter((array) $a['punkte'][$teil], static fn ($v): bool => $v === 'nio'));
            }
            // Warnungen je Aggregat
            if ($leer($a['daten']['seriennummer'])) {
                $w('seriennummer:' . $z, $name . ': Seriennummer fehlt.');
            }
            if (self::defekt($a)) {
                $w('defekt:' . $z, $name . ': als defekt markiert.');
            }
            $erdung = $bw['erdung'] ?? [];
            if ((str_starts_with((string) $a['netz']['form'], 'TN') || (string) $a['netz']['form'] === 'TT') && $leer($a['w']['erdung']['w'] ?? '')
                && in_array((string) ($erdung['basis'] ?? ''), ['generator', 'tt'], true)) {
                $w('erdung_fehlt:' . $z, $name . ': Erdungswiderstand fehlt (' . ($erdung['bezug'] ?? '') . ').');
            }
            if (($a['punkte']['erprobung']['probelauf'] ?? '') === 'io' && ($leer($a['w']['probelauf_min']) || $leer($a['w']['last_kw']))) {
                $w('probelauf:' . $z, $name . ': Probelauf i.O., aber ohne Dauer oder Last.');
            }
        }
        if ($gemessen && $i['messung']['geraete'] === []) {
            $f('messung.geraete', 'Messwerte ohne Prüfgerät – bitte das Messgerät angeben.');
        }

        // ---------------------------------------------- Ergebnis
        $kurzOffen = self::kurzlisteOffen($i['aggregate']);
        $offeneMaengel = count(array_filter($i['maengel'], static fn (array $m): bool => trim((string) ($m['behoben'] ?? '')) === ''));
        $bereit = (string) $i['ergebnis']['betriebsbereit'];
        if ($bereit === '') {
            $f('ergebnis.betriebsbereit', 'Ergebnis fehlt: sind die Stromerzeugungsaggregate betriebsbereit (ja oder nein)?');
        } elseif ($bereit === 'ja' && ($mangel > 0 || $nio > 0)) {
            $f('ergebnis.betriebsbereit', '„Ja“ trotz Mängeln – nach der Behebung neu messen bzw. den Prüfpunkt neu bewerten, oder „Nein“ wählen.');
        } elseif ($bereit === 'nein' && $leer($i['ergebnis']['instand_bis']) && $i['maengel'] === []) {
            $f('ergebnis.instand_bis', 'Bei „Nein“ bitte eine Frist zur Instandsetzung oder die Mängel angeben.');
        }
        if ($bereit === 'ja' && $kurzOffen > 0) {
            $f('punkte', $kurzOffen . ($kurzOffen === 1 ? ' Punkt' : ' Punkte') . ' der Kurzliste nicht beantwortet – i.O., n.i.O. oder entf. wählen.');
        }
        if ((string) $i['ergebnis']['maengelfrei'] === 'ja'
            && ($mangel > 0 || $nio > 0 || $offeneMaengel > 0 || !$leer($i['ergebnis']['instand_bis']) || $bereit === 'nein')) {
            $f('ergebnis.maengelfrei', '„Mängelfrei: Ja“ widerspricht den eingetragenen Mängeln.');
        }

        // ---------------------------------------------- Warnungen
        foreach ($i['messung']['geraete'] as $gid) {
            $g = Pruefgeraete::find((int) $gid);
            if ($g !== null && Pruefgeraete::abgelaufen($g, (string) $kopf['pruefdatum'])) {
                $w('kalibrierung:' . (int) $g['id'], 'Kalibrierung abgelaufen: ' . Pruefgeraete::text($g) . '.');
            }
        }
        if ($hinweis > 0) {
            $w('hinweise', $hinweis . ' Aggregat(e) mit Hinweis.');
        }
        if ($bereit !== 'ja' && $kurzOffen > 0) {
            $w('punkte_offen', $kurzOffen . ($kurzOffen === 1 ? ' Punkt' : ' Punkte') . ' der Kurzliste nicht beantwortet.');
        }
        return ['fehler' => $fehler, 'warnungen' => $warnungen];
    }

    /**
     * Stand je Abschnitt für die Leiste im Formular: offene Punkte und Mängel.
     *
     * @return array<string,array{offen:int,mangel:int}>
     */
    public static function abschnitte(array $inhalt, ?array $bewertung = null): array
    {
        $i = InbetriebnahmeSchema::vollstaendig($inhalt);
        $bewertung ??= InbetriebnahmeGrenzwerte::alle($i);
        $leer = static fn (mixed $v): bool => trim((string) $v) === '';
        $kopf = $i['kopf'];
        $kopfOffen = count(array_filter([$kopf['kunde']['firma'], $kopf['pruefdatum'], $kopf['ort'], $kopf['einsatzort'], $i['grundlage']['grund']], $leer))
            + ($i['grundlage']['normen'] === [] && $leer($i['grundlage']['sonstige']) ? 1 : 0);
        $offen = $i['aggregate'] === [] ? 1 : self::kurzlisteOffen($i['aggregate']);
        $mangel = 0;
        $gemessen = false;
        foreach ($i['aggregate'] as $a) {
            $bw = $bewertung['aggregate'][(string) $a['z']] ?? ['auto' => ''];
            $gemessen = $gemessen || $bw['auto'] !== '';
            // Wie in abschlussPruefen(): ein fehlender Wert ist offen, auch neben einem Mangel; „selbst bewerten“ nur, solange
            // der Prüfer nicht gewählt hat.
            $fehlt = array_filter((array) ($bw['meldungen'] ?? []), static fn (array $m): bool => ($m['stufe'] ?? '') === 'fehlt') !== [];
            if (in_array($bw['auto'], ['', 'fehlt'], true) || $fehlt || ($bw['auto'] === 'manuell' && (string) $a['pruefer'] === 'auto') || $leer($a['netz']['form'])) {
                $offen++;
            }
            if ($bw['auto'] === 'mangel' || $a['pruefer'] === 'nio') {
                $mangel++;
            }
            foreach (['besichtigung', 'erprobung'] as $teil) {
                $mangel += count(array_filter((array) $a['punkte'][$teil], static fn ($v): bool => $v === 'nio'));
            }
        }
        // Messwerte ohne Prüfgerät hält der Abschluss an – die Prüfgeräte stehen im Abschnitt Aggregate.
        if ($gemessen && $i['messung']['geraete'] === []) {
            $offen++;
        }
        return [
            'kopf'      => ['offen' => $kopfOffen, 'mangel' => 0],
            'aggregate' => ['offen' => $offen, 'mangel' => $mangel],
            'ergebnis'  => ['offen' => $leer($i['ergebnis']['betriebsbereit']) ? 1 : 0, 'mangel' => 0],
        ];
    }

    /**
     * Der eingefrorene Inhalt: der gespeicherte Stand mit festen Kopien von
     * allem, was sich später ändern könnte – Prüfer, Firma, Messgeräte, Texte
     * des Katalogs und der Einstellungen, die Bewertung. Die Schlüssel sind
     * dieselben wie beim Übergabebericht (BerichtService::FESTE_KOPIEN, dazu
     * kopf.pruefer), ohne Verweis auf einen Vorgang. Liest nur.
     *
     * $vorgaengerPflicht: beim Einfrieren einer Korrektur muss der Vorgänger
     * da sein – sonst \DomainException.
     *
     * @param array{user_id:string,name:string,qualifikation:string,konto?:string} $pruefer
     */
    public static function einfrieren(array $b, array $pruefer, bool $vorgaengerPflicht = false): array
    {
        $i = InbetriebnahmeSchema::vollstaendig($b['inhalt']);
        foreach (['nummer', 'fassung', 'vorgaenger', 'auftragnehmer', 'messgeraete', 'labels', 'texte', 'bewertung'] as $schluessel) {
            unset($i[$schluessel]);
        }
        unset($i['kopf']['pruefer'], $i['kopf']['rental'], $i['kopf']['eventworx']);
        $i['art'] = 'inbetriebnahme';
        $i['bewertung'] = InbetriebnahmeGrenzwerte::alle($i);
        $fassung = (int) $b['fassung'];
        $i['nummer'] = (string) $b['nummer'];
        $i['fassung'] = (string) $fassung;
        if ($fassung > 1 && $b['vorgaenger_id'] !== null) {
            $v = Database::first('SELECT nummer, fassung, inhalt_hash, abgeschlossen_am FROM berichte WHERE id = ?', [(int) $b['vorgaenger_id']]);
            if ($v !== null) {
                $i['vorgaenger'] = ['nummer' => (string) $v['nummer'], 'fassung' => (string) (int) $v['fassung'], 'inhalt_hash' => (string) $v['inhalt_hash'],
                    'abgeschlossen_am' => (string) ($v['abgeschlossen_am'] ?? ''), 'grund' => (string) $b['korrektur_grund']];
            } elseif ($vorgaengerPflicht) {
                throw new \DomainException('Vorgänger fehlt');
            }
        } elseif ($fassung > 1 && $vorgaengerPflicht) {
            throw new \DomainException('Vorgänger fehlt');
        }
        $i['kopf']['qualifikation'] = $pruefer['qualifikation'];
        $i['kopf']['pruefer'] = $pruefer;
        $i['auftragnehmer'] = [];
        foreach (['name', 'zusatz', 'anschrift', 'kontakt', 'bank', 'register'] as $feld) {
            $i['auftragnehmer'][$feld] = Einstellungen::wert('firma.' . $feld);
        }
        $i['messgeraete'] = [];
        foreach ($i['messung']['geraete'] as $gid) {
            $g = Pruefgeraete::find((int) $gid);
            if ($g !== null) {
                $i['messgeraete'][] = ['id' => (string) (int) $g['id'], 'fabrikat' => (string) $g['fabrikat'], 'typ' => (string) $g['typ'],
                    'seriennummer' => (string) $g['seriennummer'], 'norm' => (string) $g['norm'], 'kalibriert_bis' => (string) $g['kalibriert_bis']];
            }
        }
        $text = static fn (array $p): string => (string) $p['text'];
        $i['labels'] = [
            'besichtigung'   => array_map($text, InbetriebnahmeKatalog::besichtigung()),
            'erprobung'      => array_map($text, InbetriebnahmeKatalog::erprobung()),
            'normen'         => InbetriebnahmeKatalog::normen(),
            'gruende'        => InbetriebnahmeKatalog::gruende(),
            'netzformen'     => InbetriebnahmeKatalog::netzformen(),
            'bestaetigungen' => array_map($text, InbetriebnahmeKatalog::bestaetigungen()),
        ];
        $bereitschaft = trim((string) $i['kopf']['bereitschaft']) !== '' ? (string) $i['kopf']['bereitschaft'] : Einstellungen::wert('berichte.bereitschaft');
        $i['texte'] = [
            'kunde'        => Einstellungen::wert('inbetriebnahme.text_kunde'),
            'einweisung'   => str_replace('{telefon}', $bereitschaft !== '' ? $bereitschaft : '–', Einstellungen::wert('inbetriebnahme.text_einweisung')),
            'datenschutz'  => Einstellungen::wert('inbetriebnahme.datenschutz'),
            'bereitschaft' => $bereitschaft,
        ];
        return $i;
    }

    /** Die letzte abgeschlossene (sichtbare) Inbetriebnahme dieser Anlage – oder null. */
    public static function letzteAnObjekt(int $objektId): ?array
    {
        return InbetriebnahmeVorbelegung::letzteJe([$objektId], [])['objekte'][$objektId] ?? null;
    }

    /** Die letzte abgeschlossene (sichtbare) Inbetriebnahme dieses Inventarstücks – oder null. */
    public static function letzteAnInventar(int $inventarId): ?array
    {
        return InbetriebnahmeVorbelegung::letzteJe([], [$inventarId])['inventar'][$inventarId] ?? null;
    }

    /** Unbeantwortete Punkte der Kurzliste über alle Aggregate; „entf.“ zählt als beantwortet. */
    private static function kurzlisteOffen(array $aggregate): int
    {
        $offen = 0;
        foreach ($aggregate as $a) {
            foreach (['besichtigung' => InbetriebnahmeKatalog::besichtigung(), 'erprobung' => InbetriebnahmeKatalog::erprobung()] as $teil => $katalog) {
                $antworten = is_array($a['punkte'][$teil] ?? null) ? $a['punkte'][$teil] : [];
                foreach ($katalog as $schluessel => $punkt) {
                    if ($punkt['kurz'] && trim((string) ($antworten[$schluessel] ?? '')) === '') {
                        $offen++;
                    }
                }
            }
        }
        return $offen;
    }

    /** Ist die Anlage bzw. das Stück eines Aggregats als defekt markiert (jetziger Stand)? */
    private static function defekt(array $a): bool
    {
        $oid = (int) ($a['objekt_id'] ?? 0);
        if ($oid > 0 && (AnlagenService::find($oid)['status'] ?? '') === 'defekt') {
            return true;
        }
        $iid = (int) ($a['inventar_id'] ?? 0);
        return $iid > 0 && (int) (InventarService::find($iid)['defekt'] ?? 0) === 1;
    }
}
