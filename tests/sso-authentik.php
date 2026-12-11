<?php
declare(strict_types=1);

/**
 * Anmeldung über SSO in Authentik einrichten (App\Auth\Sso\Authentik) – wie
 * Rentalmanagement und Servermanager: Adresse und API-Token, „In Authentik
 * einrichten“, „Verbindung prüfen“ mit Grant-Typ und Gruppen, „Trennen“.
 * Gegen die OIDC-Attrappe mit der API von Authentik (tests/hilfen/
 * oidc-attrappe.php), in einer eigenen Instanz.
 *
 * A. Zugang: Adresse (nur https://host[:port], http nur lokal), Token
 *    verschlüsselt und an die Adresse gebunden, neue Adresse ohne Token
 *    entfernt es, „-“ entfernt, nie im Audit, im Zustand nur „hinterlegt“.
 * B. Einrichten: Vorbedingungen ohne Netz (Adresse, Token, Slug, Name,
 *    Rechte an den Zuordnungen), Provider wie verlangt (vertraulich, Grant
 *    authorization_code, nur die Rückruf-Adresse und /login als Abmelde-
 *    Adresse, Signaturschlüssel, Scopes, gehashte Benutzer-ID, Flows),
 *    Anwendung mit Herausgeber/Beschreibung, Verbindung hier eingetragen,
 *    Rücksprung an, Gruppen geholt, Prüfen und Einschalten, eine ganze
 *    Anmeldung danach, kein zweites Einrichten.
 * C. Fehlerfälle ohne Reste: Anwendung schon da, kein Schlüssel, kein Flow,
 *    403, Umleitung, ohne Secret, Anwendung abgelehnt (Provider wieder weg,
 *    nur Feldname, kein Rumpf), älteres Authentik (nur die Rückruf-Adresse),
 *    Update während des Wartens, Verbindung während des Wartens geändert,
 *    Adresse und Token während des Wartens geändert (das neue Token geht
 *    nie an die alte Adresse), Provider-Name schon vergeben, keine Antwort
 *    beim Anlegen, Sperre gegen den Doppelklick (keine Sperrdatei bleibt),
 *    nur Pfade aus der festen Liste und nur an die eingetragene Adresse,
 *    Frist der ganzen Web-Anfrage (Anfragezeit).
 * D. Prüfen: fehlender Grant ergänzt (Audit), abgelehnt → ✗, ohne Token und
 *    fremder Provider nur Hinweis, während eines Updates und bei von Hand
 *    geänderter Verbindung nichts in Authentik, Gruppen in Seiten zu 20,
 *    gekürzt, gefiltert.
 * E. Trennen: SSO aus, Client-ID/Secret/Einrichtung weg, in Authentik nur
 *    Eigenes gelöscht (andere Client-ID, fremde Anwendung, Lesezeichen,
 *    Anwendung ohne Provider mit fremdem Herausgeber, Backchannel-Provider),
 *    Meldung und Audit sagen, was wirklich gelöscht ist, ohne Token nur
 *    hier, API-Fehler → nichts, Update beim Löschen → nichts hier,
 *    Verknüpfungen und Zuordnungen bleiben.
 * F. Keine Geheimnisse (API-Token, Client-Secret) in Log, Audit, Zustand,
 *    Protokoll der Attrappe.
 * G. HTTP (eigener PHP-Server, die Attrappe als eigener Server): Seite ohne
 *    PHP-Meldung und ohne Token, CSRF, Recht, Einrichten und Trennen über
 *    die Formulare (data-laeuft, data-confirm).
 */

require __DIR__ . '/hilfen/instanz.php';
if (getenv('PM_INSTANZ') !== '1') {
    // Der Port der App steht in app.url (Rückruf-Adresse) – also vor der Instanz wählen.
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $n = (string) stream_socket_get_name($s, false);
    fclose($s);
    inEigenerInstanz(__FILE__, ['app' => ['url' => 'http://127.0.0.1:' . (int) substr($n, strrpos($n, ':') + 1)], 'sso' => ['lokal_http' => true]]);
}
require __DIR__ . '/hilfen/pruefung.php';
require_once __DIR__ . '/hilfen/oidc-attrappe.php';

use App\Auth\Auth;
use App\Auth\Sso\Anbieter;
use App\Auth\Sso\Anmeldung;
use App\Auth\Sso\Authentik;
use App\Auth\Sso\AuthentikFehler;
use App\Auth\Sso\Einstellungen;
use App\Auth\Sso\Konten;
use App\Auth\Zugriff;
use App\Messung\Http;
use App\Services\BenutzerService;
use App\Services\UpdateService;
use App\Support\Anfragezeit;
use App\Support\Config;
use App\Support\Crypto;
use App\Support\Database;
use App\Support\Settings;

$wurzel = dirname(__DIR__);
$ordner = (string) getenv('PM_INSTANZ_ORDNER');
$basis = rtrim((string) Config::get('app.url'), '/');
$portA = (int) parse_url($basis, PHP_URL_PORT);
if (getenv('PM_INSTANZ') !== '1' || $ordner === '' || !is_dir($ordner) || $portA <= 0) {
    pruefe(false, 'läuft in einer eigenen Instanz');
    ende('sso-authentik');
}
pruefe(str_starts_with((string) Config::get('database.path'), $ordner), 'eigene Datenbank der Instanz');

$kennung = 'pm-ak-' . bin2hex(random_bytes(3));
$logDatei = APP_ROOT . '/storage/logs/app.log';
clearstatcache();
$logVorher = is_file($logDatei) ? (int) filesize($logDatei) : 0;
$auditVorher = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM audit_log');

$portB = freierPort();
$idpBasis = 'http://127.0.0.1:' . $portB;
$idp = OidcAttrappe::einrichten($ordner . '/oidc', $idpBasis);
Http::$attrappe = $idp->http();
$apiToken = 'ak-' . $kennung . '-' . bin2hex(random_bytes(24));
$idp->apiToken($apiToken);
$rueckruf = $basis . '/login/sso/rueckruf';
$pw = 'Pruefung-' . bin2hex(random_bytes(4)) . '!A1';
$admin = BenutzerService::anlegen($kennung . '-admin', $pw, 'admin', false);
alsBenutzer($admin);

/** Wie oft die Attrappe bisher etwas über die API gefragt wurde (alle Methoden). */
$apiAnfragen = static fn (): int => count(array_filter($idp->protokoll(), static fn (array $e): bool => str_starts_with((string) $e['pfad'], 'api:')));
/** Der Stand hier: Verbindung, Einrichtung, SSO an/aus. */
$hier = static fn (): array => [Einstellungen::aussteller(), Einstellungen::clientId(), Einstellungen::secretZustand(), Authentik::einrichtung(),
    Einstellungen::schalter(Einstellungen::AKTIV)];
/** Provider und Anwendungen „in Authentik“. */
$dort = static fn (): array => [array_keys($idp->api()['provider']), array_keys($idp->api()['anwendungen'])];

