<?php
declare(strict_types=1);

namespace App\Auth\Sso;

use App\Messung\Http;
use App\Services\UpdateService;
use App\Support\Anfragezeit;
use App\Support\Audit;
use App\Support\Config;
use App\Support\Crypto;
use App\Support\Logger;
use App\Support\Settings;

/**
 * Die Anmeldung über SSO mit einem Klick in Authentik einrichten – wie
 * Rentalmanagement und Servermanager: Adresse von Authentik und ein API-Token
 * eintragen, „In Authentik einrichten“ legt dort den OAuth2/OpenID-Provider
 * und die Anwendung an und trägt Aussteller, Client-ID und Secret hier ein
 * (Einstellungen::verbindungSpeichern). „Verbindung prüfen“ ergänzt an diesem
 * Provider den Grant-Typ Authorization Code, wenn er fehlt (Authentik ab
 * 2026.5 erlaubt einem Provider nur die angehakten), und holt die Gruppen
 * als Vorschläge; „Trennen“ löscht Provider und Anwendung dort wieder.
 *
 * Für die Anmeldung selbst braucht es das API-Token nicht (die geht wie
 * bisher über Anbieter/Anmeldung) – es darf nach dem Einrichten wieder weg.
 *
 * Sicherheit:
 * - Das Token liegt verschlüsselt (Settings::GEHEIM_AUTHENTIK_TOKEN) und gilt
 *   nur für die Adresse, für die es eingetragen wurde (Settings::BINDUNG).
 *   Ändert sich die Adresse ohne neues Token, ist es weg.
 * - Nur eine feste Liste von Pfaden der API (PFADE), nie eine Umleitung,
 *   höchstens MAX_ANTWORT je Antwort. Dieselben Verbindungsangaben aus
 *   config.php wie der Anmeldedienst (sso.verbinden_ueber, sso.ca_datei).
 * - Geändert oder gelöscht wird in Authentik nur, was diese Einrichtung
 *   angelegt hat: der Provider nur mit der hier gemerkten Client-ID
 *   (eigenerProvider), die Anwendung nur, wenn sie an diesem Provider hängt
 *   oder – ohne Provider – Herausgeber und Beschreibung dieser Einrichtung
 *   trägt, und nie mit Backchannel-Providern (die löschte Authentik mit).
 *   Zeigt die Adresse inzwischen auf ein anderes Authentik, kann dieselbe
 *   Nummer einem fremden Provider gehören.
 * - Das Token geht nur an die Adresse, für die es gilt: Ein Lauf nimmt das
 *   vom Start (mitZugang) – auch fürs Aufräumen, wenn inzwischen jemand
 *   Adresse und Token geändert hat.
 * - Jede Anfrage höchstens ZEIT Sekunden, alle zusammen nicht über die Frist
 *   der Web-Anfrage (App\Support\Anfragezeit).
 * - Ins Log nur Schritt, Status und Dauer; in Meldungen von Authentik nur
 *   Status, Feldnamen und eine gekürzte erste Meldung – nie der Rumpf, nie
 *   Token oder Secret.
 * - Einrichten und Trennen warten auf Authentik und laufen ohne
 *   Sitzungssperre: je Instanz nur einmal zur Zeit (Sperre ohne Warten), und
 *   vor dem Schreiben hier noch einmal die Schreibsperre eines Updates und
 *   der Stand der Verbindung – sonst wird das in Authentik Angelegte wieder
 *   gelöscht. „Verbindung prüfen“ ändert während eines Updates nichts in
 *   Authentik und merkt sich keine Gruppen (auch nicht in bin/power pruefen
 *   unter der Schreibsperre).
 */
final class Authentik
{
    public const ADRESSE = 'sso.authentik_adresse', EINRICHTUNG = 'sso.authentik_einrichtung',
        GRUPPEN = 'sso.authentik_gruppen', GRUPPEN_AM = 'sso.authentik_gruppen_am';
    public const VORGABE_SLUG = 'powermanagement', VORGABE_ANWENDUNG = 'PowerManagement';
    /** Was die Einrichtung in die Anwendung schreibt – eine Anwendung ohne Provider löscht „Trennen“ nur mit beidem. */
    public const HERAUSGEBER = 'Setnetz', BESCHREIBUNG = 'PowerManagement – Stromverteilung, Messung und Planung';
    public const ZEIT = 10, MAX_ANTWORT = 524288, MAX_SEITEN = 20, MAX_GRUPPEN = 500;
    /** Scopes des Providers (managed-Kennungen der Property Mappings): openid, email, profile – profile liefert die Gruppen. */
    public const SCOPES = ['goauthentik.io/providers/oauth2/scope-openid', 'goauthentik.io/providers/oauth2/scope-email',
        'goauthentik.io/providers/oauth2/scope-profile'];
    /** Grant-Typen, die die Anmeldung braucht (ab Authentik 2026.5 Pflicht; ältere kennen das Feld nicht). */
    public const GRANT_TYPES = ['authorization_code'];
    /** Slugs, die Authentik selbst belegt (Application.reserved_slugs). */
    public const RESERVIERT = ['authorize', 'token', 'device', 'userinfo', 'introspect', 'revoke'];
    private const SLUG = '[a-z0-9][a-z0-9-]{1,49}';

    /** Die einzigen Pfade der API, die PowerManagement aufruft (nach /api/v3/). */
    private const PFADE = [
        'GET'    => ['core/groups/', 'flows/instances/', 'propertymappings/provider/scope/', 'providers/oauth2/',
            'crypto/certificatekeypairs/', '#^core/applications/' . self::SLUG . '/$#', '#^providers/oauth2/[1-9][0-9]{0,9}/$#'],
        'POST'   => ['providers/oauth2/', 'core/applications/'],
        'PATCH'  => ['#^providers/oauth2/[1-9][0-9]{0,9}/$#'],
        'DELETE' => ['#^providers/oauth2/[1-9][0-9]{0,9}/$#', '#^core/applications/' . self::SLUG . '/$#'],
    ];
    private const KOPF = ['Accept' => 'application/json', 'User-Agent' => 'PowerManagement'];

    /** Während eines Laufs (mitZugang): [Adresse, Token] – jede Anfrage nur dorthin und nur damit. */
    private static ?array $zugang = null;

    // ------------------------------------------------------------ Zustand (ohne Netz)

    /** Die eingetragene Adresse von Authentik (https://host[:port]) oder ''. */
    public static function adresse(): string
    {
        return (string) Settings::get(self::ADRESSE, '');
    }

    /** Das API-Token – '' ohne, für eine andere Adresse oder unlesbar (app.key). */
    public static function token(): string
    {
        try {
            return Settings::gebunden(Settings::GEHEIM_AUTHENTIK_TOKEN);
        } catch (\Throwable) {
            return '';
        }
    }

