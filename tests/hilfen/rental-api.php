<?php
declare(strict_types=1);

/**
 * Die offene Schnittstelle von Rentalmanagement (`/api/open/v1`) als
 * Attrappe – nur, was PowerManagement liest: me, projects, projects/{id},
 * firms, firms/{id} (expand=contacts), quotes?kind=order. Mit Cursor-Seiten
 * (base64url der letzten ID), changed_since (updated_at ≥ …, ohne Zone),
 * archived (0|1|all; Belege kennen es nicht), denselben Fehlerformen
 * ({detail, code}) und derselben Reihenfolge der Prüfungen wie das Original
 * (abgeschaltet → 401 → Scope). Alle Namen und Werte sind erfunden.
 *
 * Für Prüfskripte zweimal benutzt: im Prozess über Http::$attrappe
 * (tests/rentalmanagement.php) und als eigener PHP-Server
 * (tests/hilfen/rental-attrappe.php: Sitzung, Update, Oberfläche).
 */

/**
 * Feste Beispieldaten (Form wie die Schnittstelle). Mietzeiten wie im
 * Original: Ortszeit Europe/Berlin mit falschem „Z“.
 *
 * @return array{firms:list<array<string,mixed>>,projects:list<array<string,mixed>>,quotes:list<array<string,mixed>>}
 */
function rentalDaten(): array
{
    $adresse = static fn (string $art, string $strasse, string $plz, string $ort, string $land = 'de'): array => ['kind' => $art, 'street' => $strasse,
        'extension' => null, 'zipcode' => $plz, 'city' => $ort, 'country' => $land];
    return [
        'firms' => [
            ['id' => 87, 'number' => 'KO-1004', 'kind' => 'company', 'name' => 'Muster Events GmbH & Co. KG', 'company_name' => 'Muster Events GmbH & Co. KG',
                'customer' => true, 'supplier' => false, 'vat_id' => 'DE000000001', 'language' => 'de',
                'addresses' => [$adresse('Privatanschrift', 'Geheimweg 9', '12345', 'Musterstadt'), $adresse('Lieferanschrift', 'Lagerweg 3', '12345', 'Musterstadt'),
                    $adresse('Rechnungsanschrift', 'Musterstraße 1', '12345', 'Musterstadt')],
                'archived' => false, 'updated_at' => '2026-05-02T09:00:00Z', 'former_numbers' => ['KO-1077'],
                'communications' => [['kind' => 'tel_business', 'value' => '+49 30 1234500'], ['kind' => 'tel_private', 'value' => '+49 30 9999999']],
                'contacts' => [
                    ['id' => 311, 'role' => 'Produktion', 'name' => 'Erika Musterfrau', 'communications' => [['kind' => 'mobile', 'value' => '+49 170 1234567'],
                        ['kind' => 'email_business', 'value' => 'erika.musterfrau@example.org'], ['kind' => 'email_private', 'value' => 'privat@example.org']]],
                    ['id' => 312, 'role' => 'Buchhaltung', 'name' => null, 'communications' => [['kind' => 'email_business', 'value' => 'buchhaltung@example.org']]],
                ]],
            ['id' => 91, 'number' => 'KO-1011', 'kind' => 'company', 'name' => 'Stadtmarketing Musterstadt e. V.', 'company_name' => 'Stadtmarketing Musterstadt e. V.',
                'customer' => true, 'supplier' => false, 'vat_id' => null, 'language' => 'de',
                'addresses' => [$adresse('Postanschrift', 'Rathausplatz 2', '12345', 'Musterstadt')], 'archived' => false, 'updated_at' => '2026-05-03T09:00:00Z',
                'former_numbers' => [], 'communications' => [], 'contacts' => []],
            ['id' => 95, 'number' => 'KO-1020', 'kind' => 'person', 'name' => 'KO-1020', 'company_name' => null, 'customer' => true, 'supplier' => false,
                'vat_id' => null, 'language' => 'de', 'addresses' => [$adresse('Privatanschrift', 'Wohnweg 1', '12345', 'Musterstadt')], 'archived' => false,
                'updated_at' => '2026-05-04T09:00:00Z', 'former_numbers' => [], 'communications' => [], 'contacts' => []],
            ['id' => 99, 'number' => 'KO-1099', 'kind' => 'company', 'name' => 'Alte Bühnen GmbH', 'company_name' => 'Alte Bühnen GmbH', 'customer' => false,
                'supplier' => true, 'vat_id' => null, 'language' => 'de', 'addresses' => [$adresse('Rechnungsanschrift', 'Ring 7', '8001', 'Zürich', 'ch')],
                'archived' => true, 'updated_at' => '2026-01-04T09:00:00Z', 'former_numbers' => [], 'communications' => [], 'contacts' => []],
        ],
        'projects' => [
            ['id' => 398, 'number' => 'P-1031', 'title' => 'Frühlingsfest 2026', 'customer_id' => 87, 'stage' => 'invoiced', 'stage_label' => 'abgerechnet',
                'starts_on' => '2026-04-10', 'ends_on' => '2026-04-12', 'external_po' => null, 'archived' => true, 'updated_at' => '2026-04-30T10:00:00Z'],
            ['id' => 412, 'number' => 'P-1042', 'title' => 'Sommerfestival 2026', 'customer_id' => 87, 'stage' => 'ordered', 'stage_label' => 'beauftragt',
                'starts_on' => '2026-07-10', 'ends_on' => '2026-07-14', 'external_po' => '4500012345', 'archived' => false, 'updated_at' => '2026-06-01T10:00:00Z'],
            ['id' => 420, 'number' => 'P-1050', 'title' => 'Herbstmarkt Musterstadt', 'customer_id' => 91, 'stage' => 'quote_sent', 'stage_label' => 'Angebot verschickt',
                'starts_on' => null, 'ends_on' => null, 'external_po' => null, 'archived' => false, 'updated_at' => '2026-06-02T10:00:00Z'],
            ['id' => 430, 'number' => 'P-1060', 'title' => 'Firmenfeier Einzelkunde', 'customer_id' => 95, 'stage' => 'ordered', 'stage_label' => 'beauftragt',
                'starts_on' => '2026-08-01', 'ends_on' => '2026-08-01', 'external_po' => null, 'archived' => false, 'updated_at' => '2026-06-03T10:00:00Z'],
        ],
        'quotes' => [
            ['id' => 1201, 'number' => 'AU-260117', 'kind' => 'order', 'version' => 1, 'status' => 'cancelled', 'title' => 'Sommerfestival 2026 (erste Fassung)',
                'project_id' => 412, 'customer_id' => 87, 'date' => '2026-05-10', 'valid_until' => null, 'period_from' => '2026-07-11T08:00:00Z',
                'period_to' => '2026-07-13T18:00:00Z', 'external_reference' => null, 'updated_at' => '2026-05-20T10:00:00Z'],
            ['id' => 1207, 'number' => 'AU-260122', 'kind' => 'order', 'version' => 2, 'status' => 'confirmed', 'title' => 'Sommerfestival 2026', 'project_id' => 412,
                'customer_id' => 87, 'date' => '2026-05-21', 'valid_until' => null, 'period_from' => '2026-07-11T08:00:00Z', 'period_to' => '2026-07-13T18:00:00Z',
                'external_reference' => '4500012345', 'updated_at' => '2026-06-01T10:00:00Z'],
            ['id' => 1210, 'number' => 'AU-260130', 'kind' => 'order', 'version' => 1, 'status' => 'draft', 'title' => 'Herbstmarkt', 'project_id' => 420,
                'customer_id' => 91, 'date' => '2026-06-02', 'valid_until' => null, 'period_from' => '2026-10-23T08:00:00Z', 'period_to' => '2026-10-25T20:00:00Z',
                'external_reference' => null, 'updated_at' => '2026-06-02T10:00:00Z'],
        ],
    ];
}