// ================================================================ A. Zugang
gleich(Authentik::tokenZustand(), 'fehlt', 'A.1: ohne Token „fehlt“');
$r = Authentik::zugangSpeichern('http://auth.example.test', '');
pruefe(!$r['ok'] && Authentik::adresse() === '', 'A.1: http (nicht lokal) → abgelehnt');
$r = Authentik::zugangSpeichern('https://user:pw@auth.example.test', '');
pruefe(!$r['ok'], 'A.1: mit Benutzer und Kennwort → abgelehnt');
$r = Authentik::zugangSpeichern('https://auth.example.test/?x=1', '');
pruefe(!$r['ok'], 'A.1: mit ? → abgelehnt');
$r = Authentik::zugangSpeichern('HTTPS://Auth.Example.TEST:443/if/admin/', '');
pruefe($r['ok'] && Authentik::adresse() === 'https://auth.example.test', 'A.1: Adresse auf https://host gekürzt (Groß/Klein, Port 443, Pfad weg)');
$r = Authentik::zugangSpeichern('auth.example.test:9443', '');
pruefe($r['ok'] && Authentik::adresse() === 'https://auth.example.test:9443', 'A.1: ohne Schema → https, eigener Port bleibt');
$r = Authentik::zugangSpeichern('https://auth.example.test', 'zu-kurz');
pruefe(!$r['ok'] && Authentik::tokenZustand() === 'fehlt', 'A.2: Token unter 16 Zeichen → abgelehnt');
$r = Authentik::zugangSpeichern('', str_repeat('t', 32));
pruefe(!$r['ok'] && Authentik::tokenZustand() === 'fehlt', 'A.2: Token ohne Adresse → abgelehnt');
$r = Authentik::zugangSpeichern('https://auth.example.test', 'ein token mit leerzeichen 1234');
pruefe(!$r['ok'], 'A.2: Token mit Leerzeichen → abgelehnt');
$r = Authentik::zugangSpeichern('https://auth.example.test', $apiToken);
pruefe($r['ok'] && Authentik::tokenZustand() === 'hinterlegt' && Authentik::token() === $apiToken, 'A.2: Token gespeichert');
$abgelegt = (string) Settings::get(Settings::GEHEIM_AUTHENTIK_TOKEN, '');
pruefe($abgelegt !== '' && !str_contains($abgelegt, $apiToken) && Crypto::decrypt($abgelegt) === $apiToken, 'A.2: in der Datenbank nur verschlüsselt');
gleich((string) Settings::get('sso.authentik_token_fuer', ''), 'https://auth.example.test:443', 'A.2: an die Adresse gebunden (Settings::BINDUNG)');
pruefe(!str_contains((string) json_encode(Authentik::zustand()), $apiToken) && Authentik::zustand()['token'] === 'hinterlegt', 'A.2: Zustand nennt nur „hinterlegt“');
Settings::put(Authentik::ADRESSE, 'https://anders.example.test');
pruefe(Authentik::token() === '' && Authentik::tokenZustand() === 'andere_adresse', 'A.3: an der Oberfläche vorbei umgestellt → kein Token, „andere Adresse“');
Settings::put(Authentik::ADRESSE, 'https://auth.example.test');
gleich(Authentik::token(), $apiToken, 'A.3: zurück auf die Adresse → Token gilt wieder');
$r = Authentik::zugangSpeichern('https://auth.example.test', '');
pruefe($r['ok'] && Authentik::token() === $apiToken, 'A.4: leer = Token unverändert');
$r = Authentik::zugangSpeichern('https://neu.example.test', '');
pruefe($r['ok'] && !empty($r['warnung']) && str_contains($r['message'], 'neu eingeben') && Authentik::tokenZustand() === 'fehlt'
    && Settings::get('sso.authentik_token_fuer') === null, 'A.4: neue Adresse ohne Token → Token und Bindung entfernt, mit Hinweis');
Authentik::zugangSpeichern('https://neu.example.test', $apiToken);
$r = Authentik::zugangSpeichern('https://neu.example.test', '-');
pruefe($r['ok'] && Authentik::tokenZustand() === 'fehlt', 'A.4: „-“ entfernt das Token');
$r = Authentik::zugangSpeichern('', '');
pruefe($r['ok'] && Authentik::adresse() === '', 'A.4: leere Adresse entfernt die Adresse');
$audit = (string) json_encode(Database::select('SELECT details FROM audit_log WHERE id > ?', [$auditVorher]));
pruefe(str_contains($audit, 'authentik') && !str_contains($audit, $apiToken) && !str_contains($audit, $abgelegt), 'A.5: Audit ohne Token (verschlüsselt oder nicht)');

// ================================================================ B. Einrichten
Settings::put(Einstellungen::NAME, 'Authentik');
$r = Authentik::einrichten('pm-test', 'PowerManagement');
pruefe(!$r['ok'] && str_contains($r['message'], 'Adresse von Authentik') && $apiAnfragen() === 0, 'B.1: ohne Adresse → abgelehnt, ohne Netz');
Authentik::zugangSpeichern($idpBasis, '');
$r = Authentik::einrichten('pm-test', 'PowerManagement');
pruefe(!$r['ok'] && str_contains($r['message'], 'API-Token') && $apiAnfragen() === 0, 'B.1: ohne Token → abgelehnt, ohne Netz');
Authentik::zugangSpeichern($idpBasis, $apiToken);
foreach (['token' => 'reserviert', 'A_b' => 'Großbuchstaben', '-x' => 'Strich vorn', str_repeat('a', 51) => '51 Zeichen'] as $slug => $warum) {
    $r = Authentik::einrichten($slug, 'PowerManagement');
    pruefe(!$r['ok'] && str_contains($r['message'], 'Slug') && $apiAnfragen() === 0, 'B.1: Slug „' . mb_substr($slug, 0, 12) . '“ (' . $warum . ') → abgelehnt, ohne Netz');
}
$r = Authentik::einrichten('pm-test', "Power\nManagement");
pruefe(!$r['ok'] && $apiAnfragen() === 0, 'B.1: Name mit Steuerzeichen → abgelehnt');

// B.2 Rechte: Gibt es Zuordnungen, richtet nur ein, wer jede selbst anlegen dürfte (wie verbindungSpeichern).
$rolleTechnik = (int) BenutzerService::rolleSpeichern(null, $kennung . '-technik', 'Prüfung', ['dashboard.view', 'karte.view'])['id'];
pruefe(Konten::zuordnungSpeichern('pm-technik', 'rolle', $rolleTechnik)['ok'], 'B.2: Gruppe pm-technik → Rolle (als Administration)');
$einrichterRolle = (int) BenutzerService::rolleSpeichern(null, $kennung . '-einrichter', 'Prüfung', ['sso.manage', 'dashboard.view'])['id'];
$einrichter = BenutzerService::anlegen($kennung . '-einrichter', $pw, (string) Database::scalar('SELECT role_key FROM roles WHERE id = ?', [$einrichterRolle]), false);
alsBenutzer($einrichter);
$r = Authentik::einrichten('pm-test', 'PowerManagement');
pruefe(!$r['ok'] && str_contains($r['message'], 'anderen Anmeldedienst') && $apiAnfragen() === 0 && $dort() === [[], []],
    'B.2: nur „SSO einrichten“, Zuordnungen da → abgelehnt, ohne Netz');
alsBenutzer($admin);

// B.3 Eingerichtet
$r = Authentik::einrichten('pm-test', 'PowerManagement');
pruefe($r['ok'], 'B.3: eingerichtet – ' . $r['message']);
$api = $idp->api();
$provider = array_values($api['provider'])[0] ?? [];
$anwendung = $api['anwendungen']['pm-test'] ?? [];
gleich(count($api['provider']), 1, 'B.3: ein Provider in Authentik');
gleich($provider['client_type'] ?? null, 'confidential', 'B.3: vertraulicher Client');
gleich($provider['grant_types'] ?? null, ['authorization_code'], 'B.3: Grant-Typ authorization_code');
gleich($provider['redirect_uris'] ?? null, [['matching_mode' => 'strict', 'url' => $rueckruf, 'redirect_uri_type' => 'authorization'],
    ['matching_mode' => 'strict', 'url' => $basis . '/login', 'redirect_uri_type' => 'logout']], 'B.3: nur die Rückruf-Adresse (Strict) und /login zum Abmelden');
gleich($provider['signing_key'] ?? null, 'k0000000-0000-4000-8000-000000000002', 'B.3: Signaturschlüssel „authentik Self-signed Certificate“');
gleich($provider['property_mappings'] ?? null, ['s0000000-0000-4000-8000-000000000003', 's0000000-0000-4000-8000-000000000001',
    's0000000-0000-4000-8000-000000000005'], 'B.3: Scopes openid, email, profile – nicht offline_access');
pruefe(($provider['sub_mode'] ?? '') === 'hashed_user_id' && ($provider['issuer_mode'] ?? '') === 'per_provider'
    && ($provider['include_claims_in_id_token'] ?? false) === true && ($provider['access_code_validity'] ?? '') === 'minutes=1',
    'B.3: gehashte Benutzer-ID, Issuer je Provider, Claims im ID-Token, Code 1 Minute');