    /** hinterlegt | fehlt | andere_adresse | unlesbar – nie das Token. */
    public static function tokenZustand(): string
    {
        if (!Settings::geheimnisHinterlegt(Settings::GEHEIM_AUTHENTIK_TOKEN)) {
            return 'fehlt';
        }
        if (!Settings::bindungPasst(Settings::GEHEIM_AUTHENTIK_TOKEN)) {
            return 'andere_adresse';
        }
        return self::token() === '' ? 'unlesbar' : 'hinterlegt';
    }

    /**
     * Was „In Authentik einrichten“ angelegt hat, oder null:
     * adresse, slug, provider (Nummer), client_id, am (Sekunden seit 1970).
     *
     * @return array{adresse:string,slug:string,provider:int,client_id:string,am:int}|null
     */
    public static function einrichtung(): ?array
    {
        $e = json_decode((string) Settings::get(self::EINRICHTUNG, ''), true);
        if (!is_array($e) || !is_string($e['adresse'] ?? null) || !is_string($e['slug'] ?? null) || !is_int($e['provider'] ?? null)
            || !is_string($e['client_id'] ?? null) || preg_match('/^' . self::SLUG . '$/', $e['slug']) !== 1 || $e['provider'] < 1) {
            return null;
        }
        return ['adresse' => $e['adresse'], 'slug' => $e['slug'], 'provider' => $e['provider'], 'client_id' => $e['client_id'],
            'am' => is_int($e['am'] ?? null) ? $e['am'] : 0];
    }

    /** Die zuletzt geholten Gruppen von Authentik (Vorschläge für Zuordnungen und Pflichtgruppen). @return list<string> */
    public static function gruppen(): array
    {
        $liste = json_decode((string) Settings::get(self::GRUPPEN, '[]'), true);
        return is_array($liste) ? array_values(array_filter($liste, static fn (mixed $g): bool => is_string($g) && $g !== '')) : [];
    }

    /**
     * Für die Einstellungsseite – ohne Netz, ohne Token: adresse, vorschlag
     * (aus dem Aussteller), token, einrichtung (mit „passt“: die Verbindung
     * hier ist noch die der Einrichtung), gruppen, gruppen_am, slug-Vorgabe.
     */
    public static function zustand(): array
    {
        $e = self::einrichtung();
        $vorschlag = '';
        if (self::adresse() === '' && Einstellungen::aussteller() !== '') {
            $vorschlag = (string) (self::adresseNormal(Einstellungen::aussteller()) ?? '');
        }
        $am = (string) Settings::get(self::GRUPPEN_AM, '');
        return [
            'adresse'     => self::adresse(),
            'vorschlag'   => $vorschlag,
            'token'       => self::tokenZustand(),
            'einrichtung' => $e === null ? null : $e + [
                'passt'      => hash_equals($e['client_id'], Einstellungen::clientId())
                    && hash_equals(self::aussteller($e['adresse'], $e['slug']), Einstellungen::aussteller()),
                'gleiche_adresse' => $e['adresse'] === self::adresse(),
            ],
            'gruppen'     => self::gruppen(),
            'gruppen_am'  => ctype_digit($am) ? (int) $am : null,
            'slug'        => self::VORGABE_SLUG,
            'anwendung'   => self::VORGABE_ANWENDUNG,
        ];
    }

    /** Der Aussteller, den Authentik für diese Anwendung nennt (Issuer je Provider): <adresse>/application/o/<slug>/ */
    public static function aussteller(string $adresse, string $slug): string
    {
        return $adresse . '/application/o/' . $slug . '/';
    }

    /**
     * https://host[:port] einer Adresse von Authentik – ohne Pfad, Query,
     * Benutzer und Kennwort (Authentik liegt an der Wurzel); null, wenn sie
     * nicht taugt (dieselben Regeln wie der Aussteller: nur https, http nur
     * mit sso.lokal_http auf Loopback).
     */
    public static function adresseNormal(string $url): ?string
    {
        $url = trim($url);
        if ($url !== '' && !str_contains($url, '://')) {
            $url = 'https://' . $url;
        }
        // Das Schema ohne Groß/Klein (HTTPS://… wie https://…).
        $url = (string) preg_replace_callback('#^[A-Za-z][A-Za-z0-9+.-]*(?=://)#', static fn (array $m): string => strtolower($m[0]), $url);
        if (strlen($url) > 255 || Einstellungen::herkunft($url) === null) {
            return null;
        }
        $p = parse_url($url);
        if (isset($p['query'])) {
            return null;
        }
        $schema = strtolower((string) $p['scheme']);
        $port = isset($p['port']) && (int) $p['port'] !== ($schema === 'https' ? 443 : 80) ? ':' . (int) $p['port'] : '';
        return $schema . '://' . strtolower((string) $p['host']) . $port;
    }

    // ------------------------------------------------------------ Speichern (ohne Netz)