/**
 * Eine Anfrage beantworten. $schalter: token (erwarteter Schlüssel),
 * abgeschaltet, scopes (im Schlüssel), wirksam (Scopes mit Recht; Vorgabe =
 * scopes), personal (Feldrecht „Personal“), partner, technisch (Vorgabe ja),
 * je_tag, rest. Rückgabe: Status, JSON-Körper, Kopfzeilen.
 *
 * @param array<string,mixed> $daten rentalDaten()
 * @param array<string,mixed> $schalter
 * @return array{status:int,json:array<string,mixed>,kopf:array<string,string>}
 */
function rentalAntwort(string $methode, string $pfadMitQuery, string $autorisierung, array $daten, array $schalter): array
{
    $fehler = static fn (int $status, string $code, string $detail): array => ['status' => $status, 'json' => ['detail' => $detail, 'code' => $code], 'kopf' => []];
    $pfad = (string) parse_url($pfadMitQuery, PHP_URL_PATH);
    parse_str((string) parse_url($pfadMitQuery, PHP_URL_QUERY), $q);
    if (!str_starts_with($pfad, '/api/open/v1/')) {
        return ['status' => 404, 'json' => [], 'kopf' => ['content-type' => 'text/html']];
    }
    $route = substr($pfad, strlen('/api/open/v1/'));
    if (!empty($schalter['abgeschaltet'])) {
        return $fehler(403, 'disabled', 'Die Schnittstelle ist abgeschaltet. Geheim: ' . ($schalter['geheim'] ?? ''));
    }
    if ($autorisierung !== 'Bearer ' . (string) ($schalter['token'] ?? '')) {
        return $fehler(401, 'unauthorized', 'Gültigen API-Schlüssel mitsenden.');
    }
    if ($methode !== 'GET') {
        return $fehler(405, 'method_not_allowed', 'Nur GET.');
    }
    $scopes = array_values((array) ($schalter['scopes'] ?? ['firms:contacts', 'firms:read', 'projects:read', 'quotes:read']));
    $wirksam = array_values((array) ($schalter['wirksam'] ?? $scopes));
    $kopf = ['x-ratelimit-limit' => (string) ($schalter['je_tag'] ?? 10000), 'x-ratelimit-remaining' => (string) ($schalter['rest'] ?? 9876)];
    if ($route === 'me') {
        if (!empty($schalter['partner'])) {
            return ['status' => 200, 'json' => ['name' => 'Partner Muster', 'prefix' => 'ab12cd34', 'partner' => true, 'scopes' => ['partner:availability'],
                'show_quantity' => false, 'limits' => ['per_second' => 5, 'per_day' => 1000], 'expires_at' => null, 'api_version' => '1', 'app_version' => '0.4.143'], 'kopf' => $kopf];
        }
        return ['status' => 200, 'json' => ['name' => (string) ($schalter['name'] ?? 'Erika Musterfrau'), 'prefix' => 'ab12cd34', 'technical' => $schalter['technisch'] ?? true,
            'scopes' => $scopes, 'effective_scopes' => $wirksam, 'field_rights' => array_values((array) ($schalter['feldrechte'] ?? [])),
            'limits' => ['per_second' => 5, 'per_day' => (int) ($schalter['je_tag'] ?? 10000)], 'expires_at' => null, 'api_version' => '1', 'app_version' => '0.4.143',
            'eventworx' => ['leads' => false, 'disconnected' => true, 'switched_at' => '2026-11-11T08:00:00Z']], 'kopf' => $kopf];
    }
    $nicht = $fehler(404, 'not_found', 'Nicht gefunden.');
    if (preg_match('#^(projects|firms)(?:/([0-9]+))?$#', $route, $m) === 1 || $route === 'quotes') {
        $liste = $route === 'quotes' ? 'quotes' : $m[1];
        $scope = ['projects' => 'projects:read', 'firms' => 'firms:read', 'quotes' => 'quotes:read'][$liste];
        if (!in_array($scope, $wirksam, true)) {
            return $fehler(403, 'scope_missing', 'Dem Schlüssel fehlt der Scope ' . $scope . ' (oder das Recht dazu).');
        }
        $persoenlich = static function (array $z) use ($schalter): array {
            // Ohne Feldrecht „Personal“: bei allem, was keine Firma ist, statt des Namens die Nummer.
            if (($z['kind'] ?? 'company') !== 'company' && empty($schalter['personal'])) {
                $z['name'] = $z['company_name'] ?? $z['number'];
            }
            return $z;
        };
        if (isset($m[2]) && $m[2] !== '') {
            foreach ($daten[$liste] as $z) {
                if ((string) $z['id'] === $m[2]) {
                    if ($liste === 'firms') {
                        $z = $persoenlich($z);
                        if (($q['expand'] ?? '') === 'contacts' && in_array('firms:contacts', $wirksam, true)) {
                            $z['communications'] = array_values(array_filter($z['communications'] ?? [], static fn (array $c): bool => !str_contains($c['kind'], 'private')));
                            foreach ($z['contacts'] as &$c) {
                                $c['communications'] = array_values(array_filter($c['communications'], static fn (array $k): bool => !str_contains($k['kind'], 'private')));
                                $c['name'] = empty($schalter['personal']) ? null : $c['name'];
                            }
                            unset($c);
                        } else {
                            unset($z['contacts'], $z['communications']);
                        }
                    }
                    return ['status' => 200, 'json' => $z, 'kopf' => $kopf];
                }
            }
            return $nicht;
        }
        if ($liste === 'quotes' && ($q['kind'] ?? 'offer') !== 'order') {
            return $fehler(400, 'validation', 'kind muss offer oder order sein.');
        }
        $limit = max(1, min(200, (int) ($q['limit'] ?? 50)));
        $ab = 0;
        if (isset($q['cursor'])) {
            $ab = (int) base64_decode(strtr((string) $q['cursor'], '-_', '+/'), true);
            if ($ab <= 0) {
                return $fehler(400, 'validation', 'Ungültiger Cursor.');
            }
        }
        $seit = isset($q['changed_since']) ? substr(str_replace('Z', '', (string) $q['changed_since']), 0, 19) : null;
        $archiv = (string) ($q['archived'] ?? '0');
        $treffer = [];
        foreach ($daten[$liste] as $z) {
            if ($z['id'] <= $ab || ($seit !== null && substr(str_replace('Z', '', (string) $z['updated_at']), 0, 19) < $seit)) {
                continue;
            }
            if ($liste !== 'quotes' && $archiv !== 'all' && ($archiv === '1') !== ($z['archived'] === true)) {
                continue;
            }
            $z = $liste === 'firms' ? $persoenlich($z) : $z;
            unset($z['contacts'], $z['communications']);
            $treffer[] = $z;
        }
        usort($treffer, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        $seite = array_slice($treffer, 0, $limit);
        $letzte = end($seite);
        $weiter = count($treffer) > $limit && $letzte !== false ? rtrim(strtr(base64_encode((string) $letzte['id']), '+/', '-_'), '=') : null;
        return ['status' => 200, 'json' => ['data' => $seite, 'next_cursor' => $weiter], 'kopf' => $kopf];
    }
    return $nicht;
}