gleich([$provider['authorization_flow'] ?? null, $provider['invalidation_flow'] ?? null],
    ['f0000000-0000-4000-8000-000000000002', 'f0000000-0000-4000-8000-000000000004'], 'B.3: Flows implicit-consent und provider-invalidation');
pruefe(($anwendung['provider'] ?? null) === ($provider['pk'] ?? -1) && ($anwendung['meta_launch_url'] ?? '') === $basis . '/login/sso'
    && ($anwendung['meta_publisher'] ?? '') === Authentik::HERAUSGEBER && ($anwendung['meta_description'] ?? '') === Authentik::BESCHREIBUNG
    && ($anwendung['name'] ?? '') === 'PowerManagement', 'B.3: Anwendung am Provider, Kachel meldet an (/login/sso), Herausgeber und Beschreibung');
gleich(Einstellungen::aussteller(), $idpBasis . '/application/o/pm-test/', 'B.3: Aussteller eingetragen (mit „/“)');
pruefe(Einstellungen::clientId() === ($provider['client_id'] ?? '-') && Einstellungen::secret() === ($provider['client_secret'] ?? '-')
    && Einstellungen::secretZustand() === 'hinterlegt', 'B.3: Client-ID und Secret eingetragen, Secret an die Verbindung gebunden');
$e = Authentik::einrichtung();
pruefe($e !== null && $e['slug'] === 'pm-test' && $e['provider'] === $provider['pk'] && $e['client_id'] === $provider['client_id'] && $e['adresse'] === $idpBasis,
    'B.3: Einrichtung gemerkt (Adresse, Slug, Provider, Client-ID)');
pruefe(Einstellungen::schalter(Einstellungen::RUECKKEHR), 'B.3: „Rücksprung nach dem Abmelden ist eingetragen“ an');
gleich(Authentik::gruppen(), ['pm-personal', 'pm-planung', 'pm-technik'], 'B.3: Gruppen als Vorschläge geholt');
pruefe(!Einstellungen::schalter(Einstellungen::AKTIV), 'B.3: noch aus – eingeschaltet wird nach der Prüfung');
$p = Anbieter::pruefen();
pruefe($p['ok'], 'B.4: Verbindung prüfen → in Ordnung');
$texte = implode("\n", array_column($p['befunde'], 'text'));
pruefe(str_contains($texte, 'Grant-Typ Authorization Code ist gesetzt') && str_contains($texte, '3 Gruppe(n)') && str_contains($texte, 'Client-Zugang angenommen'),
    'B.4: Befund mit Grant-Typ, Gruppen und Token-Probe des neuen Clients');
pruefe(Einstellungen::einschalten()['ok'] && Einstellungen::aktiv(), 'B.4: eingeschaltet');
// B.5 Eine ganze Anmeldung: unbekannt, in pm-technik → automatisch angelegt (über die Zuordnung).
Settings::put(Einstellungen::ANLEGEN, '1');
$idp->benutzer(['sub' => 'sub-' . $kennung, 'preferred_username' => $kennung . '-dort', 'name' => 'Person dort', 'email' => $kennung . '@example.com',
    'email_verified' => true, 'groups' => ['pm-technik'], 'amr' => ['pwd']]);
$_SESSION = [];
Auth::vergessen();
$url = Anmeldung::starten('anmelden', null, false);
parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
pruefe(str_starts_with($url, $idpBasis . '/application/o/authorize/') && ($q['client_id'] ?? '') === $provider['client_id'] && ($q['redirect_uri'] ?? '') === $rueckruf,
    'B.5: Start zur Attrappe mit der neuen Client-ID und der Rückruf-Adresse');
$a = $idp->bearbeiten('GET', '/application/o/authorize/', $q, [], []);
parse_str((string) parse_url((string) ($a['kopf']['Location'] ?? ''), PHP_URL_QUERY), $zurueck);
$r = Anmeldung::rueckruf($zurueck, '198.51.100.9');
$neu = Database::first('SELECT u.id FROM users u JOIN sso_identitaeten i ON i.user_id = u.id WHERE i.subjekt = ?', ['sub-' . $kennung]);
pruefe($r['ok'] && $neu !== null && Auth::id() === (int) $neu['id'], 'B.5: angemeldet über den eingerichteten Provider (Konto angelegt) – ' . ($r['meldung'] ?? $r['code'] ?? ''));
$_SESSION = [];
Auth::vergessen();
Zugriff::vergessen();
alsBenutzer($admin);
$vorher = $dort();
$r = Authentik::einrichten('pm-zwei', 'Zweites');
pruefe(!$r['ok'] && str_contains($r['message'], 'Trennen') && $dort() === $vorher, 'B.6: schon eingerichtet → kein zweites Einrichten');

// ================================================================ D. Prüfen
$pk = (int) $provider['pk'];
$idp->apiProviderAendern($pk, ['grant_types' => []]);
$idp->benutzer(['sub' => 'sub-' . $kennung, 'preferred_username' => $kennung . '-dort', 'groups' => ['pm-technik'], 'amr' => ['pwd']]);
$url = Anmeldung::starten('anmelden', null, false);
parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
$a = $idp->bearbeiten('GET', '/application/o/authorize/', $q, [], []);
pruefe(str_contains((string) ($a['kopf']['Location'] ?? ''), 'error=invalid_request'), 'D.1: ohne Grant-Typ lehnt die Attrappe ab wie Authentik 2026.5');
$_SESSION = [];
alsBenutzer($admin);
$auditGrant = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM audit_log');
$p = Anbieter::pruefen();
gleich($idp->api()['provider'][(string) $pk]['grant_types'] ?? null, ['authorization_code'], 'D.1: Prüfen ergänzt den Grant-Typ am Provider');
pruefe($p['ok'] && str_contains(implode("\n", array_column($p['befunde'], 'text')), 'Grant-Typ Authorization Code ergänzt'), 'D.1: … und sagt es im Befund');
pruefe(str_contains((string) json_encode(Database::select("SELECT details FROM audit_log WHERE id > ? AND action = 'einstellungen.sso'", [$auditGrant])), 'grant_types_ergaenzt'),
    'D.1: … und im Audit');
$idp->apiProviderAendern($pk, ['grant_types' => ['refresh_token']]);
$idp->steuern(['api_nur_lesen' => true]);
$p = Anbieter::pruefen();
$idp->zuruecksetzen();
$fehler = array_values(array_filter($p['befunde'], static fn (array $b): bool => !$b['ok']));
pruefe(!$p['ok'] && str_contains((string) ($fehler[0]['text'] ?? ''), 'ergänzen ging nicht') && ($idp->api()['provider'][(string) $pk]['grant_types'] ?? null) === ['refresh_token'],
    'D.2: Ergänzen abgelehnt (Token darf nicht ändern) → ✗ mit Rat, Provider unverändert');
Anbieter::pruefen();
gleich($idp->api()['provider'][(string) $pk]['grant_types'] ?? null, ['refresh_token', 'authorization_code'], 'D.2: danach ergänzt – andere Grant-Typen bleiben');
Authentik::zugangSpeichern($idpBasis, '-');
$n = $apiAnfragen();
$p = Anbieter::pruefen();
pruefe($p['ok'] && str_contains(implode("\n", array_column($p['befunde'], 'text')), 'Ohne API-Token') && $apiAnfragen() === $n,
    'D.3: ohne Token: nur ein Hinweis, die Prüfung bleibt in Ordnung, keine API-Anfrage');
Authentik::zugangSpeichern($idpBasis, $apiToken);
$echteId = (string) $provider['client_id'];
$idp->apiProviderAendern($pk, ['client_id' => 'fremd-' . $kennung, 'grant_types' => []]);
$p = Anbieter::pruefen();
pruefe(str_contains(implode("\n", array_column($p['befunde'], 'text')), 'gehört nicht zu dieser Einrichtung') && ($idp->api()['provider'][(string) $pk]['grant_types'] ?? null) === [],
    'D.4: andere Client-ID am Provider → Hinweis, nichts geändert');
