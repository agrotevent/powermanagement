<?php
declare(strict_types=1);

namespace App\Services;

use App\Messung\Http;
use App\Support\Anfragezeit;
use App\Support\Audit;
use App\Support\Config;
use App\Support\Crypto;
use App\Support\Database;
use App\Support\Logger;
use App\Support\Settings;
use App\Support\Zeit;

/**
 * Rentalmanagement – Projekte, Firmen und Aufträge für Übergabeberichte und
 * die Kundenverwaltung, **nur lesend** über die offene Schnittstelle
 * (`/api/open/v1`, technischer Schlüssel `rm_<präfix>_<geheimnis>`).
 *
 * Rentalmanagement kennt keine Suche. Deshalb liest PowerManagement Firmen,
 * Projekte und Aufträge seitenweise in eine Merkliste (Tabellen rm_firmen,
 * rm_projekte, rm_auftraege – nur Geschäftsdaten, keine Anschriften und
 * Kontaktwege) und sucht dort; beim ersten Mal alles, danach nur, was sich
 * seit dem letzten Abgleich geändert hat (abgleichen()). Erst wer ein Projekt
 * lädt, bekommt Kunde mit Anschrift und Ansprechpartnern (projekt()) – nur in
 * der Antwort, gespeichert wird davon nichts, bis jemand es in den Bericht
 * übernimmt.
 *
 * Sicherheit:
 * - **nur GET und nur die Routen aus ROUTEN**, jeder Parameter nach seinem
 *   Muster – geprüft, bevor irgendetwas ins Netz geht (\LogicException).
 * - **Der Schlüssel gilt für seine Adresse.** Verschlüsselt abgelegt
 *   (Settings::GEHEIM_RENTAL_TOKEN) und an Schema, Host und Port gebunden
 *   (Settings::BINDUNG); zieht die Adresse um, ohne dass ein neuer kommt,
 *   wird er entfernt, und gebunden() gibt ihn für ein anderes Ziel nicht
 *   heraus. Angezeigt wird nur das Präfix. Http folgt keiner Umleitung – ein
 *   3xx heißt meist: der Reverse-Proxy schickt /api/open/v1 auf eine
 *   Anmeldeseite.
 * - **Höchstens MAX_ANTWORT je Antwort, ZEIT Sekunden je Anfrage**, alle
 *   zusammen nicht über die Frist der Web-Anfrage (Anfragezeit), höchstens
 *   vier Anfragen je Sekunde über alle PHP-Prozesse (takt()). Ein 429 mit
 *   kurzem Retry-After wird einmal abgewartet.
 * - **Nichts von Rentalmanagement ins Log und in Meldungen.** Protokolliert
 *   wird je Anfrage die Routenschablone (`projects/{id}`), Status, `code` und
 *   Dauer; Fehler sind eigene Sätze je Status und `code` – `detail` von
 *   Rentalmanagement nie.
 * - **Wer nach dem Warten schreibt**, fragt vorher die Schreibsperre eines
 *   Updates (UpdateService::wartungAktiv()); während eines Updates schreibt
 *   der Abgleich nichts. Nur ein Abgleich zur Zeit (Sperre ohne Warten).
 * - Der Kundenbereich fragt Rentalmanagement nie.
 *
 * Zeitfalle: `period_from`/`period_to` der Aufträge sind Ortszeit
 * Europe/Berlin mit einem falschen „Z“ – sie werden als Ortszeit gelesen und
 * in UTC gespeichert. `starts_on`/`ends_on` der Projekte sind Tage.
 */
final class Rentalmanagement
{
    public const ADRESSE = 'rental.adresse';
    /** Ergebnis von „Prüfen“ (JSON, ohne Namen) – gilt nur für Adresse und Präfix von damals. */
    public const PRUEFUNG = 'rental.pruefung';
    /** Für welche Adresse und welchen Schlüssel (Präfix) die Merkliste gefüllt ist. */
    public const MERKLISTE_FUER = 'rental.merkliste_fuer';
    public const ABGLEICH_AM = 'rental.abgleich_am';
    /** JSON je Liste: changed_since für den nächsten Abgleich. */
    public const ABGLEICH_SEIT = 'rental.abgleich_seit';
    public const VOLL_AM = 'rental.voll_am';

    public const PFAD = '/api/open/v1';
    public const SCHLUESSEL = '/^rm_([0-9a-f]{8})_([A-Za-z0-9_-]{20,128})$/';
    public const ZEIT = 15;
    public const MAX_ANTWORT = 1048576;
    public const SEITE = 200;
    /** Je Liste höchstens so viele Seiten (zu je SEITE). */
    public const MAX_SEITEN = 250;
    /** Älter als so viele Sekunden: vor einer Suche erst abgleichen. */
    public const ABGLEICH_ALTER = 600;
    /** So lange in einer Suche höchstens abgleichen (Sekunden). */
    public const ABGLEICH_IN_SUCHE = 45;
    /** Ganz neu lesen (auch, was dort weg ist) spätestens nach so vielen Sekunden. */
    public const VOLL_ALTER = 7 * 86400;
    /** changed_since so viele Sekunden vor dem Beginn des letzten Abgleichs (Uhren gehen nicht gleich). */
    public const SICHERHEIT = 300;
    public const TREFFER = 20;
    /** Funktion → Scopes, die sie braucht. */
    public const SCOPES = ['bericht' => ['projects:read', 'firms:read', 'quotes:read']];
    public const SCOPE_ANSPRECHPARTNER = 'firms:contacts';
    public const STATUS_AUFTRAG = ['draft' => 'Entwurf', 'confirmed' => 'bestätigt', 'completed' => 'abgeschlossen', 'cancelled' => 'storniert'];
    /** In dieser Zeitzone schreibt Rentalmanagement Mietzeiten (mit falschem „Z“). */
    public const ORTSZEIT = 'Europe/Berlin';

    /** Die einzigen Routen (nach /api/open/v1/) – nur GET – mit dem Scope, den sie brauchen, und ihren Parametern. */
    private const ROUTEN = [
        'me'            => ['scope' => '', 'parameter' => []],
        'projects'      => ['scope' => 'projects:read', 'parameter' => ['limit', 'cursor', 'changed_since', 'archived']],
        'projects/{id}' => ['scope' => 'projects:read', 'parameter' => []],
        'firms'         => ['scope' => 'firms:read', 'parameter' => ['limit', 'cursor', 'changed_since', 'archived']],
        'firms/{id}'    => ['scope' => 'firms:read', 'parameter' => ['expand']],
        'quotes'        => ['scope' => 'quotes:read', 'parameter' => ['kind', 'limit', 'cursor', 'changed_since']],
    ];
    private const PARAMETER = [
        'limit'         => '/^(?:[1-9]|[1-9][0-9]|1[0-9][0-9]|200)$/',
        'cursor'        => '/^[A-Za-z0-9_-]{1,32}$/',
        'changed_since' => '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/',
        'archived'      => '/^(?:0|1|all)$/',
        'expand'        => '/^contacts$/',
        'kind'          => '/^order$/',
    ];
    private const ID = '/^[1-9][0-9]{0,9}$/';
    /** Liste der Merkliste → Route und Tabelle. */
    private const LISTEN = ['firms' => 'rm_firmen', 'projects' => 'rm_projekte', 'quotes' => 'rm_auftraege'];
    private const KOPF = ['Accept' => 'application/json', 'User-Agent' => 'PowerManagement'];
    /** Steuerzeichen und Richtungszeichen (die einen Namen im PDF umdrehen könnten). */
    private const STEUERZEICHEN = '/[\p{Cc}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u';
    /** Sekunden zwischen zwei Anfragen (höchstens vier je Sekunde). */
    private const TAKT = 0.25;
    /** Wer länger warten müsste, bekommt eine Meldung statt einer hängenden Seite. */
    private const HOECHSTENS_WARTEN = 2.0;
    /** Ein 429 mit höchstens so vielen Sekunden Retry-After wird einmal abgewartet. */
    private const RETRY_HOECHSTENS = 5;

    private const NICHT_EINGERICHTET = 'Rentalmanagement ist nicht eingerichtet (Systemeinstellungen).';
    private const UNERWARTET = 'Rentalmanagement antwortet nicht wie erwartet.';
    private const UMLEITUNG = 'Rentalmanagement leitet um – die Adresse genau so eintragen, wie Rentalmanagement erreichbar ist, und am Reverse-Proxy '
        . '/api/open/v1/ ohne Anmeldung durchlassen (die Schnittstelle meldet sich mit dem Schlüssel an, nicht mit einer Anmeldeseite).';

    /** Für Prüfskripte: Uhr (Sekunden als float) und Schlafen ersetzen. */
    public static ?\Closure $uhr = null;
    public static ?\Closure $schlafen = null;

    /** Die Kontingent-Kopfzeilen der letzten Antwort (nur Zahlen) – für „Prüfen“. @var array{limit:?int,rest:?int} */
    private static array $kontingent = ['limit' => null, 'rest' => null];

    // ------------------------------------------------------------ Adresse und Schlüssel (ohne Netz)

