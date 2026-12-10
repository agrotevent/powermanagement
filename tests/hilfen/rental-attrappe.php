<?php
declare(strict_types=1);

/**
 * Rentalmanagement als eigener PHP-Server für Prüfskripte:
 *
 *   php -S 127.0.0.1:<port> tests/hilfen/rental-attrappe.php
 *
 * mit RM_ATTRAPPE_ORDNER in der Umgebung. Darin:
 *   token          der erwartete Schlüssel (Pflicht)
 *   verzoegerung   Sekunden, die jede Antwort wartet (Vorgabe 0)
 *   schalter.json  weitere Schalter für rentalAntwort() (optional)
 *   daten.json     andere Daten als rentalDaten() (optional)
 *   pfade          hier hängt die Attrappe jede Anfrage an: „GET /api/open/v1/…“
 *
 * Antworten wie tests/hilfen/rental-api.php – nur GET auf /api/open/v1/….
 */

require __DIR__ . '/rental-api.php';

$ordner = (string) getenv('RM_ATTRAPPE_ORDNER');
$lesen = static fn (string $datei): string => is_file($ordner . '/' . $datei) ? trim((string) file_get_contents($ordner . '/' . $datei)) : '';
$warten = (float) ($lesen('verzoegerung') !== '' ? $lesen('verzoegerung') : '0');
if ($warten > 0) {
    usleep((int) ($warten * 1_000_000));
}
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$methode = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
file_put_contents($ordner . '/pfade', $methode . ' ' . $uri . "\n", FILE_APPEND | LOCK_EX);
$schalter = json_decode($lesen('schalter.json'), true);
$schalter = (is_array($schalter) ? $schalter : []) + ['token' => $lesen('token')];
$daten = json_decode($lesen('daten.json'), true);
$a = rentalAntwort($methode, $uri, (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''), is_array($daten) ? $daten : rentalDaten(), $schalter);
http_response_code($a['status']);
header('Content-Type: ' . ($a['kopf']['content-type'] ?? 'application/json'));
header('Cache-Control: no-store');
foreach ($a['kopf'] as $name => $wert) {
    if ($name !== 'content-type') {
        header($name . ': ' . $wert);
    }
}
echo ($a['kopf']['content-type'] ?? '') === 'text/html' ? '<html><body>Anmeldung</body></html>' : json_encode($a['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