$idp->apiProviderAendern($pk, ['client_id' => $echteId, 'grant_types' => []]);
// D.6 Während eines Updates: nichts in Authentik geändert, keine Gruppen gemerkt, nur ein Hinweis (auch in bin/power pruefen).
$updD = (string) Config::get('update.verzeichnis');
@mkdir($updD . '/ist', 0700, true);
file_put_contents($updD . '/ist/wartung', UpdateService::KOPF_WARTUNG . "\nseit " . time() . "\nkennung -\n");
UpdateService::vergessen();
$n = $apiAnfragen();
$gruppenVorher = Settings::get(Authentik::GRUPPEN_AM);
$p = Anbieter::pruefen();
@unlink($updD . '/ist/wartung');
UpdateService::vergessen();
pruefe(str_contains(implode("\n", array_column($p['befunde'], 'text')), 'Während eines Updates') && $apiAnfragen() === $n
    && ($idp->api()['provider'][(string) $pk]['grant_types'] ?? null) === [] && Settings::get(Authentik::GRUPPEN_AM) === $gruppenVorher,
    'D.6: während eines Updates keine Anfrage an die API, Grant-Typ nicht ergänzt, Gruppen nicht gemerkt');
pruefe(!$p['ok'] && str_contains(implode("\n", array_column($p['befunde'], 'text')), 'prüft das Secret nicht')
    && !str_contains(implode("\n", array_column($p['befunde'], 'text')), 'Client-Zugang angenommen'),
    'D.6: … die Gegenprobe der Token-Probe sagt trotzdem, dass der Grant-Typ fehlt (✗ statt „Client-Zugang angenommen“)');
// D.7 Die Verbindung ist von Hand auf einen anderen Provider umgestellt → dessen Einrichtung geht diese nichts an.
$clientJetzt = Einstellungen::clientId();
Settings::put(Einstellungen::CLIENT_ID, 'von-hand-' . $kennung);
$n = $apiAnfragen();
$p = Anbieter::pruefen();
pruefe(str_contains(implode("\n", array_column($p['befunde'], 'text')), 'von Hand geändert') && $apiAnfragen() === $n
    && ($idp->api()['provider'][(string) $pk]['grant_types'] ?? null) === [], 'D.7: Verbindung von Hand geändert → am Provider der Einrichtung nichts geprüft oder geändert');
Settings::put(Einstellungen::CLIENT_ID, $clientJetzt);
Anbieter::pruefen();
gleich($idp->api()['provider'][(string) $pk]['grant_types'] ?? null, ['authorization_code'], 'D.7: danach wieder ergänzt');
$viele = [];
for ($i = 0; $i < 150; $i++) {
    $viele[] = sprintf('gruppe-%03d', 149 - $i);
}
$idp->apiGruppen(array_merge($viele, ["mit\nsteuerzeichen", str_repeat('l', 151), 'Zeta']));
$vorherGruppen = count(array_filter($idp->protokoll(), static fn (array $e): bool => $e['pfad'] === 'api:GET core/groups/'));
Anbieter::pruefen();
gleich(count(array_filter($idp->protokoll(), static fn (array $e): bool => $e['pfad'] === 'api:GET core/groups/')) - $vorherGruppen, 8,
    'D.5: Gruppen in Seiten zu 20 (Authentik nennt je Gruppe alle Mitglieder) – 153 Gruppen, 8 Seiten');
$g = Authentik::gruppen();
pruefe(count($g) === 151 && $g[0] === 'gruppe-000' && $g[149] === 'gruppe-149' && end($g) === 'Zeta' && !in_array("mit\nsteuerzeichen", $g, true),
    'D.5: Gruppen über zwei Seiten, sortiert ohne Groß/Klein, Steuerzeichen und über 150 Zeichen übergangen');
$idp->apiGruppen(array_map(static fn (int $i): string => 'g' . $i, range(1, 620)));
Anbieter::pruefen();
gleich(count(Authentik::gruppen()), Authentik::MAX_GRUPPEN, 'D.5: höchstens ' . Authentik::MAX_GRUPPEN . ' Vorschläge');
$idp->apiGruppen(['pm-personal', 'pm-planung', 'pm-technik']);
Anbieter::pruefen();

// ================================================================ E. Trennen
Einstellungen::einschalten();
$identitaeten = (int) Database::scalar('SELECT COUNT(*) FROM sso_identitaeten');
$zuordnungen = (int) Database::scalar('SELECT COUNT(*) FROM sso_zuordnungen');
$idp->steuern(['api_403' => true]);
$vorher = $hier();
$r = Authentik::trennen();
$idp->zuruecksetzen();
pruefe(!$r['ok'] && str_contains($r['message'], 'verweigert') && $hier() === $vorher && count($idp->api()['provider']) === 1,
    'E.1: Authentik verweigert → nicht getrennt, hier und dort nichts geändert, mit Rat (Token entfernen)');
$r = Authentik::trennen();
pruefe($r['ok'] && empty($r['warnung']), 'E.2: getrennt – ' . $r['message']);
pruefe(!Einstellungen::schalter(Einstellungen::AKTIV) && Einstellungen::clientId() === '' && Einstellungen::secretZustand() === 'fehlt'
    && Authentik::einrichtung() === null && Settings::get(Einstellungen::BEFUND) === null, 'E.2: hier aus, Client-ID, Secret, Einrichtung und Befund weg');
gleich($dort(), [[], []], 'E.2: in Authentik Provider und Anwendung gelöscht');
pruefe((int) Database::scalar('SELECT COUNT(*) FROM sso_identitaeten') === $identitaeten && (int) Database::scalar('SELECT COUNT(*) FROM sso_zuordnungen') === $zuordnungen,
    'E.2: Verknüpfungen und Zuordnungen bleiben');
$r = Authentik::trennen();
pruefe(!$r['ok'] && str_contains($r['message'], 'keine Einrichtung'), 'E.3: ohne Einrichtung nichts zu trennen');

// E.4 Ohne Token: nur hier getrennt, in Authentik bleibt alles (mit Hinweis).
// „Vorhandene Konten über den Benutzernamen verknüpfen“ gilt für den Anmeldedienst, für den
// es eingeschaltet wurde: Einrichten (neue Client-ID) und Trennen schalten es aus.
pruefe(Einstellungen::optionenSpeichern(['verknuepfen_name' => true, 'verbindung' => Einstellungen::verbindungStand()])['ok'] && Einstellungen::nameVerknuepfen(), 'E.4: über den Benutzernamen verknüpfen an');
$r = Authentik::einrichten('pm-test', 'PowerManagement');
pruefe($r['ok'], 'E.4: wieder eingerichtet (derselbe Slug)');
pruefe(!empty($r['warnung']) && str_contains($r['message'], Einstellungen::T_NAME_AUS) && !Einstellungen::schalter(Einstellungen::VERKNUEPFEN_NAME)
    && !Einstellungen::nameVerknuepfen(), 'E.4: … eine neue Verbindung schaltet „über den Benutzernamen verknüpfen“ aus, mit Meldung');
gleich(Einstellungen::aussteller(), $idpBasis . '/application/o/pm-test/', 'E.4: derselbe Aussteller – Verknüpfungen gelten weiter');
pruefe(Einstellungen::optionenSpeichern(['verknuepfen_name' => true, 'verbindung' => Einstellungen::verbindungStand()])['ok'] && Einstellungen::nameVerknuepfen(), 'E.4: für die neue Verbindung wieder an');
Authentik::zugangSpeichern($idpBasis, '-');
$r = Authentik::trennen();
pruefe($r['ok'] && !empty($r['warnung']) && str_contains($r['message'], 'von Hand') && Authentik::einrichtung() === null && count($idp->api()['provider']) === 1
    && isset($idp->api()['anwendungen']['pm-test']), 'E.4: ohne Token → hier getrennt, dort bleibt alles, mit Hinweis');
pruefe(str_contains($r['message'], Einstellungen::T_NAME_AUS) && !Einstellungen::schalter(Einstellungen::VERKNUEPFEN_NAME)
    && Settings::get(Einstellungen::VERKNUEPFEN_NAME_FUER) === null, 'E.4: Trennen schaltet „über den Benutzernamen verknüpfen“ aus, mit Meldung');
