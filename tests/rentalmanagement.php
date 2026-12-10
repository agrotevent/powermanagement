<?php
declare(strict_types=1);

/**
 * Rentalmanagement nur lesend – eigene Instanz, ohne Netz (Http::$attrappe
 * mit tests/hilfen/rental-api.php, falsche Uhr über Rentalmanagement::$uhr
 * und $schlafen) und am Ende über HTTP gegen eine Attrappe als eigener
 * PHP-Server (tests/hilfen/rental-attrappe.php).
 *
 * Geprüft werden:
 * - Adresse (nur https, Pfadpräfix, /api/open/v1 abgeschnitten, kein
 *   Benutzer, „?“, „#“, kein Schlüssel darin; http nur mit rental.lokal_http
 *   auf Loopback) und Schlüssel (Form rm_<8 hex>_…, verschlüsselt, an die
 *   Adresse gebunden – Settings::BINDUNG/ZIEL –, mit neuer Adresse ohne neuen
 *   Schlüssel entfernt, angezeigt nur das Präfix, Audit ohne Schlüssel);
 * - die feste Routen- und Parameterliste (\LogicException, bevor etwas ins
 *   Netz geht), die Form der Anfragen (nur GET, Bearer, Grenze, Frist), der
 *   Takt (vier je Sekunde, sonst Meldung statt Warten) und jede
 *   Fehlerantwort mit eigenem Satz – nie `detail` von Rentalmanagement, auch
 *   nicht im Log (dort nur Routenschablone, Status, Code, Dauer);
 * - „Prüfen“ (Scopes je Funktion, Partner-Schlüssel abgelehnt, Schlüssel
 *   einer Person, Feldrechte, ohne Recht; gemerkt ohne Namen, nicht während
 *   eines Updates);
 * - die Merkliste (alles mit Cursor-Seiten, danach changed_since, ganz neu
 *   nach VOLL_ALTER oder auf Wunsch – dann ist weg, was dort fehlt –,
 *   Mietzeiten als Ortszeit gelesen, ungültige Kennungen übergangen, keine
 *   Anschriften, eine Sperre ohne Warten, Frist, Seitenzahl, unerwartete
 *   Antworten, die Schreibsperre eines Updates vor dem ersten und mitten im
 *   Abgleich, neue Adresse leert sie);
 * - Suche und Laden eines Projekts (Gruppen des Berichts, nie
 *   Privat- oder Lieferanschrift, private Kontaktwege, Namen nur mit
 *   Feldrecht, Ansprechpartner nur mit firms:contacts, Kunde nicht mehr da,
 *   Steuer- und Richtungszeichen);
 * - PDF: Projekt- und Auftragsnummer aus kopf.rental bzw. kopf.eventworx
 *   ergeben dieselben Bytes wie eingetragen (ERZEUGER bleibt);
 * - Kunden: Firma verknüpfen (Rückfrage bei anderem Namen, je nur einmal,
 *   nur mit „berichte.rental“, Audit nur Kennungen), Vorschläge, Lösen;
 * - Migration 020 (MySQL-Form, Recht zieht um, Eventworx-Token weg);
 * - Demo ohne Netz;
 * - HTTP: Einstellungen (CSRF, Recht, Prüfen, Abgleichen), Karte
 *   „Rentalmanagement“ am Kunden (Suche ohne Zwischenspeicher, Rückfrage,
 *   verknüpfen, lösen), Suche und Projekt im Bericht (JSON), nur GET an
 *   Rentalmanagement.
 *
 * Alle Daten sind erfunden.
 */

require __DIR__ . '/hilfen/instanz.php';
inEigenerInstanz(__FILE__, ['rental' => ['lokal_http' => true], 'app' => ['timezone' => 'Europe/Berlin']]);
require __DIR__ . '/hilfen/pruefung.php';
require __DIR__ . '/hilfen/rental-api.php';

use App\Berichte\BerichtPdf;
use App\Berichte\BerichtSchema;
use App\Berichte\BerichtService;
use App\Kunden\KundenService;
use App\Messung\Http;
use App\Services\BenutzerService;
use App\Services\Rentalmanagement;
use App\Services\RentalmanagementFehler;
use App\Services\UpdateService;
use App\Support\Config;
use App\Support\Crypto;
use App\Support\Database;
use App\Support\Settings;

if (!function_exists('curl_init')) {
    uebersprungen('rentalmanagement', 'die PHP-Erweiterung curl fehlt');
}
$ordner = (string) getenv('PM_INSTANZ_ORDNER');
if ($ordner === '' || !is_dir($ordner)) {
    uebersprungen('rentalmanagement', 'ohne eigene Instanz');
}

$kennung = 'pm-rm-' . bin2hex(random_bytes(3));
$wurzel = dirname(__DIR__);
$token = 'rm_ab12cd34_' . bin2hex(random_bytes(16));
$adresse = 'https://rental.' . $kennung . '.example';
$geheim = 'GEHEIM-' . $kennung;
$logDatei = APP_ROOT . '/storage/logs/app.log';
clearstatcache();
$logAb = is_file($logDatei) ? (int) filesize($logDatei) : 0;

// Falsche Uhr: 1000 s in der Vergangenheit, damit die Taktdatei echten Anfragen (HTTP-Teil) nicht im Weg steht.
$t = microtime(true) - 1000.0;
$geschlafen = [];
$anfragen = [];
$vorbereitet = [];
$daten = rentalDaten();
$schalter = ['token' => $token, 'geheim' => $geheim];
$meldungen = [];
/** @var ?\Closure $beiAnfrage wird vor jeder Antwort gerufen (Schreibsperre setzen, zweiter Abgleich …). */
$beiAnfrage = null;

Http::$attrappe = static function (string $methode, string $url, array $optionen) use (&$anfragen, &$vorbereitet, &$daten, &$schalter, &$t, &$beiAnfrage): array {
    $anfragen[] = ['methode' => $methode, 'url' => $url, 'optionen' => $optionen, 'zeit' => $t];
    if ($beiAnfrage !== null) {
        ($beiAnfrage)($url);
    }
    if ($vorbereitet !== []) {
        return array_shift($vorbereitet);
    }
    $basis = Rentalmanagement::adresse();
    $a = rentalAntwort($methode, str_starts_with($url, $basis) ? substr($url, strlen($basis)) : (string) parse_url($url, PHP_URL_PATH),
        (string) ($optionen['kopf']['Authorization'] ?? ''), $daten, $schalter);
    $kopf = [];
    foreach ((array) ($optionen['antwortkopf'] ?? []) as $name) {
        if (isset($a['kopf'][$name])) {
            $kopf[$name] = $a['kopf'][$name];
        }
    }
    return ['ok' => true, 'status' => $a['status'], 'fehler' => '', 'kopfzeilen' => $kopf,
        'rumpf' => ($a['kopf']['content-type'] ?? '') === 'text/html' ? '<html><body>Anmeldung</body></html>' : (string) json_encode($a['json'])];
};
$json = static fn (int $status, mixed $inhalt, array $kopf = []): array => ['ok' => true, 'status' => $status, 'rumpf' => (string) json_encode($inhalt), 'fehler' => '', 'kopfzeilen' => $kopf];
$holenMethode = new ReflectionMethod(Rentalmanagement::class, 'holen');
$holen = static fn (string $pfad, array $parameter = []): array => $holenMethode->invoke(null, $pfad, $parameter);
/** Den Fehler einer Abfrage holen (und für die Geheimnis-Prüfung merken). */
$fehler = static function (callable $abfrage) use (&$meldungen): ?RentalmanagementFehler {
    try {
        $abfrage();
    } catch (RentalmanagementFehler $e) {
        $meldungen[] = $e->getMessage();
        return $e;
    }
    return null;
};
$upd = (string) Config::get('update.verzeichnis');
@mkdir($upd . '/ist', 0700, true);
$sperre = static function (bool $an) use ($upd): void {
    $pfad = $upd . '/ist/wartung';
    $an ? file_put_contents($pfad, UpdateService::KOPF_WARTUNG . "\nseit " . time() . "\nkennung -\n") : @unlink($pfad);
    UpdateService::vergessen();
};
$zeilen = static fn (string $tabelle): array => array_column(Database::select('SELECT rm_id FROM ' . $tabelle . ' ORDER BY id'), 'rm_id');
$seitWert = static fn (): array => (array) json_decode((string) Settings::get(Rentalmanagement::ABGLEICH_SEIT, ''), true);