    /**
     * Adresse von Authentik und API-Token. Token: '' = unverändert, '-' =
     * entfernen. Eine andere Adresse ohne neues Token entfernt das bisherige
     * (es gälte ohnehin nicht mehr – Settings::BINDUNG).
     *
     * @return array{ok:bool,message:string,warnung?:bool}
     */
    public static function zugangSpeichern(string $adresse, #[\SensitiveParameter] string $token): array
    {
        $token = trim($token);
        $normal = trim($adresse) === '' ? '' : self::adresseNormal($adresse);
        if ($normal === null) {
            return ['ok' => false, 'message' => 'Die Adresse von Authentik taugt nicht – https://auth.example.com (ohne Pfad, ohne Benutzer und Kennwort).'];
        }
        $neuesToken = $token !== '' && $token !== '-';
        if ($neuesToken) {
            if (preg_match('/^[\x21-\x7e]{16,512}$/', $token) !== 1) {
                return ['ok' => false, 'message' => 'Das API-Token besteht aus 16 bis 512 sichtbaren Zeichen ohne Leerzeichen – so einfügen, wie Authentik es anzeigt.'];
            }
            if ($normal === '') {
                return ['ok' => false, 'message' => 'Ein API-Token gilt nur zusammen mit der Adresse von Authentik – bitte die Adresse eintragen.'];
            }
            $schluessel = Crypto::schluesselFehler();
            if ($schluessel !== null) {
                return ['ok' => false, 'message' => $schluessel];
            }
        }
        $hatte = Settings::geheimnisHinterlegt(Settings::GEHEIM_AUTHENTIK_TOKEN);
        $neueAdresse = $normal !== self::adresse();
        $meldungen = ['Zugang zu Authentik gespeichert.'];
        $warnung = false;
        $stand = 'unverändert';
        $normal === '' ? Settings::forget(self::ADRESSE) : Settings::put(self::ADRESSE, $normal);
        if ($neuesToken) {
            // Nach der Adresse: das Token gilt für die Adresse, unter der es jetzt eingetragen wird.
            Settings::geheimnisSetzen(Settings::GEHEIM_AUTHENTIK_TOKEN, $token);
            $stand = 'gesetzt';
        } elseif ($hatte && ($token === '-' || $neueAdresse)) {
            Settings::forget(Settings::GEHEIM_AUTHENTIK_TOKEN);
            $stand = 'entfernt';
            if ($token !== '-') {
                $warnung = true;
                $meldungen[] = 'Für die neue Adresse bitte das API-Token neu eingeben – das bisherige ist entfernt.';
            }
        }
        if ($neueAdresse) {
            Settings::forget(self::GRUPPEN);
            Settings::forget(self::GRUPPEN_AM);
            $e = self::einrichtung();
            if ($e !== null && $e['adresse'] !== $normal) {
                $warnung = true;
                $meldungen[] = 'Die Einrichtung in Authentik gehört zu ' . $e['adresse'] . ' – „Prüfen“ und „Trennen“ ändern dort nichts, solange die Adresse eine andere ist.';
            }
        }
        Audit::log('einstellungen.sso', 'settings', '', ['authentik' => ['adresse' => $normal, 'token' => $stand]]);
        return ['ok' => true, 'message' => implode(' ', $meldungen), 'warnung' => $warnung];
    }

    // ------------------------------------------------------------ Einrichten, Prüfen, Trennen (mit Netz)

    /**
     * „In Authentik einrichten“: Provider und Anwendung anlegen, Aussteller,
     * Client-ID und Secret hier eintragen. Danach „Verbindung prüfen“ bzw.
     * „Einschalten“ wie nach einer Einrichtung von Hand.
     *
     * $kommandozeile wie Einstellungen::verbindungSpeichern (ohne Prüfung der
     * Rechte an den Zuordnungen). Wartet auf Authentik – der Controller ruft
     * es ohne Sitzungssperre.
     *
     * @return array{ok:bool,message:string,warnung?:bool}
     */
    public static function einrichten(string $slug, string $anwendung, bool $kommandozeile = false): array
    {
        $slug = trim($slug) === '' ? self::VORGABE_SLUG : trim($slug);
        $anwendung = trim($anwendung) === '' ? self::VORGABE_ANWENDUNG : trim($anwendung);
        if (preg_match('/^' . self::SLUG . '$/', $slug) !== 1 || in_array($slug, self::RESERVIERT, true)) {
            return ['ok' => false, 'message' => 'Der Slug hat 2 bis 50 Zeichen aus a–z, 0–9 und „-“, beginnt mit einem Buchstaben oder einer Ziffer und ist keiner aus ' . implode(', ', self::RESERVIERT) . '.'];
        }
        if (preg_match('//u', $anwendung) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $anwendung) === 1 || mb_strlen($anwendung) > 60) {
            return ['ok' => false, 'message' => 'Der Name der Anwendung hat 1 bis 60 Zeichen, ohne Steuerzeichen.'];
        }
        $vorher = self::vorbedingungen($kommandozeile);
        if (isset($vorher['message'])) {
            return ['ok' => false, 'message' => $vorher['message']];
        }
        // Das Token vom Anfang (gebunden an diese Adresse) gilt für alle Anfragen dieses Laufs – auch fürs
        // Aufräumen, wenn inzwischen jemand Adresse und Token geändert hat: Es geht nie an eine andere Adresse.
        return self::gesperrt(static fn (): array => self::mitZugang($vorher['adresse'], $vorher['token'], static function () use ($slug, $anwendung, $kommandozeile, $vorher): array {
            $adresse = $vorher['adresse'];
            $rueckruf = Einstellungen::rueckrufAdresse();
            $abmelden = Einstellungen::abmeldeRueckkehr();
            $providerName = 'Provider for ' . $anwendung;
            try {
                if (self::anwendung($adresse, $slug) !== null) {
                    return ['ok' => false, 'message' => 'In Authentik gibt es schon eine Anwendung „' . $slug . '“ – dort löschen (Authentik lässt dabei ihren Provider stehen, auch den löschen) oder einen anderen Slug und Namen wählen. Hier ist nichts geändert.'];
                }
                foreach (self::alle($adresse, 'providers/oauth2/', ['name' => $providerName]) as $vorhanden) {
                    if (($vorhanden['name'] ?? null) === $providerName) {
                        return ['ok' => false, 'message' => 'In Authentik gibt es schon einen Provider „' . $providerName . '“ (von einer früheren Einrichtung?) – dort löschen oder einen anderen Namen der Anwendung wählen. Hier ist nichts geändert.'];
                    }
                }
                $flow = self::flow($adresse, 'authorization', 'default-provider-authorization-implicit-consent');
                $ende = self::flow($adresse, 'invalidation', 'default-provider-invalidation-flow');
                if ($flow === null || $ende === null) {
                    return ['ok' => false, 'message' => 'In Authentik fehlt ein ' . ($flow === null ? 'Autorisierungs-Flow (authorization)' : 'Invalidierungs-Flow (invalidation)') . ' – die Standard-Flows von Authentik wiederherstellen. Hier ist nichts geändert.'];
                }
                $scopes = self::scopes($adresse);
                if (count($scopes) !== count(self::SCOPES)) {
                    return ['ok' => false, 'message' => 'In Authentik fehlen die Scope-Zuordnungen für openid, email und profile (die mitgelieferten Property Mappings). Hier ist nichts geändert.'];
                }
                $schluessel = self::signaturSchluessel($adresse);
                if ($schluessel === null) {
                    return ['ok' => false, 'message' => 'In Authentik gibt es kein Zertifikat mit privatem Schlüssel zum Signieren (System → Certificates) – ohne signiert Authentik mit HS256, das nimmt PowerManagement nicht an. Hier ist nichts geändert.'];
                }
                $uris = [['matching_mode' => 'strict', 'url' => $rueckruf, 'redirect_uri_type' => 'authorization']];
                if ($abmelden !== '') {
                    $uris[] = ['matching_mode' => 'strict', 'url' => $abmelden, 'redirect_uri_type' => 'logout'];
                }
            } catch (AuthentikFehler $e) {
                return ['ok' => false, 'message' => $e->getMessage() . ' Hier ist nichts geändert.'];
            }
            try {
                $provider = self::anfrage($adresse, 'POST', 'providers/oauth2/', [
                    'name'                       => $providerName,
                    'authorization_flow'         => $flow,
                    'invalidation_flow'          => $ende,
                    'client_type'                => 'confidential',
                    'grant_types'                => self::GRANT_TYPES,
                    'redirect_uris'              => $uris,
                    'property_mappings'          => $scopes,
                    'signing_key'                => $schluessel,
                    'sub_mode'                   => 'hashed_user_id',
                    'issuer_mode'                => 'per_provider',
                    'include_claims_in_id_token' => true,
                    'access_code_validity'       => 'minutes=1',
                ]);
            } catch (AuthentikFehler $e) {
                // Ohne Antwort (Zeit, Verbindung) oder mit 5xx kann der Provider trotzdem entstanden sein.
                $unklar = $e->status === 0 || $e->status >= 500;
                return ['ok' => false, 'message' => $e->getMessage() . ' Hier ist nichts geändert.'
                    . ($unklar ? ' Ob Authentik den Provider „' . $providerName . '“ trotzdem angelegt hat, dort nachsehen und ihn gegebenenfalls löschen.' : '')];
            }
            $pk = $provider['pk'] ?? null;
            $clientId = is_string($provider['client_id'] ?? null) ? $provider['client_id'] : '';
            $secret = is_string($provider['client_secret'] ?? null) ? $provider['client_secret'] : '';
            if (!is_int($pk) || $pk < 1) {
                return ['ok' => false, 'message' => 'Authentik hat den Provider angelegt, aber ohne Nummer geantwortet – in Authentik „' . $providerName . '“ prüfen und von Hand löschen.'];
            }
            // Wieder löschen, was dieser Lauf angelegt hat, und sagen, was daraus wurde. Hier ist dann nichts geändert.
            $aufraeumen = static function (string $grund) use ($adresse, $pk, $slug, $clientId): array {
                try {
                    $l = self::loeschen($adresse, $slug, $pk, $clientId);
                    $ausgang = in_array('provider', $l['geloescht'], true) ? 'In Authentik wieder gelöscht.' : 'In Authentik nichts gelöscht.';
                    $ausgang .= $l['notizen'] === [] ? '' : ' ' . implode(' ', $l['notizen']);
                } catch (AuthentikFehler $e) {
                    $ausgang = 'Wieder löschen ging nicht (' . $e->getMessage() . ') – in Authentik Anwendung „' . $slug . '“ und Provider ' . $pk . ' von Hand löschen.';
                }
                return ['ok' => false, 'message' => $grund . ' Hier ist nichts geändert. ' . $ausgang];
            };
            if (preg_match('/^[\x21-\x7e]{1,255}$/', $clientId) !== 1 || preg_match('/^[\x21-\x7e]{16,512}$/', $secret) !== 1) {
                return $aufraeumen('Authentik hat Client-ID oder Secret nicht mitgeschickt (darf das Token Provider lesen?).');
            }
            try {
                // Ältere Authentik kennen den Typ einer Rücksprung-Adresse nicht – dann wäre /login eine weitere
                // Rückruf-Adresse für Codes. Nur die eine Rückruf-Adresse lassen.
                $logout = false;
                foreach ((array) ($provider['redirect_uris'] ?? []) as $u) {
                    if (is_array($u) && ($u['redirect_uri_type'] ?? null) === 'logout' && ($u['url'] ?? null) === $abmelden) {
                        $logout = true;
                    }
                }
                if (!$logout && count($uris) > 1) {
                    self::anfrage($adresse, 'PATCH', 'providers/oauth2/' . $pk . '/', ['redirect_uris' => [$uris[0]]]);
                }
                self::anfrage($adresse, 'POST', 'core/applications/', [
                    'name' => $anwendung, 'slug' => $slug, 'provider' => $pk, 'meta_launch_url' => self::appUrl() . '/login/sso',
                    'meta_publisher' => self::HERAUSGEBER, 'meta_description' => self::BESCHREIBUNG, 'policy_engine_mode' => 'any',
                ]);
            } catch (AuthentikFehler $e) {
                return $aufraeumen($e->getMessage());
            }
            $gruppen = null;
            try {
                $gruppen = self::gruppenHolen($adresse);
            } catch (AuthentikFehler) {
                // nur Vorschläge – ohne Recht auf Gruppen geht es trotzdem
            }

            // Lange gewartet: Hat inzwischen ein Update begonnen oder jemand die Verbindung geändert, nichts eintragen.
            Settings::vergessen();
            if (UpdateService::wartungAktiv()) {
                return $aufraeumen('Gerade läuft ein Update – bitte in etwa einer Minute noch einmal.') + ['wartung' => true];
            }
            if (self::einrichtung() !== null || Einstellungen::aussteller() !== $vorher['aussteller'] || Einstellungen::clientId() !== $vorher['client_id']
                || self::adresse() !== $adresse || !hash_equals(self::token(), $vorher['token'])) {
                return $aufraeumen('Während des Einrichtens hat sich die Verbindung hier geändert – Seite neu laden und noch einmal.');
            }
            $r = Einstellungen::verbindungSpeichern(self::aussteller($adresse, $slug), $clientId, $secret, Einstellungen::name(), $kommandozeile);
            if (!$r['ok']) {
                return $aufraeumen($r['message']);
            }
            // Was verbindungSpeichern sonst noch zu sagen hat (SSO war an und ist jetzt aus, Verknüpfungen eines anderen Ausstellers).
            $zusatz = trim(str_replace(['Verbindung gespeichert.', 'Bitte noch das Client-Secret eintragen.', 'Für eine neue Verbindung bitte das Secret neu eingeben.'], '', $r['message']));
            Settings::put(self::EINRICHTUNG, (string) json_encode(['adresse' => $adresse, 'slug' => $slug, 'provider' => $pk,
                'client_id' => $clientId, 'am' => Einstellungen::jetzt()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            if ($logout) {
                Settings::put(Einstellungen::RUECKKEHR, '1');
            }
            if ($gruppen !== null) {
                self::gruppenMerken($gruppen);
            }
            Audit::log('einstellungen.sso', 'settings', '', ['authentik' => ['eingerichtet' => $slug, 'provider' => $pk, 'abmelden' => $logout]]);
            return ['ok' => true, 'warnung' => $zusatz !== '', 'message' => 'In Authentik eingerichtet: Anwendung „' . $anwendung . '“ (' . $slug . ') mit Provider ' . $pk
                . ($logout ? ' und Rücksprung nach dem Abmelden' : '') . '. Aussteller, Client-ID und Secret sind eingetragen.'
                . ' Wer sich anmelden darf, regeln die Bindungen der Anwendung in Authentik (ohne Bindung: alle) oder hier die Pflichtgruppen.'
                . ($zusatz === '' ? '' : ' ' . $zusatz)];
        }));
    }

    /**
     * Für „Verbindung prüfen“ (Anbieter::pruefen, vor den Prüfungen des
     * Anmeldedienstes): Hat „In Authentik einrichten“ den Provider angelegt
     * und ist ein Token für dieselbe Adresse da, wird dort ein fehlender
     * Grant-Typ ergänzt und die Gruppen werden geholt. Probleme mit der API
     * sind nur Hinweise (das Token darf fehlen) – außer der Grant-Typ fehlt
     * und lässt sich nicht ergänzen: Dann scheitert jede Anmeldung.
     *
     * @return list<array{ok:bool,text:string}>
     */
    public static function nachpruefen(): array
    {
        $e = self::einrichtung();
        if ($e === null) {
            return [];
        }
        if (UpdateService::wartungAktiv()) {
            return [['ok' => true, 'text' => 'Hinweis: Während eines Updates sind Grant-Typ und Gruppen in Authentik nicht geprüft.']];
        }
        if (self::adresse() !== $e['adresse']) {
            return [['ok' => true, 'text' => 'Hinweis: Die Einrichtung in Authentik gehört zu ' . $e['adresse'] . ', eingetragen ist eine andere Adresse – dort nichts geprüft.']];
        }
        // Von Hand auf einen anderen Provider umgestellt: dessen Grant-Typen gehen diese Einrichtung nichts an.
        if (!hash_equals($e['client_id'], Einstellungen::clientId()) || self::aussteller($e['adresse'], $e['slug']) !== Einstellungen::aussteller()) {
            return [['ok' => true, 'text' => 'Hinweis: Die Verbindung ist seit der Einrichtung in Authentik von Hand geändert – dort nichts geprüft oder geändert.']];
        }
        $token = self::token();
        if ($token === '') {
            return [['ok' => true, 'text' => 'Hinweis: Ohne API-Token für Authentik sind Grant-Typ und Gruppen am Provider ' . $e['provider'] . ' nicht geprüft.']];
        }
        return self::mitZugang($e['adresse'], $token, static function () use ($e): array {
            $befunde = [];
            try {
                $provider = self::eigenerProvider($e['adresse'], $e['provider'], $e['client_id']);
                $hat = $provider['grant_types'] ?? null;
                if (is_array($hat)) {
                    $fehlt = array_values(array_diff(self::GRANT_TYPES, $hat));
                    if ($fehlt === []) {
                        $befunde[] = ['ok' => true, 'text' => 'Provider ' . $e['provider'] . ' in Authentik: Grant-Typ Authorization Code ist gesetzt.'];
                    } elseif (UpdateService::wartungAktiv()) {
                        // Hat inzwischen ein Update begonnen: nichts mehr ändern (das Audit nähme ein Zurückrollen mit).
                        $befunde[] = ['ok' => true, 'text' => 'Hinweis: Am Provider ' . $e['provider'] . ' in Authentik fehlt der Grant-Typ Authorization Code – während eines Updates nicht ergänzt, danach noch einmal prüfen.'];
                    } else {
                        try {
                            self::anfrage($e['adresse'], 'PATCH', 'providers/oauth2/' . $e['provider'] . '/',
                                ['grant_types' => array_values(array_merge(array_filter($hat, 'is_string'), $fehlt))]);
                            Audit::log('einstellungen.sso', 'settings', '', ['authentik' => ['grant_types_ergaenzt' => $fehlt, 'provider' => $e['provider']]]);
                            $befunde[] = ['ok' => true, 'text' => 'Provider ' . $e['provider'] . ' in Authentik: Grant-Typ Authorization Code ergänzt (fehlte – ohne ihn scheitert jede Anmeldung ab Authentik 2026.5).'];
                        } catch (AuthentikFehler $f) {
                            $befunde[] = ['ok' => false, 'text' => 'Am Provider ' . $e['provider'] . ' in Authentik fehlt der Grant-Typ Authorization Code, und ergänzen ging nicht (' . $f->getMessage() . ') – in Authentik den Provider bearbeiten, Grant Types → Authorization Code anhaken.'];
                        }
                    }
                }
            } catch (FremderProvider $f) {
                $befunde[] = ['ok' => true, 'text' => 'Hinweis: ' . $f->getMessage() . ' – dort nichts geprüft oder geändert.'];
            } catch (AuthentikFehler $f) {
                $befunde[] = ['ok' => true, 'text' => 'Hinweis: Authentik-API: ' . $f->getMessage()];
            }
            try {
                $gruppen = self::gruppenHolen($e['adresse']);
                if (!UpdateService::wartungAktiv()) {
                    self::gruppenMerken($gruppen);
                    $befunde[] = ['ok' => true, 'text' => count($gruppen) . ' Gruppe(n) aus Authentik als Vorschläge geholt.'];
                }
            } catch (AuthentikFehler $f) {
                $befunde[] = ['ok' => true, 'text' => 'Hinweis: Gruppen aus Authentik nicht geholt (' . $f->getMessage() . ').'];
            }
            return $befunde;
        });
    }

    /**
     * „Trennen“: Die Anmeldung über SSO aus, in Authentik Provider und
     * Anwendung dieser Einrichtung löschen (nur mit Token für dieselbe
     * Adresse, nur Eigenes), hier Client-ID, Secret und die Einrichtung
     * entfernen. Verknüpfte Konten und Zuordnungen bleiben – eine neue
     * Einrichtung mit demselben Slug hat denselben Aussteller.
     *
     * @return array{ok:bool,message:string,warnung?:bool,wartung?:bool}
     */
    public static function trennen(): array
    {
        $e = self::einrichtung();
        if ($e === null) {
            return ['ok' => false, 'message' => 'Es gibt keine Einrichtung in Authentik, die sich trennen ließe – eine von Hand eingetragene Verbindung unter „Verbindung“ ändern.'];
        }
        return self::gesperrt(static function () use ($e): array {
            $notizen = [];
            $geloescht = [];
            $token = self::token();
            if (self::adresse() !== $e['adresse'] || $token === '') {
                $notizen[] = 'In Authentik nichts gelöscht (' . (self::adresse() !== $e['adresse'] ? 'eingetragen ist eine andere Adresse' : 'kein API-Token')
                    . ') – dort von Hand die Anwendung „' . $e['slug'] . '“ und ihren Provider löschen.';
            } else {
                try {
                    $l = self::mitZugang($e['adresse'], $token, static fn (): array => self::loeschen($e['adresse'], $e['slug'], $e['provider'], $e['client_id']));
                    $notizen = $l['notizen'];
                    $geloescht = $l['geloescht'];
                } catch (AuthentikFehler $f) {
                    return ['ok' => false, 'message' => 'Nicht getrennt: ' . $f->getMessage() . ' Hier ist nichts geändert. Ohne Authentik zu fragen, trennt es nach dem Entfernen des API-Tokens („-“).'];
                }
            }
            $dort = match (true) {
                $geloescht === ['anwendung', 'provider'] => 'Anwendung und Provider in Authentik gelöscht',
                $geloescht === ['provider']              => 'den Provider in Authentik gelöscht',
                $geloescht === ['anwendung']             => 'die Anwendung in Authentik gelöscht',
                default                                  => '',
            };
            Settings::vergessen();
            if (UpdateService::wartungAktiv()) {
                return ['ok' => false, 'wartung' => true, 'message' => ($dort !== '' ? ucfirst($dort) . ', aber hier' : 'Hier') . ' wegen eines laufenden Updates noch nicht getrennt – bitte in etwa einer Minute noch einmal.'];
            }
            $jetzt = self::einrichtung();
            if ($jetzt === null || $jetzt['provider'] !== $e['provider'] || $jetzt['adresse'] !== $e['adresse']) {
                return ['ok' => false, 'message' => 'Inzwischen hat jemand anderes getrennt oder neu eingerichtet – Seite neu laden.'];
            }
            Einstellungen::ausschalten();
            // Ohne Verbindung gilt auch die Bestätigung für ihren Anmeldedienst nicht mehr.
            $nameAus = Einstellungen::nameVerknuepfenAus();
            foreach ([Einstellungen::CLIENT_ID, Settings::GEHEIM_SSO_SECRET, Einstellungen::SECRET_FUER, Einstellungen::DISCOVERY, Einstellungen::DISCOVERY_AM,
                Einstellungen::DISCOVERY_NEU_AM, Einstellungen::JWKS, Einstellungen::JWKS_AM, Einstellungen::JWKS_NEU_AM, Einstellungen::GEPRUEFT_AM,
                Einstellungen::BEFUND, self::EINRICHTUNG] as $k) {
                Settings::forget($k);
            }
            Audit::log('einstellungen.sso', 'settings', '', ['authentik' => ['getrennt' => $e['slug'], 'provider' => $e['provider'], 'dort_geloescht' => $geloescht]]
                + ($nameAus ? ['schalter' => ['verknuepfen_name' => false]] : []));
            return ['ok' => true, 'warnung' => $notizen !== [] || $nameAus, 'message' => 'Getrennt: Die Anmeldung über ' . Einstellungen::name() . ' ist aus, Client-ID und Secret sind entfernt'
                . ($dort !== '' ? ', ' . $dort : '') . '. Verknüpfte Konten und Gruppen-Zuordnungen bleiben.'
                . ($nameAus ? ' ' . Einstellungen::T_NAME_AUS : '')
                . ($notizen === [] ? '' : ' ' . implode(' ', $notizen))];
        });
    }

    // ------------------------------------------------------------ intern: Bausteine

    /**
     * Vor dem Einrichten, ohne Netz: app.url, Adresse, Token, keine
     * Einrichtung, die Rechte für eine neue Verbindung. Gibt die Ausgangslage
     * zurück (zum Vergleich nach dem Warten) oder ['message' => …].
     *
     * @return array{adresse:string,token:string,aussteller:string,client_id:string}|array{message:string}
     */
    private static function vorbedingungen(bool $kommandozeile): array
    {
        $fehler = Einstellungen::appUrlFehler();
        if ($fehler !== null) {
            return ['message' => $fehler];
        }
        if (self::einrichtung() !== null) {
            return ['message' => 'Schon in Authentik eingerichtet – für eine neue Einrichtung erst „Trennen“.'];
        }
        $adresse = self::adresse();
        if ($adresse === '') {
            return ['message' => 'Erst die Adresse von Authentik und ein API-Token eintragen.'];
        }
        $token = self::token();
        if ($token === '') {
            return ['message' => match (self::tokenZustand()) {
                'andere_adresse' => 'Das API-Token gilt für eine andere Adresse – bitte neu eingeben.',
                'unlesbar'       => 'Das API-Token lässt sich nicht entschlüsseln (app.key geändert?) – bitte neu eingeben.',
                default          => 'Erst ein API-Token von Authentik eintragen (Directory → Tokens and App passwords, Zweck API).',
            }];
        }
        if (!$kommandozeile) {
            $fehler = Einstellungen::verbindungRechtFehler();
            if ($fehler !== null) {
                return ['message' => $fehler];
            }
        }
        if (Crypto::schluesselFehler() !== null) {
            return ['message' => (string) Crypto::schluesselFehler()];
        }
        return ['adresse' => $adresse, 'token' => $token, 'aussteller' => Einstellungen::aussteller(), 'client_id' => Einstellungen::clientId()];
    }

    /**
     * Die Anwendung mit diesem Slug oder null (404).
     */
    private static function anwendung(string $adresse, string $slug): ?array
    {
        try {
            return self::anfrage($adresse, 'GET', 'core/applications/' . $slug . '/');
        } catch (AuthentikFehler $e) {
            if ($e->status === 404) {
                return null;
            }
            throw $e;
        }
    }

    /** pk des Flows mit dieser designation – der bevorzugte Slug, sonst der erste. */
    private static function flow(string $adresse, string $designation, string $bevorzugt): ?string
    {
        $flows = self::alle($adresse, 'flows/instances/', ['designation' => $designation]);
        $f = null;
        foreach ($flows as $x) {
            if (($x['slug'] ?? null) === $bevorzugt) {
                $f = $x;
                break;
            }
        }
        $f ??= $flows[0] ?? null;
        return is_array($f) && is_string($f['pk'] ?? null) && $f['pk'] !== '' ? $f['pk'] : null;
    }

    /** @return list<string> pk der Scope-Zuordnungen openid, email, profile (in dieser Reihenfolge, nur die gefundenen) */
    private static function scopes(string $adresse): array
    {
        $gefunden = [];
        foreach (self::alle($adresse, 'propertymappings/provider/scope/') as $m) {
            if (is_string($m['managed'] ?? null) && in_array($m['managed'], self::SCOPES, true) && is_string($m['pk'] ?? null)) {
                $gefunden[$m['managed']] = $m['pk'];
            }
        }
        return array_values(array_filter(array_map(static fn (string $s): ?string => $gefunden[$s] ?? null, self::SCOPES)));
    }

    /** pk eines Zertifikats mit privatem Schlüssel – bevorzugt „authentik Self-signed Certificate“. */
    private static function signaturSchluessel(string $adresse): ?string
    {
        $liste = self::alle($adresse, 'crypto/certificatekeypairs/', ['has_key' => 'true']);
        $k = null;
        foreach ($liste as $x) {
            if (($x['name'] ?? null) === 'authentik Self-signed Certificate') {
                $k = $x;
                break;
            }
        }
        $k ??= $liste[0] ?? null;
        return is_array($k) && is_string($k['pk'] ?? null) && $k['pk'] !== '' ? $k['pk'] : null;
    }

    /** @return list<string> Gruppennamen, sortiert, höchstens MAX_GRUPPEN, je höchstens 150 Zeichen ohne Steuerzeichen */
    private static function gruppenHolen(string $adresse): array
    {
        $namen = [];
        // Kleine Seiten: Authentik nennt je Gruppe auch ohne include_users die Nummern aller Mitglieder.
        foreach (self::alle($adresse, 'core/groups/', ['include_users' => 'false'], 20, intdiv(self::MAX_GRUPPEN, 20) + 1) as $g) {
            $n = is_string($g['name'] ?? null) ? trim($g['name']) : '';
            if ($n !== '' && preg_match('//u', $n) === 1 && preg_match('/[\x00-\x1F\x7F]/', $n) !== 1 && mb_strlen($n) <= 150) {
                $namen[$n] = true;
            }
        }
        $liste = array_keys($namen);
        usort($liste, static fn (string $a, string $b): int => strcasecmp($a, $b));
        return array_slice(array_map('strval', $liste), 0, self::MAX_GRUPPEN);
    }

    /** @param list<string> $gruppen */
    private static function gruppenMerken(array $gruppen): void
    {
        Settings::put(self::GRUPPEN, (string) json_encode($gruppen, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        Settings::put(self::GRUPPEN_AM, (string) Einstellungen::jetzt());
    }

    /**
     * Der Provider dieser Einrichtung: providers/oauth2/<pk>/ mit der hier
     * gemerkten Client-ID. FremderProvider, wenn es ihn nicht (mehr) gibt
     * (404) oder er eine andere Client-ID hat. Die Antwort kann das Secret
     * tragen – nie loggen, zeigen oder speichern.
     */
    private static function eigenerProvider(string $adresse, int $pk, string $clientId): array
    {
        try {
            $p = self::anfrage($adresse, 'GET', 'providers/oauth2/' . $pk . '/');
        } catch (AuthentikFehler $e) {
            if ($e->status === 404) {
                throw new FremderProvider('Den Provider ' . $pk . ' dieser Einrichtung gibt es in Authentik nicht mehr', 404);
            }
            throw $e;
        }
        if ($clientId === '' || !is_string($p['client_id'] ?? null) || !hash_equals($clientId, $p['client_id'])) {
            throw new FremderProvider('Der Provider ' . $pk . ' in Authentik gehört nicht zu dieser Einrichtung (andere Client-ID)', 0);
        }
        return $p;
    }

    /**
     * Anwendung und Provider dieser Einrichtung löschen, nichts anderes: den
     * Provider nur mit der gemerkten Client-ID; die Anwendung nur, wenn sie an
     * diesem Provider hängt oder – ohne Provider – Herausgeber und
     * Beschreibung dieser Einrichtung trägt, und nie, wenn Backchannel-
     * Provider an ihr hängen (die löschte Authentik mit). Gibt zurück, was
     * gelöscht wurde (anwendung, provider) und Hinweise, was blieb.
     *
     * @return array{geloescht:list<string>, notizen:list<string>}
     */
    private static function loeschen(string $adresse, string $slug, int $pk, string $clientId): array
    {
        $eigen = false;
        $weg = '';
        try {
            self::eigenerProvider($adresse, $pk, $clientId);
            $eigen = true;
        } catch (FremderProvider $e) {
            if ($e->status !== 404) {
                // Andere Client-ID: dieselbe Nummer gehört dort jemand anderem – weder Provider noch Anwendung anfassen.
                return ['geloescht' => [], 'notizen' => ['In Authentik nichts gelöscht: ' . $e->getMessage() . ' – Anwendung „' . $slug . '“ und ihren Provider dort von Hand prüfen.']];
            }
            $weg = $e->getMessage();
        }
        $notizen = [];
        $pfade = [];
        $app = self::anwendung($adresse, $slug);
        if ($app !== null) {
            $lose = array_key_exists('provider', $app) && $app['provider'] === null;
            $hierAngelegt = $lose && ($app['meta_publisher'] ?? null) === self::HERAUSGEBER && ($app['meta_description'] ?? null) === self::BESCHREIBUNG;
            $backchannel = is_array($app['backchannel_providers'] ?? null) && $app['backchannel_providers'] !== [];
            if (($eigen && ($app['provider'] ?? null) === $pk) || $hierAngelegt) {
                if ($backchannel) {
                    $notizen[] = 'Die Anwendung „' . $slug . '“ bleibt in Authentik: An ihr hängen Backchannel-Provider, die Authentik mit ihr löschen würde – erst umhängen, dann die Anwendung von Hand löschen.';
                } else {
                    $pfade['anwendung'] = 'core/applications/' . $slug . '/';
                }
            } elseif ($eigen || $weg === '') {
                $notizen[] = 'Die Anwendung „' . $slug . '“ in Authentik bleibt: Sie ' . ($lose ? 'hat keinen Provider und trägt nicht Herausgeber und Beschreibung dieser Einrichtung (von Hand angelegt?)'
                    : 'hängt an einem anderen Provider') . ' – gehört sie doch dazu, dort von Hand löschen.';
            } else {
                $notizen[] = 'In Authentik nichts gelöscht: ' . $weg . ', und die Anwendung „' . $slug . '“ dort '
                    . ($lose ? 'trägt nicht Herausgeber und Beschreibung dieser Einrichtung (von Hand angelegt?)' : 'hängt an einem anderen Provider')
                    . ' – gehört sie doch dazu, dort von Hand löschen.';
            }
        }
        if ($eigen) {
            $pfade['provider'] = 'providers/oauth2/' . $pk . '/';
        }
        $geloescht = [];
        foreach ($pfade as $was => $pfad) {
            try {
                self::anfrage($adresse, 'DELETE', $pfad);
                $geloescht[] = $was;
            } catch (AuthentikFehler $e) {
                if ($e->status !== 404) {
                    throw $e;
                }
            }
        }
        return ['geloescht' => $geloescht, 'notizen' => $notizen];
    }

    /**
     * Je Instanz nur ein Einrichten bzw. Trennen zur Zeit – ohne Warten (die
     * Anfrage läuft ohne Sitzungssperre; ein Doppelklick legte sonst zwei
     * Provider an).
     *
     * @param callable():array $arbeit
     */
    private static function gesperrt(callable $arbeit): array
    {
        $datenbank = [];
        foreach (['driver', 'path', 'host', 'port', 'database'] as $k) {
            $datenbank[$k] = Config::get('database.' . $k);
        }
        $pfad = dirname(__DIR__, 3) . '/storage/cache/sso-authentik-' . substr(hash('sha256', (string) json_encode($datenbank)), 0, 24) . '.sperre';
        if (!is_dir(dirname($pfad))) {
            @mkdir(dirname($pfad), 0775, true);
        }
        $griff = @fopen($pfad, 'c');
        if ($griff === false) {
            return ['ok' => false, 'message' => 'storage/cache ist nicht beschreibbar – nichts geändert.'];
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
            return ['ok' => false, 'message' => 'In Authentik wird gerade schon eingerichtet oder getrennt – nichts doppelt gemacht. Gleich die Seite neu laden.'];
        }
        try {
            return $arbeit();
        } finally {
            @unlink($pfad);
            flock($griff, LOCK_UN);
            fclose($griff);
        }
    }

    /**
     * $arbeit mit diesem Zugang ausführen: Jede Anfrage dabei geht nur an
     * $adresse und mit genau diesem Token (dem, das beim Start für diese
     * Adresse galt) – liest also nie ein inzwischen für eine andere Adresse
     * eingetragenes Token.
     *
     * @template T
     * @param callable():T $arbeit
     * @return T
     */
    private static function mitZugang(string $adresse, #[\SensitiveParameter] string $token, callable $arbeit): mixed
    {
        $vorher = self::$zugang;
        self::$zugang = [$adresse, $token];
        try {
            return $arbeit();
        } finally {
            self::$zugang = $vorher;
        }
    }

    /**
     * Alle Seiten einer Liste (results, pagination.next) – höchstens $seiten
     * zu je $groesse.
     *
     * @param array<string,string> $query
     * @return list<array>
     */
    private static function alle(string $adresse, string $pfad, array $query = [], int $groesse = 100, int $seiten = self::MAX_SEITEN): array
    {
        $alle = [];
        for ($seite = 1; $seite <= $seiten; $seite++) {
            $j = self::anfrage($adresse, 'GET', $pfad, null, $query + ['page' => (string) $seite, 'page_size' => (string) $groesse]);
            foreach ((array) ($j['results'] ?? []) as $x) {
                if (is_array($x)) {
                    $alle[] = $x;
                }
            }
            $weiter = $j['pagination']['next'] ?? null;
            if (!is_int($weiter) || $weiter <= $seite) {
                break;
            }
        }
        return $alle;
    }

    /**
     * Eine Anfrage an die API von Authentik – nur Pfade aus PFADE, mit dem
     * Token als Bearer, ohne Umleitung, höchstens MAX_ANTWORT, Antwort ein
     * JSON-Objekt (204 = leer).
     *
     * @param array<string,string> $query
     */
    private static function anfrage(string $adresse, string $methode, string $pfad, ?array $rumpf = null, array $query = []): array
    {
        if (!self::pfadErlaubt($methode, $pfad)) {
            throw new AuthentikFehler('PowerManagement ruft ' . $methode . ' ' . $pfad . ' bei Authentik nicht auf.', 0);
        }
        // Das Token nur an die Adresse, für die es gilt: im Lauf das vom Start (mitZugang), sonst das
        // eingetragene nur für die eingetragene Adresse.
        if (self::$zugang !== null) {
            [$fuer, $token] = self::$zugang;
            if ($fuer !== $adresse) {
                throw new AuthentikFehler('PowerManagement schickt das API-Token nur an ' . $fuer . '.', 0);
            }
        } else {
            $token = self::adresse() === $adresse ? self::token() : '';
        }
        if ($token === '') {
            throw new AuthentikFehler('Kein API-Token für diese Adresse von Authentik hinterlegt.', 0);
        }
        $url = $adresse . '/api/v3/' . $pfad . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        // Jede Anfrage bis ZEIT, alle zusammen nicht über die Frist der Web-Anfrage (Einrichten sind ein Dutzend).
        $frist = (int) floor(Anfragezeit::hoechstens((float) self::ZEIT));
        if ($frist < 1) {
            throw new AuthentikFehler('Die Anfrage dauert schon zu lange – nichts mehr an Authentik geschickt.', 0);
        }
        $kopf = self::KOPF + ['Authorization' => 'Bearer ' . $token];
        $optionen = ['zeit' => $frist, 'verbindung' => min(4, $frist), 'max' => self::MAX_ANTWORT] + Einstellungen::verbindung();
        if ($rumpf !== null) {
            $kopf['Content-Type'] = 'application/json';
            $optionen['rumpf'] = (string) json_encode($rumpf, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $optionen['kopf'] = $kopf;
        $start = hrtime(true);
        $a = Http::anfrage($methode, $url, $optionen);
        $status = (int) ($a['status'] ?? 0);
        Logger::info('authentik', ['schritt' => $methode . ' ' . (string) preg_replace('#^(providers/oauth2|core/applications)/[^/]+/$#', '$1/…/', $pfad), 'status' => $status,
            'ms' => (int) round((hrtime(true) - $start) / 1e6)]);
        if (!($a['ok'] ?? false)) {
            if ((int) ($a['nummer'] ?? 0) === Http::ZU_GROSS) {
                throw new AuthentikFehler('Die Antwort von Authentik ist zu groß (über ' . intdiv(self::MAX_ANTWORT, 1024) . ' KiB) – abgebrochen.', $status);
            }
            throw new AuthentikFehler('Authentik ist nicht erreichbar (' . self::kurz((string) ($a['fehler'] ?? '')) . ') – Adresse, DNS und ausgehendes HTTPS prüfen.', 0);
        }
        if ($status >= 300 && $status < 400) {
            throw new AuthentikFehler('Authentik leitet um – die Adresse genau so eintragen, wie Authentik erreichbar ist (https, ohne Pfad).', $status);
        }
        if ($status === 401 || $status === 403) {
            throw new AuthentikFehler('Authentik verweigert den Zugriff (HTTP ' . $status . ') – API-Token und seine Rechte prüfen.', $status);
        }
        $text = ltrim((string) ($a['rumpf'] ?? ''));
        $json = null;
        if ($text !== '' && ($text[0] === '{' || $text[0] === '[')) {
            try {
                $json = json_decode($text, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $json = null;
            }
        }
        if ($status >= 400) {
            throw new AuthentikFehler('Authentik lehnt ' . $methode . ' ' . (string) preg_replace('#\?.*$#', '', $pfad) . ' ab (HTTP ' . $status
                . self::fehlerText($json) . ').', $status);
        }
        if ($status === 204 || ($text === '' && $methode === 'DELETE')) {
            return [];
        }
        if ($status < 200 || !is_array($json) || array_is_list($json) && $json !== []) {
            throw new AuthentikFehler('Authentik antwortet nicht wie erwartet (HTTP ' . $status . ') – ist das die Adresse von Authentik?', $status);
        }
        return $json;
    }

    private static function pfadErlaubt(string $methode, string $pfad): bool
    {
        foreach (self::PFADE[$methode] ?? [] as $muster) {
            if ($muster[0] === '#' ? preg_match($muster, $pfad) === 1 : $muster === $pfad) {
                return true;
            }
        }
        return false;
    }

    /** Aus einer Fehlerantwort nur Feldnamen und eine gekürzte erste Meldung – nie der Rumpf. */
    private static function fehlerText(mixed $json): string
    {
        if (!is_array($json) || $json === []) {
            return '';
        }
        $felder = [];
        $erste = '';
        foreach ($json as $k => $v) {
            if (is_string($k) && preg_match('/^[a-z_]{1,40}$/', $k) === 1) {
                $felder[] = $k;
            }
            if ($erste === '') {
                $w = is_array($v) ? ($v[0] ?? null) : $v;
                if (is_array($w)) {
                    $w = reset($w);
                    $w = is_array($w) ? ($w[0] ?? null) : $w;
                }
                $erste = is_string($w) ? self::kurz($w) : '';
            }
        }
        $felder = array_slice($felder, 0, 5);
        return ($felder === [] ? '' : ', ' . implode(', ', $felder)) . ($erste === '' ? '' : ': ' . $erste);
    }

    private static function kurz(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);
        if (preg_match('//u', $text) !== 1) {
            $text = (string) preg_replace('/[^\x20-\x7e]+/', '?', $text);
        }
        return mb_substr(trim($text), 0, 120);
    }

    private static function appUrl(): string
    {
        return rtrim(trim((string) Config::get('app.url', '')), '/');
    }
}