gleich(json_decode((string) Database::scalar("SELECT details FROM audit_log WHERE action = 'einstellungen.sso' ORDER BY id DESC LIMIT 1"), true)['schalter'] ?? null,
    ['verknuepfen_name' => false], 'E.4: … und im Audit');
// Aufräumen „von Hand“ (wie in Authentik):
foreach (array_keys($idp->api()['provider']) as $x) {
    $idp->bearbeiten('DELETE', '/api/v3/providers/oauth2/' . $x . '/', [], [], ['Authorization' => 'Bearer ' . $apiToken]);
}
$idp->bearbeiten('DELETE', '/api/v3/core/applications/pm-test/', [], [], ['Authorization' => 'Bearer ' . $apiToken]);
gleich($dort(), [[], []], 'E.4: von Hand aufgeräumt');
Authentik::zugangSpeichern($idpBasis, $apiToken);

// E.5 Die Anwendung hängt an einem anderen Provider → nur der eigene Provider weg.
pruefe(Authentik::einrichten('pm-test', 'PowerManagement')['ok'], 'E.5: eingerichtet');
$e = (array) Authentik::einrichtung();
$idp->bearbeiten('POST', '/api/v3/providers/oauth2/', [], [], ['Authorization' => 'Bearer ' . $apiToken],
    (string) json_encode(['name' => 'fremd', 'authorization_flow' => 'f0000000-0000-4000-8000-000000000001', 'invalidation_flow' => 'f0000000-0000-4000-8000-000000000003']));
$fremd = max(array_map('intval', array_keys($idp->api()['provider'])));
$idp->bearbeiten('DELETE', '/api/v3/core/applications/pm-test/', [], [], ['Authorization' => 'Bearer ' . $apiToken]);
$idp->apiAnwendung('pm-test', $fremd);
$r = Authentik::trennen();
pruefe($r['ok'] && str_contains($r['message'], 'den Provider in Authentik gelöscht') && str_contains($r['message'], 'hängt an einem anderen Provider')
    && !str_contains($r['message'], 'Anwendung und Provider in Authentik gelöscht') && !isset($idp->api()['provider'][(string) $e['provider']])
    && isset($idp->api()['provider'][(string) $fremd]) && ($idp->api()['anwendungen']['pm-test']['provider'] ?? null) === $fremd,
    'E.5: Anwendung an einem fremden Provider → nur der eigene Provider gelöscht, die Anwendung bleibt');
$idp->bearbeiten('DELETE', '/api/v3/core/applications/pm-test/', [], [], ['Authorization' => 'Bearer ' . $apiToken]);
$idp->bearbeiten('DELETE', '/api/v3/providers/oauth2/' . $fremd . '/', [], [], ['Authorization' => 'Bearer ' . $apiToken]);

// E.6 Der eigene Provider ist schon weg: eine Anwendung ohne Provider nur mit Herausgeber und Beschreibung dieser Einrichtung.
pruefe(Authentik::einrichten('pm-test', 'PowerManagement')['ok'], 'E.6: eingerichtet');
$e = (array) Authentik::einrichtung();
$idp->bearbeiten('DELETE', '/api/v3/providers/oauth2/' . $e['provider'] . '/', [], [], ['Authorization' => 'Bearer ' . $apiToken]);
$r = Authentik::trennen();
pruefe($r['ok'] && !isset($idp->api()['anwendungen']['pm-test']), 'E.6: Provider weg, Anwendung ohne Provider mit Herausgeber/Beschreibung → gelöscht');
pruefe(Authentik::einrichten('pm-test', 'PowerManagement')['ok'], 'E.6: eingerichtet');
$e = (array) Authentik::einrichtung();
$idp->bearbeiten('DELETE', '/api/v3/providers/oauth2/' . $e['provider'] . '/', [], [], ['Authorization' => 'Bearer ' . $apiToken]);
$idp->bearbeiten('DELETE', '/api/v3/core/applications/pm-test/', [], [], ['Authorization' => 'Bearer ' . $apiToken]);
$idp->apiAnwendung('pm-test', null, 'Jemand', 'Lesezeichen von Hand');
$r = Authentik::trennen();
pruefe($r['ok'] && !empty($r['warnung']) && str_contains($r['message'], 'nichts gelöscht') && !str_contains($r['message'], 'in Authentik gelöscht')
    && isset($idp->api()['anwendungen']['pm-test']) && Authentik::einrichtung() === null, 'E.6: … ein Lesezeichen von Hand (anderer Herausgeber) bleibt, mit Hinweis; hier getrennt');
$idp->bearbeiten('DELETE', '/api/v3/core/applications/pm-test/', [], [], ['Authorization' => 'Bearer ' . $apiToken]);

// E.7 Dieselbe Nummer mit einer anderen Client-ID (neues Authentik?) → dort gar nichts.
pruefe(Authentik::einrichten('pm-test', 'PowerManagement')['ok'], 'E.7: eingerichtet');
$e = (array) Authentik::einrichtung();
$idp->apiProviderAendern((int) $e['provider'], ['client_id' => 'andere-' . $kennung]);
$r = Authentik::trennen();
pruefe($r['ok'] && !empty($r['warnung']) && isset($idp->api()['provider'][(string) $e['provider']]) && isset($idp->api()['anwendungen']['pm-test'])
    && Authentik::einrichtung() === null && !str_contains($r['message'], 'in Authentik gelöscht')
    && str_contains((string) Database::scalar("SELECT details FROM audit_log WHERE action = 'einstellungen.sso' ORDER BY id DESC LIMIT 1"), '"dort_geloescht":[]'),
    'E.7: andere Client-ID → in Authentik weder Provider noch Anwendung gelöscht (Meldung und Audit sagen es), hier getrennt');
$idp->bearbeiten('DELETE', '/api/v3/core/applications/pm-test/', [], [], ['Authorization' => 'Bearer ' . $apiToken]);
$idp->bearbeiten('DELETE', '/api/v3/providers/oauth2/' . $e['provider'] . '/', [], [], ['Authorization' => 'Bearer ' . $apiToken]);
gleich($dort(), [[], []], 'E.7: aufgeräumt');

// E.8 Der eigene Provider steht noch, die Anwendung mit dem Slug hat keinen Provider und einen anderen Herausgeber → nur der Provider.
pruefe(Authentik::einrichten('pm-test', 'PowerManagement')['ok'], 'E.8: eingerichtet');
$e = (array) Authentik::einrichtung();
$idp->bearbeiten('DELETE', '/api/v3/core/applications/pm-test/', [], [], ['Authorization' => 'Bearer ' . $apiToken]);
$idp->apiAnwendung('pm-test', null, 'IT-Abteilung', 'Lesezeichen');
$r = Authentik::trennen();
pruefe($r['ok'] && isset($idp->api()['anwendungen']['pm-test']) && !isset($idp->api()['provider'][(string) $e['provider']])
    && str_contains($r['message'], 'den Provider in Authentik gelöscht') && str_contains($r['message'], 'keinen Provider'),
    'E.8: eigener Provider da, Anwendung ohne Provider mit fremdem Herausgeber → nur der Provider gelöscht, die Anwendung bleibt');
$idp->bearbeiten('DELETE', '/api/v3/core/applications/pm-test/', [], [], ['Authorization' => 'Bearer ' . $apiToken]);

// E.9 Backchannel-Provider an der Anwendung: Authentik löschte sie mit → die Anwendung bleibt.
pruefe(Authentik::einrichten('pm-test', 'PowerManagement')['ok'], 'E.9: eingerichtet');
$e = (array) Authentik::einrichtung();
$idp->apiAnwendungAendern('pm-test', ['backchannel_providers' => [99]]);
$r = Authentik::trennen();
pruefe($r['ok'] && isset($idp->api()['anwendungen']['pm-test']) && !isset($idp->api()['provider'][(string) $e['provider']])
    && str_contains($r['message'], 'Backchannel'), 'E.9: Backchannel-Provider an der Anwendung → nur der eigene Provider gelöscht, die Anwendung bleibt, mit Hinweis');