try {
    Config::set('app.demo', false);
    Rentalmanagement::$uhr = static function () use (&$t): float {
        return $t;
    };
    Rentalmanagement::$schlafen = static function (float $s) use (&$t, &$geschlafen): void {
        $geschlafen[] = $s;
        $t += $s;
    };
    $admin = BenutzerService::anlegen($kennung . '-admin', 'Pruefung-' . bin2hex(random_bytes(6)) . '!', 'admin', false);
    alsBenutzer($admin);

    // ================================================================ Adresse
    foreach (['rental.example.com' => 'https://rental.example.com', 'https://rental.example.com/' => 'https://rental.example.com',
        'https://rental.example.com/api/open/v1' => 'https://rental.example.com', 'HTTPS://Rental.Example.COM:443/api/open/v1/' => 'https://rental.example.com',
        'https://rental.example.com:8443' => 'https://rental.example.com:8443', 'https://example.com/rm/' => 'https://example.com/rm',
        'https://example.com/firma/rm/api/open/v1' => 'https://example.com/firma/rm', 'http://127.0.0.1:8080/api/open/v1' => 'http://127.0.0.1:8080',
        'http://localhost:8080' => 'http://localhost:8080', ' https://rental.example.com ' => 'https://rental.example.com'] as $eingabe => $soll) {
        gleich(Rentalmanagement::adresseNormal($eingabe), $soll, 'Adresse „' . $eingabe . '“');
    }
    foreach (['', 'http://rental.example.com', 'ftp://rental.example.com', 'https://u:p@rental.example.com', 'https://u@rental.example.com',
        'https://rental.example.com/?x=1', 'https://rental.example.com/#x', 'https://rental.example.com\\@evil.com', 'https://rental.example.com/a/b/c/d/e',
        'https://rental.example.com/../x', 'https://rental .example.com', "https://rental.\nexample.com", 'https://-a.example.com', 'https://a..example.com',
        'https://rental.example.com/rm_ab12cd34_' . str_repeat('x', 24), 'rental.example.com/x?rm_ab12cd34_geheim', 'http://10.0.0.1', 'http://192.168.1.2:8080',
        'javascript:alert(1)', 'https://' . str_repeat('a', 260) . '.example.com'] as $eingabe) {
        gleich(Rentalmanagement::adresseNormal($eingabe), null, 'abgelehnt: ' . json_encode($eingabe, JSON_UNESCAPED_UNICODE));
    }
    Config::set('rental.lokal_http', false);
    gleich(Rentalmanagement::adresseNormal('http://127.0.0.1:8080'), null, 'http auf Loopback nur mit rental.lokal_http');
    Config::set('rental.lokal_http', true);

    // ================================================================ Schlüssel
    pruefe(!Rentalmanagement::eingerichtet() && !Rentalmanagement::pruefen()['ok'] && Rentalmanagement::abgleichen()['code'] === 'nicht_eingerichtet' && $anfragen === [],
        'ohne Einrichtung: kein Prüfen, kein Abgleich, keine Anfrage');
    foreach (['abc', 'rm_ab12cd3_' . str_repeat('x', 24), 'rm_AB12CD34_' . str_repeat('x', 24), 'rm_ab12cd34_kurz', 'rm_ab12cd34_' . str_repeat('x', 129),
        "rm_ab12cd34_xxxxxxxxxxxxxxxxxxxxxxxx\r\nX-Eingeschleust: 1", 'mtma_' . str_repeat('a', 40), 'Bearer ' . $token] as $falsch) {
        $r = Rentalmanagement::einstellungenSpeichern($adresse, $falsch);
        pruefe(!$r['ok'] && !Settings::geheimnisHinterlegt(Settings::GEHEIM_RENTAL_TOKEN) && Settings::get(Rentalmanagement::ADRESSE) === null,
            'Schlüssel abgelehnt, nichts gespeichert: ' . json_encode(substr($falsch, 0, 30)));
        pruefe(!str_contains($r['message'], $falsch), 'die Meldung nennt den abgelehnten Schlüssel nicht');
    }
    pruefe(!Rentalmanagement::einstellungenSpeichern('', $token)['ok'] && !Settings::geheimnisHinterlegt(Settings::GEHEIM_RENTAL_TOKEN), 'Schlüssel ohne Adresse abgelehnt');
    pruefe(!Rentalmanagement::einstellungenSpeichern('http://rental.example.com', $token)['ok'], 'Adresse mit http abgelehnt');
    $r = Rentalmanagement::einstellungenSpeichern($adresse . '/api/open/v1/', $token);
    pruefe($r['ok'] && empty($r['warnung']), 'Adresse und Schlüssel gespeichert: ' . $r['message']);
    $abgelegt = (string) Settings::get(Settings::GEHEIM_RENTAL_TOKEN, '');
    pruefe($abgelegt !== '' && !str_contains($abgelegt, $token) && !str_contains($abgelegt, 'ab12cd34'), 'Schlüssel verschlüsselt abgelegt');
    gleich(Crypto::decrypt($abgelegt), $token, 'Schlüssel entschlüsselbar');
    gleich([Settings::get(Rentalmanagement::ADRESSE), Settings::BINDUNG[Settings::GEHEIM_RENTAL_TOKEN] ?? null, Settings::ZIEL[Settings::GEHEIM_RENTAL_TOKEN] ?? null],
        [$adresse, 'rental.token_fuer', ['rental.adresse']], 'Adresse ohne /api/open/v1; Bindung an rental.adresse (Settings::BINDUNG, ZIEL)');
    pruefe((string) Settings::get('rental.token_fuer', '') !== '' && Settings::bindungPasst(Settings::GEHEIM_RENTAL_TOKEN), 'Schlüssel an die Adresse gebunden');
    gleich([Rentalmanagement::tokenZustand(), Rentalmanagement::praefix(), Rentalmanagement::eingerichtet()], ['hinterlegt', 'rm_ab12cd34', true], 'Zustand, Präfix, eingerichtet');
    $zustand = (string) json_encode(Rentalmanagement::zustand());
    pruefe(!str_contains($zustand, substr($token, 12)) && str_contains($zustand, 'rm_ab12cd34'), 'Zustand für die Seite: nur das Präfix, nie das Geheimnis');
    pruefe(Rentalmanagement::einstellungenSpeichern($adresse, '')['ok'] && Crypto::decrypt((string) Settings::get(Settings::GEHEIM_RENTAL_TOKEN)) === $token, 'leerer Schlüssel behält den alten');
    // An der Oberfläche vorbei umgestellt: der Schlüssel geht nicht an die neue Adresse.
    Settings::put(Rentalmanagement::ADRESSE, 'https://fremd.' . $kennung . '.example');
    gleich([Rentalmanagement::tokenZustand(), Rentalmanagement::praefix(), Rentalmanagement::eingerichtet()], ['andere_adresse', '', false],
        'Adresse an der Oberfläche vorbei umgestellt: Schlüssel gilt nicht, kein Präfix, nicht eingerichtet');
    $n = count($anfragen);
    pruefe(!Rentalmanagement::pruefen()['ok'] && count($anfragen) === $n, '… und keine Anfrage an die fremde Adresse');
    Settings::put(Rentalmanagement::ADRESSE, $adresse);
    pruefe(Rentalmanagement::tokenZustand() === 'hinterlegt', 'zurückgestellt: Schlüssel gilt wieder');
    $r = Rentalmanagement::einstellungenSpeichern('https://neu.' . $kennung . '.example', '');
    pruefe($r['ok'] && !empty($r['warnung']) && !Settings::geheimnisHinterlegt(Settings::GEHEIM_RENTAL_TOKEN) && str_contains($r['message'], 'neu eintragen'),
        'neue Adresse ohne neuen Schlüssel: Schlüssel entfernt, Warnung');
    pruefe(Rentalmanagement::einstellungenSpeichern($adresse, $token)['ok'] && Rentalmanagement::eingerichtet(), 'wieder eingetragen');
    pruefe(Rentalmanagement::einstellungenSpeichern($adresse, '-')['ok'] && !Settings::geheimnisHinterlegt(Settings::GEHEIM_RENTAL_TOKEN)
        && Settings::get(Rentalmanagement::ADRESSE) === $adresse, '„-“ entfernt nur den Schlüssel');
    pruefe(Rentalmanagement::einstellungenSpeichern('', '')['ok'] && Settings::get(Rentalmanagement::ADRESSE) === null, 'leere Adresse: Anbindung entfernt');
    pruefe(Rentalmanagement::einstellungenSpeichern($adresse, $token)['ok'], 'eingerichtet für die weiteren Prüfungen');
    $audit = Database::select("SELECT details FROM audit_log WHERE action = 'einstellungen.rental' ORDER BY id");
    $auditText = (string) json_encode($audit);
    pruefe(count($audit) >= 7 && !str_contains($auditText, substr($token, 12)) && !str_contains($auditText, 'ab12cd34'), 'Audit einstellungen.rental ohne Schlüssel und Präfix');
    gleich(json_decode((string) end($audit)['details'], true), ['adresse' => $adresse, 'schluessel' => 'gesetzt'], 'Audit nur Adresse und Stand des Schlüssels');

    // ================================================================ Routen und Parameter
    $n = count($anfragen);
    foreach ([['projects/abc', []], ['projects/0', []], ['projects/01', []], ['firms/87/contacts', []], ['quotes/5', []], ['me/', []], ['../me', []],
        ['projects?limit=1', []], ['users', []], ['PROJECTS', []], ['projects/{id}', []], ['projects/12345678901', []], ['', []],
        ['projects', ['limit' => '201']], ['projects', ['limit' => '0']], ['projects', ['search' => 'x']], ['quotes', ['kind' => 'offer']],
        ['firms/87', ['expand' => 'all']], ['projects', ['cursor' => 'a/b']], ['projects', ['changed_since' => '2026-01-01']], ['me', ['limit' => '1']],
        ['projects', ['limit' => 5]], ['projects', ['archived' => 'ja']], ['projects/412', ['expand' => 'contacts']], ['quotes', ['archived' => 'all']]] as [$pfad, $parameter]) {
        $logik = false;
        try {
            $holen($pfad, $parameter);
        } catch (LogicException) {
            $logik = true;
        } catch (Throwable) {
            $logik = false;
        }
        pruefe($logik, 'nicht in der Liste: ' . $pfad . ' ' . json_encode($parameter));
    }
    gleich(count($anfragen), $n, 'nichts außerhalb der Liste ging ins Netz');

    // ================================================================ Form der Anfragen, Takt
    $geschlafen = [];
    $antwort = $holen('projects', ['limit' => '200', 'archived' => 'all']);
    $a = end($anfragen);
    gleich([$a['methode'], $a['url']], ['GET', $adresse . '/api/open/v1/projects?limit=200&archived=all'], 'GET auf die Adresse mit /api/open/v1');
    gleich([$a['optionen']['kopf']['Authorization'] ?? null, $a['optionen']['kopf']['Accept'] ?? null, $a['optionen']['max'] ?? null],
        ['Bearer ' . $token, 'application/json', Rentalmanagement::MAX_ANTWORT], 'Bearer-Schlüssel, Accept JSON, höchstens 1 MiB');
    pruefe(($a['optionen']['zeit'] ?? 99) <= Rentalmanagement::ZEIT && ($a['optionen']['verbindung'] ?? 99) <= 5 && !isset($a['optionen']['rumpf']), 'Frist je Anfrage, kein Rumpf');
    pruefe(count($antwort['data'] ?? []) === 4, 'Antwort als JSON-Objekt');
    $holen('me');
    $holen('me');
    gleich($geschlafen, [0.25, 0.25], 'Takt: höchstens vier Anfragen je Sekunde (gewartet wird außerhalb der Sperre)');
    $taktDatei = APP_ROOT . '/storage/cache/rentalmanagement.lock';
    file_put_contents($taktDatei, sprintf('%.6F', $t + 2.0));
    $n = count($anfragen);
    $e = $fehler(static fn () => $holen('me'));
    pruefe($e !== null && $e->fehlercode === 'takt' && count($anfragen) === $n, 'Takt: wer länger als zwei Sekunden warten müsste, bekommt eine Meldung, keine Anfrage');
    $t += 3.0;

    // ================================================================ Fehlerantworten
    $faelle = [
        ['me', $json(401, ['detail' => $geheim, 'code' => 'unauthorized']), 'unauthorized', 'lehnt den Schlüssel ab'],
        ['me', $json(403, ['detail' => $geheim, 'code' => 'disabled']), 'disabled', 'ausgeschaltet'],
        ['projects', $json(403, ['detail' => $geheim, 'code' => 'scope_missing']), 'scope_missing', 'der Scope projects:read'],
        ['quotes', $json(403, ['detail' => $geheim, 'code' => 'scope_missing']), 'scope_missing', 'der Scope quotes:read'],
        ['me', $json(403, ['detail' => $geheim, 'code' => 'ip_blocked']), 'ip_blocked', 'verweigert den Zugriff (HTTP 403)'],
        ['me', $json(403, ['detail' => $geheim, 'code' => 'Böser Code!']), 'verweigert', 'verweigert den Zugriff'],
        ['projects/412', $json(404, ['detail' => $geheim, 'code' => 'not_found']), 'not_found', 'nicht (mehr) vorhanden'],
        ['projects', $json(404, ['detail' => $geheim, 'code' => 'not_found']), 'keine_route', 'kennt diese Abfrage nicht'],
        ['me', ['ok' => true, 'status' => 404, 'rumpf' => '<html>' . $geheim . '</html>', 'fehler' => ''], 'keine_schnittstelle', 'stimmt die Adresse'],
        ['me', ['ok' => true, 'status' => 302, 'rumpf' => $geheim, 'fehler' => ''], 'umleitung', 'leitet um'],
        ['me', $json(429, ['detail' => $geheim, 'code' => 'rate_limited'], ['retry-after' => '7200']), 'rate_limited', 'Tageskontingent'],
        ['me', $json(400, ['detail' => $geheim, 'code' => 'validation']), 'validation', 'lehnt die Anfrage ab (HTTP 400)'],
        ['me', $json(422, ['detail' => $geheim]), 'validation', 'lehnt die Anfrage ab (HTTP 422)'],
        ['me', $json(503, ['detail' => $geheim, 'code' => 'busy']), 'busy', 'ausgelastet'],
        ['me', $json(500, ['detail' => $geheim]), 'server', 'Serverfehler (HTTP 500)'],
        ['me', $json(418, ['detail' => $geheim]), 'abgelehnt', 'lehnt die Anfrage ab (HTTP 418)'],
        ['me', $json(204, ['detail' => $geheim]), 'unerwartet', 'nicht wie erwartet. (HTTP 204)'],
        ['me', ['ok' => true, 'status' => 200, 'rumpf' => '<html>' . $geheim . '</html>', 'fehler' => ''], 'kein_json', 'nicht mit JSON'],
        ['me', $json(200, [1, 2, $geheim]), 'kein_json', 'nicht mit JSON'],
        ['me', ['ok' => true, 'status' => 200, 'rumpf' => '{"detail":"' . $geheim, 'fehler' => ''], 'kein_json', 'nicht mit JSON'],
        ['me', ['ok' => false, 'status' => 200, 'rumpf' => '', 'fehler' => 'zu groß', 'nummer' => Http::ZU_GROSS], 'zu_gross', 'zu groß (über 1 MiB)'],
        ['me', ['ok' => false, 'status' => 0, 'rumpf' => '', 'fehler' => 'Connection refused ' . $geheim], 'netz', 'nicht erreichbar'],
    ];
    foreach ($faelle as [$pfad, $vor, $code, $text]) {
        $vorbereitet = [$vor];
        $n = count($anfragen);
        $e = $fehler(static fn () => $holen($pfad));
        pruefe($e !== null && $e->fehlercode === $code && str_contains($e->getMessage(), $text) && count($anfragen) === $n + 1,
            'HTTP ' . $vor['status'] . ' ' . $code . ' → „' . $text . '“, genau eine Anfrage' . ($e !== null ? ' (' . $e->fehlercode . ': ' . $e->getMessage() . ')' : ''));
        $vorbereitet = [];
    }
    // 429 mit kurzem Retry-After: einmal abgewartet, dann noch einmal
    $geschlafen = [];
    $vorbereitet = [$json(429, ['detail' => $geheim, 'code' => 'rate_limited'], ['retry-after' => '2'])];
    $n = count($anfragen);
    $me = $holen('me');
    pruefe(($me['prefix'] ?? '') === 'ab12cd34' && count($anfragen) === $n + 2 && in_array(2.0, $geschlafen, true), '429 mit Retry-After 2: einmal abgewartet, zweite Anfrage gelingt');
    $vorbereitet = [$json(429, ['code' => 'rate_limited'], ['retry-after' => '1']), $json(429, ['code' => 'rate_limited'], ['retry-after' => '1'])];
    $n = count($anfragen);
    $e = $fehler(static fn () => $holen('me'));
    pruefe($e !== null && str_contains($e->getMessage(), 'gerade zu viele Anfragen') && count($anfragen) === $n + 2, '429 zweimal: nach einem Neuversuch Schluss');
    $vorbereitet = [$json(429, ['code' => 'rate_limited'], ['retry-after' => '6'])];
    $n = count($anfragen);
    $e = $fehler(static fn () => $holen('me'));
    pruefe($e !== null && count($anfragen) === $n + 1 && str_contains($e->getMessage(), 'Tageskontingent'), '429 mit Retry-After über fünf Sekunden: nicht abgewartet');
    $vorbereitet = [];
    foreach ($meldungen as $m) {
        pruefe(!str_contains($m, $geheim) && !str_contains($m, 'ab12cd34') && !str_contains($m, $token), 'Meldung ohne detail und ohne Schlüssel: ' . mb_substr($m, 0, 60));
    }

    // ================================================================ Prüfen
    $r = Rentalmanagement::pruefen();
    pruefe($r['ok'] && str_contains($r['message'], 'Verbunden mit Rentalmanagement 0.4.143') && str_contains($r['message'], 'mit Ansprechpartnern') && $r['warnungen'] === [],
        'Prüfen: verbunden, alles lesbar, keine Warnung – ' . $r['message']);
    $gemerkt = (string) Settings::get(Rentalmanagement::PRUEFUNG, '');
    $p = json_decode($gemerkt, true);
    pruefe(is_array($p) && $p['fuer'] === Rentalmanagement::fuer() && $p['fehlt'] === [] && $p['je_tag_rest'] === 9876 && $p['je_tag'] === 10000
        && !str_contains($gemerkt, 'Erika') && !str_contains($gemerkt, 'eventworx'), 'Prüfung gemerkt: für Adresse und Präfix, Kontingent, ohne Namen und fremde Felder');
    pruefe(Rentalmanagement::zustand()['pruefung'] !== null, 'Zustand zeigt die Prüfung');
    $pruefen = static function (array $zusatz) use (&$schalter, $token, $geheim): array {
        $schalter = $zusatz + ['token' => $token, 'geheim' => $geheim];
        $r = Rentalmanagement::pruefen();
        $schalter = ['token' => $token, 'geheim' => $geheim];
        return $r;
    };
    $r = $pruefen(['partner' => true]);
    pruefe(!$r['ok'] && str_contains($r['message'], 'Partner-Schlüssel') && Settings::get(Rentalmanagement::PRUEFUNG) === $gemerkt, 'Partner-Schlüssel abgelehnt, nicht gemerkt');
    $r = $pruefen(['technisch' => false]);
    pruefe($r['ok'] && str_contains(implode(' ', $r['warnungen']), 'Schlüssel einer Person'), 'Schlüssel einer Person: Warnung');
    $r = $pruefen(['scopes' => ['firms:read', 'projects:read', 'quotes:read']]);
    pruefe($r['ok'] && str_contains(implode(' ', $r['warnungen']), 'firms:contacts') && !str_contains($r['message'], 'mit Ansprechpartnern'), 'ohne firms:contacts: Warnung');
    $r = $pruefen(['feldrechte' => ['preise.sehen', 'personal.sehen']]);
    pruefe($r['ok'] && str_contains(implode(' ', $r['warnungen']), 'Preise oder den Einkauf'), 'Feldrecht „Preise“: Warnung');
    $r = $pruefen(['wirksam' => ['firms:contacts', 'firms:read', 'projects:read']]);
    pruefe(!$r['ok'] && str_contains($r['message'], 'fehlt für den Übergabebericht: quotes:read') && str_contains(implode(' ', $r['warnungen']), 'ohne das Recht dazu (wirkt nicht): quotes:read'),
        'Scope ohne Recht: fehlt und wirkt nicht – ' . $r['message']);
    $r = $pruefen(['abgeschaltet' => true]);
    pruefe(!$r['ok'] && str_contains($r['message'], 'ausgeschaltet') && !str_contains($r['message'], $geheim), 'Schnittstelle ausgeschaltet');
    $r = $pruefen(['token' => 'rm_ab12cd34_anderer' . str_repeat('x', 20)]);
    pruefe(!$r['ok'] && str_contains($r['message'], 'lehnt den Schlüssel ab'), 'Schlüssel abgelehnt (401)');
    $sperre(true);
    Settings::forget(Rentalmanagement::PRUEFUNG);
    pruefe(Rentalmanagement::pruefen()['ok'] && Settings::get(Rentalmanagement::PRUEFUNG) === null, 'während eines Updates: geprüft, aber nicht gemerkt');
    $sperre(false);
    pruefe(Rentalmanagement::pruefen()['ok'] && Settings::get(Rentalmanagement::PRUEFUNG) !== null, 'danach wieder gemerkt');
    $ausgewertet = Rentalmanagement::meAuswerten(['name' => 'Erika', 'technical' => true, 'scopes' => ['projects:read', 'x', 'a:b:c', 'firms:read', 'quotes:read', 'projects:read'],
        'field_rights' => ['personal.sehen', '<b>'], 'limits' => ['per_day' => -5, 'per_second' => 5], 'app_version' => '<script>', 'expires_at' => '2027-01-01T00:00:00+01:00']);
    gleich([$ausgewertet['scopes'], $ausgewertet['wirksam'], $ausgewertet['personal'], $ausgewertet['je_tag'], $ausgewertet['version'], $ausgewertet['ablauf'], isset($ausgewertet['name'])],
        [['firms:read', 'projects:read', 'quotes:read'], ['firms:read', 'projects:read', 'quotes:read'], true, null, '', '2026-12-31T23:00:00+00:00', false],
        'meAuswerten: Listen nur nach Muster, ohne effective_scopes gilt der Schlüssel, kein Name');

    // ================================================================ Merkliste
    // Viele Projekte: drei Seiten zu 200.
    for ($i = 1; $i <= 450; $i++) {
        $daten['projects'][] = ['id' => 10000 + $i, 'number' => 'P-9' . str_pad((string) $i, 3, '0', STR_PAD_LEFT), 'title' => 'Füllprojekt ' . $i, 'customer_id' => 91,
            'stage' => 'lead', 'stage_label' => 'Anfrage', 'starts_on' => null, 'ends_on' => null, 'external_po' => null, 'archived' => $i % 2 === 0, 'updated_at' => '2026-01-01T10:00:00Z'];
    }
    $daten['projects'][] = ['id' => 'abc', 'number' => 'P-X', 'title' => 'ohne Kennung', 'archived' => false, 'updated_at' => '2026-01-01T10:00:00Z'];
    $daten['projects'][] = ['id' => '412', 'number' => 'P-0', 'title' => 'Kennung als Text', 'archived' => false, 'updated_at' => '2026-01-01T10:00:00Z'];
    $daten['quotes'][] = ['id' => 1300, 'number' => 'AN-1', 'kind' => 'offer', 'status' => 'draft', 'project_id' => 412, 'updated_at' => '2026-06-01T10:00:00Z'];
    $n = count($anfragen);
    $r = Rentalmanagement::abgleichen();
    $neu = array_slice($anfragen, $n);
    gleich([$r['ok'], $r['zahlen'] ?? null], [true, ['firmen' => 4, 'projekte' => 454, 'auftraege' => 3]], 'erster Abgleich: alles, auch archivierte – ' . $r['message']);
    pruefe(str_contains($r['message'], '3 Einträge ohne gültige Kennung übergangen'), 'Einträge ohne gültige Kennung (und ein Angebot) übergangen');
    $urls = array_map(static fn (array $a): string => substr($a['url'], strlen($adresse . '/api/open/v1/')), $neu);
    gleich(count($urls), 5, 'fünf Anfragen: Firmen, drei Seiten Projekte, Aufträge');
    pruefe(($urls[0] ?? '') === 'firms?limit=200&archived=all' && ($urls[1] ?? '') === 'projects?limit=200&archived=all' && str_contains($urls[2] ?? '', 'cursor=')
        && str_contains($urls[3] ?? '', 'cursor=') && ($urls[4] ?? '') === 'quotes?limit=200&kind=order', 'Reihenfolge, Cursor-Seiten, Aufträge nur kind=order: ' . implode(' | ', $urls));
    pruefe(!str_contains(implode('', $urls), 'changed_since'), 'erster Abgleich ohne changed_since');
    $seit = $seitWert();
    gleich(array_keys($seit), ['firms', 'projects', 'quotes'], 'Stand je Liste');
    pruefe(preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) ($seit['projects'] ?? '')) === 1
        && strtotime((string) $seit['projects']) <= (int) $t - Rentalmanagement::SICHERHEIT, 'changed_since mit Sicherheitsabstand vor dem Beginn');
    pruefe(Settings::get(Rentalmanagement::VOLL_AM) !== null && Settings::get(Rentalmanagement::MERKLISTE_FUER) === Rentalmanagement::fuer() && !Rentalmanagement::abgleichFaellig(),
        'ganz gelesen, für Adresse und Präfix, nicht fällig');
    $f87 = Database::first("SELECT * FROM rm_firmen WHERE rm_id = '87'");
    gleich([$f87['nummer'], json_decode((string) $f87['fruehere_nummern'], true), $f87['name'], (int) $f87['kunde'], (int) $f87['archiviert'], $f87['geaendert_am']],
        ['KO-1004', ['KO-1077'], 'Muster Events GmbH & Co. KG', 1, 0, '2026-05-02T09:00:00+00:00'], 'Firma in der Merkliste');
    gleich(Database::scalar("SELECT name FROM rm_firmen WHERE rm_id = '95'"), 'KO-1020', 'Person ohne Feldrecht „Personal“: wie geliefert (die Nummer statt des Namens)');
    $merkText = (string) json_encode([Database::select('SELECT * FROM rm_firmen'), Database::select('SELECT * FROM rm_projekte WHERE LENGTH(rm_id) < 5'), Database::select('SELECT * FROM rm_auftraege')]);
    foreach (['Musterstraße', 'Geheimweg', 'Lagerweg', '+49', '@example.org', 'Erika', 'DE000000001'] as $nicht) {
        pruefe(!str_contains($merkText, $nicht), 'keine Anschriften, Kontaktwege, Ansprechpartner in der Merkliste: ' . $nicht);
    }
    $a1207 = Database::first("SELECT * FROM rm_auftraege WHERE rm_id = '1207'");
    $a1210 = Database::first("SELECT * FROM rm_auftraege WHERE rm_id = '1210'");
    gleich([$a1207['von'], $a1207['bis'], $a1207['projekt_id'], $a1207['status'], $a1207['referenz']],
        ['2026-07-11T06:00:00+00:00', '2026-07-13T16:00:00+00:00', '412', 'confirmed', '4500012345'], 'Mietzeit im Sommer: Ortszeit mit falschem „Z“ → UTC −2 h');
    gleich([$a1210['von'], $a1210['bis']], ['2026-10-23T06:00:00+00:00', '2026-10-25T19:00:00+00:00'], 'Mietzeit über die Zeitumstellung: Ende im Winter → UTC −1 h');
    gleich([Rentalmanagement::ortszeit('2026-01-15T08:00:00Z'), Rentalmanagement::ortszeit('2026-01-15T08:00'), Rentalmanagement::ortszeit('2026-01-15'),
        Rentalmanagement::ortszeit(null), Rentalmanagement::ortszeit('2026-01-15T08:00:00+05:00')],
        ['2026-01-15T07:00:00+00:00', '2026-01-15T07:00:00+00:00', null, null, null], 'ortszeit(): Winter, ohne „Z“, nur Tag, leer, mit Versatz');
    $p412 = Database::first("SELECT * FROM rm_projekte WHERE rm_id = '412'");
    gleich([$p412['nummer'], $p412['titel'], $p412['firma_id'], $p412['stand'], $p412['stand_text'], $p412['von'], $p412['bis'], $p412['bestellnummer']],
        ['P-1042', 'Sommerfestival 2026', '87', 'ordered', 'beauftragt', '2026-07-10', '2026-07-14', '4500012345'], 'Projekt in der Merkliste');

    // Danach nur Geändertes.
    $n = count($anfragen);
    $r = Rentalmanagement::abgleichen();
    $urls = array_map(static fn (array $a): string => (string) parse_url($a['url'], PHP_URL_QUERY), array_slice($anfragen, $n));
    pruefe($r['ok'] && ($r['geaendert'] ?? -1) === 0 && count($urls) === 3, 'zweiter Abgleich: drei Anfragen, nichts geändert');
    pruefe(str_contains($urls[1] ?? '', 'changed_since=' . rawurlencode((string) $seit['projects'])) && str_contains($urls[0] ?? '', 'changed_since=')
        && str_contains($urls[2] ?? '', 'changed_since='), 'zweiter Abgleich mit changed_since je Liste');
    foreach ($daten['projects'] as &$z) {
        if ($z['id'] === 412) {
            $z['title'] = 'Sommerfestival 2026 – Hauptbühne';
            $z['updated_at'] = gmdate('Y-m-d\TH:i:s\Z', (int) $t);
        }
    }
    unset($z);
    $daten['projects'] = array_values(array_filter($daten['projects'], static fn (array $z): bool => $z['id'] !== 420));
    $r = Rentalmanagement::abgleichen();
    pruefe($r['ok'] && ($r['geaendert'] ?? 0) === 1 && Database::scalar("SELECT titel FROM rm_projekte WHERE rm_id = '412'") === 'Sommerfestival 2026 – Hauptbühne',
        'geändertes Projekt nachgezogen');
    pruefe(in_array('420', $zeilen('rm_projekte'), true), 'nur Geändertes: ein dort weggefallenes Projekt bleibt bis zum ganzen Abgleich');
    $daten['projects'] = array_values(array_filter($daten['projects'], static fn (array $z): bool => !is_int($z['id']) || $z['id'] < 10000));
    $n = count($anfragen);
    $r = Rentalmanagement::abgleichen(true);
    $urls = implode(' ', array_map(static fn (array $a): string => $a['url'], array_slice($anfragen, $n)));
    gleich([$r['ok'], $r['zahlen'] ?? null, str_contains($urls, 'changed_since')], [true, ['firmen' => 4, 'projekte' => 3, 'auftraege' => 3], false],
        'ganz neu („voll“): Weggefallenes ist weg');
    $daten = rentalDaten();
    Settings::put(Rentalmanagement::VOLL_AM, gmdate('c', time() - Rentalmanagement::VOLL_ALTER - 60));
    $n = count($anfragen);
    $r = Rentalmanagement::abgleichen();
    $urls = implode(' ', array_map(static fn (array $a): string => $a['url'], array_slice($anfragen, $n)));
    pruefe($r['ok'] && !str_contains($urls, 'changed_since') && ($r['zahlen']['projekte'] ?? 0) === 4, 'nach VOLL_ALTER von selbst ganz neu');
    Settings::put(Rentalmanagement::ABGLEICH_AM, gmdate('c', time() - Rentalmanagement::ABGLEICH_ALTER - 5));
    pruefe(Rentalmanagement::abgleichFaellig(), 'älter als zehn Minuten: fällig');
    $n = count($anfragen);
    pruefe(Rentalmanagement::abgleichenWennFaellig() === null && count($anfragen) === $n + 3 && !Rentalmanagement::abgleichFaellig(), 'vor einer Suche abgeglichen, wenn fällig');
    $n = count($anfragen);
    pruefe(Rentalmanagement::abgleichenWennFaellig() === null && count($anfragen) === $n, 'nicht fällig: keine Anfrage');

    // Fehler mitten im Abgleich
    $vorbereitet = [$json(200, ['data' => [], 'next_cursor' => null]), $json(200, ['data' => [], 'next_cursor' => 'a/b'])];
    $r = Rentalmanagement::abgleichen();
    pruefe(!$r['ok'] && $r['code'] === 'unerwartet' && str_contains($r['message'], 'Liste projects'), 'ungültiger Cursor: abgebrochen');
    $vorbereitet = [$json(200, ['data' => ['x' => 1], 'next_cursor' => null])];
    $r = Rentalmanagement::abgleichen();
    pruefe(!$r['ok'] && $r['code'] === 'unerwartet', 'data keine Liste: abgebrochen');
    $vorbereitet = [$json(200, ['data' => [], 'next_cursor' => null]), $json(200, ['data' => [], 'next_cursor' => 'c1']), $json(200, ['data' => [], 'next_cursor' => 'c1'])];
    $r = Rentalmanagement::abgleichen();
    pruefe(!$r['ok'] && $r['code'] === 'unerwartet', 'derselbe Cursor zweimal: abgebrochen statt im Kreis');
    $vorbereitet = [$json(200, ['data' => [], 'next_cursor' => null])];
    for ($i = 1; $i <= Rentalmanagement::MAX_SEITEN + 2; $i++) {
        $vorbereitet[] = $json(200, ['data' => [], 'next_cursor' => 'seite' . $i]);
    }
    $n = count($anfragen);
    $r = Rentalmanagement::abgleichen();
    pruefe(!$r['ok'] && $r['code'] === 'zu_viele' && count($anfragen) === $n + 1 + Rentalmanagement::MAX_SEITEN, 'höchstens MAX_SEITEN Seiten je Liste');
    $vorbereitet = [$json(403, ['detail' => $geheim, 'code' => 'scope_missing'])];
    $r = Rentalmanagement::abgleichen();
    pruefe(!$r['ok'] && $r['code'] === 'scope_missing' && !str_contains($r['message'], $geheim), 'Fehler der Schnittstelle: eigener Satz');
    $vorbereitet = [];
    $n = count($anfragen);
    $r = Rentalmanagement::abgleichen(false, -1.0);
    pruefe(!$r['ok'] && $r['code'] === 'frist' && count($anfragen) === $n, 'Frist abgelaufen: keine Anfrage');
    // Nur einer zur Zeit
    $innen = null;
    $beiAnfrage = static function (string $url) use (&$innen, &$beiAnfrage): void {
        $beiAnfrage = null;
        $innen = Rentalmanagement::abgleichen();
    };
    $r = Rentalmanagement::abgleichen();
    pruefe($r['ok'] && ($innen['code'] ?? '') === 'laeuft', 'ein zweiter Abgleich während des ersten: „läuft schon“ ohne Warten');
    $datenbank = [];
    foreach (['driver', 'path', 'host', 'port', 'database'] as $k) {
        $datenbank[$k] = Config::get('database.' . $k);
    }
    pruefe(!is_file(APP_ROOT . '/storage/cache/rental-abgleich-' . substr(hash('sha256', (string) json_encode($datenbank)), 0, 24) . '.sperre'), 'Sperrdatei danach weg');
    // Schreibsperre eines Updates: vorher nichts, mittendrin nichts mehr
    Rentalmanagement::merklisteLeeren();
    $sperre(true);
    $n = count($anfragen);
    $r = Rentalmanagement::abgleichen();
    pruefe(!$r['ok'] && $r['code'] === 'wartung' && count($anfragen) === $n && Rentalmanagement::merkliste() === ['firmen' => 0, 'projekte' => 0, 'auftraege' => 0],
        'Schreibsperre vor dem Abgleich: keine Anfrage, nichts geschrieben');
    $sperre(false);
    $beiAnfrage = static function (string $url) use ($sperre, &$beiAnfrage): void {
        if (str_contains($url, '/projects?')) {
            $beiAnfrage = null;
            $sperre(true);
        }
    };
    $r = Rentalmanagement::abgleichen();
    $sperre(false);
    pruefe(!$r['ok'] && $r['code'] === 'wartung' && Rentalmanagement::merkliste() === ['firmen' => 4, 'projekte' => 0, 'auftraege' => 0]
        && array_keys($seitWert()) === ['firms'] && Settings::get(Rentalmanagement::ABGLEICH_AM) === null,
        'Schreibsperre mitten im Abgleich: die Seite danach nicht geschrieben, Stand der Liste bleibt');
    $r = Rentalmanagement::abgleichen();
    pruefe($r['ok'] && Rentalmanagement::merkliste() === ['firmen' => 4, 'projekte' => 4, 'auftraege' => 3], 'nach dem Update: weiter');
    // Neue Adresse (oder neuer Schlüssel): Merkliste und Prüfung gehören zum alten Zugang
    Rentalmanagement::pruefen();
    pruefe(Rentalmanagement::einstellungenSpeichern($adresse, 'rm_ff00ff00_' . str_repeat('y', 32))['ok'] && Rentalmanagement::merkliste()['projekte'] === 0
        && Settings::get(Rentalmanagement::PRUEFUNG) === null, 'neuer Schlüssel: Merkliste und Prüfung geleert');
    pruefe(Rentalmanagement::einstellungenSpeichern($adresse, $token)['ok'] && Rentalmanagement::abgleichen()['ok'], 'alter Schlüssel, neu abgeglichen');
    // Neuer Schlüssel mitten im Abgleich (zweiter Reiter): nichts mehr übernommen – nie Einträge zweier Zugänge nebeneinander
    $beiAnfrage = static function (string $url) use ($adresse, &$beiAnfrage): void {
        if (str_contains($url, '/projects?')) {
            $beiAnfrage = null;
            Rentalmanagement::einstellungenSpeichern($adresse, 'rm_ff00ff00_' . str_repeat('y', 32));
        }
    };
    $n = count($anfragen);
    $r = Rentalmanagement::abgleichen(true);
    pruefe(!$r['ok'] && $r['code'] === 'zugang' && Rentalmanagement::merkliste() === ['firmen' => 0, 'projekte' => 0, 'auftraege' => 0]
        && count($anfragen) === $n + 2 && Settings::get(Rentalmanagement::ABGLEICH_AM) === null && Settings::get(Rentalmanagement::MERKLISTE_FUER) === null,
        'Schlüssel während des Abgleichs geändert: die Seite danach nicht geschrieben, keine weitere Anfrage, kein Stand');
    pruefe(Rentalmanagement::einstellungenSpeichern($adresse, $token)['ok'] && Rentalmanagement::abgleichen()['ok']
        && Rentalmanagement::merkliste() === ['firmen' => 4, 'projekte' => 4, 'auftraege' => 3], 'danach mit dem Zugang von vorn');
    Settings::put(Rentalmanagement::ADRESSE, 'https://fremd.' . $kennung . '.example');
    pruefe(Rentalmanagement::firma('87') === null, 'Merkliste für einen anderen Zugang: keine Firma');
    Settings::put(Rentalmanagement::ADRESSE, $adresse);

    // ================================================================ Suche
    $treffer = Rentalmanagement::projekteSuchen('P-1042');
    gleich([$treffer[0]['id'] ?? null, $treffer[0]['genau'] ?? null, $treffer[0]['auftraege'] ?? null, $treffer[0]['kunde'] ?? null, $treffer[0]['von'] ?? null],
        ['412', true, ['AU-260117', 'AU-260122'], 'Muster Events GmbH & Co. KG', '2026-07-10'], 'Suche nach Projektnummer');
    gleich(array_column(Rentalmanagement::projekteSuchen('au-260122'), 'id'), ['412'], 'Suche nach Auftragsnummer (Groß/Klein egal)');
    gleich(array_column(Rentalmanagement::projekteSuchen('KO-1004'), 'id'), ['412'], 'Suche nach KO-Nummer des Kunden – ohne archivierte');
    gleich(array_column(Rentalmanagement::projekteSuchen('KO-1004', true), 'id'), ['412', '398'], '… mit archivierten');
    gleich(array_column(Rentalmanagement::projekteSuchen('musterstadt'), 'id'), ['420'], 'Suche im Titel und Namen des Kunden');
    gleich([Rentalmanagement::projekteSuchen('%%'), Rentalmanagement::projekteSuchen('__')], [[], []], '„%“ und „_“ wörtlich');
    $e = $fehler(static fn () => Rentalmanagement::projekteSuchen(" x\u{200B} "));
    pruefe($e !== null && $e->fehlercode === 'suchtext', 'Suchtext unter zwei Zeichen (ohne Steuerzeichen): Meldung');
    $f = Rentalmanagement::firmenSuchen('ko-1077');
    gleich([$f[0]['id'] ?? null, $f[0]['genau'] ?? null, $f[0]['frueher'] ?? null], ['87', true, ['KO-1077']], 'Firmensuche über eine frühere KO-Nummer');
    gleich(array_column(Rentalmanagement::firmenSuchen('Bühnen'), 'id'), ['99'], 'Firmensuche findet archivierte');

    // ================================================================ Projekt laden
    $n = count($anfragen);
    $p = Rentalmanagement::projekt('412');
    gleich(array_map(static fn (array $a): string => substr($a['url'], strlen($adresse . '/api/open/v1/')), array_slice($anfragen, $n)),
        ['projects/412', 'firms/87?expand=contacts'], 'Projekt laden: Projekt und Kunde mit Ansprechpartnern');
    gleich($p['verweis'], ['projekt_id' => '412', 'nummer' => 'P-1042', 'host' => $adresse, 'firma_id' => '87'], 'Verweis');
    gleich($p['gruppen'], [
        'veranstaltung' => ['veranstaltung' => 'Sommerfestival 2026', 'auftrag_nr' => 'AU-260122', 'projekt_nr' => 'P-1042'],
        'kunde'         => ['firma' => 'Muster Events GmbH & Co. KG', 'anschrift' => "Musterstraße 1\n12345 Musterstadt", 'kundennummer' => 'KO-1004'],
        'zeitraum'      => ['zeitraum' => '10.07.2026 – 14.07.2026'],
    ], 'Gruppen: Auftrag ohne den stornierten, Rechnungsanschrift, KO-Nummer, Zeitraum des Projekts');
    gleich(array_map(static fn (array $a): array => [$a['ansprechpartner'], $a['telefon'], $a['email']], $p['ansprechpartner']),
        [['Produktion', '+49 170 1234567', 'erika.musterfrau@example.org'], ['Buchhaltung', '', 'buchhaltung@example.org'], ['', '+49 30 1234500', '']],
        'Ansprechpartner ohne Feldrecht „Personal“: Rolle statt Name, dazu die Firma allgemein');
    $text = (string) json_encode($p, JSON_UNESCAPED_UNICODE);
    foreach (['Geheimweg', 'Lagerweg', 'privat@example.org', '+49 30 9999999', 'Erika Musterfrau', 'DE000000001'] as $nicht) {
        pruefe(!str_contains($text, $nicht), 'nicht im geladenen Projekt: ' . $nicht);
    }
    $schalter['personal'] = true;
    $p = Rentalmanagement::projekt('412');
    gleich($p['ansprechpartner'][0]['ansprechpartner'] ?? null, 'Erika Musterfrau, Produktion', 'mit Feldrecht „Personal“: Name und Rolle');
    unset($schalter['personal']);
    $schalter['wirksam'] = ['firms:read', 'projects:read', 'quotes:read'];
    $p = Rentalmanagement::projekt('412');
    pruefe($p['ansprechpartner'] === [] && str_contains(implode(' ', $p['hinweise']), 'firms:contacts') && $p['gruppen']['kunde']['kundennummer'] === 'KO-1004',
        'ohne firms:contacts: Kunde ja, Ansprechpartner nein, mit Hinweis');
    unset($schalter['wirksam']);
    $p = Rentalmanagement::projekt('420');
    gleich([$p['gruppen']['veranstaltung']['auftrag_nr'], $p['gruppen']['zeitraum']['zeitraum'], $p['gruppen']['kunde']['anschrift']],
        ['AU-260130', 'Mietzeit 23.10.2026 – 25.10.2026', "Rathausplatz 2\n12345 Musterstadt"], 'Projekt ohne Tage: Mietzeit des Auftrags (Ortsdatum), Postanschrift');
    $p = Rentalmanagement::projekt('430');
    gleich([$p['gruppen']['kunde']['firma'], $p['gruppen']['kunde']['anschrift'], $p['gruppen']['zeitraum']['zeitraum']], ['KO-1020', '', '01.08.2026'],
        'Person als Kunde: nur die Privatanschrift → keine Anschrift; ein Tag');
    foreach ($daten['projects'] as &$z) {
        if ($z['id'] === 412) {
            $z['customer_id'] = 4711;
            $z['title'] = "Fest\u{202E}gnureffiL\nZeile2\u{0007}";
        }
    }
    unset($z);
    $p = Rentalmanagement::projekt('412');
    pruefe(str_contains(implode(' ', $p['hinweise']), 'nicht mehr') && $p['gruppen']['kunde'] === ['firma' => '', 'anschrift' => '', 'kundennummer' => '']
        && $p['verweis']['firma_id'] === '4711', 'Kunde dort weg (404): Hinweis, Kundendaten leer');
    gleich($p['gruppen']['veranstaltung']['veranstaltung'], 'Fest gnureffiL Zeile2', 'Steuer- und Richtungszeichen aus Texten entfernt');
    $daten = rentalDaten();
    $n = count($anfragen);
    foreach (['abc', '0', '-1', '412/../me', '99999999999'] as $falsch) {
        $e = $fehler(static fn () => Rentalmanagement::projekt($falsch));
        pruefe($e !== null && $e->fehlercode === 'id', 'ungültige Projektkennung ' . $falsch . ': Meldung');
    }
    gleich(count($anfragen), $n, '… ohne Anfrage');
    $e = $fehler(static fn () => Rentalmanagement::projekt('9999'));
    pruefe($e !== null && $e->fehlercode === 'not_found' && str_contains($e->getMessage(), 'nicht (mehr) vorhanden'), 'unbekanntes Projekt: 404 als Satz');
    $vorbereitet = [$json(200, ['id' => 413, 'number' => 'P-X'])];
    $e = $fehler(static fn () => Rentalmanagement::projekt('412'));
    pruefe($e !== null && $e->fehlercode === 'anderes_projekt', 'ein anderes Projekt als verlangt: abgelehnt');
    $vorbereitet = [];

    // ================================================================ PDF: Nummern aus den Verweisen
    $pdfBericht = static function (array $kopf): array {
        $inhalt = BerichtSchema::leer();
        $inhalt['kopf'] = array_replace($inhalt['kopf'], ['veranstaltung' => 'Sommerfestival 2026', 'datum' => '2026-07-10'], $kopf);
        return ['id' => 1, 'nummer' => 'UB-2026-0001', 'fassung' => 1, 'status' => 'abgeschlossen', 'inhalt' => $inhalt, 'inhalt_hash' => str_repeat('a', 64)];
    };
    $mit = BerichtPdf::erzeugen($pdfBericht(['auftrag_nr' => 'AU-1042', 'projekt_nr' => 'P-1042']), [], false);
    $aus = BerichtPdf::erzeugen($pdfBericht(['auftrag_nr' => '', 'projekt_nr' => '', 'eventworx' => ['nummer' => 'AU-1042'], 'rental' => ['nummer' => 'P-1042']]), [], false);
    $ohne = BerichtPdf::erzeugen($pdfBericht(['auftrag_nr' => '', 'projekt_nr' => '']), [], false);
    pruefe($mit === $aus && $mit !== $ohne, 'PDF: Auftrag aus kopf.eventworx und Projekt aus kopf.rental – dieselben Bytes wie eingetragen');
    $beides = BerichtPdf::erzeugen($pdfBericht(['auftrag_nr' => 'AU-1042', 'projekt_nr' => 'P-1042', 'eventworx' => ['nummer' => 'AU-9'], 'rental' => ['nummer' => 'P-9']]), [], false);
    gleich([$beides === $mit, BerichtPdf::ERZEUGER], [true, 'pm-pdf-2'], 'eingetragene Nummern gehen vor; ERZEUGER bleibt');

    // ================================================================ Kunden
    $kA = (int) KundenService::speichern(null, ['name' => 'Muster Events GmbH'])['id'];
    $kB = (int) KundenService::speichern(null, ['name' => 'Ganz Anders AG ' . $kennung])['id'];
    pruefe($kA > 0 && $kB > 0, 'zwei Kunden angelegt');
    $r = KundenService::rentalSuchen($kA, 'KO-1004');
    gleich([$r['ok'], $r['treffer'][0]['id'] ?? null, array_key_exists('verknuepft', $r['treffer'][0] ?? []) ? $r['treffer'][0]['verknuepft'] : 'fehlt'], [true, '87', null],
        'Firmensuche am Kunden');
    $r = KundenService::rentalVerknuepfen($kA, '87', false);
    $k = KundenService::find($kA);
    pruefe($r['ok'] && $k['rm_host'] === $adresse && $k['rm_firma_id'] === '87' && $k['rm_firma_name'] === 'Muster Events GmbH & Co. KG', 'ähnlicher Name: ohne Rückfrage verknüpft');
    gleich(json_decode((string) Database::scalar("SELECT details FROM audit_log WHERE action = 'kunden.rental_verknuepft' ORDER BY id DESC LIMIT 1"), true),
        ['kunde_id' => $kA, 'rm_firma_id' => '87'], 'Audit nur Kennungen');
    gleich(KundenService::rentalSuchen($kB, 'KO-1004')['treffer'][0]['verknuepft'] ?? null, 'Muster Events GmbH', 'Suche zeigt: schon bei einem anderen Kunden');
    gleich(KundenService::rentalSuchen($kA, 'KO-1004')['treffer'][0]['verknuepft'] ?? null, 'dieser', '… bzw. bei diesem');
    pruefe(!KundenService::rentalVerknuepfen($kB, '87', true)['ok'] && KundenService::find($kB)['rm_firma_id'] === null, 'eine Firma nur bei einem Kunden');
    $r = KundenService::rentalVerknuepfen($kB, '91', false);
    pruefe(!$r['ok'] && !empty($r['bestaetigen']) && str_contains($r['message'], 'Stadtmarketing') && KundenService::find($kB)['rm_firma_id'] === null,
        'anderer Name: Rückfrage, nichts verknüpft');
    pruefe(KundenService::rentalVerknuepfen($kB, '91', true)['ok'] && KundenService::find($kB)['rm_firma_id'] === '91', 'mit Bestätigung verknüpft');
    pruefe(str_contains(KundenService::rentalVerknuepfen($kA, '91', true)['message'], 'erst lösen'), 'ein Kunde nur mit einer Firma');
    pruefe(!KundenService::rentalVerknuepfen($kA, '9999', true)['ok'] && !KundenService::rentalVerknuepfen($kA, '87 OR 1=1', true)['ok'], 'Firma nicht in der Merkliste: abgelehnt');
    $doppelt = false;
    try {
        Database::update('kunden', $kA, ['rm_firma_id' => '91', 'rm_host' => $adresse]);
    } catch (PDOException) {
        $doppelt = true;
    }
    pruefe($doppelt && KundenService::find($kA)['rm_firma_id'] === '87', 'eindeutiger Index: eine Firma je Adresse nur einmal (auch an der Prüfung vorbei)');
    gleich((int) (KundenService::vorschlagFuerBericht(['rm_host' => $adresse, 'rm_firma_id' => '87', 'rm_nummer' => 'P-1042'])['kunde']['id'] ?? 0), $kA,
        'Vorschlag für einen Bericht mit einem Projekt der Firma');
    pruefe(KundenService::vorschlagFuerBericht(['rm_host' => 'https://anders.example', 'rm_firma_id' => '87']) === null
        && KundenService::vorschlagFuerBericht(['rm_host' => $adresse, 'rm_firma_id' => '95']) === null, 'kein Vorschlag von einer anderen Adresse oder Firma');
    $firma = KundenService::rentalFirma(KundenService::find($kA));
    gleich([$firma['nummer'] ?? null, $firma['in_merkliste'] ?? null, $firma['andere_adresse'] ?? null], ['KO-1004', true, false], 'verknüpfte Firma mit Nummer aus der Merkliste');
    // Ohne „berichte.rental“
    $rolle = (int) BenutzerService::rolleSpeichern(null, $kennung . ' Kunden', '', ['kunden.view', 'kunden.manage', 'berichte.view', 'berichte.manage'])['id'];
    $ohneKennwort = 'Pruefung-' . bin2hex(random_bytes(6)) . '!';
    $ohne = BenutzerService::anlegen($kennung . '-ohne', $ohneKennwort, (string) Database::scalar('SELECT role_key FROM roles WHERE id = ?', [$rolle]), false);
    alsBenutzer($ohne);
    pruefe(!KundenService::rentalSuchen($kA, 'KO-1004')['ok'] && !KundenService::rentalVerknuepfen($kA, '91', true)['ok'], 'ohne „berichte.rental“: weder suchen noch verknüpfen');
    alsBenutzer($admin);
    pruefe(KundenService::rentalLoesen($kB)['ok'] && KundenService::find($kB)['rm_firma_id'] === null && !KundenService::rentalLoesen($kB)['ok'], 'Lösen, ein zweites Mal nichts zu lösen');
    gleich(json_decode((string) Database::scalar("SELECT details FROM audit_log WHERE action = 'kunden.rental_geloest' ORDER BY id DESC LIMIT 1"), true),
        ['kunde_id' => $kB, 'rm_firma_id' => '91'], 'Audit beim Lösen nur Kennungen');

    // ================================================================ Migration 020
    $sql = (string) file_get_contents($wurzel . '/database/migrations/020_rentalmanagement.sql');
    pruefe(substr_count($sql, 'CREATE TABLE') === 3 && substr_count($sql, '){{ENGINE}}') === 3, 'Migration 020: drei Tabellen, je mit {{ENGINE}}');
    $teile = array_map('trim', explode(';--split', $sql));
    $typen = [];
    foreach ($teile as $teil) {
        if (preg_match('/CREATE TABLE (\w+) \((.*)\)\{\{ENGINE\}\}/s', $teil, $m) === 1) {
            foreach (preg_split('/,\s*\n/', trim($m[2])) as $spalte) {
                $w = preg_split('/\s+/', trim($spalte));
                $typen[$m[1] . '.' . $w[0]] = $w[1] ?? '';
            }
        } elseif (preg_match('/ALTER TABLE (\w+) ADD COLUMN (\w+) (\S+)/', $teil, $m) === 1) {
            $typen[$m[1] . '.' . $m[2]] = $m[3];
        }
    }
    foreach ($teile as $teil) {
        if (preg_match('/CREATE (?:UNIQUE )?INDEX \w+ ON (\w+) \(([^)]+)\)/', $teil, $m) === 1) {
            foreach (array_map('trim', explode(',', $m[2])) as $spalte) {
                $typ = $typen[$m[1] . '.' . $spalte] ?? null;
                if ($typ === null) {
                    // Spalten aus älteren Migrationen sind hier nicht indiziert.
                    pruefe(false, 'Index auf unbekannte Spalte ' . $m[1] . '.' . $spalte);
                    continue;
                }
                pruefe(preg_match('/^VARCHAR\((\d+)\)$/', $typ, $v) === 1 && (int) $v[1] <= 190, 'MySQL: indizierte Spalte ' . $m[1] . '.' . $spalte . ' ist ' . $typ);
            }
        }
    }
    pruefe(!str_contains($sql, 'REFERENCES') && !preg_match('/\bTEXT\b/', $sql), 'keine Fremdschlüssel, kein TEXT ohne Platzhalter');
    foreach (['planung', 'technik'] as $rolleKey) {
        gleich((int) Database::scalar("SELECT COUNT(*) FROM role_permissions rp JOIN roles r ON r.id = rp.role_id WHERE r.role_key = ? AND rp.permission = 'berichte.rental'", [$rolleKey]), 1,
            'Recht umgezogen: ' . $rolleKey . ' hat „berichte.rental“');
    }
    gleich((int) Database::scalar("SELECT COUNT(*) FROM role_permissions WHERE permission = 'berichte.eventworx'"), 0, 'kein „berichte.eventworx“ mehr');
    // Die letzten drei Anweisungen noch einmal auf einen Bestand mit Eventworx angewandt.
    $alt = (int) BenutzerService::rolleSpeichern(null, $kennung . ' Alt', '', ['berichte.view'])['id'];
    Database::insert('role_permissions', ['role_id' => $alt, 'permission' => 'berichte.eventworx']);
    foreach (['eventworx.host' => 'firma.eventworx.biz', 'eventworx.token_host' => 'firma.eventworx.biz', 'eventworx.token_enc' => 'verschluesselt'] as $s => $w) {
        Database::insert('settings', ['setting_key' => $s, 'setting_value' => $w]);
    }
    foreach (array_slice(array_values(array_filter($teile, static fn (string $s): bool => $s !== '')), -3) as $anweisung) {
        Database::execute((string) preg_replace('/^(--[^\n]*\n)+/', '', $anweisung));
    }
    gleich([(int) Database::scalar("SELECT COUNT(*) FROM role_permissions WHERE role_id = ? AND permission = 'berichte.rental'", [$alt]),
        (int) Database::scalar("SELECT COUNT(*) FROM role_permissions WHERE permission = 'berichte.eventworx'"),
        (int) Database::scalar("SELECT COUNT(*) FROM settings WHERE setting_key LIKE 'eventworx.%'")], [1, 0, 0],
        'Migration 020 auf einem Bestand: Recht umgezogen, Mandant und Token von Eventworx gelöscht');
    Settings::vergessen();

    // ================================================================ Demo
    $vorDemo = count($anfragen);
    Config::set('app.demo', true);
    $r = Rentalmanagement::pruefen();
    pruefe(Rentalmanagement::eingerichtet() && $r['ok'] && str_starts_with($r['message'], 'Demo-Modus (ohne Netz): '), 'Demo: eingerichtet, Prüfen ohne Netz');
    $r = Rentalmanagement::abgleichen(true);
    gleich([$r['ok'], $r['zahlen'] ?? null], [true, ['firmen' => 3, 'projekte' => 3, 'auftraege' => 3]], 'Demo: Merkliste aus erfundenen Daten');
    $p = Rentalmanagement::projekt('412');
    pruefe($p['gruppen']['veranstaltung']['projekt_nr'] === 'P-1042' && $p['gruppen']['veranstaltung']['auftrag_nr'] === 'AU-260122'
        && !str_contains((string) json_encode($p, JSON_UNESCAPED_UNICODE), 'Geheimweg'), 'Demo: Projekt P-1042 ohne Privatanschrift');
    gleich(count($anfragen), $vorDemo, 'Demo: keine Anfrage');
    Config::set('app.demo', false);
    gleich(Settings::get(Rentalmanagement::MERKLISTE_FUER), 'demo', 'Demo füllt die Merkliste für ihren eigenen Zugang');
    pruefe(Rentalmanagement::abgleichen()['ok'] && Rentalmanagement::merkliste() === ['firmen' => 4, 'projekte' => 4, 'auftraege' => 3], 'ohne Demo: wieder der echte Zugang (neu angefangen)');

    // ================================================================ HTTP
    $rmPort = freierPort();
    $pmPort = freierPort();
    $rmOrdner = $ordner . '/rm';
    @mkdir($rmOrdner, 0700, true);
    $tokenHttp = 'rm_ab12cd34_' . bin2hex(random_bytes(16));
    file_put_contents($rmOrdner . '/token', $tokenHttp);
    file_put_contents($rmOrdner . '/schalter.json', json_encode(['geheim' => $geheim]));
    hintergrund([PHP_BINARY, '-S', '127.0.0.1:' . $rmPort, $wurzel . '/tests/hilfen/rental-attrappe.php'], ['RM_ATTRAPPE_ORDNER' => $rmOrdner]);
    @mkdir($ordner . '/sitzungen', 0700, true);
    $serverFehler = $ordner . '/server-fehler.log';
    hintergrund([PHP_BINARY, '-d', 'session.save_path=' . $ordner . '/sitzungen', '-d', 'log_errors=1', '-d', 'display_errors=0',
        '-S', '127.0.0.1:' . $pmPort, '-t', $wurzel . '/public'], ['PHP_CLI_SERVER_WORKERS' => '4'], $serverFehler);
    for ($i = 0; $i < 50 && !(erreichbar('127.0.0.1', $rmPort) && erreichbar('127.0.0.1', $pmPort)); $i++) {
        usleep(100000);
    }
    pruefe(erreichbar('127.0.0.1', $rmPort) && erreichbar('127.0.0.1', $pmPort), 'PHP-Server und Attrappe von Rentalmanagement laufen');
    $basis = 'http://127.0.0.1:' . $pmPort;
    $anfrage = static function (string $dose, string $methode, string $pfad, array $felder = [], array $kopf = []) use ($basis): array {
        $c = curl_init($basis . $pfad);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEJAR => $dose, CURLOPT_COOKIEFILE => $dose,
            CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => array_merge(['Expect:'], $kopf)]);
        if ($methode === 'POST') {
            curl_setopt($c, CURLOPT_POST, true);
            curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($felder));
        }
        $antwort = (string) curl_exec($c);
        $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $laenge = (int) curl_getinfo($c, CURLINFO_HEADER_SIZE);
        curl_close($c);
        return ['status' => $status, 'kopf' => substr($antwort, 0, $laenge), 'text' => substr($antwort, $laenge)];
    };
    $meldung = static function (string $html): string {
        preg_match_all('/<div class="flash [a-z]+">([^<]*)<\/div>/', $html, $m);
        return html_entity_decode(implode(' ', $m[1]), ENT_QUOTES, 'UTF-8');
    };
    $csrf = static fn (string $html): string => preg_match('/name="_token" value="([^"]+)"/', $html, $m) === 1 ? $m[1] : '';
    $anmelden = static function (string $name, string $kennwort) use ($anfrage, $csrf, $ordner): array {
        $dose = (string) tempnam($ordner, 'dose-');
        $s = $anfrage($dose, 'GET', '/login');
        $anfrage($dose, 'POST', '/login', ['username' => $name, 'password' => $kennwort, '_token' => $csrf($s['text'])]);
        $s = $anfrage($dose, 'GET', '/system/einstellungen');
        return [$dose, $csrf($s['text']), $s];
    };
    $adminKennwort = 'Pruefung-' . bin2hex(random_bytes(6)) . '!';
    BenutzerService::anlegen($kennung . '-web', $adminKennwort, 'admin', false);
    [$dose, $tok, $seite] = $anmelden($kennung . '-web', $adminKennwort);
    pruefe($seite['status'] === 200 && str_contains($seite['text'], 'id="rental"') && str_contains($seite['text'], 'name="rental_schluessel"'), 'Einstellungen: Karte „Rentalmanagement“');
    pruefe(!str_contains($seite['text'], substr($token, 12)) && str_contains($seite['text'], 'rm_ab12cd34'), 'Karte zeigt nur das Präfix des Schlüssels');
    $rmAdresse = 'http://127.0.0.1:' . $rmPort;
    $r = $anfrage($dose, 'POST', '/system/einstellungen/rental', ['rental_adresse' => $rmAdresse . '/api/open/v1', 'rental_schluessel' => $tokenHttp]);
    Settings::vergessen();
    pruefe(in_array($r['status'], [302, 303], true) && Settings::get(Rentalmanagement::ADRESSE) === $adresse, 'ohne CSRF-Token: zurück, nichts gespeichert');
    $r = $anfrage($dose, 'POST', '/system/einstellungen/rental', ['_token' => $tok, 'rental_adresse' => $rmAdresse . '/api/open/v1', 'rental_schluessel' => $tokenHttp]);
    Settings::vergessen();
    pruefe(in_array($r['status'], [302, 303], true) && str_contains($r['kopf'], '/system/einstellungen#rental') && Settings::get(Rentalmanagement::ADRESSE) === $rmAdresse
        && Rentalmanagement::tokenZustand() === 'hinterlegt' && Rentalmanagement::merkliste()['projekte'] === 0, 'gespeichert (neuer Zugang: Merkliste geleert), zurück zur Karte');
    $s = $anfrage($dose, 'GET', '/system/einstellungen');
    pruefe(str_contains($meldung($s['text']), 'Rentalmanagement gespeichert.') && !str_contains($s['text'], substr($tokenHttp, 12)), 'Meldung, Schlüssel nicht in der Seite');
    $anfrage($dose, 'POST', '/system/einstellungen/rental/pruefen', ['_token' => $tok]);
    $s = $anfrage($dose, 'GET', '/system/einstellungen');
    pruefe(str_contains($meldung($s['text']), 'Verbunden mit Rentalmanagement 0.4.143'), 'Prüfen über die Oberfläche: ' . $meldung($s['text']));
    Settings::vergessen();
    pruefe((json_decode((string) Settings::get(Rentalmanagement::PRUEFUNG), true)['je_tag_rest'] ?? null) === 9876, 'Kontingent aus der Kopfzeile der Antwort (über den PHP-Server)');
    // Kopfzeilen der Antwort in Http selbst – mit curl und über Streams; nur die verlangten, Name ohne Groß/Klein
    $attrappeVorher = Http::$attrappe;
    Http::$attrappe = null;
    foreach ([false, true] as $ohne) {
        Http::$ohneCurl = $ohne;
        $a = Http::anfrage('GET', $rmAdresse . '/api/open/v1/me', ['kopf' => ['Authorization' => 'Bearer ' . $tokenHttp],
            'antwortkopf' => ['X-RateLimit-Remaining', 'retry-after'], 'zeit' => 5]);
        pruefe(($a['status'] ?? 0) === 200 && ($a['kopfzeilen']['x-ratelimit-remaining'] ?? null) === '9876' && !isset($a['kopfzeilen']['retry-after'])
            && !isset($a['kopfzeilen']['content-type']), 'Http liest nur die verlangten Kopfzeilen der Antwort (' . ($ohne ? 'ohne curl' : 'curl') . ')');
    }
    Http::$ohneCurl = false;
    Http::$attrappe = $attrappeVorher;
    $anfrage($dose, 'POST', '/system/einstellungen/rental/abgleichen', ['_token' => $tok]);
    $s = $anfrage($dose, 'GET', '/system/einstellungen');
    pruefe(str_contains($meldung($s['text']), 'Merkliste abgeglichen: 4 Firmen, 4 Projekte, 3 Aufträge'), 'Abgleichen über die Oberfläche: ' . $meldung($s['text']));
    // Kunde: Karte „Rentalmanagement“
    $frisch = static fn (int $id): array => Database::first('SELECT rm_host, rm_firma_id FROM kunden WHERE id = ?', [$id]) ?? [];
    $s = $anfrage($dose, 'GET', '/kunden/' . $kB . '?tab=stammdaten');
    pruefe($s['status'] === 200 && str_contains($s['text'], 'id="rental"') && str_contains($s['text'], 'action="/kunden/' . $kB . '/rental/suche"')
        && str_contains($s['text'], 'data-laeuft-seite'), 'Kunde: Karte mit Suche (data-laeuft-seite)');
    $r = $anfrage($dose, 'POST', '/kunden/' . $kB . '/rental/suche', ['_token' => $tok, 'q' => 'KO-1011']);
    pruefe($r['status'] === 200 && str_contains($r['text'], 'Stadtmarketing Musterstadt e. V.') && str_contains($r['text'], 'name="firma_id" value="91"')
        && stripos($r['kopf'], 'Cache-Control: no-store') !== false, 'Suche am Kunden: Treffer mit „verknüpfen“, nicht zwischengespeichert');
    $r = $anfrage($dose, 'POST', '/kunden/' . $kB . '/rental/verknuepfen', ['_token' => $tok, 'firma_id' => '91']);
    pruefe($r['status'] === 200 && str_contains($r['text'], 'id="rental-rueckfrage"') && $frisch($kB)['rm_firma_id'] === null, 'anderer Name: Rückfrage in der Antwort, nichts verknüpft');
    $r = $anfrage($dose, 'POST', '/kunden/' . $kB . '/rental/verknuepfen', ['_token' => $tok, 'firma_id' => '91', 'bestaetigt' => '1']);
    pruefe(in_array($r['status'], [302, 303], true) && $frisch($kB)['rm_firma_id'] === '91' && $frisch($kB)['rm_host'] === $rmAdresse, 'bestätigt: verknüpft');
    $s = $anfrage($dose, 'GET', '/kunden/' . $kB . '?tab=stammdaten');
    pruefe(str_contains($s['text'], 'Stadtmarketing Musterstadt e. V. (KO-1011)') && str_contains($s['text'], 'action="/kunden/' . $kB . '/rental/loesen"'), 'verknüpfte Firma mit Nummer und „Lösen“');
    $r = $anfrage($dose, 'POST', '/kunden/' . $kB . '/rental/loesen', []);
    pruefe(in_array($r['status'], [302, 303], true) && $frisch($kB)['rm_firma_id'] === '91', 'Lösen ohne CSRF-Token: nichts gelöst');
    $anfrage($dose, 'POST', '/kunden/' . $kB . '/rental/loesen', ['_token' => $tok]);
    pruefe($frisch($kB)['rm_firma_id'] === null, 'gelöst');
    // Bericht: Suche und Projekt als JSON
    $site = Database::insert('sites', ['name' => $kennung . ' Gelände', 'created_at' => gmdate('c')]);
    $bericht = (int) (BerichtService::anlegen($site, null, [])['id'] ?? 0);
    pruefe($bericht > 0, 'Bericht angelegt');
    $jsonKopf = ['Accept: application/json'];
    $r = $anfrage($dose, 'POST', '/berichte/' . $bericht . '/rental/suche', ['_token' => $tok, 'q' => 'P-1042'], $jsonKopf);
    $j = json_decode($r['text'], true);
    pruefe($r['status'] === 200 && ($j['ok'] ?? false) && ($j['treffer'][0]['nummer'] ?? '') === 'P-1042', 'Bericht: Suche nach P-1042');
    $r = $anfrage($dose, 'POST', '/berichte/' . $bericht . '/rental/suche', ['_token' => $tok, 'q' => 'x'], $jsonKopf);
    gleich($r['status'], 422, 'Suchtext zu kurz: 422');
    $r = $anfrage($dose, 'POST', '/berichte/' . $bericht . '/rental/projekt', ['_token' => $tok, 'projekt_id' => '412'], $jsonKopf);
    $j = json_decode($r['text'], true);
    pruefe($r['status'] === 200 && ($j['verweis']['nummer'] ?? '') === 'P-1042' && ($j['gruppen']['kunde']['kundennummer'] ?? '') === 'KO-1004'
        && !str_contains($r['text'], 'Geheimweg') && !str_contains($r['text'], 'private') && !isset($j['verweis']['firma_id']), 'Bericht: Projekt geladen, ohne Privates und ohne Firmen-Kennung');
    $r = $anfrage($dose, 'POST', '/berichte/' . $bericht . '/rental/projekt', ['_token' => $tok, 'projekt_id' => '9999'], $jsonKopf);
    $j = json_decode($r['text'], true);
    pruefe($r['status'] === 502 && str_contains((string) ($j['message'] ?? ''), 'nicht (mehr) vorhanden') && !str_contains($r['text'], 'Nicht gefunden.'), 'unbekanntes Projekt: 502 mit eigenem Satz');
    $r = $anfrage($dose, 'POST', '/berichte/' . $bericht . '/rental/projekt', ['projekt_id' => '412'], $jsonKopf);
    gleich($r['status'], 419, 'Projekt laden ohne CSRF-Token: 419');
    // Ohne Rechte
    [$doseOhne, $tokOhne] = $anmelden($kennung . '-ohne', $ohneKennwort);
    $s = $anfrage($doseOhne, 'GET', '/kunden/' . $kA . '?tab=stammdaten');
    $tokOhne = $csrf($s['text']);
    $r = $anfrage($doseOhne, 'POST', '/system/einstellungen/rental', ['_token' => $tokOhne, 'rental_adresse' => 'https://boese.example', 'rental_schluessel' => '-']);
    Settings::vergessen();
    pruefe($r['status'] === 403 && Settings::get(Rentalmanagement::ADRESSE) === $rmAdresse, 'Einstellungen ohne „Systemeinstellungen ändern“: 403');
    foreach (['/system/einstellungen/rental/pruefen', '/system/einstellungen/rental/abgleichen'] as $pfad) {
        gleich($anfrage($doseOhne, 'POST', $pfad, ['_token' => $tokOhne])['status'], 403, $pfad . ' ohne Recht: 403');
    }
    gleich($anfrage($doseOhne, 'POST', '/berichte/' . $bericht . '/rental/suche', ['_token' => $tokOhne, 'q' => 'P-1042'], $jsonKopf)['status'], 403, 'Bericht-Suche ohne „berichte.rental“: 403');
    $r = $anfrage($doseOhne, 'POST', '/kunden/' . $kA . '/rental/suche', ['_token' => $tokOhne, 'q' => 'KO-1004']);
    $s = $anfrage($doseOhne, 'GET', '/kunden/' . $kA . '?tab=stammdaten');
    pruefe(in_array($r['status'], [302, 303], true) && str_contains($meldung($s['text']), 'Kundendaten aus Rentalmanagement suchen') && !str_contains($s['text'], 'action="/kunden/' . $kA . '/rental/suche"'),
        'Kundensuche ohne „berichte.rental“: Meldung, keine Suche auf der Karte');
    $pfade = (string) @file_get_contents($rmOrdner . '/pfade');
    $zeilenPfade = array_values(array_filter(explode("\n", $pfade)));
    pruefe($zeilenPfade !== [] && array_filter($zeilenPfade, static fn (string $z): bool => !str_starts_with($z, 'GET /api/open/v1/')) === [],
        'an Rentalmanagement nur GET auf /api/open/v1/ (' . count($zeilenPfade) . ' Anfragen)');
    $fehlerLog = (string) @file_get_contents($serverFehler);
    pruefe(!preg_match('/PHP (Warning|Notice|Deprecated|Fatal)/', $fehlerLog), 'keine PHP-Meldung im Server');

    // ================================================================ Keine Geheimnisse
    pruefe(array_keys(array_filter(array_column($anfragen, 'methode'), static fn (string $m): bool => $m !== 'GET')) === [], 'im Prozess nur GET');
    clearstatcache();
    $log = is_file($logDatei) ? (string) file_get_contents($logDatei, false, null, $logAb) : '';
    foreach ([substr($token, 12), substr($tokenHttp, 12), $geheim, 'Musterstraße', 'Geheimweg', 'erika.musterfrau', 'Sommerfestival'] as $nicht) {
        pruefe(!str_contains($log, $nicht), 'nicht im Log: ' . mb_substr($nicht, 0, 12) . '…');
    }
    pruefe(str_contains($log, 'projects\/{id}') || str_contains($log, 'projects/{id}'), 'im Log die Routenschablone');
    pruefe(!preg_match('#projects\\\\?/412#', $log), 'im Log keine Kennung');
    $auditAlles = (string) json_encode(Database::select('SELECT action, details FROM audit_log'));
    pruefe(!str_contains($auditAlles, substr($token, 12)) && !str_contains($auditAlles, substr($tokenHttp, 12)) && !str_contains($auditAlles, 'Musterstraße'),
        'Audit ohne Schlüssel und Anschriften');
} catch (Throwable $e) {
    pruefe(false, 'Ausnahme: ' . get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
} finally {
    Http::$attrappe = null;
    Rentalmanagement::$uhr = null;
    Rentalmanagement::$schlafen = null;
    @unlink($upd . '/ist/wartung');
}

ende('rentalmanagement');