    /**
     * https://host[:port][/präfix] einer Adresse von Rentalmanagement – ohne
     * angehängtes /api/open/v1, ohne Benutzer, Kennwort, „?“ und „#“, Port
     * 443 weggelassen, ein Pfadpräfix bis vier Abschnitte bleibt. http nur mit
     * rental.lokal_http auf Loopback (Prüfskripte). null, wenn sie nicht
     * taugt – auch, wenn ein Schlüssel darin steht.
     */
    public static function adresseNormal(string $eingabe): ?string
    {
        $url = trim($eingabe);
        if ($url === '' || strlen($url) > 255 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1 || preg_match('/rm_[0-9a-f]{8}_/i', $url) === 1) {
            return null;
        }
        if (!str_contains($url, '://')) {
            $url = 'https://' . $url;
        }
        $url = (string) preg_replace_callback('#^[A-Za-z][A-Za-z0-9+.-]*(?=://)#', static fn (array $m): string => strtolower($m[0]), $url);
        if (str_contains($url, '?') || str_contains($url, '#')) {
            return null;
        }
        $p = parse_url($url);
        if (!is_array($p) || !isset($p['scheme'], $p['host']) || $p['host'] === '' || isset($p['user']) || isset($p['pass'])
            || !str_starts_with($url, $p['scheme'] . '://')) {
            return null;
        }
        $host = strtolower($p['host']);
        $lokal = in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true);
        if ($p['scheme'] !== 'https' && !($p['scheme'] === 'http' && $lokal && Config::get('rental.lokal_http') === true)) {
            return null;
        }
        if ($host !== '[::1]' && preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $host) !== 1) {
            return null;
        }
        $pfad = rtrim((string) ($p['path'] ?? ''), '/');
        if (preg_match('#^(.*?)/api/open/v1$#i', $pfad, $m) === 1) {
            $pfad = rtrim($m[1], '/');
        }
        if ($pfad !== '') {
            $abschnitte = explode('/', ltrim($pfad, '/'));
            if (count($abschnitte) > 4) {
                return null;
            }
            foreach ($abschnitte as $a) {
                if (preg_match('/^[A-Za-z0-9._~-]{1,64}$/', $a) !== 1 || $a === '.' || $a === '..') {
                    return null;
                }
            }
            $pfad = '/' . implode('/', $abschnitte);
        }
        $port = isset($p['port']) && (int) $p['port'] !== ($p['scheme'] === 'https' ? 443 : 80) ? ':' . (int) $p['port'] : '';
        return $p['scheme'] . '://' . $host . $port . $pfad;
    }

    /** Die eingetragene Adresse (https://host[:port][/präfix]) oder ''. */
    public static function adresse(): string
    {
        return (string) Settings::get(self::ADRESSE, '');
    }

    /** Der Schlüssel – '' ohne, für eine andere Adresse oder unlesbar (app.key). */
    private static function token(): string
    {
        try {
            return Settings::gebunden(Settings::GEHEIM_RENTAL_TOKEN);
        } catch (\Throwable) {
            return '';
        }
    }

    /** hinterlegt | fehlt | andere_adresse | unlesbar – nie der Schlüssel. */
    public static function tokenZustand(): string
    {
        if (!Settings::geheimnisHinterlegt(Settings::GEHEIM_RENTAL_TOKEN)) {
            return 'fehlt';
        }
        if (!Settings::bindungPasst(Settings::GEHEIM_RENTAL_TOKEN)) {
            return 'andere_adresse';
        }
        return self::token() === '' ? 'unlesbar' : 'hinterlegt';
    }

    /** Das Präfix des gültigen Schlüssels („rm_a1b2c3d4“) – das einzige, was davon je angezeigt wird. '' ohne. */
    public static function praefix(): string
    {
        return preg_match(self::SCHLUESSEL, self::token(), $m) === 1 ? 'rm_' . $m[1] : '';
    }

    /** Wofür Merkliste und Prüfung gelten: Adresse und Präfix des Schlüssels (Demo: die erfundenen Daten). */
    public static function fuer(): string
    {
        return Config::isDemo() ? 'demo' : self::adresse() . ' ' . self::praefix();
    }

    /** Adresse und ein gültiger Schlüssel für genau diese Adresse (Demo: immer). */
    public static function eingerichtet(): bool
    {
        return Config::isDemo() || (self::adresse() !== '' && self::token() !== '');
    }

    /**
     * Für die Einstellungen – ohne Netz, ohne Schlüssel: Adresse, Zustand des
     * Schlüssels, Präfix, die letzte Prüfung (nur, wenn sie noch für Adresse
     * und Schlüssel gilt) und der Stand der Merkliste.
     *
     * @return array<string,mixed>
     */
    public static function zustand(): array
    {
        $pruefung = json_decode((string) Settings::get(self::PRUEFUNG, ''), true);
        $fuer = self::fuer();
        $aktuell = (string) Settings::get(self::MERKLISTE_FUER, '') === $fuer;
        return [
            'adresse'      => self::adresse(),
            'token'        => self::tokenZustand(),
            'praefix'      => self::praefix(),
            'eingerichtet' => self::eingerichtet(),
            'demo'         => Config::isDemo(),
            'pruefung'     => is_array($pruefung) && ($pruefung['fuer'] ?? null) === $fuer ? $pruefung : null,
            'merkliste'    => self::merkliste() + ['am' => $aktuell ? Settings::get(self::ABGLEICH_AM) : null, 'aktuell' => $aktuell],
        ];
    }

    /** @return array{firmen:int,projekte:int,auftraege:int} */
    public static function merkliste(): array
    {
        return [
            'firmen'    => (int) Database::scalar('SELECT COUNT(*) FROM rm_firmen'),
            'projekte'  => (int) Database::scalar('SELECT COUNT(*) FROM rm_projekte'),
            'auftraege' => (int) Database::scalar('SELECT COUNT(*) FROM rm_auftraege'),
        ];
    }

    /**
     * Adresse und Schlüssel aus dem Formular. Schlüssel: '' = unverändert,
     * '-' = entfernen. Eine andere Adresse ohne neuen Schlüssel entfernt den
     * bisherigen (er gälte ohnehin nicht mehr – Settings::BINDUNG). Adresse
     * leer: Anbindung ganz entfernen. Wechseln Adresse oder Schlüssel, wird
     * die Merkliste geleert – sie gehörte zu einem anderen Zugang.
     *
     * @return array{ok:bool,message:string,warnung?:bool}
     */
    public static function einstellungenSpeichern(string $adresse, #[\SensitiveParameter] string $token): array
    {
        $token = trim($token);
        $normal = trim($adresse) === '' ? '' : self::adresseNormal($adresse);
        if ($normal === null) {
            return ['ok' => false, 'message' => 'Die Adresse von Rentalmanagement taugt nicht – etwa https://rental.example.com (mit oder ohne /api/open/v1, '
                . 'nur https, ohne Benutzer, Kennwort, „?“, „#“ und ohne den Schlüssel).'];
        }
        $neuerSchluessel = $token !== '' && $token !== '-';
        if ($neuerSchluessel) {
            if (preg_match(self::SCHLUESSEL, $token) !== 1) {
                return ['ok' => false, 'message' => 'Der Schlüssel hat die Form rm_<8 Zeichen>_<Geheimnis> – so einfügen, wie Rentalmanagement ihn unter '
                    . 'Verwaltung → Schnittstelle (nur einmal) anzeigt. Nichts gespeichert.'];
            }
            if ($normal === '') {
                return ['ok' => false, 'message' => 'Ein Schlüssel gilt nur zusammen mit der Adresse von Rentalmanagement – bitte die Adresse eintragen.'];
            }
            $schluessel = Crypto::schluesselFehler();
            if ($schluessel !== null) {
                return ['ok' => false, 'message' => $schluessel];
            }
        }
        $hatte = Settings::geheimnisHinterlegt(Settings::GEHEIM_RENTAL_TOKEN);
        $fuerVorher = self::fuer();
        $neueAdresse = $normal !== self::adresse();
        $meldungen = [$normal === '' ? 'Anbindung an Rentalmanagement entfernt – Kundendaten werden als Freitext eingetragen.' : 'Rentalmanagement gespeichert.'];
        $warnung = false;
        $stand = 'unverändert';
        $normal === '' ? Settings::forget(self::ADRESSE) : Settings::put(self::ADRESSE, $normal);
        if ($neuerSchluessel) {
            // Nach der Adresse: der Schlüssel gilt für die Adresse, unter der er jetzt eingetragen wird.
            Settings::geheimnisSetzen(Settings::GEHEIM_RENTAL_TOKEN, $token);
            $stand = 'gesetzt';
            $meldungen[] = 'Jetzt „Prüfen“ und danach „Abgleichen“.';
        } elseif ($hatte && ($token === '-' || $neueAdresse)) {
            // Ein Schlüssel gilt für seine Adresse. Sonst ginge er bei der ersten Abfrage an die neue – wer immer das ist.
            Settings::forget(Settings::GEHEIM_RENTAL_TOKEN);
            $stand = 'entfernt';
            if ($token !== '-' && $normal !== '') {
                $warnung = true;
                $meldungen[] = 'Für die neue Adresse bitte den Schlüssel neu eintragen – der bisherige ist entfernt.';
            }
        }
        if (self::fuer() !== $fuerVorher) {
            self::merklisteLeeren();
            Settings::forget(self::PRUEFUNG);
        }
        Audit::log('einstellungen.rental', 'settings', '', ['adresse' => $normal, 'schluessel' => $stand]);
        return ['ok' => true, 'message' => implode(' ', $meldungen), 'warnung' => $warnung];
    }

    /** Die Merkliste leeren (andere Adresse, anderer Schlüssel). */
    public static function merklisteLeeren(): void
    {
        foreach (self::LISTEN as $tabelle) {
            Database::execute('DELETE FROM ' . $tabelle);
        }
        foreach ([self::MERKLISTE_FUER, self::ABGLEICH_AM, self::ABGLEICH_SEIT, self::VOLL_AM] as $s) {
            Settings::forget($s);
        }
    }

    // ------------------------------------------------------------ Prüfen

    /**
     * „Prüfen“: GET me – Version, wirksame Scopes, was je Funktion fehlt, was
     * im Schlüssel steht, aber ohne das Recht dazu wirkt. Das Ergebnis (ohne
     * den Namen des Schlüssels) wird für Adresse und Präfix gemerkt – nicht
     * während eines Updates. Wartet auf Rentalmanagement: der Aufrufer hält
     * die Sitzung nicht.
     *
     * @return array{ok:bool,message:string,warnungen:list<string>}
     */
    public static function pruefen(): array
    {
        if (!self::eingerichtet()) {
            return ['ok' => false, 'message' => self::NICHT_EINGERICHTET . ' Adresse und Schlüssel eintragen.', 'warnungen' => []];
        }
        $fuer = self::fuer();
        try {
            $me = self::holen('me');
        } catch (RentalmanagementFehler $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'warnungen' => []];
        }
        $erg = self::meAuswerten($me);
        $erg['je_tag_rest'] = self::$kontingent['rest'];
        $demo = Config::isDemo() ? 'Demo-Modus (ohne Netz): ' : '';
        if ($erg['partner']) {
            return ['ok' => false, 'warnungen' => [], 'message' => $demo . 'Das ist ein Partner-Schlüssel – PowerManagement braucht einen technischen Schlüssel '
                . '(in Rentalmanagement: Verwaltung → Schnittstelle).'];
        }
        // Merken nur außerhalb eines Updates (ein Zurückrollen nähme es ohnehin mit) und nur für den Zugang vom Start.
        if (!UpdateService::wartungAktiv() && self::fuer() === $fuer) {
            Settings::put(self::PRUEFUNG, (string) json_encode($erg + ['am' => gmdate('c'), 'fuer' => $fuer], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        $version = $erg['version'] !== '' ? ' ' . $erg['version'] : '';
        $warnungen = [];
        if (!$erg['technisch']) {
            $warnungen[] = 'Das ist der Schlüssel einer Person – er sieht höchstens, was sie sieht, und endet mit ihr. Besser einen technischen Schlüssel „PowerManagement“ anlegen.';
        }
        if (!$erg['ansprechpartner']) {
            $warnungen[] = 'Ohne den Scope firms:contacts kommen keine Ansprechpartner mit – sie werden dann von Hand eingetragen.';
        }
        if (array_intersect(['preise.sehen', 'finanzen.sehen'], $erg['feldrechte']) !== []) {
            $warnungen[] = 'Der Schlüssel darf Preise oder den Einkauf sehen – PowerManagement braucht das nicht. In Rentalmanagement die Feldrechte „Preise“ und „Einkauf“ abwählen.';
        }
        if ($erg['ohne_recht'] !== []) {
            $warnungen[] = 'Im Schlüssel, aber ohne das Recht dazu (wirkt nicht): ' . implode(', ', $erg['ohne_recht']) . '.';
        }
        if ($erg['fehlt'] !== []) {
            return ['ok' => false, 'warnungen' => $warnungen, 'message' => $demo . 'Verbunden mit Rentalmanagement' . $version . ', aber dem Schlüssel fehlt für den '
                . 'Übergabebericht: ' . implode(', ', $erg['fehlt']) . ' – in Rentalmanagement unter Verwaltung → Schnittstelle ankreuzen.'];
        }
        return ['ok' => true, 'warnungen' => $warnungen, 'message' => $demo . 'Verbunden mit Rentalmanagement' . $version
            . ' – Projekte, Firmen und Aufträge lesbar' . ($erg['ansprechpartner'] ? ', mit Ansprechpartnern' : '') . '.'];
    }

    /**
     * @internal Antwort auf GET me auswerten – ohne den Namen (der kann der
     * einer Person sein), Listen nur nach Muster. Direkt prüfbar.
     *
     * @return array{partner:bool,technisch:bool,version:string,api:string,scopes:list<string>,wirksam:list<string>,fehlt:list<string>,ohne_recht:list<string>,ansprechpartner:bool,personal:bool,feldrechte:list<string>,je_tag:?int,je_sekunde:?int,ablauf:?string}
     */
    public static function meAuswerten(array $me): array
    {
        $liste = static function (mixed $werte, string $muster): array {
            $out = [];
            foreach (is_array($werte) ? $werte : [] as $w) {
                if (is_string($w) && preg_match($muster, $w) === 1 && !in_array($w, $out, true)) {
                    $out[] = $w;
                }
            }
            sort($out);
            return array_slice($out, 0, 50);
        };
        $scopes = $liste($me['scopes'] ?? [], '/^[a-z_]{1,32}:[a-z_]{1,32}$/');
        $partner = ($me['partner'] ?? null) === true;
        // Ein Partner-Schlüssel nennt keine effective_scopes; ältere Fassungen auch nicht – dann gilt, was im Schlüssel steht.
        $wirksam = array_key_exists('effective_scopes', $me) ? $liste($me['effective_scopes'], '/^[a-z_]{1,32}:[a-z_]{1,32}$/') : $scopes;
        $feldrechte = $liste($me['field_rights'] ?? [], '/^[a-z_]{1,32}\.[a-z_]{1,32}$/');
        $zahl = static fn (mixed $w): ?int => is_int($w) && $w >= 0 ? $w : null;
        $text = static fn (mixed $w): string => is_string($w) && preg_match('/^[0-9A-Za-z.+_-]{1,32}$/', $w) === 1 ? $w : '';
        $ablauf = is_string($me['expires_at'] ?? null) ? self::zeitUtc($me['expires_at']) : null;
        return [
            'partner'         => $partner,
            'technisch'       => !$partner && ($me['technical'] ?? null) === true,
            'version'         => $text($me['app_version'] ?? null),
            'api'             => $text($me['api_version'] ?? null),
            'scopes'          => $scopes,
            'wirksam'         => $wirksam,
            'fehlt'           => array_values(array_diff(self::SCOPES['bericht'], $wirksam)),
            'ohne_recht'      => array_values(array_diff($scopes, $wirksam)),
            'ansprechpartner' => in_array(self::SCOPE_ANSPRECHPARTNER, $wirksam, true),
            'personal'        => in_array('personal.sehen', $feldrechte, true),
            'feldrechte'      => $feldrechte,
            'je_tag'          => $zahl(is_array($me['limits'] ?? null) ? ($me['limits']['per_day'] ?? null) : null),
            'je_sekunde'      => $zahl(is_array($me['limits'] ?? null) ? ($me['limits']['per_second'] ?? null) : null),
            'ablauf'          => $ablauf,
        ];
    }

    // ------------------------------------------------------------ Merkliste

    /**
     * Die Merkliste abgleichen: Firmen, Projekte und Aufträge (`archived=all`,
     * seitenweise zu SEITE). Gibt es für eine Liste schon einen Stand, nur,
     * was sich seitdem geändert hat (changed_since, SICHERHEIT vor dem Beginn
     * des letzten Durchgangs); ganz neu beim ersten Mal, nach VOLL_ALTER und
     * mit $voll – dann ist danach auch weg, was es dort nicht mehr gibt.
     *
     * Nur einer zur Zeit (Sperre ohne Warten). Vor jedem Schreiben die
     * Schreibsperre eines Updates: ist sie gesetzt, hört er auf („wartung“) –
     * was bis dahin stand, ist vollständig, der Stand der Liste bleibt der
     * alte, das nächste Mal geht es von dort weiter. Ebenso, wenn jemand
     * währenddessen Adresse oder Schlüssel ändert (einstellungenSpeichern()
     * leert die Merkliste): geprüft wird in derselben Transaktion wie das
     * Schreiben, damit nie Einträge zweier Instanzen nebeneinander stehen.
     * $frist (Sekunden): so lange höchstens (eine Suche wartet nicht ewig auf
     * den ersten Abgleich).
     *
     * @return array{ok:bool,message:string,code?:string,zahlen?:array{firmen:int,projekte:int,auftraege:int},geaendert?:int}
     */
    public static function abgleichen(bool $voll = false, ?float $frist = null): array
    {
        if (!self::eingerichtet()) {
            return ['ok' => false, 'code' => 'nicht_eingerichtet', 'message' => self::NICHT_EINGERICHTET];
        }
        // Auf der Kommandozeile (Wartung) wie ein POST der Oberfläche: angemeldet, bevor gefragt wird.
        UpdateService::anfrageAnmelden();
        $bis = $frist !== null ? self::jetzt() + $frist : null;
        return self::gesperrt(static function () use ($voll, $bis): array {
            Settings::vergessen();
            $fuer = self::fuer();
            if (UpdateService::wartungAktiv()) {
                return self::wartung();
            }
            if ((string) Settings::get(self::MERKLISTE_FUER, '') !== $fuer) {
                // Eine andere Adresse oder ein anderer Schlüssel: neu anfangen.
                self::merklisteLeeren();
                Settings::put(self::MERKLISTE_FUER, $fuer);
            }
            $seit = json_decode((string) Settings::get(self::ABGLEICH_SEIT, ''), true);
            $seit = is_array($seit) ? $seit : [];
            $vollAm = Zeit::ts(Settings::get(self::VOLL_AM));
            $alleVoll = $voll || $vollAm === null || $vollAm < time() - self::VOLL_ALTER;
            // Noch derselbe Zugang wie beim Start? Frisch gelesen – in einer
            // Transaktion (unter SQLite BEGIN IMMEDIATE) der festgeschriebene Stand.
            $gleicherZugang = static function () use ($fuer): bool {
                Settings::vergessen();
                return self::fuer() === $fuer;
            };
            $geaendert = 0;
            $uebergangen = 0;
            $warVoll = true;
            foreach (self::LISTEN as $liste => $tabelle) {
                $vollListe = $alleVoll || !is_string($seit[$liste] ?? null) || preg_match(self::PARAMETER['changed_since'], (string) $seit[$liste]) !== 1;
                $warVoll = $warVoll && $vollListe;
                $beginn = (int) floor(self::jetzt());
                $parameter = ['limit' => (string) self::SEITE] + ($liste === 'quotes' ? ['kind' => 'order'] : ['archived' => 'all'])
                    + ($vollListe ? [] : ['changed_since' => (string) $seit[$liste]]);
                $gesehen = [];
                $cursor = null;
                for ($seite = 1; ; $seite++) {
                    if ($seite > self::MAX_SEITEN) {
                        return ['ok' => false, 'code' => 'zu_viele', 'message' => 'Rentalmanagement liefert mehr als ' . (self::MAX_SEITEN * self::SEITE)
                            . ' Einträge in einer Liste – abgebrochen. Der Abgleich geht beim nächsten Mal weiter.'];
                    }
                    if ($bis !== null && self::jetzt() > $bis) {
                        return ['ok' => false, 'code' => 'frist', 'message' => 'Der Abgleich der Merkliste braucht länger, als hier Zeit ist – er geht beim '
                            . 'nächsten Mal weiter (oder in den Systemeinstellungen „Abgleichen“).'];
                    }
                    if (!$gleicherZugang()) {
                        return self::zugangGeaendert();
                    }
                    try {
                        $antwort = self::holen($liste, $parameter + ($cursor !== null ? ['cursor' => $cursor] : []));
                    } catch (RentalmanagementFehler $e) {
                        return ['ok' => false, 'code' => $e->fehlercode, 'message' => $e->getMessage()];
                    }
                    $daten = $antwort['data'] ?? null;
                    $weiter = $antwort['next_cursor'] ?? null;
                    if (!is_array($daten) || !array_is_list($daten) || ($weiter !== null && (!is_string($weiter) || preg_match(self::PARAMETER['cursor'], $weiter) !== 1))
                        || ($weiter !== null && $weiter === $cursor)) {
                        Logger::info('rentalmanagement', ['route' => $liste, 'code' => 'liste_unerwartet']);
                        return ['ok' => false, 'code' => 'unerwartet', 'message' => self::UNERWARTET . ' (Liste ' . $liste . ')'];
                    }
                    $zeilen = [];
                    foreach ($daten as $roh) {
                        $zeile = is_array($roh) ? self::zeile($liste, $roh) : null;
                        if ($zeile === null) {
                            $uebergangen++;
                            continue;
                        }
                        $zeilen[] = $zeile;
                        $gesehen[$zeile['rm_id']] = true;
                    }
                    // Unmittelbar vor dem Schreiben: Hat inzwischen ein Update begonnen, nichts mehr.
                    if (UpdateService::wartungAktiv()) {
                        return self::wartung();
                    }
                    $neu = Database::transaktion(static fn (): ?int => $gleicherZugang() ? self::einfuegen($tabelle, $zeilen) : null);
                    if ($neu === null) {
                        return self::zugangGeaendert();
                    }
                    $geaendert += $neu;
                    if ($weiter === null) {
                        break;
                    }
                    $cursor = $weiter;
                }
                if (UpdateService::wartungAktiv()) {
                    return self::wartung();
                }
                $seit[$liste] = gmdate('Y-m-d\TH:i:s\Z', $beginn - self::SICHERHEIT);
                $fertig = Database::transaktion(static function () use ($gleicherZugang, $vollListe, $tabelle, $gesehen, $seit): bool {
                    if (!$gleicherZugang()) {
                        return false;
                    }
                    if ($vollListe) {
                        self::wegraeumen($tabelle, $gesehen);
                    }
                    Settings::put(self::ABGLEICH_SEIT, (string) json_encode($seit));
                    return true;
                });
                if (!$fertig) {
                    return self::zugangGeaendert();
                }
            }
            $fertig = Database::transaktion(static function () use ($gleicherZugang, $warVoll): bool {
                if (!$gleicherZugang()) {
                    return false;
                }
                Settings::put(self::ABGLEICH_AM, gmdate('c'));
                if ($warVoll) {
                    Settings::put(self::VOLL_AM, gmdate('c'));
                }
                return true;
            });
            if (!$fertig) {
                return self::zugangGeaendert();
            }
            $zahlen = self::merkliste();
            return ['ok' => true, 'zahlen' => $zahlen, 'geaendert' => $geaendert, 'message' => 'Merkliste abgeglichen: '
                . number_format($zahlen['firmen'], 0, ',', '.') . ' Firmen, ' . number_format($zahlen['projekte'], 0, ',', '.') . ' Projekte, '
                . number_format($zahlen['auftraege'], 0, ',', '.') . ' Aufträge (' . $geaendert . ' neu oder geändert)'
                . ($uebergangen > 0 ? '; ' . $uebergangen . ' Einträge ohne gültige Kennung übergangen' : '') . '.'];
        });
    }

    /** Ist die Merkliste älter als ABGLEICH_ALTER (oder für einen anderen Zugang)? */
    public static function abgleichFaellig(): bool
    {
        if ((string) Settings::get(self::MERKLISTE_FUER, '') !== self::fuer()) {
            return true;
        }
        $am = Zeit::ts(Settings::get(self::ABGLEICH_AM));
        return $am === null || $am < time() - self::ABGLEICH_ALTER;
    }

    /**
     * Vor einer Suche: abgleichen, wenn fällig – höchstens ABGLEICH_IN_SUCHE
     * Sekunden. Rückgabe: ein Hinweis, wenn das nicht ging (gesucht wird dann
     * im bisherigen Stand), sonst null. Wartet auf Rentalmanagement – der
     * Aufrufer hält die Sitzung nicht.
     */
    public static function abgleichenWennFaellig(): ?string
    {
        if (!self::abgleichFaellig()) {
            return null;
        }
        $r = self::abgleichen(false, (float) self::ABGLEICH_IN_SUCHE);
        if ($r['ok']) {
            return null;
        }
        return ($r['code'] ?? '') === 'laeuft' ? null : $r['message'] . ' Gesucht wird im bisherigen Stand der Merkliste.';
    }

    /**
     * Projekte in der Merkliste: Projektnummer (P-…), Auftragsnummer (AU-…),
     * Titel oder Name des Kunden – standardmäßig ohne archivierte, genaue
     * Nummern zuerst, dann die neuesten, höchstens TREFFER.
     *
     * @return list<array{id:string,nummer:string,titel:string,kunde:string,firma_id:string,stand:string,von:?string,bis:?string,archiviert:bool,auftraege:list<string>,genau:bool}>
     */
    public static function projekteSuchen(string $text, bool $archivierte = false): array
    {
        $text = self::suchtext($text);
        $muster = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text) . '%';
        $klein = mb_strtolower($text);
        // Genaue Nummern (Projekt oder Auftrag) zuerst, dann die neuesten.
        $zeilen = Database::select("SELECT p.rm_id, p.nummer, p.titel, p.firma_id, p.stand_text, p.von, p.bis, p.archiviert, f.name AS kunde,
                CASE WHEN LOWER(p.nummer) = ? OR EXISTS (SELECT 1 FROM rm_auftraege g WHERE g.projekt_id = p.rm_id AND LOWER(g.nummer) = ?) THEN 1 ELSE 0 END AS genau
            FROM rm_projekte p LEFT JOIN rm_firmen f ON f.rm_id = p.firma_id
            WHERE (p.nummer LIKE ? ESCAPE '!' OR p.titel LIKE ? ESCAPE '!' OR f.name LIKE ? ESCAPE '!' OR f.nummer LIKE ? ESCAPE '!'
                OR EXISTS (SELECT 1 FROM rm_auftraege a WHERE a.projekt_id = p.rm_id AND a.nummer LIKE ? ESCAPE '!'))"
            . ($archivierte ? '' : ' AND p.archiviert = 0') . ' ORDER BY genau DESC, p.von DESC, p.id DESC LIMIT ' . self::TREFFER,
            [$klein, $klein, $muster, $muster, $muster, $muster, $muster]);
        $treffer = [];
        foreach ($zeilen as $z) {
            $auftraege = array_column(Database::select('SELECT nummer FROM rm_auftraege WHERE projekt_id = ? ORDER BY LENGTH(rm_id), rm_id', [(string) $z['rm_id']]), 'nummer');
            $treffer[] = [
                'id'         => (string) $z['rm_id'],
                'nummer'     => (string) $z['nummer'],
                'titel'      => (string) $z['titel'],
                'kunde'      => (string) ($z['kunde'] ?? ''),
                'firma_id'   => (string) $z['firma_id'],
                'stand'      => (string) $z['stand_text'],
                'von'        => $z['von'] !== null ? (string) $z['von'] : null,
                'bis'        => $z['bis'] !== null ? (string) $z['bis'] : null,
                'archiviert' => (int) $z['archiviert'] === 1,
                'auftraege'  => array_map('strval', $auftraege),
                'genau'      => (int) $z['genau'] === 1,
            ];
        }
        return $treffer;
    }

    /**
     * Firmen in der Merkliste: Name oder KO-Nummer – auch eine frühere
     * (zusammengeführte Kontakte). Kunden und genaue Nummern zuerst,
     * höchstens TREFFER.
     *
     * @return list<array{id:string,nummer:string,name:string,kunde:bool,archiviert:bool,frueher:list<string>,genau:bool}>
     */
    public static function firmenSuchen(string $text): array
    {
        $text = self::suchtext($text);
        $muster = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text) . '%';
        $klein = mb_strtolower($text);
        $treffer = [];
        foreach (Database::select("SELECT rm_id, nummer, fruehere_nummern, name, kunde, archiviert FROM rm_firmen
            WHERE name LIKE ? ESCAPE '!' OR nummer LIKE ? ESCAPE '!' OR fruehere_nummern LIKE ? ESCAPE '!'
            ORDER BY kunde DESC, archiviert, name, id LIMIT 200", [$muster, $muster, $muster]) as $z) {
            $frueher = json_decode((string) ($z['fruehere_nummern'] ?? ''), true);
            $frueher = is_array($frueher) ? array_values(array_filter($frueher, 'is_string')) : [];
            $treffer[] = [
                'id'         => (string) $z['rm_id'],
                'nummer'     => (string) $z['nummer'],
                'name'       => (string) $z['name'],
                'kunde'      => (int) $z['kunde'] === 1,
                'archiviert' => (int) $z['archiviert'] === 1,
                'frueher'    => $frueher,
                'genau'      => mb_strtolower((string) $z['nummer']) === $klein || in_array($klein, array_map('mb_strtolower', $frueher), true),
            ];
        }
        usort($treffer, static fn (array $a, array $b): int => (int) $b['genau'] <=> (int) $a['genau']);
        return array_slice($treffer, 0, self::TREFFER);
    }

    /** Eine Firma der Merkliste (für die gerade eingetragene Adresse) – oder null. @return array<string,mixed>|null */
    public static function firma(string $rmId): ?array
    {
        if (preg_match(self::ID, $rmId) !== 1 || (string) Settings::get(self::MERKLISTE_FUER, '') !== self::fuer()) {
            return null;
        }
        return Database::first('SELECT rm_id, nummer, fruehere_nummern, name, kunde, archiviert FROM rm_firmen WHERE rm_id = ?', [$rmId]);
    }

    // ------------------------------------------------------------ Projekt laden

    /**
     * Ein Projekt frisch lesen (projects/{id}), dazu seinen Kunden mit
     * Ansprechpartnern (firms/{id}?expand=contacts – ohne firms:contacts
     * fehlen sie still) und seine Aufträge aus der Merkliste – aufbereitet
     * für den Bericht. Wartet auf Rentalmanagement.
     *
     * @return array{verweis:array{projekt_id:string,nummer:string,host:string,firma_id:string},gruppen:array<string,array<string,string>>,ansprechpartner:list<array{text:string,ansprechpartner:string,telefon:string,email:string}>,hinweise:list<string>}
     */
    public static function projekt(string $id): array
    {
        $id = trim($id);
        if (preg_match(self::ID, $id) !== 1) {
            throw new RentalmanagementFehler('Unbekannte Projektkennung – bitte das Projekt über die Suche wählen.', 0, 'id');
        }
        $p = self::holen('projects/' . $id);
        if ((string) ($p['id'] ?? '') !== $id || array_is_list($p)) {
            throw new RentalmanagementFehler(self::UNERWARTET, 200, 'anderes_projekt');
        }
        $hinweise = [];
        $firma = null;
        $kunde = is_int($p['customer_id'] ?? null) && $p['customer_id'] > 0 ? (string) $p['customer_id'] : '';
        if ($kunde !== '') {
            try {
                $firma = self::holen('firms/' . $kunde, ['expand' => 'contacts']);
                if ((string) ($firma['id'] ?? '') !== $kunde) {
                    $firma = null;
                    $hinweise[] = 'Rentalmanagement lieferte eine andere Firma als die des Projekts – Kundendaten bitte von Hand.';
                }
            } catch (RentalmanagementFehler $e) {
                if ($e->fehlercode !== 'not_found') {
                    throw $e;
                }
                $hinweise[] = 'Den Kunden des Projekts gibt es in Rentalmanagement nicht mehr (zusammengeführt?) – Kundendaten bitte von Hand.';
            }
        }
        $auftraege = (string) Settings::get(self::MERKLISTE_FUER, '') === self::fuer()
            ? Database::select('SELECT nummer, status, von, bis FROM rm_auftraege WHERE projekt_id = ? ORDER BY LENGTH(rm_id), rm_id', [$id]) : [];
        return self::abbilden($p, $firma, $auftraege, $hinweise);
    }

    /**
     * @internal Reine Abbildung von Projekt, Kunde und Aufträgen auf die
     * Gruppen des Berichts (direkt prüfbar). Nur Klartext; was hier nicht
     * steht, geht nicht hinaus – nie die Privatanschrift, nie Beträge.
     *
     * @param list<array<string,mixed>> $auftraege Zeilen der Merkliste (nummer, status, von, bis in UTC)
     * @param list<string> $hinweise
     * @return array{verweis:array{projekt_id:string,nummer:string,host:string,firma_id:string},gruppen:array<string,array<string,string>>,ansprechpartner:list<array{text:string,ansprechpartner:string,telefon:string,email:string}>,hinweise:list<string>}
     */
    public static function abbilden(array $p, ?array $firma, array $auftraege, array $hinweise = []): array
    {
        $auftrag = null;
        foreach ($auftraege as $a) {
            if ((string) ($a['status'] ?? '') !== 'cancelled' && (string) ($a['nummer'] ?? '') !== '') {
                $auftrag = $a;
                break;
            }
        }
        $von = self::datum($p['starts_on'] ?? null);
        $bis = self::datum($p['ends_on'] ?? null);
        $tag = static fn (?string $iso): string => $iso === null ? '' : Zeit::anzeige($iso, 'd.m.Y');
        $deutsch = static fn (?string $d): string => $d === null ? '' : substr($d, 8, 2) . '.' . substr($d, 5, 2) . '.' . substr($d, 0, 4);
        if ($von !== null || $bis !== null) {
            $zeitraum = $von !== null && $bis !== null && $von !== $bis ? $deutsch($von) . ' – ' . $deutsch($bis) : $deutsch($von ?? $bis);
        } elseif ($auftrag !== null && ($auftrag['von'] !== null || $auftrag['bis'] !== null)) {
            $a = $tag($auftrag['von'] !== null ? (string) $auftrag['von'] : null);
            $b = $tag($auftrag['bis'] !== null ? (string) $auftrag['bis'] : null);
            $zeitraum = 'Mietzeit ' . ($a !== '' && $b !== '' && $a !== $b ? $a . ' – ' . $b : ($a !== '' ? $a : $b));
        } else {
            $zeitraum = '';
        }
        $ansprechpartner = [];
        if ($firma !== null) {
            if (!array_key_exists('contacts', $firma)) {
                $hinweise[] = 'Ansprechpartner liefert Rentalmanagement nur mit dem Scope firms:contacts – bitte von Hand.';
            }
            foreach (array_slice(is_array($firma['contacts'] ?? null) ? $firma['contacts'] : [], 0, 50) as $c) {
                if (!is_array($c)) {
                    continue;
                }
                $name = self::text($c['name'] ?? '', 120);
                $rolle = self::text($c['role'] ?? '', 60);
                $eintrag = self::kontaktwege(is_array($c['communications'] ?? null) ? $c['communications'] : []);
                if ($name === '' && $rolle === '' && $eintrag['telefon'] === '' && $eintrag['email'] === '') {
                    continue;
                }
                $person = $name !== '' ? $name . ($rolle !== '' ? ', ' . $rolle : '') : ($rolle !== '' ? $rolle : 'Ansprechpartner');
                $ansprechpartner[] = ['ansprechpartner' => mb_substr($person, 0, 190)] + $eintrag
                    + ['text' => implode(' · ', array_filter([$person, $eintrag['telefon'], $eintrag['email']]))];
            }
            $zentrale = self::kontaktwege(is_array($firma['communications'] ?? null) ? $firma['communications'] : []);
            if ($zentrale['telefon'] !== '' || $zentrale['email'] !== '') {
                $ansprechpartner[] = ['ansprechpartner' => ''] + $zentrale
                    + ['text' => implode(' · ', array_filter(['Firma allgemein', $zentrale['telefon'], $zentrale['email']]))];
            }
        }
        return [
            'verweis' => [
                'projekt_id' => (string) (int) ($p['id'] ?? 0),
                'nummer'     => self::text($p['number'] ?? '', 64),
                'host'       => self::adresse(),
                // Die Firma des Projekts – nur zum Vorschlag im Kundenbereich, nie ins PDF.
                'firma_id'   => $firma !== null && is_int($firma['id'] ?? null) ? (string) $firma['id']
                    : (is_int($p['customer_id'] ?? null) && $p['customer_id'] > 0 ? (string) $p['customer_id'] : ''),
            ],
            'gruppen' => [
                'veranstaltung' => [
                    'veranstaltung' => self::text($p['title'] ?? ''),
                    'auftrag_nr'    => $auftrag !== null ? self::text($auftrag['nummer'], 64) : '',
                    'projekt_nr'    => self::text($p['number'] ?? '', 64),
                ],
                'kunde' => $firma === null ? ['firma' => '', 'anschrift' => '', 'kundennummer' => ''] : [
                    'firma'        => self::text($firma['name'] ?? ''),
                    'anschrift'    => self::anschrift(is_array($firma['addresses'] ?? null) ? $firma['addresses'] : []),
                    // Die Kontaktnummer (KO-…) – die gedruckte Kundennummer gibt die Schnittstelle nicht heraus.
                    'kundennummer' => self::text($firma['number'] ?? '', 64),
                ],
                'zeitraum' => ['zeitraum' => $zeitraum],
            ],
            'ansprechpartner' => $ansprechpartner,
            'hinweise'        => array_values(array_unique($hinweise)),
        ];
    }

    // ------------------------------------------------------------ Netz

    /**
     * Eine GET-Anfrage auf eine Route aus ROUTEN; Rückgabe ist das JSON-Objekt
     * der Antwort. Jede Abweichung wird zur RentalmanagementFehler-Meldung; ein
     * unerlaubter Pfad oder Parameter ist ein Programmfehler (\LogicException,
     * bevor etwas ins Netz geht).
     */
    private static function holen(string $pfad, array $parameter = []): array
    {
        $route = self::route($pfad, $parameter);
        if (Config::isDemo()) {
            return self::demoAntwort($route, $pfad, $parameter);
        }
        $adresse = self::adresse();
        $token = self::token();
        if ($adresse === '' || $token === '') {
            throw new RentalmanagementFehler(self::NICHT_EINGERICHTET, 0, 'nicht_eingerichtet');
        }
        $url = $adresse . self::PFAD . '/' . $pfad . ($parameter === [] ? '' : '?' . http_build_query($parameter, '', '&', PHP_QUERY_RFC3986));
        for ($versuch = 1; ; $versuch++) {
            // Jede Anfrage bis ZEIT, alle zusammen nicht über die Frist der Web-Anfrage.
            $frist = (int) floor(Anfragezeit::hoechstens((float) self::ZEIT));
            if ($frist < 1) {
                throw new RentalmanagementFehler('Die Anfrage dauert schon zu lange – nichts mehr an Rentalmanagement geschickt.', 0, 'frist');
            }
            self::takt();
            $beginn = self::jetzt();
            $antwort = Http::anfrage('GET', $url, [
                'kopf'        => self::KOPF + ['Authorization' => 'Bearer ' . $token],
                'zeit'        => $frist,
                'verbindung'  => min(5, $frist),
                'max'         => self::MAX_ANTWORT,
                'antwortkopf' => ['retry-after', 'x-ratelimit-limit', 'x-ratelimit-remaining'],
            ]);
            $ms = (int) round((self::jetzt() - $beginn) * 1000);
            $status = (int) ($antwort['status'] ?? 0);
            $kopf = is_array($antwort['kopfzeilen'] ?? null) ? $antwort['kopfzeilen'] : [];
            foreach (['limit' => 'x-ratelimit-limit', 'rest' => 'x-ratelimit-remaining'] as $k => $name) {
                if (isset($kopf[$name]) && preg_match('/^\d{1,9}$/', (string) $kopf[$name]) === 1) {
                    self::$kontingent[$k] = (int) $kopf[$name];
                }
            }
            $warten = isset($kopf['retry-after']) && preg_match('/^\d{1,9}$/', trim((string) $kopf['retry-after'])) === 1 ? (int) trim((string) $kopf['retry-after']) : null;
            try {
                $daten = self::einordnen($antwort, $route, $warten);
            } catch (RentalmanagementFehler $e) {
                Logger::info('rentalmanagement', ['route' => $route, 'status' => $status, 'code' => $e->fehlercode, 'ms' => $ms]);
                // Die Sekundengrenze (Retry-After kurz): einmal abwarten, dann noch einmal.
                if ($e->fehlercode === 'rate_limited' && $versuch === 1 && $warten !== null && $warten <= self::RETRY_HOECHSTENS
                    && Anfragezeit::hoechstens((float) self::ZEIT) > $warten + 1) {
                    self::schlafen((float) max(1, $warten));
                    continue;
                }
                throw $e;
            }
            Logger::info('rentalmanagement', ['route' => $route, 'status' => $status, 'code' => '', 'ms' => $ms]);
            return $daten;
        }
    }

    /**
     * Steht die Route in ROUTEN und passt jeder Parameter? Sonst
     * \LogicException – bevor etwas ins Netz geht. Rückgabe: die
     * Routenschablone fürs Log (`projects/{id}` – nie die Kennung).
     */
    private static function route(string $pfad, array $parameter): string
    {
        $route = (string) preg_replace('#^(projects|firms)/[1-9][0-9]{0,9}$#', '$1/{id}', $pfad);
        $erlaubt = self::ROUTEN[$route] ?? null;
        if ($erlaubt === null || ($route === $pfad && str_contains($route, '{'))) {
            throw new \LogicException('Rentalmanagement: Route nicht in der Liste.');
        }
        foreach ($parameter as $name => $wert) {
            if (!is_string($name) || !in_array($name, $erlaubt['parameter'], true) || !is_string($wert) || preg_match(self::PARAMETER[$name], $wert) !== 1) {
                throw new \LogicException('Rentalmanagement: Parameter nicht erlaubt.');
            }
        }
        return $route;
    }

    /**
     * Eine Antwort einordnen: zurück kommt nur ein JSON-Objekt nach Erfolg.
     * Fehler als eigener Satz je Status und `code` – nie `detail`.
     */
    private static function einordnen(array $antwort, string $route, ?int $warten): array
    {
        $status = (int) ($antwort['status'] ?? 0);
        if (!($antwort['ok'] ?? false)) {
            if ((int) ($antwort['nummer'] ?? 0) === Http::ZU_GROSS) {
                throw new RentalmanagementFehler('Die Antwort von Rentalmanagement ist zu groß (über ' . intdiv(self::MAX_ANTWORT, 1048576) . ' MiB) – abgebrochen.', $status, 'zu_gross');
            }
            throw new RentalmanagementFehler('Rentalmanagement ist nicht erreichbar – Adresse, DNS und ausgehendes HTTPS prüfen.', 0, 'netz');
        }
        if ($status >= 300 && $status < 400) {
            throw new RentalmanagementFehler(self::UMLEITUNG, $status, 'umleitung');
        }
        $text = ltrim((string) ($antwort['rumpf'] ?? ''));
        $json = null;
        if ($text !== '' && $text[0] === '{') {
            try {
                $json = json_decode($text, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $json = null;
            }
        }
        $json = is_array($json) && !array_is_list($json) ? $json : (is_array($json) && $json === [] ? [] : null);
        $code = is_array($json) && is_string($json['code'] ?? null) && preg_match('/^[a-z_]{1,40}$/', $json['code']) === 1 ? $json['code'] : '';
        $scope = self::ROUTEN[$route]['scope'] ?? '';
        if ($status === 401) {
            throw new RentalmanagementFehler('Rentalmanagement lehnt den Schlüssel ab (unbekannt, abgelaufen oder deaktiviert) – in Rentalmanagement unter '
                . 'Verwaltung → Schnittstelle prüfen bzw. einen neuen technischen Schlüssel anlegen und hier eintragen.', $status, 'unauthorized');
        }
        if ($status === 403) {
            throw match ($code) {
                'disabled'      => new RentalmanagementFehler('Die Schnittstelle ist in Rentalmanagement ausgeschaltet – dort unter Verwaltung → Schnittstelle einschalten.', $status, 'disabled'),
                'scope_missing' => new RentalmanagementFehler('Dem Schlüssel fehlt ' . ($scope !== '' ? 'der Scope ' . $scope : 'ein Scope') . ' (oder das Recht dazu) – in '
                    . 'Rentalmanagement unter Verwaltung → Schnittstelle ankreuzen.', $status, 'scope_missing'),
                default         => new RentalmanagementFehler('Rentalmanagement verweigert den Zugriff (HTTP 403).', $status, $code !== '' ? $code : 'verweigert'),
            };
        }
        if ($status === 404) {
            if ($code === 'not_found' && str_contains($route, '{id}')) {
                throw new RentalmanagementFehler('In Rentalmanagement nicht (mehr) vorhanden.', $status, 'not_found');
            }
            throw new RentalmanagementFehler($code === 'not_found'
                ? 'Rentalmanagement kennt diese Abfrage nicht – ist es eine ältere Fassung ohne offene Schnittstelle?'
                : 'Unter dieser Adresse antwortet keine Schnittstelle von Rentalmanagement (HTTP 404) – stimmt die Adresse?', $status, $code !== '' ? 'keine_route' : 'keine_schnittstelle');
        }
        if ($status === 429) {
            throw new RentalmanagementFehler($warten !== null && $warten > self::RETRY_HOECHSTENS
                ? 'Das Tageskontingent des Schlüssels in Rentalmanagement ist aufgebraucht – wieder in ' . self::dauer($warten) . ', oder dort „Anfragen je Tag“ anheben.'
                : 'Rentalmanagement: gerade zu viele Anfragen – bitte gleich noch einmal.', $status, 'rate_limited');
        }
        if ($status === 400 || $status === 422) {
            throw new RentalmanagementFehler('Rentalmanagement lehnt die Anfrage ab (HTTP ' . $status . ') – ist Rentalmanagement aktuell?', $status, $code !== '' ? $code : 'validation');
        }
        if ($status === 503) {
            throw new RentalmanagementFehler('Rentalmanagement ist gerade ausgelastet (HTTP 503) – bitte gleich noch einmal.', $status, $code !== '' ? $code : 'busy');
        }
        if ($status >= 500) {
            throw new RentalmanagementFehler('Rentalmanagement meldet einen Serverfehler (HTTP ' . $status . ').', $status, 'server');
        }
        if ($status >= 400) {
            throw new RentalmanagementFehler('Rentalmanagement lehnt die Anfrage ab (HTTP ' . $status . ').', $status, $code !== '' ? $code : 'abgelehnt');
        }
        if ($status !== 200) {
            throw new RentalmanagementFehler(self::UNERWARTET . ' (HTTP ' . $status . ')', $status, 'unerwartet');
        }
        if ($json === null) {
            throw new RentalmanagementFehler('Rentalmanagement antwortet nicht mit JSON – stimmt die Adresse (ohne Anmeldeseite davor)?', $status, 'kein_json');
        }
        return $json;
    }

    /**
     * Höchstens eine Anfrage je TAKT über alle PHP-Prozesse: Jede Anfrage
     * reserviert unter der Sperre ihren Zeitpunkt und wartet dann außerhalb
     * davon. Wäre sie erst in mehr als zwei Sekunden dran, wartet sie nicht.
     */
    private static function takt(): void
    {
        $datei = dirname(__DIR__, 2) . '/storage/cache/rentalmanagement.lock';
        if (!is_dir(dirname($datei))) {
            @mkdir(dirname($datei), 0775, true);
        }
        $griff = @fopen($datei, 'c+');
        if ($griff === false) {
            Logger::error('rentalmanagement: Takt ohne Sperrdatei', ['datei' => 'storage/cache/rentalmanagement.lock']);
            return;
        }
        try {
            flock($griff, LOCK_EX);
            $jetzt = self::jetzt();
            $letzter = (float) trim((string) stream_get_contents($griff, -1, 0));
            if ($letzter > $jetzt + self::HOECHSTENS_WARTEN + self::TAKT) {
                $letzter = 0.0; // die Uhr wurde zurückgestellt
            }
            $dran = max($jetzt, $letzter + self::TAKT);
            if ($dran - $jetzt > self::HOECHSTENS_WARTEN) {
                throw new RentalmanagementFehler('Rentalmanagement: gerade viele Anfragen – bitte gleich noch einmal.', 0, 'takt');
            }
            ftruncate($griff, 0);
            rewind($griff);
            fwrite($griff, sprintf('%.6F', $dran));
            fflush($griff);
        } finally {
            flock($griff, LOCK_UN);
            fclose($griff);
        }
        if ($dran > $jetzt) {
            self::schlafen($dran - $jetzt);
        }
    }

    private static function schlafen(float $sekunden): void
    {
        self::$schlafen !== null ? (self::$schlafen)($sekunden) : usleep((int) round($sekunden * 1_000_000));
    }

    /** @internal Die Uhr (Sekunden als float). */
    public static function jetzt(): float
    {
        return self::$uhr !== null ? (float) (self::$uhr)() : microtime(true);
    }

    /**
     * Je Instanz nur ein Abgleich zur Zeit – ohne Warten (die Anfrage läuft
     * ohne Sitzungssperre; ein Doppelklick oder eine Suche in einem zweiten
     * Reiter hinge sonst mit der Sitzung fest).
     *
     * @param callable():array $arbeit
     */
    private static function gesperrt(callable $arbeit): array
    {
        $datenbank = [];
        foreach (['driver', 'path', 'host', 'port', 'database'] as $k) {
            $datenbank[$k] = Config::get('database.' . $k);
        }
        $pfad = dirname(__DIR__, 2) . '/storage/cache/rental-abgleich-' . substr(hash('sha256', (string) json_encode($datenbank)), 0, 24) . '.sperre';
        if (!is_dir(dirname($pfad))) {
            @mkdir(dirname($pfad), 0775, true);
        }
        $griff = @fopen($pfad, 'c');
        if ($griff === false) {
            return ['ok' => false, 'code' => 'sperre', 'message' => 'storage/cache ist nicht beschreibbar – nicht abgeglichen.'];
        }
        $frei = flock($griff, LOCK_EX | LOCK_NB);
        if ($frei) {
            // Noch dieselbe Datei? Sonst hat sie der Vorgänger schon gelöscht.
            clearstatcache(true, $pfad);
            $jetzt = @stat($pfad);
            $meine = fstat($griff);
            $frei = $jetzt !== false && $meine !== false && $jetzt['ino'] === $meine['ino'] && $jetzt['dev'] === $meine['dev'];
            if (!$frei) {
                flock($griff, LOCK_UN);
            }
        }
        if (!$frei) {
            fclose($griff);
            return ['ok' => false, 'code' => 'laeuft', 'message' => 'Die Merkliste wird gerade schon abgeglichen – gleich noch einmal.'];
        }
        try {
            return $arbeit();
        } finally {
            @unlink($pfad);
            flock($griff, LOCK_UN);
            fclose($griff);
        }
    }

    /** @return array{ok:false,code:string,message:string} */
    /** @return array{ok:false,code:string,message:string} */
    private static function zugangGeaendert(): array
    {
        return ['ok' => false, 'code' => 'zugang', 'message' => 'Adresse oder Schlüssel von Rentalmanagement wurden während des Abgleichs '
            . 'geändert – nichts mehr übernommen. Der nächste Abgleich beginnt mit dem neuen Zugang von vorn.'];
    }

    private static function wartung(): array
    {
        return ['ok' => false, 'code' => 'wartung', 'message' => 'Gerade läuft ein Update – die Merkliste ist nicht (weiter) abgeglichen. In etwa einer Minute noch einmal.'];
    }

    /**
     * Eine Zeile einer Liste in die Form der Merkliste – oder null ohne gültige
     * Kennung (bzw. für einen Beleg, der kein Auftrag ist).
     *
     * @return array<string,mixed>|null
     */
    private static function zeile(string $liste, array $z): ?array
    {
        $id = is_int($z['id'] ?? null) && $z['id'] > 0 && $z['id'] < 10_000_000_000 ? (string) $z['id'] : '';
        if ($id === '') {
            return null;
        }
        $kennung = static fn (mixed $w): string => is_int($w) && $w > 0 && $w < 10_000_000_000 ? (string) $w : '';
        $geaendert = is_string($z['updated_at'] ?? null) ? self::zeitUtc($z['updated_at']) : null;
        if ($liste === 'firms') {
            $frueher = [];
            foreach (is_array($z['former_numbers'] ?? null) ? $z['former_numbers'] : [] as $n) {
                if (is_string($n) && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $n) === 1 && count($frueher) < 50) {
                    $frueher[] = $n;
                }
            }
            return ['rm_id' => $id, 'nummer' => self::text($z['number'] ?? '', 64), 'fruehere_nummern' => $frueher === [] ? null : (string) json_encode($frueher),
                'name' => self::text($z['name'] ?? ''), 'kunde' => ($z['customer'] ?? null) === true ? 1 : 0, 'archiviert' => ($z['archived'] ?? null) === true ? 1 : 0,
                'geaendert_am' => $geaendert];
        }
        if ($liste === 'projects') {
            $stand = is_string($z['stage'] ?? null) && preg_match('/^[a-z_]{1,32}$/', $z['stage']) === 1 ? $z['stage'] : '';
            return ['rm_id' => $id, 'nummer' => self::text($z['number'] ?? '', 64), 'titel' => self::text($z['title'] ?? ''), 'firma_id' => $kennung($z['customer_id'] ?? null),
                'stand' => $stand, 'stand_text' => self::text($z['stage_label'] ?? '', 64), 'von' => self::datum($z['starts_on'] ?? null), 'bis' => self::datum($z['ends_on'] ?? null),
                'bestellnummer' => self::text($z['external_po'] ?? '', 64), 'archiviert' => ($z['archived'] ?? null) === true ? 1 : 0, 'geaendert_am' => $geaendert];
        }
        if (array_key_exists('kind', $z) && $z['kind'] !== 'order') {
            return null;
        }
        $status = is_string($z['status'] ?? null) && preg_match('/^[a-z_]{1,16}$/', $z['status']) === 1 ? $z['status'] : '';
        return ['rm_id' => $id, 'nummer' => self::text($z['number'] ?? '', 64), 'projekt_id' => $kennung($z['project_id'] ?? null), 'status' => $status,
            'von' => self::ortszeit($z['period_from'] ?? null), 'bis' => self::ortszeit($z['period_to'] ?? null), 'referenz' => self::text($z['external_reference'] ?? '', 190),
            'geaendert_am' => $geaendert];
    }

    /**
     * Zeilen in die Merkliste schreiben – neu oder ersetzt (rm_id eindeutig).
     * Gibt zurück, wie viele neu oder geändert sind.
     *
     * @param list<array<string,mixed>> $zeilen
     */
    private static function einfuegen(string $tabelle, array $zeilen): int
    {
        $n = 0;
        foreach ($zeilen as $z) {
            $vorhanden = Database::first('SELECT * FROM ' . $tabelle . ' WHERE rm_id = ?', [$z['rm_id']]);
            if ($vorhanden === null) {
                Database::insert($tabelle, $z);
                $n++;
                continue;
            }
            $anders = false;
            foreach ($z as $k => $w) {
                $anders = $anders || (string) ($vorhanden[$k] ?? '') !== (string) ($w ?? '') || ($vorhanden[$k] === null) !== ($w === null);
            }
            if ($anders) {
                Database::update($tabelle, (int) $vorhanden['id'], $z);
                $n++;
            }
        }
        return $n;
    }

    /** Nach einem vollständigen Durchgang: was Rentalmanagement nicht mehr liefert, aus der Merkliste. @param array<string,true> $gesehen */
    private static function wegraeumen(string $tabelle, array $gesehen): void
    {
        $weg = [];
        foreach (Database::select('SELECT id, rm_id FROM ' . $tabelle) as $z) {
            if (!isset($gesehen[(string) $z['rm_id']])) {
                $weg[] = (int) $z['id'];
            }
        }
        foreach (array_chunk($weg, 200) as $teil) {
            Database::execute('DELETE FROM ' . $tabelle . ' WHERE id IN (' . implode(',', array_fill(0, count($teil), '?')) . ')', $teil);
        }
    }

    // ------------------------------------------------------------ Demo

    /**
     * Rohdaten der Demo (Form wie die Schnittstelle): ein Schlüssel, drei
     * Firmen, drei Projekte, drei Aufträge. Im Demo-Modus antwortet holen()
     * daraus und geht nie ins Netz. Alle Namen und Werte sind erfunden.
     *
     * @return array{me:array<string,mixed>,firms:list<array<string,mixed>>,projects:list<array<string,mixed>>,quotes:list<array<string,mixed>>}
     */
    public static function demo(): array
    {
        $heute = new \DateTimeImmutable('today', new \DateTimeZone(self::ORTSZEIT));
        $tag = static fn (int $t): string => $heute->modify(($t >= 0 ? '+' : '') . $t . ' days')->format('Y-m-d');
        // Mietzeit wie Rentalmanagement sie liefert: Ortszeit mit falschem „Z“.
        $miete = static fn (int $t, string $uhr): string => $tag($t) . 'T' . $uhr . ':00Z';
        $geaendert = static fn (int $tage): string => gmdate('Y-m-d\TH:i:s\Z', (int) $heute->modify('-' . $tage . ' days')->format('U') + 9 * 3600);
        $adresse = static fn (string $art, string $strasse, string $plz, string $ort): array => ['kind' => $art, 'street' => $strasse, 'extension' => null,
            'zipcode' => $plz, 'city' => $ort, 'country' => 'de'];
        return [
            'me' => ['name' => 'PowerManagement', 'prefix' => 'de000042', 'technical' => true,
                'scopes' => ['firms:contacts', 'firms:read', 'projects:read', 'quotes:read'],
                'effective_scopes' => ['firms:contacts', 'firms:read', 'projects:read', 'quotes:read'],
                'field_rights' => ['personal.sehen'], 'limits' => ['per_second' => 5, 'per_day' => 10000], 'expires_at' => null, 'api_version' => '1', 'app_version' => 'Demo'],
            'firms' => [
                ['id' => 87, 'number' => 'KO-1004', 'kind' => 'company', 'name' => 'Muster Events GmbH & Co. KG', 'company_name' => 'Muster Events GmbH & Co. KG',
                    'customer' => true, 'supplier' => false, 'vat_id' => null, 'language' => 'de',
                    'addresses' => [$adresse('Rechnungsanschrift', 'Musterstraße 1', '12345', 'Musterstadt'), $adresse('Privatanschrift', 'Geheimweg 9', '12345', 'Musterstadt')],
                    'archived' => false, 'updated_at' => $geaendert(20), 'former_numbers' => ['KO-1077'],
                    'communications' => [['kind' => 'tel_business', 'value' => '+49 30 1234500']],
                    'contacts' => [
                        ['id' => 311, 'role' => 'Produktion', 'name' => 'Erika Musterfrau', 'communications' => [['kind' => 'tel_business', 'value' => '+49 30 1234567'],
                            ['kind' => 'email_business', 'value' => 'erika.musterfrau@example.org']]],
                        ['id' => 312, 'role' => 'Buchhaltung', 'name' => null, 'communications' => [['kind' => 'email_business', 'value' => 'buchhaltung@example.org']]],
                    ]],
                ['id' => 91, 'number' => 'KO-1011', 'kind' => 'company', 'name' => 'Stadtmarketing Musterstadt e. V.', 'company_name' => 'Stadtmarketing Musterstadt e. V.',
                    'customer' => true, 'supplier' => false, 'vat_id' => null, 'language' => 'de',
                    'addresses' => [$adresse('Postanschrift', 'Rathausplatz 2', '12345', 'Musterstadt')], 'archived' => false, 'updated_at' => $geaendert(40), 'former_numbers' => [],
                    'communications' => [],
                    'contacts' => [['id' => 340, 'role' => 'Märkte', 'name' => 'Max Mustermann', 'communications' => [['kind' => 'mobile', 'value' => '0170 1234567']]]]],
                ['id' => 95, 'number' => 'KO-1020', 'kind' => 'company', 'name' => 'Bühnenbau Beispiel GmbH', 'company_name' => 'Bühnenbau Beispiel GmbH',
                    'customer' => false, 'supplier' => true, 'vat_id' => null, 'language' => 'de',
                    'addresses' => [$adresse('Rechnungsanschrift', 'Industriestraße 5', '12347', 'Musterstadt')], 'archived' => false, 'updated_at' => $geaendert(90),
                    'former_numbers' => [], 'communications' => [], 'contacts' => []],
            ],
            'projects' => [
                ['id' => 398, 'number' => 'P-1031', 'title' => 'Frühlingsfest 2026', 'customer_id' => 87, 'stage' => 'invoiced', 'stage_label' => 'abgerechnet',
                    'starts_on' => $tag(-62), 'ends_on' => $tag(-60), 'external_po' => null, 'archived' => true, 'updated_at' => $geaendert(50)],
                ['id' => 412, 'number' => 'P-1042', 'title' => 'Sommerfestival 2026', 'customer_id' => 87, 'stage' => 'ordered', 'stage_label' => 'beauftragt',
                    'starts_on' => $tag(-4), 'ends_on' => $tag(4), 'external_po' => '4500012345', 'archived' => false, 'updated_at' => $geaendert(1)],
                ['id' => 420, 'number' => 'P-1050', 'title' => 'Herbstmarkt Musterstadt', 'customer_id' => 91, 'stage' => 'quote_sent', 'stage_label' => 'Angebot verschickt',
                    'starts_on' => $tag(30), 'ends_on' => $tag(32), 'external_po' => null, 'archived' => false, 'updated_at' => $geaendert(3)],
            ],
            'quotes' => [
                ['id' => 1188, 'number' => 'AU-260098', 'kind' => 'order', 'version' => 1, 'status' => 'completed', 'title' => 'Frühlingsfest 2026', 'project_id' => 398,
                    'customer_id' => 87, 'date' => $tag(-80), 'valid_until' => null, 'period_from' => $miete(-62, '08:00'), 'period_to' => $miete(-60, '20:00'),
                    'external_reference' => null, 'updated_at' => $geaendert(50)],
                ['id' => 1201, 'number' => 'AU-260117', 'kind' => 'order', 'version' => 1, 'status' => 'cancelled', 'title' => 'Sommerfestival 2026 (erste Fassung)',
                    'project_id' => 412, 'customer_id' => 87, 'date' => $tag(-30), 'valid_until' => null, 'period_from' => $miete(-2, '08:00'), 'period_to' => $miete(3, '18:00'),
                    'external_reference' => null, 'updated_at' => $geaendert(10)],
                ['id' => 1207, 'number' => 'AU-260122', 'kind' => 'order', 'version' => 2, 'status' => 'confirmed', 'title' => 'Sommerfestival 2026', 'project_id' => 412,
                    'customer_id' => 87, 'date' => $tag(-12), 'valid_until' => null, 'period_from' => $miete(-2, '08:00'), 'period_to' => $miete(3, '18:00'),
                    'external_reference' => '4500012345', 'updated_at' => $geaendert(1)],
            ],
        ];
    }

    /** Im Demo-Modus: dieselben Antwortformen wie die Schnittstelle, aus demo(). */
    private static function demoAntwort(string $route, string $pfad, array $parameter): array
    {
        $demo = self::demo();
        if ($route === 'me') {
            return $demo['me'];
        }
        if ($route === 'projects/{id}' || $route === 'firms/{id}') {
            $id = (int) substr($pfad, (int) strrpos($pfad, '/') + 1);
            foreach ($demo[$route === 'firms/{id}' ? 'firms' : 'projects'] as $z) {
                if ($z['id'] === $id) {
                    if ($route === 'firms/{id}' && ($parameter['expand'] ?? '') !== 'contacts') {
                        unset($z['contacts'], $z['communications']);
                    }
                    return $z;
                }
            }
            throw new RentalmanagementFehler('In Rentalmanagement nicht (mehr) vorhanden.', 404, 'not_found');
        }
        $liste = $demo[$route];
        $archiv = $parameter['archived'] ?? '0';
        $seit = $parameter['changed_since'] ?? null;
        $ab = isset($parameter['cursor']) ? (int) base64_decode(strtr($parameter['cursor'], '-_', '+/'), true) : 0;
        $zeilen = array_values(array_filter($liste, static function (array $z) use ($route, $archiv, $seit, $ab): bool {
            if ($z['id'] <= $ab || ($seit !== null && $z['updated_at'] < $seit)) {
                return false;
            }
            return $route === 'quotes' || $archiv === 'all' || ($archiv === '1') === ($z['archived'] === true);
        }));
        usort($zeilen, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        $limit = (int) ($parameter['limit'] ?? 50);
        $seite = array_slice($zeilen, 0, $limit);
        foreach ($seite as &$z) {
            unset($z['contacts'], $z['communications']);
        }
        unset($z);
        $letzte = end($seite);
        return ['data' => $seite, 'next_cursor' => count($zeilen) > $limit && $letzte !== false ? rtrim(strtr(base64_encode((string) $letzte['id']), '+/', '-_'), '=') : null];
    }

    // ------------------------------------------------------------ Hilfen

    /** Der Suchtext: ohne Steuerzeichen, Leerraum zusammengezogen, 2 bis 64 Zeichen. */
    private static function suchtext(string $text): string
    {
        $text = (string) preg_replace(self::STEUERZEICHEN, '', (string) preg_replace('/[\s\p{Z}]+/u', ' ', mb_scrub($text, 'UTF-8')));
        $text = trim(mb_substr(trim($text), 0, 64));
        if (mb_strlen($text) < 2) {
            throw new RentalmanagementFehler('Bitte mindestens zwei Zeichen eingeben – am sichersten die Projekt- oder Auftragsnummer.', 0, 'suchtext');
        }
        return $text;
    }

    /** Text aus Rentalmanagement: ohne Steuer- und Richtungszeichen, Leerraum zusammengezogen, gekürzt. */
    private static function text(mixed $wert, int $hoechstens = 255): string
    {
        if (!is_string($wert) && !is_int($wert)) {
            return '';
        }
        $text = (string) preg_replace(self::STEUERZEICHEN, ' ', str_replace(["\r", "\n", "\t"], ' ', mb_scrub((string) $wert, 'UTF-8')));
        $text = (string) preg_replace('/[\s\p{Z}]+/u', ' ', $text);
        return trim(mb_substr(trim($text), 0, $hoechstens));
    }

    /** Ein Tag JJJJ-MM-TT – sonst null. */
    private static function datum(mixed $wert): ?string
    {
        return is_string($wert) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $wert, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $wert : null;
    }

    /** Ein Zeitpunkt mit „Z“ oder Versatz → ISO in UTC; sonst null. */
    private static function zeitUtc(string $wert): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:\d{2})$/', trim($wert)) !== 1) {
            return null;
        }
        try {
            return (new \DateTimeImmutable(trim($wert)))->setTimezone(new \DateTimeZone('UTC'))->format('c');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @internal Eine Mietzeit aus Rentalmanagement (Ortszeit Europe/Berlin,
     * oft mit falschem „Z“) → ISO in UTC; sonst null.
     */
    public static function ortszeit(mixed $wert): ?string
    {
        if (!is_string($wert) || preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})(?::(\d{2}))?Z?$/', trim($wert), $m) !== 1) {
            return null;
        }
        $ort = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $m[1] . ' ' . $m[2] . ':' . ($m[3] ?? '00'), new \DateTimeZone(self::ORTSZEIT));
        return $ort === false ? null : $ort->setTimezone(new \DateTimeZone('UTC'))->format('c');
    }

    /** Rechnungs-, sonst Postanschrift – nie die Privatanschrift (Lieferanschrift auch nicht: die ist ein Ort, kein Kunde). */
    private static function anschrift(array $adressen): string
    {
        foreach (['Rechnungsanschrift', 'Postanschrift'] as $art) {
            foreach ($adressen as $a) {
                if (!is_array($a) || ($a['kind'] ?? null) !== $art) {
                    continue;
                }
                $land = self::text($a['country'] ?? '', 40);
                $zeilen = [
                    self::text($a['street'] ?? ''),
                    self::text($a['extension'] ?? ''),
                    trim(self::text($a['zipcode'] ?? '', 16) . ' ' . self::text($a['city'] ?? '')),
                    $land === '' || strtolower($land) === 'de' ? '' : (strlen($land) === 2 ? strtoupper($land) : $land),
                ];
                return mb_substr(implode("\n", array_filter($zeilen, static fn (string $z): bool => $z !== '')), 0, 1000);
            }
        }
        return '';
    }

    /** Telefon und E-Mail aus Kontaktwegen: geschäftlich bzw. mobil, je der erste gültige. @return array{telefon:string,email:string} */
    private static function kontaktwege(array $wege): array
    {
        $erster = static function (array $arten, \Closure $gueltig) use ($wege): string {
            foreach ($arten as $art) {
                foreach ($wege as $w) {
                    if (is_array($w) && ($w['kind'] ?? null) === $art) {
                        $wert = self::text($w['value'] ?? '', 190);
                        if ($wert !== '' && $gueltig($wert)) {
                            return $wert;
                        }
                    }
                }
            }
            return '';
        };
        return [
            'telefon' => $erster(['tel_business', 'mobile'], static fn (string $v): bool => preg_match('#^[0-9 +()/.-]{3,40}$#', $v) === 1),
            'email'   => $erster(['email_business'], static fn (string $v): bool => strlen($v) <= 190 && filter_var($v, FILTER_VALIDATE_EMAIL) !== false),
        ];
    }

    private static function dauer(int $sekunden): string
    {
        return $sekunden >= 3600 ? 'etwa ' . (int) ceil($sekunden / 3600) . ' Stunde(n)' : 'etwa ' . max(1, (int) ceil($sekunden / 60)) . ' Minute(n)';
    }
}