$idp->bearbeiten('DELETE', '/api/v3/core/applications/pm-test/', [], [], ['Authorization' => 'Bearer ' . $apiToken]);

// E.10 Trennen, während ein Update beginnt: dort gelöscht, hier nichts – danach geht es.
pruefe(Authentik::einrichten('pm-test', 'PowerManagement')['ok'], 'E.10: eingerichtet');
$updE = (string) Config::get('update.verzeichnis');
@mkdir($updE . '/ist', 0700, true);
$durchE = $idp->http();
Http::$attrappe = static function (string $m, string $u, array $o = []) use ($durchE, $updE): array {
    if ($m === 'DELETE' && str_contains((string) parse_url($u, PHP_URL_PATH), '/providers/oauth2/')) {
        file_put_contents($updE . '/ist/wartung', UpdateService::KOPF_WARTUNG . "\nseit " . time() . "\nkennung -\n");
        UpdateService::vergessen();
    }
    return $durchE($m, $u, $o);
};
$vorher = $hier();
$r = Authentik::trennen();
Http::$attrappe = $durchE;
@unlink($updE . '/ist/wartung');
UpdateService::vergessen();
pruefe(!$r['ok'] && !empty($r['wartung']) && $hier() === $vorher && $dort() === [[], []] && str_contains($r['message'], 'Anwendung und Provider in Authentik gelöscht'),
    'E.10: Update beginnt beim Löschen → dort gelöscht, hier nichts geändert, „wartung“');
$r = Authentik::trennen();
pruefe($r['ok'] && Authentik::einrichtung() === null && Einstellungen::clientId() === '' && !str_contains($r['message'], 'in Authentik gelöscht'),
    'E.10: danach noch einmal → hier getrennt (dort war schon alles weg)');

// ================================================================ C. Fehlerfälle ohne Reste
$hierLeer = $hier();
/** Einrichten mit einer Abweichung der Attrappe – danach dieselbe Lage hier und dort. */
$scheitert = static function (array $steuern, string $erwartet, string $text) use ($idp, $hier, $dort, $hierLeer): void {
    $idp->steuern($steuern);
    $r = Authentik::einrichten('pm-test', 'PowerManagement');
    $idp->zuruecksetzen();
    pruefe(!$r['ok'] && str_contains($r['message'], $erwartet) && $hier() === $hierLeer && $dort() === [[], []], $text . ' – „' . mb_substr($r['message'], 0, 90) . '“');
};
$idp->apiAnwendung('pm-test', null, 'Jemand', 'von Hand');
$r = Authentik::einrichten('pm-test', 'PowerManagement');
pruefe(!$r['ok'] && str_contains($r['message'], 'schon eine Anwendung') && $hier() === $hierLeer && count($idp->api()['provider']) === 0, 'C.1: Anwendung mit dem Slug schon da → nichts angelegt');
$idp->bearbeiten('DELETE', '/api/v3/core/applications/pm-test/', [], [], ['Authorization' => 'Bearer ' . $apiToken]);
$scheitert(['api_ohne_schluessel' => true], 'HS256', 'C.2: kein Zertifikat mit Schlüssel → abgelehnt, nichts angelegt');
$scheitert(['api_ohne_flow' => 'invalidation'], 'Invalidierungs-Flow', 'C.3: kein Invalidierungs-Flow → abgelehnt');
$scheitert(['api_ohne_flow' => 'authorization'], 'Autorisierungs-Flow', 'C.3: kein Autorisierungs-Flow → abgelehnt');
$scheitert(['api_403' => true], 'verweigert', 'C.4: 403 → abgelehnt');
$scheitert(['api_umleiten' => true], 'leitet um', 'C.5: Umleitung → abgelehnt (nie gefolgt)');
$scheitert(['api_ohne_secret' => true], 'In Authentik wieder gelöscht.', 'C.6: Antwort ohne Secret → Provider wieder gelöscht (und das sagt die Meldung)');
$scheitert(['api_anwendung_fehler' => true], 'meta_launch_url', 'C.7: Anwendung abgelehnt → Provider wieder gelöscht, Feldname in der Meldung');
// C.15 Ein Provider mit dem Namen gibt es schon (Authentik lässt ihn beim Löschen einer Anwendung stehen) → klare Meldung, nichts angelegt.
$idp->bearbeiten('POST', '/api/v3/providers/oauth2/', [], [], ['Authorization' => 'Bearer ' . $apiToken],
    (string) json_encode(['name' => 'Provider for PowerManagement', 'authorization_flow' => 'f0000000-0000-4000-8000-000000000001', 'invalidation_flow' => 'f0000000-0000-4000-8000-000000000003']));
$r = Authentik::einrichten('pm-test', 'PowerManagement');
pruefe(!$r['ok'] && str_contains($r['message'], 'schon einen Provider „Provider for PowerManagement“') && count($idp->api()['provider']) === 1 && $hier() === $hierLeer,
    'C.15: Provider-Name schon vergeben → abgelehnt, bevor etwas angelegt ist');
foreach (array_keys($idp->api()['provider']) as $x) {
    $idp->bearbeiten('DELETE', '/api/v3/providers/oauth2/' . $x . '/', [], [], ['Authorization' => 'Bearer ' . $apiToken]);
}
// C.16 Keine Antwort auf das Anlegen des Providers (Zeit) → hier nichts, mit dem Rat, in Authentik nachzusehen.
$durchC = $idp->http();
Http::$attrappe = static function (string $m, string $u, array $o = []) use ($durchC): array {
    if ($m === 'POST' && str_ends_with((string) parse_url($u, PHP_URL_PATH), '/providers/oauth2/')) {
        return ['ok' => false, 'status' => 0, 'rumpf' => '', 'fehler' => 'Operation timed out', 'nummer' => 28];
    }
    return $durchC($m, $u, $o);
};
$r = Authentik::einrichten('pm-test', 'PowerManagement');
Http::$attrappe = $durchC;
pruefe(!$r['ok'] && str_contains($r['message'], 'trotzdem angelegt') && $hier() === $hierLeer, 'C.16: keine Antwort beim Anlegen des Providers → Rat, dort nachzusehen; hier nichts');
$idp->steuern(['api_anwendung_fehler' => true]);
$r = Authentik::einrichten('pm-test', 'PowerManagement');
$idp->zuruecksetzen();
pruefe(!str_contains($r['message'], '{') && !str_contains($r['message'], '"'), 'C.7: … ohne rohen Rumpf');
$scheitert(['gross' => 'api', 'gross_bytes' => Authentik::MAX_ANTWORT + 1], 'zu groß', 'C.8: Antwort über ' . Authentik::MAX_ANTWORT . ' Byte → abgebrochen');

// C.9 Älteres Authentik (kein Typ an Rücksprung-Adressen, keine Grant-Typen): nur die Rückruf-Adresse.
$idp->steuern(['api_alt' => true]);
$r = Authentik::einrichten('pm-test', 'PowerManagement');
$idp->zuruecksetzen();
$p = array_values($idp->api()['provider'])[0] ?? [];
pruefe($r['ok'] && ($p['redirect_uris'] ?? null) === [['matching_mode' => 'strict', 'url' => $rueckruf, 'redirect_uri_type' => 'authorization']]
    && !str_contains($r['message'], 'Rücksprung'), 'C.9: älteres Authentik → /login wieder entfernt, nur die Rückruf-Adresse');
$p = Anbieter::pruefen();
pruefe($p['ok'] && !str_contains(implode("\n", array_column($p['befunde'], 'text')), 'Grant-Typ'), 'C.9: Prüfen: ohne Feld grant_types nichts zu ergänzen');
pruefe(Authentik::trennen()['ok'] && $dort() === [[], []], 'C.9: getrennt, aufgeräumt');
$hierLeer = $hier();

// C.10 Ein Update beginnt, während auf Authentik gewartet wird → dort wieder gelöscht, hier nichts.
$upd = (string) Config::get('update.verzeichnis');
pruefe($upd !== '' && str_starts_with($upd, $ordner . '/'), 'C.10: storage/update der Instanz');
@mkdir($upd . '/ist', 0700, true);
$durch = $idp->http();
Http::$attrappe = static function (string $m, string $u, array $o = []) use ($durch, $upd): array {
    if ($m === 'POST' && str_ends_with((string) parse_url($u, PHP_URL_PATH), '/core/applications/')) {
        file_put_contents($upd . '/ist/wartung', UpdateService::KOPF_WARTUNG . "\nseit " . time() . "\nkennung -\n");
        UpdateService::vergessen();
    }
    return $durch($m, $u, $o);
};
$r = Authentik::einrichten('pm-test', 'PowerManagement');
@unlink($upd . '/ist/wartung');
UpdateService::vergessen();
Http::$attrappe = $durch;
pruefe(!$r['ok'] && !empty($r['wartung']) && $hier() === $hierLeer && $dort() === [[], []], 'C.10: Update während des Wartens → dort gelöscht, hier nichts eingetragen, „wartung“');

// C.11 Jemand ändert die Verbindung, während gewartet wird → dort wieder gelöscht, hier bleibt seine.
Http::$attrappe = static function (string $m, string $u, array $o = []) use ($durch): array {
    if ($m === 'POST' && str_ends_with((string) parse_url($u, PHP_URL_PATH), '/core/applications/')) {
        Settings::put(Einstellungen::CLIENT_ID, 'von-hand-dazwischen');
    }
    return $durch($m, $u, $o);
};
$r = Authentik::einrichten('pm-test', 'PowerManagement');
Http::$attrappe = $durch;
pruefe(!$r['ok'] && str_contains($r['message'], 'geändert') && Einstellungen::clientId() === 'von-hand-dazwischen' && Authentik::einrichtung() === null
    && $dort() === [[], []], 'C.11: Verbindung während des Wartens geändert → dort gelöscht, die Änderung hier bleibt');
Settings::forget(Einstellungen::CLIENT_ID);

// C.17 Adresse und Token ändern sich, während gewartet wird: Das neue Token geht nie an die alte Adresse –
// aufgeräumt wird mit dem Token vom Start (das für die alte Adresse galt).
$tokenNeu = 'neu-' . $kennung . '-' . bin2hex(random_bytes(20));
$gesehen = [];
Http::$attrappe = static function (string $m, string $u, array $o = []) use ($durchC, &$gesehen, $tokenNeu): array {
    $gesehen[] = [(string) parse_url($u, PHP_URL_HOST) . ':' . (int) parse_url($u, PHP_URL_PORT), (string) ($o['kopf']['Authorization'] ?? '')];
    if ($m === 'POST' && str_ends_with((string) parse_url($u, PHP_URL_PATH), '/core/applications/')) {
        Authentik::zugangSpeichern('http://localhost:' . (int) parse_url($u, PHP_URL_PORT), $tokenNeu);
    }
    return $durchC($m, $u, $o);
};
$r = Authentik::einrichten('pm-test', 'PowerManagement');
Http::$attrappe = $durchC;
$neuGesendet = array_filter($gesehen, static fn (array $g): bool => str_contains($g[1], $tokenNeu));
pruefe(!$r['ok'] && str_contains($r['message'], 'geändert') && $neuGesendet === [] && $dort() === [[], []] && str_contains($r['message'], 'In Authentik wieder gelöscht.'),
    'C.17: Adresse und Token während des Wartens geändert → das neue Token ging nirgends hin, mit dem alten aufgeräumt');
Authentik::zugangSpeichern($idpBasis, $apiToken);
$hierLeer = $hier();

// C.12 Doppelklick: Hält eine andere Anfrage die Sperre, fragt diese nicht einmal Authentik.
$datenbank = [];
foreach (['driver', 'path', 'host', 'port', 'database'] as $k) {
    $datenbank[$k] = Config::get('database.' . $k);
}
$sperrPfad = APP_ROOT . '/storage/cache/sso-authentik-' . substr(hash('sha256', (string) json_encode($datenbank)), 0, 24) . '.sperre';
$griff = fopen($sperrPfad, 'c');
flock($griff, LOCK_EX);
$n = $apiAnfragen();
$r1 = Authentik::einrichten('pm-test', 'PowerManagement');
flock($griff, LOCK_UN);
fclose($griff);
pruefe(!$r1['ok'] && str_contains($r1['message'], 'gerade schon') && $apiAnfragen() === $n && $dort() === [[], []], 'C.12: Sperre belegt → „gerade schon“, keine Anfrage an Authentik');
@unlink($sperrPfad);
pruefe(Authentik::einrichten('pm-test', 'PowerManagement')['ok'] && !is_file($sperrPfad), 'C.12: nach einem Lauf bleibt keine Sperrdatei liegen');
pruefe(Authentik::trennen()['ok'] && $dort() === [[], []] && !is_file($sperrPfad), 'C.12: … auch nach dem Trennen nicht');

// C.13 Nur Pfade aus der festen Liste – sonst gar keine Anfrage.
$anfrage = new ReflectionMethod(Authentik::class, 'anfrage');
foreach ([['GET', 'core/users/'], ['POST', 'core/tokens/'], ['DELETE', 'core/groups/'], ['GET', 'core/applications/../users/'], ['PATCH', 'core/applications/pm-test/'],
    ['GET', 'providers/oauth2/0/'], ['PUT', 'providers/oauth2/1/'], ['GET', 'admin/version/']] as [$m, $pf]) {
    $n = $apiAnfragen();
    try {
        $anfrage->invoke(null, $idpBasis, $m, $pf);
        $abgelehnt = false;
    } catch (AuthentikFehler $f) {
        $abgelehnt = str_contains($f->getMessage(), 'nicht auf');
    }
    pruefe($abgelehnt && $apiAnfragen() === $n, 'C.13: ' . $m . ' ' . $pf . ' → nicht aufgerufen');
}
$n = $apiAnfragen();
try {
    $anfrage->invoke(null, 'http://localhost:' . $portB, 'GET', 'core/groups/');
    $abgelehnt = false;
} catch (AuthentikFehler $f) {
    $abgelehnt = str_contains($f->getMessage(), 'Kein API-Token für diese Adresse');
}
pruefe($abgelehnt && $apiAnfragen() === $n, 'C.13: an eine andere Adresse als die eingetragene geht das Token nie (keine Anfrage)');

// C.14 Die Frist der ganzen Web-Anfrage (Anfragezeit) gilt: fast um → nichts mehr an Authentik.
Anfragezeit::$beginn = microtime(true) - Anfragezeit::SEKUNDEN + 0.5;
$n = $apiAnfragen();
$r = Authentik::einrichten('pm-test', 'PowerManagement');
Anfragezeit::$beginn = null;
pruefe(!$r['ok'] && str_contains($r['message'], 'zu lange') && $apiAnfragen() === $n && $dort() === [[], []] && $hier() === $hierLeer,
    'C.14: Frist der Anfrage fast um → keine Anfrage an Authentik, nichts angelegt');

// ================================================================ F. Keine Geheimnisse
$secrets = [$apiToken];
foreach ($idp->api()['provider'] as $x) {
    $secrets[] = (string) $x['client_secret'];
}
pruefe(Authentik::einrichten('pm-test', 'PowerManagement')['ok'], 'F: eingerichtet');
Anbieter::pruefen();
$clientSecret = Einstellungen::secret();
$secrets[] = $clientSecret;
clearstatcache();
$log = is_file($logDatei) ? (string) file_get_contents($logDatei, false, null, $logVorher) : '';
$auditText = (string) json_encode(Database::select('SELECT action, details FROM audit_log WHERE id > ?', [$auditVorher]));
$protokoll = (string) json_encode($idp->protokoll());
$zustand = (string) json_encode([Authentik::zustand(), Einstellungen::zustand()]);
$ohne = static function (string $text) use ($secrets): bool {
    foreach ($secrets as $g) {
        if ($g !== '' && (str_contains($text, $g) || str_contains($text, rawurlencode($g)))) {
            return false;
        }
    }
    return true;
};
pruefe(str_contains($log, 'authentik') && $ohne($log), 'F.1: Log nennt die Schritte, ohne API-Token und Client-Secret');
pruefe($ohne($auditText), 'F.2: Audit ohne API-Token und Client-Secret');
pruefe($ohne($protokoll) && str_contains($protokoll, '"token_ok":true'), 'F.3: Protokoll der Attrappe ohne Token (nur token_ok)');
pruefe($ohne($zustand), 'F.4: Zustand für die Seite ohne Geheimnisse');
pruefe(Authentik::trennen()['ok'], 'F: getrennt');

// ================================================================ G. HTTP
Authentik::zugangSpeichern($idpBasis, '-');
alsBenutzer(null);
hintergrund(['php', '-S', '127.0.0.1:' . $portB, $wurzel . '/tests/hilfen/oidc-attrappe.php'], ['OIDC_ATTRAPPE' => $ordner . '/oidc', 'PHP_CLI_SERVER_WORKERS' => '2']);
@mkdir($ordner . '/sitzungen', 0700);
$serverFehler = $ordner . '/server-fehler.txt';
touch($serverFehler);
hintergrund(['php', '-d', 'session.save_path=' . $ordner . '/sitzungen', '-d', 'log_errors=1', '-d', 'display_errors=0',
    '-S', '127.0.0.1:' . $portA, '-t', $wurzel . '/public'], ['PHP_CLI_SERVER_WORKERS' => '4'], $serverFehler);
for ($i = 0; $i < 50 && (!erreichbar('127.0.0.1', $portA) || !erreichbar('127.0.0.1', $portB)); $i++) {
    usleep(100_000);
}
if (!erreichbar('127.0.0.1', $portA) || !erreichbar('127.0.0.1', $portB)) {
    pruefe(false, 'G: eingebauter PHP-Server startet nicht');
    ende('sso-authentik');
}

/** @return array{status:int, kopf:string, text:string, ziel:string} */
$browser = static function (string $pfad, string $dose, string $methode = 'GET', array $felder = []) use ($basis): array {
    $c = curl_init($basis . $pfad);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $dose, CURLOPT_COOKIEFILE => $dose,
        CURLOPT_TIMEOUT => 90, CURLOPT_FOLLOWLOCATION => false]);
    if ($methode === 'POST') {
        curl_setopt($c, CURLOPT_POST, true);
        curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($felder));
    }
    $roh = (string) curl_exec($c);
    $laenge = (int) curl_getinfo($c, CURLINFO_HEADER_SIZE);
    $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    curl_close($c);
    $kopf = substr($roh, 0, $laenge);
    return ['status' => $status, 'kopf' => $kopf, 'text' => substr($roh, $laenge), 'ziel' => preg_match('/^Location:\s*(\S+)/mi', $kopf, $m) === 1 ? $m[1] : ''];
};
$token = static fn (string $html): string => preg_match('/name="_token" value="([^"]+)"/', $html, $m) === 1 ? $m[1] : '';
$anmelden = static function (string $name) use ($browser, $token, $pw, $ordner): string {
    $d = $ordner . '/dose-' . $name . '.txt';
    @unlink($d);
    touch($d);
    $seite = $browser('/login', $d);
    $r = $browser('/login', $d, 'POST', ['username' => $name, 'password' => $pw, '_token' => $token($seite['text'])]);
    pruefe($r['status'] === 302 && !str_starts_with($r['ziel'], '/login'), 'G: Kennwort-Anmeldung ' . $name);
    return $d;
};
$serverMeldungen = static function () use ($serverFehler): array {
    clearstatcache(true, $serverFehler);
    preg_match_all('/PHP (?:Warning|Notice|Deprecated|Fatal error|Parse error):.*$/m', (string) file_get_contents($serverFehler), $m);
    return $m[0];
};
$dAdmin = $anmelden($kennung . '-admin');
$seite = $browser('/system/sso', $dAdmin);
pruefe($seite['status'] === 200 && str_contains($seite['text'], 'id="authentik"') && str_contains($seite['text'], 'In Authentik einrichten'), 'G.1: Seite mit der Karte „In Authentik einrichten“');
pruefe(str_contains($seite['text'], 'action="/system/sso/authentik/einrichten"') && str_contains($seite['text'], 'data-laeuft="richtet ein …"'), 'G.1: Formular mit data-laeuft');
pruefe(preg_match('/<script(?![^>]*\bsrc=)(?![^>]*\bnonce=)/i', $seite['text']) !== 1 && preg_match('/\son[a-z]+\s*=/i', $seite['text']) !== 1, 'G.1: ohne Inline-Skript');
$r = $browser('/system/sso/authentik', $dAdmin, 'POST', ['adresse' => $idpBasis, 'token' => $apiToken]);
pruefe($r['status'] === 419 || ($r['status'] === 302 && Authentik::tokenZustand() === 'fehlt'), 'G.2: ohne CSRF-Token nichts gespeichert');
Settings::vergessen();
pruefe(Authentik::tokenZustand() === 'fehlt', 'G.2: … Token weiter „fehlt“');
$dEinrichter = $anmelden($kennung . '-einrichter');
$ohneRecht = (int) BenutzerService::rolleSpeichern(null, $kennung . '-ohne', 'Prüfung', ['dashboard.view'])['id'];
$niemand = BenutzerService::anlegen($kennung . '-niemand', $pw, (string) Database::scalar('SELECT role_key FROM roles WHERE id = ?', [$ohneRecht]), false);
$dNiemand = $anmelden($kennung . '-niemand');
$s2 = $browser('/dashboard', $dNiemand);
$r = $browser('/system/sso/authentik', $dNiemand, 'POST', ['adresse' => $idpBasis, 'token' => $apiToken, '_token' => $token($s2['text'])]);
Settings::vergessen();
pruefe($r['status'] === 403 && Authentik::tokenZustand() === 'fehlt', 'G.3: ohne „SSO einrichten“ → 403, nichts gespeichert');
$r = $browser('/system/sso/authentik', $dAdmin, 'POST', ['adresse' => $idpBasis, 'token' => $apiToken, '_token' => $token($seite['text'])]);
Settings::vergessen();
pruefe($r['status'] === 302 && str_ends_with($r['ziel'], '/system/sso#authentik') && Authentik::tokenZustand() === 'hinterlegt', 'G.4: Zugang gespeichert');
$seite = $browser('/system/sso', $dAdmin);
pruefe(!str_contains($seite['text'], $apiToken) && str_contains($seite['text'], 'hinterlegt – leer lassen zum Behalten'), 'G.4: Seite ohne Token, „hinterlegt“');
$r = $browser('/system/sso/authentik/einrichten', $dAdmin, 'POST', ['slug' => 'pm-test', 'anwendung' => 'PowerManagement', 'einschalten' => '1',
    '_token' => $token($seite['text'])]);
Settings::vergessen();
pruefe($r['status'] === 302 && Authentik::einrichtung() !== null && Einstellungen::aktiv() && count($idp->api()['provider']) === 1,
    'G.5: über das Formular eingerichtet, geprüft und eingeschaltet (echter Weg über HTTP zur Attrappe)');
$seite = $browser('/system/sso', $dAdmin);
pruefe(str_contains($seite['text'], 'eingeschaltet') && str_contains($seite['text'], 'action="/system/sso/authentik/trennen"')
    && str_contains($seite['text'], 'data-confirm="Trennen?') && str_contains($seite['text'], 'list="sso-gruppen-vorschlag"')
    && str_contains($seite['text'], '<option value="pm-planung">'), 'G.5: Meldung, Trennen mit Rückfrage, Gruppen als Vorschläge');
pruefe(!str_contains($seite['text'], Einstellungen::secret()) && !str_contains($seite['text'], $apiToken), 'G.5: Seite ohne Secret und Token');
$r = $browser('/system/sso/authentik/trennen', $dAdmin, 'POST', ['_token' => $token($seite['text'])]);
Settings::vergessen();
pruefe($r['status'] === 302 && Authentik::einrichtung() === null && !Einstellungen::schalter(Einstellungen::AKTIV) && $dort() === [[], []], 'G.6: über das Formular getrennt');
gleich($serverMeldungen(), [], 'G.7: keine PHP-Meldung im Fehlerprotokoll des Servers');

ende('sso-authentik');
