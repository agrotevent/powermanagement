<?php
declare(strict_types=1);

/**
 * OIDC-Attrappe für die Prüfskripte: ein Anmeldedienst mit den Pfaden und
 * Antwortformen von Authentik (Anwendung „pm-test“, Issuer je Anwendung).
 *
 * Eine Datei, zwei Arten des Aufrufs:
 *
 *   Als Server:  OIDC_ATTRAPPE=<ordner> php -S 127.0.0.1:<B> tests/hilfen/oidc-attrappe.php
 *   Im Prozess:  $idp = OidcAttrappe::einrichten($ordner, 'https://idp.example.test');
 *                Http::$attrappe = $idp->http();
 *
 * Sie lädt bootstrap.php nicht. Ihr Zustand liegt nur in ihrem Ordner
 * (zustand.json unter flock, die Schlüssel als PEM): Client, „angemeldeter“
 * Benutzer, Steuerung, ausgegebene Codes und Tokens, Protokoll. Das
 * Protokoll nennt je Anfrage, was die Anwendung geschickt hat (Client-
 * Anmeldung, PKCE, prompt …) – nie Secret, Code oder Token.
 *
 * Endpunkte (wie Authentik 2026.x):
 *   GET  /application/o/pm-test/.well-known/openid-configuration
 *   GET  /application/o/authorize/        sofort 302 zur redirect_uri (keine Oberfläche)
 *   POST /application/o/token/            Basic (rawurldecode = unquote) oder Post, Code einmalig 60 s, PKCE S256
 *   GET  /application/o/userinfo/         Bearer
 *   GET  /application/o/pm-test/jwks/     RSA (mit x5c wie Authentik) und EC
 *   GET  /application/o/pm-test/end-session/
 *
 * steuern() schaltet Abweichungen ein (null entfernt eine):
 *   alg (RS256|ES256|HS256|none), kid, signatur_kaputt, crit, fuenf_teile;
 *   iss, aud (String|Liste), azp, exp_delta, iat_delta, nbf_delta, nonce (falsch|fehlt),
 *   claims_im_id_token (false: nur in der Userinfo), userinfo_sub;
 *   token_fehler, authorize_fehler, authorize_beschreibung;
 *   discovery (Felder überschreiben, null entfernt), discovery_404, umleiten, gross
 *   (true = alle JSON-Endpunkte, sonst discovery|jwks|token|userinfo oder eine Liste davon);
 *   schluessel_wechseln (neue Schlüssel rsa-2/ec-2, die alten fallen weg), prompt_ignorieren,
 *   iss_param, kennung (steht in Codes und Access-Tokens – für die Suche nach Geheimnissen),
 *   verzoegerung (Sekunden, die jede Anfrage außer authorize wartet – ein träger Anmeldedienst;
 *   gewartet wird vor der Sperre des Zustands).
 *
 * Dazu die API von Authentik (/api/v3/, Bearer-Token aus apiToken(); ohne Token ist die API zu):
 *   GET admin/version/, core/groups/ (seitenweise, je Gruppe die Nummern der Mitglieder),
 *   flows/instances/?designation=…, propertymappings/provider/scope/,
 *   crypto/certificatekeypairs/?has_key=true, providers/oauth2/?name=…,
 *   GET/DELETE core/applications/<slug>/, POST core/applications/,
 *   POST providers/oauth2/, GET/PATCH/DELETE providers/oauth2/<pk>/.
 * Eine Anwendung mit dem Slug der Attrappe („pm-test“) wird ihr Client: Client-ID, Secret,
 * Rückruf- und Abmelde-Adressen kommen dann vom Provider dieser Anwendung, ohne Anwendung ist
 * die Discovery 404. Fehlt am Provider der Grant-Typ authorization_code (ab 2026.5), endet
 * authorize mit invalid_request. Abweichungen über steuern(): api_403, api_umleiten,
 * api_nur_lesen (nur GET), api_ohne_schluessel, api_ohne_flow (authorization|invalidation),
 * api_alt (kennt weder redirect_uri_type noch grant_types), api_ohne_secret,
 * api_anwendung_fehler; gross = 'api' bläht die Antworten auf (gross_bytes, Vorgabe 70000).
 * Das Protokoll nennt API-Anfragen als pfad „api:<METHODE> <pfad>“ mit token_ok – nie das Token.
 */
final class OidcAttrappe
{
    public const SLUG = 'pm-test';

    /** Im Prozess: dieselbe Uhr wie die Anwendung (Einstellungen::jetzt). */
    public static ?\Closure $uhr = null;

    /** mit → [Datei, kid, alg] */
    private const SCHLUESSEL = [
        'rsa'      => ['rsa.pem', 'rsa-1', 'RS256'],
        'rsa-neu'  => ['rsa-neu.pem', 'rsa-2', 'RS256'],
        'ec'       => ['ec.pem', 'ec-1', 'ES256'],
        'ec-neu'   => ['ec-neu.pem', 'ec-2', 'ES256'],
        'rsa-1024' => ['rsa-1024.pem', 'rsa-1024', 'RS256'],
    ];

    private function __construct(private readonly string $ordner)
    {
    }

    /**
     * Neu einrichten: Schlüssel (RSA 2048 „rsa-1“, EC P-256 „ec-1“, dazu die
     * für den Wechsel und RSA 1024), Client-ID und ein Secret mit den
     * Sonderzeichen %+:/~ und „%41“ (prüft die Kodierung der Basic-Anmeldung:
     * ohne rawurlencode käme beim Anmeldedienst „A“ an).
     *
     * @param list<string> $redirectUris die eingetragenen Rückruf-Adressen (Strict); leer: jede Anmeldung
     *                                  scheitert (wie Authentik 2026.x – redirect_uri_no_match)
     * @param list<string> $logoutUris   Rücksprung nach dem Abmelden (Typ „Post Logout“)
     */
    public static function einrichten(string $ordner, string $basis, array $redirectUris = [], array $logoutUris = []): self
    {
        if (!is_dir($ordner)) {
            mkdir($ordner, 0700, true);
        }
        foreach (self::SCHLUESSEL as $mit => [$datei]) {
            $k = $mit === 'ec' || $mit === 'ec-neu'
                ? openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'])
                : openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $mit === 'rsa-1024' ? 1024 : 2048]);
            if ($k === false || !openssl_pkey_export($k, $pem)) {
                throw new RuntimeException('OidcAttrappe: Schlüssel ' . $mit . ' ließ sich nicht erzeugen.');
            }
            file_put_contents($ordner . '/' . $datei, $pem);
            chmod($ordner . '/' . $datei, 0600);
        }
        $idp = new self($ordner);
        $idp->schreiben([
            'basis'         => rtrim($basis, '/'),
            'client'        => ['id' => 'pm-test-' . bin2hex(random_bytes(4)), 'secret' => 'Ge%41he+im:/~' . bin2hex(random_bytes(12))],
            'redirect_uris' => array_values($redirectUris),
            'logout_uris'   => array_values($logoutUris),
            'benutzer'      => null,
            'steuern'       => [],
            'codes'         => [],
            'tokens'        => [],
            'protokoll'     => [],
            'versatz'       => 0,
            'api'           => ['token' => null, 'naechste' => 1, 'provider' => [], 'anwendungen' => [],
                'gruppen' => ['pm-personal', 'pm-planung', 'pm-technik']],
        ]);
        return $idp;
    }

    public static function laden(string $ordner): self
    {
        if (!is_file($ordner . '/zustand.json')) {
            throw new RuntimeException('OidcAttrappe: kein Zustand in ' . $ordner);
        }
        return new self($ordner);
    }

    public function aussteller(): string
    {
        return $this->lesen()['basis'] . '/application/o/' . self::SLUG . '/';
    }

    /** @return array{id:string,secret:string} */
    public function client(): array
    {
        return $this->lesen()['client'];
    }

    /**
     * Wer bei der Attrappe „angemeldet“ ist: sub, preferred_username, name,
     * email, email_verified, groups, amr, auth_time (Vorgabe: jetzt).
     */
    public function benutzer(array $b): void
    {
        $jetzt = $this->jetzt();
        $this->aendern(static function (array &$z) use ($b, $jetzt): void {
            $z['benutzer'] = $b + ['auth_time' => $jetzt];
        });
    }

    /** Abweichungen setzen (null entfernt eine); zuruecksetzen() nimmt alle weg. */
    public function steuern(array $aenderung): void
    {
        $this->aendern(static function (array &$z) use ($aenderung): void {
            foreach ($aenderung as $k => $v) {
                if ($v === null) {
                    unset($z['steuern'][$k]);
                } else {
                    $z['steuern'][$k] = $v;
                }
            }
        });
    }

    /**
     * Den Provider „in Authentik von Hand“ ändern: redirect_uris (Liste, Strict),
     * grant_types (Liste; null = Authentik vor 2026.5, kennt keine) und
     * client_type (confidential|public – bei public prüft der Token-Endpunkt kein Secret).
     */
    public function providerSetzen(array $felder): void
    {
        $this->aendern(static function (array &$z) use ($felder): void {
            if (array_key_exists('redirect_uris', $felder)) {
                $z['redirect_uris'] = array_values((array) $felder['redirect_uris']);
            }
            if (array_key_exists('grant_types', $felder)) {
                $z['grant_types'] = $felder['grant_types'] === null ? null : array_values((array) $felder['grant_types']);
            }
            if (array_key_exists('client_type', $felder)) {
                $z['client_typ'] = (string) $felder['client_type'];
            }
        });
    }

    public function zuruecksetzen(): void
    {
        $this->aendern(static function (array &$z): void {
            $z['steuern'] = [];
        });
    }

    /** Für den Server: die Uhr um $sekunden verstellen (im Prozess: $uhr). */
    public function versatz(int $sekunden): void
    {
        $this->aendern(static function (array &$z) use ($sekunden): void {
            $z['versatz'] = $sekunden;
        });
    }

    /**
     * Je Anfrage: pfad, methode, client_auth (basic|post|keine), client_ok,
     * pkce_ok, code_da (Token), prompt, max_age, scope, redirect_uri, response_mode, hint_ok,
     * post_logout_redirect_uri – nie Secret, Code oder Token.
     *
     * @return list<array<string,mixed>>
     */
    public function protokoll(): array
    {
        return $this->lesen()['protokoll'];
    }

    /** Das API-Token, das die API von Authentik annimmt (null: die API ist zu). */
    public function apiToken(?string $token): void
    {
        $this->aendern(static function (array &$z) use ($token): void {
            $z['api']['token'] = $token;
        });
    }

    /** @param list<string> $gruppen die Gruppen in „Authentik“ */
    public function apiGruppen(array $gruppen): void
    {
        $this->aendern(static function (array &$z) use ($gruppen): void {
            $z['api']['gruppen'] = array_values($gruppen);
        });
    }

    /** Der Zustand der API: provider (pk → Felder samt Secret), anwendungen (slug → Felder). */
    public function api(): array
    {
        return $this->lesen()['api'];
    }

    /** Einen Provider „in Authentik“ ändern (etwa grant_types leeren, client_id tauschen); null entfernt ein Feld. */
    public function apiProviderAendern(int $pk, array $felder): void
    {
        $this->aendern(function (array &$z) use ($pk, $felder): void {
            if (!isset($z['api']['provider'][(string) $pk])) {
                throw new RuntimeException('OidcAttrappe: kein Provider ' . $pk);
            }
            foreach ($felder as $k => $v) {
                if ($v === null) {
                    unset($z['api']['provider'][(string) $pk][$k]);
                } else {
                    $z['api']['provider'][(string) $pk][$k] = $v;
                }
            }
            $this->clientAusAnwendung($z);
        });
    }

    /** Felder einer Anwendung „in Authentik“ ändern (etwa backchannel_providers). */
    public function apiAnwendungAendern(string $slug, array $felder): void
    {
        $this->aendern(function (array &$z) use ($slug, $felder): void {
            foreach ($felder as $k => $v) {
                $z['api']['anwendungen'][$slug][$k] = $v;
            }
            $this->clientAusAnwendung($z);
        });
    }

    /** Eine Anwendung „in Authentik“ von Hand anlegen (ohne Prüfung). */
    public function apiAnwendung(string $slug, ?int $provider, string $herausgeber = '', string $beschreibung = ''): void
    {
        $this->aendern(function (array &$z) use ($slug, $provider, $herausgeber, $beschreibung): void {
            $z['api']['anwendungen'][$slug] = ['pk' => bin2hex(random_bytes(16)), 'slug' => $slug, 'name' => $slug, 'provider' => $provider, 'backchannel_providers' => [],
                'meta_launch_url' => '', 'meta_publisher' => $herausgeber, 'meta_description' => $beschreibung, 'policy_engine_mode' => 'any'];
            $this->clientAusAnwendung($z);
        });
    }

    /**
     * Eine Anfrage beantworten.
     *
     * @param array<string,mixed>  $query
     * @param array<string,mixed>  $post
     * @param array<string,string> $kopf
     * @return array{status:int, kopf:array<string,string>, rumpf:string}
     */
    public function bearbeiten(string $methode, string $pfad, array $query, array $post, array $kopf, string $roh = ''): array
    {
        $methode = strtoupper($methode);
        $kopf = array_change_key_case($kopf, CASE_LOWER);
        $basis = '/application/o/';
        $warten = (float) ($this->lesen()['steuern']['verzoegerung'] ?? 0);
        if ($warten > 0 && $pfad !== $basis . 'authorize/') {
            usleep((int) ($warten * 1000000));
        }
        if (str_starts_with($pfad, '/api/v3/')) {
            return $this->apiAnfrage($methode, substr($pfad, 8), $query, $kopf, $roh);
        }
        return match (true) {
            $pfad === $basis . self::SLUG . '/.well-known/openid-configuration' => $this->discovery(),
            $pfad === $basis . 'authorize/'                                      => $this->authorize($query),
            $pfad === $basis . 'token/' && $methode === 'POST'                   => $this->token($post, $kopf),
            // wie Duende IdentityServer (steuern discovery token_endpoint …/connect/token)
            $pfad === '/connect/token' && $methode === 'POST'                    => $this->token($post, $kopf),
            $pfad === $basis . 'userinfo/'                                       => $this->userinfo($kopf),
            $pfad === $basis . self::SLUG . '/jwks/'                             => $this->jwks(),
            $pfad === $basis . self::SLUG . '/end-session/'                      => $this->endSession($query),
            default => ['status' => 404, 'kopf' => ['Content-Type' => 'text/html'], 'rumpf' => '<h1>Not Found</h1>'],
        };
    }

    /**
     * Für Http::$attrappe: fn($methode, $url, $optionen) → wie Http::anfrage.
     * Eine andere Herkunft als die der Attrappe ist „nicht erreichbar“; die
     * Option „max“ wird beachtet (Nummer 63 wie CURLE_FILESIZE_EXCEEDED).
     */
    public function http(): \Closure
    {
        return function (string $methode, string $url, array $optionen = []): array {
            $p = parse_url($url);
            $b = parse_url($this->lesen()['basis']);
            $herkunft = static fn (array $u): string => ($u['scheme'] ?? '') . '://' . strtolower($u['host'] ?? '')
                . ':' . ($u['port'] ?? (($u['scheme'] ?? '') === 'https' ? 443 : 80));
            if (!is_array($p) || !is_array($b) || $herkunft($p) !== $herkunft($b)) {
                return ['ok' => false, 'status' => 0, 'rumpf' => '', 'fehler' => 'Could not resolve host: ' . (is_array($p) ? ($p['host'] ?? '') : ''), 'nummer' => 6];
            }
            parse_str((string) ($p['query'] ?? ''), $query);
            $post = [];
            $roh = (string) ($optionen['rumpf'] ?? '');
            if (isset($optionen['rumpf']) && !str_starts_with((string) ($p['path'] ?? ''), '/api/v3/')) {
                parse_str($roh, $post);
            }
            $a = $this->bearbeiten($methode, (string) ($p['path'] ?? '/'), $query, $post, (array) ($optionen['kopf'] ?? []), $roh);
            $max = isset($optionen['max']) ? (int) $optionen['max'] : 0;
            if ($max > 0 && strlen($a['rumpf']) > $max) {
                return ['ok' => false, 'status' => $a['status'], 'rumpf' => '', 'fehler' => 'Die Antwort ist zu groß – abgebrochen.', 'nummer' => 63];
            }
            return ['ok' => true, 'status' => $a['status'], 'rumpf' => $a['rumpf'], 'fehler' => '', 'nummer' => 0];
        };
    }

    /**
     * Ein ID-Token mit genau diesen Claims. $kopf ergänzt oder ersetzt den
     * Kopf (null entfernt eine Angabe). $mit: rsa|rsa-neu|ec|ec-neu|rsa-1024
     * (signiert mit diesem Schlüssel, dessen kid im Kopf), hmac:<schlüssel>
     * (HS256, kid rsa-1 – die klassische Verwechslung), none (mit einem
     * Schein-Teil als Signatur, damit nicht schon das Format scheitert).
     */
    public function idToken(array $claims, array $kopf = [], string $mit = 'rsa'): string
    {
        [$alg, $kid] = match (true) {
            isset(self::SCHLUESSEL[$mit]) => [self::SCHLUESSEL[$mit][2], self::SCHLUESSEL[$mit][1]],
            str_starts_with($mit, 'hmac:') => ['HS256', 'rsa-1'],
            $mit === 'none' => ['none', null],
            default => throw new InvalidArgumentException('OidcAttrappe: unbekannter Schlüssel ' . $mit),
        };
        $h = ['alg' => $alg, 'typ' => 'JWT'] + ($kid === null ? [] : ['kid' => $kid]);
        foreach ($kopf as $k => $v) {
            if ($v === null) {
                unset($h[$k]);
            } else {
                $h[$k] = $v;
            }
        }
        return $this->signieren(self::json($h), self::json($claims), $mit);
    }

    /** Ein JWS aus rohem JSON für Kopf und Claims (für Format-Prüfungen: Listen, Tiefe …). */
    public function signieren(string $kopfJson, string $claimsJson, string $mit = 'rsa'): string
    {
        $eingabe = self::b64($kopfJson) . '.' . self::b64($claimsJson);
        if ($mit === 'none') {
            return $eingabe . '.' . self::b64('none');
        }
        if (str_starts_with($mit, 'hmac:')) {
            return $eingabe . '.' . self::b64(hash_hmac('sha256', $eingabe, substr($mit, 5), true));
        }
        $schluessel = openssl_pkey_get_private((string) file_get_contents($this->ordner . '/' . self::SCHLUESSEL[$mit][0]));
        if ($schluessel === false || !openssl_sign($eingabe, $sig, $schluessel, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('OidcAttrappe: Signieren mit ' . $mit . ' ging nicht.');
        }
        if (self::SCHLUESSEL[$mit][2] === 'ES256') {
            $sig = self::derZuRs($sig);
        }
        return $eingabe . '.' . self::b64($sig);
    }

    /** Der öffentliche Schlüssel als JWK (wie im JWKS). */
    public function jwk(string $mit): array
    {
        [$datei, $kid, $alg] = self::SCHLUESSEL[$mit];
        $d = openssl_pkey_get_details(openssl_pkey_get_private((string) file_get_contents($this->ordner . '/' . $datei)));
        if ($alg === 'ES256') {
            return ['kty' => 'EC', 'alg' => 'ES256', 'use' => 'sig', 'kid' => $kid, 'crv' => 'P-256',
                'x' => self::b64(str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT)), 'y' => self::b64(str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT))];
        }
        $jwk = ['kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'kid' => $kid, 'n' => self::b64($d['rsa']['n']), 'e' => self::b64($d['rsa']['e'])];
        if ($mit === 'rsa') {
            // Authentik schickt das Zertifikat mit – PowerManagement liest es nie
            // (hier absichtlich kein passendes, nur Bytes in der richtigen Form).
            $jwk['x5c'] = [base64_encode("\x30\x82\x01\x0a" . random_bytes(266))];
            $jwk['x5t'] = self::b64(random_bytes(20));
        }
        return $jwk;
    }

    /** DER SEQUENCE{INTEGER r, INTEGER s} → R‖S je 32 Byte (JWS-Form von ES256). */
    public static function derZuRs(string $der): string
    {
        $pos = 2;
        if ((ord($der[1]) & 0x80) !== 0) {
            $pos += ord($der[1]) & 0x7f;
        }
        $teile = [];
        for ($i = 0; $i < 2; $i++) {
            $laenge = ord($der[$pos + 1]);
            $wert = ltrim(substr($der, $pos + 2, $laenge), "\0");
            $teile[] = str_pad($wert, 32, "\0", STR_PAD_LEFT);
            $pos += 2 + $laenge;
        }
        return $teile[0] . $teile[1];
    }

    public static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    // ------------------------------------------------------------ Endpunkte

    private function discovery(): array
    {
        $this->protokollieren(['pfad' => 'discovery', 'methode' => 'GET']);
        $z = $this->lesen();
        $s = $z['steuern'];
        if (!empty($s['discovery_404'])) {
            return ['status' => 404, 'kopf' => ['Content-Type' => 'text/html'], 'rumpf' => '<h1>Not Found</h1>'];
        }
        if ($this->trifft($s['umleiten'] ?? null, 'discovery')) {
            return $this->umleitung($z['basis'] . '/if/flow/default-authentication-flow/');
        }
        $b = $z['basis'] . '/application/o/';
        $d = [
            'issuer'                                => $this->aussteller(),
            'authorization_endpoint'                => $b . 'authorize/',
            'token_endpoint'                        => $b . 'token/',
            'userinfo_endpoint'                     => $b . 'userinfo/',
            'end_session_endpoint'                  => $b . self::SLUG . '/end-session/',
            'introspection_endpoint'                => $b . 'introspect/',
            'revocation_endpoint'                   => $b . 'revoke/',
            'device_authorization_endpoint'         => $b . 'device/',
            'response_types_supported'              => ['code', 'id_token', 'id_token token', 'code token', 'code id_token', 'code id_token token'],
            'response_modes_supported'              => ['query', 'fragment', 'form_post'],
            'jwks_uri'                              => $b . self::SLUG . '/jwks/',
            'grant_types_supported'                 => ['authorization_code', 'refresh_token', 'implicit', 'client_credentials', 'password', 'urn:ietf:params:oauth:grant-type:device_code'],
            'id_token_signing_alg_values_supported' => ['RS256'],
            'subject_types_supported'               => ['public'],
            'token_endpoint_auth_methods_supported' => ['client_secret_post', 'client_secret_basic'],
            'acr_values_supported'                  => ['goauthentik.io/providers/oauth2/default'],
            'scopes_supported'                      => ['openid', 'email', 'profile'],
            'request_parameter_supported'           => false,
            'claims_supported'                      => ['sub', 'iss', 'aud', 'exp', 'iat', 'auth_time', 'acr', 'amr', 'nonce', 'email', 'email_verified', 'name', 'given_name', 'preferred_username', 'nickname', 'groups'],
            'claims_parameter_supported'            => false,
            'code_challenge_methods_supported'      => ['plain', 'S256'],
        ];
        foreach ((array) ($s['discovery'] ?? []) as $k => $v) {
            if ($v === null) {
                unset($d[$k]);
            } else {
                $d[$k] = $v;
            }
        }
        return $this->jsonAntwort(200, $d, 'discovery');
    }

    private function jwks(): array
    {
        $this->protokollieren(['pfad' => 'jwks', 'methode' => 'GET']);
        $s = $this->lesen()['steuern'];
        if ($this->trifft($s['umleiten'] ?? null, 'jwks')) {
            return $this->umleitung($this->lesen()['basis'] . '/');
        }
        $keys = !empty($s['schluessel_wechseln']) ? [$this->jwk('rsa-neu'), $this->jwk('ec-neu')] : [$this->jwk('rsa'), $this->jwk('ec')];
        return $this->jsonAntwort(200, ['keys' => $keys], 'jwks');
    }

    private function authorize(array $q): array
    {
        $jetzt = $this->jetzt();
        $text = static fn (mixed $v): ?string => is_string($v) ? $v : null;
        $eintrag = [
            'pfad' => 'authorize', 'methode' => 'GET',
            'prompt' => $text($q['prompt'] ?? null), 'max_age' => $text($q['max_age'] ?? null), 'scope' => $text($q['scope'] ?? null),
            'redirect_uri' => $text($q['redirect_uri'] ?? null), 'response_mode' => $text($q['response_mode'] ?? null),
            'response_type' => $text($q['response_type'] ?? null), 'code_challenge_method' => $text($q['code_challenge_method'] ?? null),
            'nonce_da' => is_string($q['nonce'] ?? null) && $q['nonce'] !== '',
        ];
        $ergebnis = $this->aendern(function (array &$z) use ($q, $text, $jetzt, &$eintrag): array {
            $s = $z['steuern'];
            $redirect = $text($q['redirect_uri'] ?? null);
            if ($text($q['client_id'] ?? null) !== $z['client']['id']) {
                $eintrag['fehler'] = 'client_id';
                return ['status' => 400, 'kopf' => ['Content-Type' => 'text/html'], 'rumpf' => '<h1>Application not found</h1>'];
            }
            // Wie Authentik (views/authorize.py check_redirect_uri): nur eine eingetragene
            // Adresse (Strict, genau gleich) – ohne Eintrag gar keine.
            if ($redirect === null || !in_array($redirect, $z['redirect_uris'], true)) {
                $eintrag['fehler'] = 'redirect_uri';
                return ['status' => 400, 'kopf' => ['Content-Type' => 'text/html'], 'rumpf' => '<h1>Redirect URI Error</h1>'];
            }
            // Authentik ab 2026.5: ein Provider erlaubt nur die angehakten Grant-Typen.
            if (is_array($z['grant_types'] ?? null) && !in_array('authorization_code', $z['grant_types'], true)) {
                $eintrag['fehler'] = 'grant_type';
                $p = ['error' => 'invalid_request', 'error_description' => 'The request is otherwise malformed', 'state' => $q['state'] ?? ''];
                return $this->umleitung($redirect . (str_contains($redirect, '?') ? '&' : '?') . http_build_query($p, '', '&', PHP_QUERY_RFC3986));
            }
            $zurueck = function (array $p) use ($redirect, $q, $s): array {
                $p['state'] = $q['state'] ?? '';
                if (!empty($s['iss_param'])) {
                    $p['iss'] = is_string($s['iss_param']) ? $s['iss_param'] : $this->aussteller();
                }
                return $this->umleitung($redirect . (str_contains($redirect, '?') ? '&' : '?') . http_build_query($p, '', '&', PHP_QUERY_RFC3986));
            };
            if (!empty($s['authorize_fehler'])) {
                $eintrag['fehler'] = 'gesteuert';
                return $zurueck(['error' => (string) $s['authorize_fehler'],
                    'error_description' => (string) ($s['authorize_beschreibung'] ?? 'The resource owner or authorization server denied the request')]);
            }
            if ($text($q['response_type'] ?? null) !== 'code') {
                $eintrag['fehler'] = 'response_type';
                return $zurueck(['error' => 'unsupported_response_type', 'error_description' => 'Only code is supported here']);
            }
            if (!in_array('openid', explode(' ', (string) $text($q['scope'] ?? null)), true)) {
                $eintrag['fehler'] = 'scope';
                return $zurueck(['error' => 'invalid_scope', 'error_description' => 'openid fehlt']);
            }
            if ($text($q['code_challenge_method'] ?? null) !== 'S256' || !is_string($q['code_challenge'] ?? null) || $q['code_challenge'] === '') {
                $eintrag['fehler'] = 'pkce';
                return $zurueck(['error' => 'invalid_request', 'error_description' => 'PKCE S256 erwartet']);
            }
            if (!is_array($z['benutzer'])) {
                $eintrag['fehler'] = 'nicht_angemeldet';
                return $zurueck(['error' => 'login_required', 'error_description' => 'Niemand angemeldet']);
            }
            if (str_contains((string) $text($q['prompt'] ?? null), 'login') && empty($s['prompt_ignorieren'])) {
                $z['benutzer']['auth_time'] = $jetzt;
            }
            $code = 'code-' . (is_string($s['kennung'] ?? null) ? $s['kennung'] . '-' : '') . bin2hex(random_bytes(16));
            $z['codes'][$code] = [
                'redirect_uri' => $redirect, 'nonce' => $text($q['nonce'] ?? null), 'code_challenge' => $q['code_challenge'],
                'scope' => $text($q['scope'] ?? null), 'at' => $jetzt, 'benutzer' => $z['benutzer'],
            ];
            return $zurueck(['code' => $code]);
        });
        $this->protokollieren($eintrag);
        return $ergebnis;
    }

    private function token(array $post, array $kopf): array
    {
        $jetzt = $this->jetzt();
        $eintrag = ['pfad' => 'token', 'methode' => 'POST', 'client_auth' => 'keine', 'client_ok' => false, 'pkce_ok' => null,
            'code_da' => is_string($post['code'] ?? null) && $post['code'] !== '',
            'redirect_uri' => is_string($post['redirect_uri'] ?? null) ? $post['redirect_uri'] : null,
            'grant_type' => is_string($post['grant_type'] ?? null) ? $post['grant_type'] : null];
        $ergebnis = $this->aendern(function (array &$z) use ($post, $kopf, $jetzt, &$eintrag): array {
            $s = $z['steuern'];
            if ($this->trifft($s['umleiten'] ?? null, 'token')) {
                return $this->umleitung($z['basis'] . '/');
            }
            if (isset($s['token_status'])) {
                return ['status' => (int) $s['token_status'], 'kopf' => ['Content-Type' => 'text/html'], 'rumpf' => '<h1>Fehler</h1>'];
            }
            $id = null;
            $secret = null;
            $auth = (string) ($kopf['authorization'] ?? '');
            if (str_starts_with($auth, 'Basic ')) {
                $roh = (string) base64_decode(substr($auth, 6), true);
                [$id, $secret] = array_pad(explode(':', $roh, 2), 2, '');
                // Authentik: unquote, nicht unquote_plus – „+“ bleibt „+“.
                [$id, $secret] = [rawurldecode($id), rawurldecode($secret)];
                $eintrag['client_auth'] = 'basic';
            } elseif (isset($post['client_id'])) {
                $id = is_string($post['client_id']) ? $post['client_id'] : '';
                $secret = is_string($post['client_secret'] ?? null) ? $post['client_secret'] : '';
                $eintrag['client_auth'] = 'post';
            }
            $eintrag['client_ok'] = $id === $z['client']['id'] && is_string($secret) && hash_equals($z['client']['secret'], $secret);
            $fehler = fn (int $status, string $e): array => $this->jsonAntwort($status, ['error' => $e, 'error_description' => 'Attrappe: ' . $e], 'token');
            // In der Reihenfolge von Authentik (views/token.py, token/base.py,
            // token/authorization_code.py): unbekannte Client-ID → invalid_client;
            // Grant-Typ am Provider nicht erlaubt → invalid_grant, noch vor dem
            // Secret; falsches Secret → invalid_client (nur Client type
            // „Confidential“); ohne Code → invalid_grant; Rückruf-Adresse nicht
            // eingetragen → invalid_client, noch vor dem Code; jede Ablehnung
            // mit HTTP 400 (views/token.py). Mit steuern wie_keycloak / wie_gitea /
            // wie_kanidm / wie_fosite / wie_duende wie diese Anbieter.
            $code = is_string($post['code'] ?? null) ? $post['code'] : '';
            $grant = is_string($post['grant_type'] ?? null) ? $post['grant_type'] : '';
            $rueckruf = $post['redirect_uri'] ?? null;
            if (!empty($s['wie_kanidm']) && ($code === '' || !is_string($rueckruf) || $rueckruf === '')) {
                // axum: Form<AccessTokenRequest> mit Pflichtfeldern code und redirect_uri → 422, Text.
                return ['status' => 422, 'kopf' => ['Content-Type' => 'text/plain; charset=utf-8'], 'rumpf' => 'Failed to deserialize form body: missing field `code`'];
            }
            if (!empty($s['wie_kanidm'])) {
                // Kanidm: falsches Secret → AuthenticationRequired (401 ohne Rumpf), unbekannter Code → invalid_request.
                if (!$eintrag['client_ok']) {
                    return ['status' => 401, 'kopf' => ['WWW-Authenticate' => 'Bearer'], 'rumpf' => ''];
                }
                if (!isset($z['codes'][$code])) {
                    return $fehler(400, 'invalid_request');
                }
            }
            if (!empty($s['wie_fosite']) || !empty($s['wie_duende'])) {
                // fosite (Ory Hydra, Authelia) und Duende IdentityServer: erst der Client (invalid_client –
                // fosite 401, Duende 400), dann der Code (fehlt oder unbekannt: invalid_grant); die
                // Rückruf-Adresse nur gegen die des Codes, nie gegen die eingetragenen.
                if (!$eintrag['client_ok']) {
                    return $fehler(!empty($s['wie_fosite']) ? 401 : 400, 'invalid_client');
                }
                if (!isset($z['codes'][$code])) {
                    return $fehler(400, 'invalid_grant');
                }
            }
            if ($id !== $z['client']['id']) {
                return $fehler(400, 'invalid_client');
            }
            if (!empty($s['wie_keycloak'])) {
                // Keycloak: erst der Client (401 unauthorized_client), dann „Missing parameter: code“,
                // dann der Code – die Rückruf-Adresse nur gegen die des Codes, nie gegen die eingetragenen.
                if (!$eintrag['client_ok']) {
                    return $fehler(401, 'unauthorized_client');
                }
                if ($code === '') {
                    return $fehler(400, 'invalid_request');
                }
                if (!isset($z['codes'][$code])) {
                    return $fehler(400, 'invalid_grant');
                }
            }
            if (!empty($s['wie_gitea'])) {
                // Gitea (oauth2_provider.go): alles mit 400 unauthorized_client – falsches Secret, eine
                // nicht eingetragene Rückruf-Adresse (nur wenn eine kommt), unbekannter oder fehlender Code.
                if (!$eintrag['client_ok'] || (is_string($rueckruf) && $rueckruf !== '' && !in_array($rueckruf, $z['redirect_uris'], true))
                    || !isset($z['codes'][$code])) {
                    return $fehler(400, 'unauthorized_client');
                }
            }
            if (is_array($z['grant_types'] ?? null) && !in_array($grant, $z['grant_types'], true)) {
                return $fehler(400, 'invalid_grant');
            }
            // steuern secret_spaeter: ein Anbieter, der fehlende Parameter vor dem Secret beanstandet.
            if (!empty($s['secret_spaeter']) && !$eintrag['code_da']) {
                return $fehler(400, 'invalid_request');
            }
            if (!$eintrag['client_ok'] && ($z['client_typ'] ?? 'confidential') !== 'public') {
                return $fehler(400, 'invalid_client');
            }
            if ($grant !== 'authorization_code') {
                return $fehler(400, 'unsupported_grant_type');
            }
            if (!empty($s['token_fehler'])) {
                return $fehler(400, (string) $s['token_fehler']);
            }
            if ($code === '') {
                return $fehler(400, 'invalid_grant');
            }
            if (empty($s['wie_keycloak']) && empty($s['wie_fosite']) && empty($s['wie_duende']) && !in_array($rueckruf, $z['redirect_uris'], true)) {
                return $fehler(400, 'invalid_client');
            }
            $c = $z['codes'][$code] ?? null;
            unset($z['codes'][$code]);
            if (!is_array($c) || $jetzt - (int) $c['at'] > 60) {
                return $fehler(400, 'invalid_grant');
            }
            if (($post['redirect_uri'] ?? null) !== $c['redirect_uri']) {
                return $fehler(400, 'invalid_grant');
            }
            $verifier = is_string($post['code_verifier'] ?? null) ? $post['code_verifier'] : '';
            $eintrag['pkce_ok'] = $verifier !== '' && hash_equals((string) $c['code_challenge'], self::b64(hash('sha256', $verifier, true)));
            if (!$eintrag['pkce_ok']) {
                return $fehler(400, 'invalid_grant');
            }
            $b = $c['benutzer'];
            $profil = array_intersect_key($b, array_flip(['preferred_username', 'name', 'email', 'email_verified', 'groups', 'nickname', 'given_name']));
            $access = 'at-' . (is_string($s['kennung'] ?? null) ? $s['kennung'] . '-' : '') . bin2hex(random_bytes(16));
            $z['tokens'][$access] = ['bis' => $jetzt + 300, 'claims' => ['sub' => (string) $b['sub']] + $profil];
            $claims = [
                'iss'       => $s['iss'] ?? $this->ausstellerAus($z),
                'sub'       => (string) $b['sub'],
                'aud'       => $s['aud'] ?? $z['client']['id'],
                'exp'       => $jetzt + (int) ($s['exp_delta'] ?? 300),
                'iat'       => $jetzt + (int) ($s['iat_delta'] ?? 0),
                'auth_time' => (int) $b['auth_time'],
                'acr'       => 'goauthentik.io/providers/oauth2/default',
                'sid'       => hash('sha256', (string) $b['sub'] . $z['client']['id']),
            ];
            if (isset($b['amr'])) {
                $claims['amr'] = $b['amr'];
            }
            if (isset($s['nbf_delta'])) {
                $claims['nbf'] = $jetzt + (int) $s['nbf_delta'];
            }
            if (isset($s['azp'])) {
                $claims['azp'] = $s['azp'];
            }
            $nonce = $s['nonce'] ?? null;
            if ($nonce === 'falsch') {
                $claims['nonce'] = 'falsch-' . bin2hex(random_bytes(4));
            } elseif ($nonce !== 'fehlt' && $c['nonce'] !== null) {
                $claims['nonce'] = $c['nonce'];
            }
            if (($s['claims_im_id_token'] ?? true) !== false) {
                $claims += $profil;
            }
            $mit = match ($s['alg'] ?? 'RS256') {
                'ES256' => !empty($s['schluessel_wechseln']) ? 'ec-neu' : 'ec',
                'HS256' => 'hmac:' . $z['client']['secret'],
                'none'  => 'none',
                default => !empty($s['schluessel_wechseln']) ? 'rsa-neu' : 'rsa',
            };
            $kopfAenderung = [];
            if (array_key_exists('kid', $s)) {
                $kopfAenderung['kid'] = $s['kid'] === false ? null : $s['kid'];
            }
            if (!empty($s['crit'])) {
                $kopfAenderung['crit'] = ['exp'];
            }
            $idToken = $this->idToken($claims, $kopfAenderung, $mit);
            if (!empty($s['signatur_kaputt'])) {
                $teile = explode('.', $idToken);
                $sig = base64_decode(strtr($teile[2], '-_', '+/'));
                $sig[0] = chr(ord($sig[0]) ^ 0x01);
                $teile[2] = self::b64($sig);
                $idToken = implode('.', $teile);
            }
            if (!empty($s['fuenf_teile'])) {
                $idToken .= '.' . self::b64('x') . '.' . self::b64('y');
            }
            return $this->jsonAntwort(200, ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => 300,
                'id_token' => $idToken, 'scope' => (string) $c['scope']], 'token');
        });
        $this->protokollieren($eintrag);
        return $ergebnis;
    }

    private function userinfo(array $kopf): array
    {
        $z = $this->lesen();
        $s = $z['steuern'];
        $this->protokollieren(['pfad' => 'userinfo', 'methode' => 'GET']);
        if ($this->trifft($s['umleiten'] ?? null, 'userinfo')) {
            return $this->umleitung($z['basis'] . '/');
        }
        $auth = (string) ($kopf['authorization'] ?? '');
        $t = str_starts_with($auth, 'Bearer ') ? $z['tokens'][substr($auth, 7)] ?? null : null;
        if (!is_array($t) || $this->jetzt() > (int) $t['bis']) {
            return $this->jsonAntwort(401, ['error' => 'invalid_token'], 'userinfo');
        }
        $claims = $t['claims'];
        if (isset($s['userinfo_sub'])) {
            $claims['sub'] = (string) $s['userinfo_sub'];
        }
        return $this->jsonAntwort(200, $claims, 'userinfo');
    }

    private function endSession(array $q): array
    {
        $z = $this->lesen();
        $hinweis = is_string($q['id_token_hint'] ?? null) ? $q['id_token_hint'] : '';
        $ruecksprung = is_string($q['post_logout_redirect_uri'] ?? null) ? $q['post_logout_redirect_uri'] : null;
        $ok = $this->hinweisGueltig($hinweis);
        $this->protokollieren(['pfad' => 'end-session', 'methode' => 'GET', 'hint_ok' => $ok,
            'client_id_ok' => ($q['client_id'] ?? null) === $z['client']['id'], 'post_logout_redirect_uri' => $ruecksprung]);
        if ($ok && $ruecksprung !== null && in_array($ruecksprung, $z['logout_uris'], true)) {
            return $this->umleitung($ruecksprung);
        }
        return ['status' => 200, 'kopf' => ['Content-Type' => 'text/html; charset=utf-8'], 'rumpf' => '<h1>Abgemeldet (Attrappe)</h1>'];
    }

    // ------------------------------------------------------------ intern

    /** Signatur eines ID-Tokens mit einem eigenen Schlüssel – exp egal (wie Authentik beim id_token_hint). */
    private function hinweisGueltig(string $jwt): bool
    {
        $teile = explode('.', $jwt);
        if (count($teile) !== 3) {
            return false;
        }
        $kopf = json_decode((string) base64_decode(strtr($teile[0], '-_', '+/')), true);
        if (!is_array($kopf) || !is_string($kopf['kid'] ?? null)) {
            return false;
        }
        foreach (self::SCHLUESSEL as $mit => [$datei, $kid, $alg]) {
            if ($kid !== $kopf['kid'] || ($kopf['alg'] ?? null) !== $alg) {
                continue;
            }
            $sig = (string) base64_decode(strtr($teile[2], '-_', '+/'));
            if ($alg === 'ES256') {
                if (strlen($sig) !== 64) {
                    return false;
                }
                $int = static function (string $b): string {
                    $b = ltrim($b, "\0");
                    if ($b === '' || ord($b[0]) > 0x7f) {
                        $b = "\0" . $b;
                    }
                    return "\x02" . chr(strlen($b)) . $b;
                };
                $inhalt = $int(substr($sig, 0, 32)) . $int(substr($sig, 32));
                $sig = "\x30" . chr(strlen($inhalt)) . $inhalt;
            }
            $pub = openssl_pkey_get_details(openssl_pkey_get_private((string) file_get_contents($this->ordner . '/' . $datei)))['key'];
            return openssl_verify($teile[0] . '.' . $teile[1], $sig, $pub, OPENSSL_ALGO_SHA256) === 1;
        }
        return false;
    }

    // ------------------------------------------------------------ API von Authentik

    private const FLOWS = [
        ['pk' => 'f0000000-0000-4000-8000-000000000001', 'slug' => 'default-provider-authorization-explicit-consent', 'designation' => 'authorization'],
        ['pk' => 'f0000000-0000-4000-8000-000000000002', 'slug' => 'default-provider-authorization-implicit-consent', 'designation' => 'authorization'],
        ['pk' => 'f0000000-0000-4000-8000-000000000003', 'slug' => 'default-invalidation-flow', 'designation' => 'invalidation'],
        ['pk' => 'f0000000-0000-4000-8000-000000000004', 'slug' => 'default-provider-invalidation-flow', 'designation' => 'invalidation'],
    ];
    private const SCOPES = [
        ['pk' => 's0000000-0000-4000-8000-000000000001', 'managed' => 'goauthentik.io/providers/oauth2/scope-email', 'scope_name' => 'email'],
        ['pk' => 's0000000-0000-4000-8000-000000000002', 'managed' => 'goauthentik.io/providers/oauth2/scope-offline_access', 'scope_name' => 'offline_access'],
        ['pk' => 's0000000-0000-4000-8000-000000000003', 'managed' => 'goauthentik.io/providers/oauth2/scope-openid', 'scope_name' => 'openid'],
        ['pk' => 's0000000-0000-4000-8000-000000000004', 'managed' => null, 'scope_name' => 'eigenes'],
        ['pk' => 's0000000-0000-4000-8000-000000000005', 'managed' => 'goauthentik.io/providers/oauth2/scope-profile', 'scope_name' => 'profile'],
    ];
    private const SCHLUESSEL_PK = ['k0000000-0000-4000-8000-000000000001' => 'eigenes Zertifikat', 'k0000000-0000-4000-8000-000000000002' => 'authentik Self-signed Certificate'];

    private function apiAnfrage(string $methode, string $pfad, array $query, array $kopf, string $roh): array
    {
        $z = $this->lesen();
        $s = $z['steuern'];
        $token = $z['api']['token'];
        $tokenOk = is_string($token) && hash_equals('Bearer ' . $token, (string) ($kopf['authorization'] ?? ''));
        $this->protokollieren(['pfad' => 'api:' . $methode . ' ' . $pfad, 'methode' => $methode, 'token_ok' => $tokenOk]);
        $fehler = fn (int $status, array $daten): array => $this->jsonAntwort($status, $daten, 'api');
        if (!empty($s['api_umleiten'])) {
            return $this->umleitung($z['basis'] . '/if/flow/default-authentication-flow/');
        }
        if (!$tokenOk || !empty($s['api_403'])) {
            return $fehler(403, ['detail' => 'Authentication credentials were not provided.']);
        }
        if (!empty($s['api_nur_lesen']) && $methode !== 'GET') {
            return $fehler(403, ['detail' => 'You do not have permission to perform this action.']);
        }
        $rumpf = $roh === '' ? [] : json_decode($roh, true);
        if (!is_array($rumpf)) {
            return $fehler(400, ['non_field_errors' => ['Invalid JSON']]);
        }
        $liste = function (array $alle) use ($query): array {
            $seite = max(1, (int) ($query['page'] ?? 1));
            $groesse = min(100, max(1, (int) ($query['page_size'] ?? 20)));
            $teil = array_slice($alle, ($seite - 1) * $groesse, $groesse);
            $weiter = $seite * $groesse < count($alle) ? $seite + 1 : 0;
            $daten = ['pagination' => ['next' => $weiter, 'previous' => $seite > 1 ? $seite - 1 : 0, 'count' => count($alle), 'current' => $seite,
                'total_pages' => max(1, (int) ceil(count($alle) / $groesse))], 'results' => array_values($teil)];
            return $this->jsonAntwort(200, $daten, 'api');
        };
        if ($methode === 'GET' && $pfad === 'admin/version/') {
            return $this->jsonAntwort(200, ['version_current' => '2026.5.1', 'version_latest' => '2026.5.1'], 'api');
        }
        if ($methode === 'GET' && $pfad === 'core/groups/') {
            // Wie Authentik: auch mit include_users=false die Nummern aller Mitglieder.
            return $liste(array_map(static fn (string $g): array => ['pk' => hash('md5', $g), 'name' => $g, 'users' => range(1, 40)], $z['api']['gruppen']));
        }
        if ($methode === 'GET' && $pfad === 'providers/oauth2/') {
            return $liste(array_values(array_filter($z['api']['provider'], static fn (array $p): bool
                => !isset($query['name']) || $p['name'] === $query['name'])));
        }
        if ($methode === 'GET' && $pfad === 'flows/instances/') {
            $ohne = $s['api_ohne_flow'] ?? null;
            return $liste(array_values(array_filter(self::FLOWS, static fn (array $f): bool
                => (!isset($query['designation']) || $f['designation'] === $query['designation']) && $f['designation'] !== $ohne)));
        }
        if ($methode === 'GET' && $pfad === 'propertymappings/provider/scope/') {
            return $liste(self::SCOPES);
        }
        if ($methode === 'GET' && $pfad === 'crypto/certificatekeypairs/') {
            return $liste(!empty($s['api_ohne_schluessel']) ? [] : array_map(static fn (string $pk, string $name): array
                => ['pk' => $pk, 'name' => $name], array_keys(self::SCHLUESSEL_PK), self::SCHLUESSEL_PK));
        }
        if (preg_match('#^core/applications/([^/]+)/$#', $pfad, $m) === 1) {
            $slug = $m[1];
            if (!isset($z['api']['anwendungen'][$slug])) {
                return $fehler(404, ['detail' => 'No Application matches the given query.']);
            }
            if ($methode === 'GET') {
                return $this->jsonAntwort(200, $z['api']['anwendungen'][$slug], 'api');
            }
            if ($methode === 'DELETE') {
                $this->aendern(function (array &$z) use ($slug): void {
                    unset($z['api']['anwendungen'][$slug]);
                    $this->clientAusAnwendung($z);
                });
                return ['status' => 204, 'kopf' => [], 'rumpf' => ''];
            }
        }
        if ($methode === 'POST' && $pfad === 'core/applications/') {
            if (!empty($s['api_anwendung_fehler'])) {
                return $fehler(400, ['meta_launch_url' => ['Enter a valid URL.']]);
            }
            $slug = $rumpf['slug'] ?? null;
            if (!is_string($slug) || preg_match('/^[-a-zA-Z0-9_]+$/', $slug) !== 1
                || in_array($slug, ['authorize', 'token', 'device', 'userinfo', 'introspect', 'revoke'], true)) {
                return $fehler(400, ['slug' => ['Enter a valid slug.']]);
            }
            if (isset($z['api']['anwendungen'][$slug])) {
                return $fehler(400, ['slug' => ['Application with this slug already exists.']]);
            }
            $prov = $rumpf['provider'] ?? null;
            if ($prov !== null && (!is_int($prov) || !isset($z['api']['provider'][(string) $prov]))) {
                return $fehler(400, ['provider' => ['Invalid pk - object does not exist.']]);
            }
            foreach ($z['api']['anwendungen'] as $a) {
                if ($prov !== null && $a['provider'] === $prov) {
                    return $fehler(400, ['provider' => ['Application with this provider already exists.']]);
                }
            }
            $neu = ['pk' => bin2hex(random_bytes(16)), 'slug' => $slug, 'name' => (string) ($rumpf['name'] ?? ''), 'provider' => $prov, 'backchannel_providers' => [],
                'meta_launch_url' => (string) ($rumpf['meta_launch_url'] ?? ''), 'meta_publisher' => (string) ($rumpf['meta_publisher'] ?? ''),
                'meta_description' => (string) ($rumpf['meta_description'] ?? ''), 'policy_engine_mode' => (string) ($rumpf['policy_engine_mode'] ?? 'any')];
            $this->aendern(function (array &$z) use ($slug, $neu): void {
                $z['api']['anwendungen'][$slug] = $neu;
                $this->clientAusAnwendung($z);
            });
            return $this->jsonAntwort(201, $neu, 'api');
        }
        if ($methode === 'POST' && $pfad === 'providers/oauth2/') {
            $alt = !empty($s['api_alt']);
            $pflicht = ['name', 'authorization_flow'] + ($alt ? [] : [2 => 'invalidation_flow']);
            $fehlend = array_values(array_filter($pflicht, static fn (string $f): bool => !is_string($rumpf[$f] ?? null) || $rumpf[$f] === ''));
            if ($fehlend !== []) {
                return $fehler(400, array_fill_keys($fehlend, ['This field is required.']));
            }
            foreach ($z['api']['provider'] as $p) {
                if ($p['name'] === $rumpf['name']) {
                    return $fehler(400, ['name' => ['provider with this name already exists.']]);
                }
            }
            $uris = [];
            foreach ((array) ($rumpf['redirect_uris'] ?? []) as $u) {
                if (!is_array($u) || !in_array($u['matching_mode'] ?? null, ['strict', 'regex'], true) || !is_string($u['url'] ?? null)) {
                    return $fehler(400, ['redirect_uris' => ['Invalid redirect URI']]);
                }
                $typ = $u['redirect_uri_type'] ?? 'authorization';
                if (!$alt && !in_array($typ, ['authorization', 'logout'], true)) {
                    return $fehler(400, ['redirect_uris' => [['redirect_uri_type' => ['"' . (string) $typ . '" is not a valid choice.']]]]);
                }
                $uris[] = $alt ? ['matching_mode' => $u['matching_mode'], 'url' => $u['url']]
                    : ['matching_mode' => $u['matching_mode'], 'url' => $u['url'], 'redirect_uri_type' => $typ];
            }
            $grants = $rumpf['grant_types'] ?? [];
            if (!$alt && (!is_array($grants) || array_diff($grants, ['authorization_code', 'implicit', 'hybrid', 'refresh_token', 'client_credentials', 'password']) !== [])) {
                return $fehler(400, ['grant_types' => ['Invalid grant type']]);
            }
            $neu = null;
            $this->aendern(function (array &$z) use ($rumpf, $uris, $grants, $alt, $s, &$neu): void {
                $pk = (int) $z['api']['naechste'];
                $z['api']['naechste'] = $pk + 1;
                $neu = ['pk' => $pk, 'name' => $rumpf['name'], 'authorization_flow' => $rumpf['authorization_flow'],
                    'invalidation_flow' => $rumpf['invalidation_flow'] ?? null, 'client_type' => (string) ($rumpf['client_type'] ?? 'confidential'),
                    'client_id' => bin2hex(random_bytes(20)), 'client_secret' => 'Se%41cr+et:/~' . bin2hex(random_bytes(40)),
                    'redirect_uris' => $uris, 'property_mappings' => array_values((array) ($rumpf['property_mappings'] ?? [])),
                    'signing_key' => $rumpf['signing_key'] ?? null, 'sub_mode' => (string) ($rumpf['sub_mode'] ?? 'hashed_user_id'),
                    'issuer_mode' => (string) ($rumpf['issuer_mode'] ?? 'per_provider'),
                    'include_claims_in_id_token' => (bool) ($rumpf['include_claims_in_id_token'] ?? true),
                    'access_code_validity' => (string) ($rumpf['access_code_validity'] ?? 'minutes=1')];
                if (!$alt) {
                    $neu['grant_types'] = array_values($grants);
                }
                $z['api']['provider'][(string) $pk] = $neu;
                if (!empty($s['api_ohne_secret'])) {
                    unset($neu['client_secret']);
                }
            });
            return $this->jsonAntwort(201, (array) $neu, 'api');
        }
        if (preg_match('#^providers/oauth2/(\d+)/$#', $pfad, $m) === 1) {
            $pk = $m[1];
            if (!isset($z['api']['provider'][$pk])) {
                return $fehler(404, ['detail' => 'No OAuth2 Provider matches the given query.']);
            }
            if ($methode === 'GET') {
                return $this->jsonAntwort(200, $z['api']['provider'][$pk], 'api');
            }
            if ($methode === 'PATCH') {
                $p = null;
                $this->aendern(function (array &$z) use ($pk, $rumpf, &$p): void {
                    foreach (['grant_types', 'redirect_uris', 'name'] as $f) {
                        if (array_key_exists($f, $rumpf) && ($f !== 'grant_types' || array_key_exists('grant_types', $z['api']['provider'][$pk]))) {
                            $z['api']['provider'][$pk][$f] = $rumpf[$f];
                        }
                    }
                    $this->clientAusAnwendung($z);
                    $p = $z['api']['provider'][$pk];
                });
                return $this->jsonAntwort(200, (array) $p, 'api');
            }
            if ($methode === 'DELETE') {
                $this->aendern(function (array &$z) use ($pk): void {
                    unset($z['api']['provider'][$pk]);
                    foreach ($z['api']['anwendungen'] as $slug => $a) {
                        if ($a['provider'] === (int) $pk) {
                            $z['api']['anwendungen'][$slug]['provider'] = null;
                        }
                    }
                    $this->clientAusAnwendung($z);
                });
                return ['status' => 204, 'kopf' => [], 'rumpf' => ''];
            }
        }
        return $fehler(405, ['detail' => 'Method "' . $methode . '" not allowed.']);
    }

    /**
     * Die Anwendung mit dem Slug der Attrappe bestimmt den Client (Client-ID,
     * Secret, Rückruf- und Abmelde-Adressen, Grant-Typen) – sobald es über
     * die API je eine gab. Ohne sie (oder ohne Provider) ist die Discovery 404.
     */
    private function clientAusAnwendung(array &$z): void
    {
        $a = $z['api']['anwendungen'][self::SLUG] ?? null;
        $p = is_array($a) && $a['provider'] !== null ? ($z['api']['provider'][(string) $a['provider']] ?? null) : null;
        if (!is_array($p)) {
            if (is_array($a) || ($z['api']['client_aus_api'] ?? false)) {
                $z['steuern']['discovery_404'] = true;
                $z['client'] = ['id' => 'geloescht-' . bin2hex(random_bytes(4)), 'secret' => bin2hex(random_bytes(20))];
            }
            return;
        }
        $z['api']['client_aus_api'] = true;
        unset($z['steuern']['discovery_404']);
        $z['client'] = ['id' => $p['client_id'], 'secret' => $p['client_secret']];
        $z['redirect_uris'] = [];
        $z['logout_uris'] = [];
        foreach ($p['redirect_uris'] as $u) {
            if (($u['redirect_uri_type'] ?? 'authorization') === 'logout') {
                $z['logout_uris'][] = $u['url'];
            } else {
                $z['redirect_uris'][] = $u['url'];
            }
        }
        $z['grant_types'] = $p['grant_types'] ?? null;
    }

    private function jsonAntwort(int $status, array $daten, string $endpunkt): array
    {
        $s = $this->lesen()['steuern'];
        if ($this->trifft($s['gross'] ?? null, $endpunkt)) {
            $daten['fuellung'] = str_repeat('x', (int) ($s['gross_bytes'] ?? 70000));
        }
        return ['status' => $status, 'kopf' => ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'], 'rumpf' => self::json($daten)];
    }

    private function umleitung(string $ziel): array
    {
        return ['status' => 302, 'kopf' => ['Location' => $ziel], 'rumpf' => ''];
    }

    /** Gilt eine Abweichung (true = überall, Name oder Liste von Namen) für diesen Endpunkt? */
    private function trifft(mixed $wert, string $endpunkt): bool
    {
        return $wert === true || $wert === $endpunkt || (is_array($wert) && in_array($endpunkt, $wert, true));
    }

    private function ausstellerAus(array $z): string
    {
        return $z['basis'] . '/application/o/' . self::SLUG . '/';
    }

    private function jetzt(): int
    {
        return self::$uhr !== null ? (int) (self::$uhr)() : time() + (int) ($this->lesen()['versatz'] ?? 0);
    }

    private function protokollieren(array $eintrag): void
    {
        $this->aendern(static function (array &$z) use ($eintrag): void {
            $z['protokoll'][] = $eintrag;
        });
    }

    private function lesen(): array
    {
        $roh = @file_get_contents($this->ordner . '/zustand.json');
        $z = is_string($roh) ? json_decode($roh, true) : null;
        if (!is_array($z)) {
            throw new RuntimeException('OidcAttrappe: Zustand unlesbar');
        }
        return $z;
    }

    private function schreiben(array $z): void
    {
        $tmp = $this->ordner . '/zustand.json.' . bin2hex(random_bytes(4));
        file_put_contents($tmp, self::json($z));
        rename($tmp, $this->ordner . '/zustand.json');
    }

    /**
     * Den Zustand unter Sperre lesen, ändern und schreiben (der Server kann
     * mehrere Anfragen zugleich bearbeiten).
     */
    private function aendern(callable $aenderung): mixed
    {
        $sperre = fopen($this->ordner . '/zustand.lock', 'c');
        if ($sperre === false) {
            throw new RuntimeException('OidcAttrappe: keine Sperre');
        }
        try {
            flock($sperre, LOCK_EX);
            $z = $this->lesen();
            $ergebnis = $aenderung($z);
            $this->schreiben($z);
            return $ergebnis;
        } finally {
            flock($sperre, LOCK_UN);
            fclose($sperre);
        }
    }

    private static function json(mixed $wert): string
    {
        return (string) json_encode($wert, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}

// Als Router des eingebauten Servers: jede Anfrage an die Attrappe.
if (PHP_SAPI === 'cli-server' && is_string(getenv('OIDC_ATTRAPPE')) && getenv('OIDC_ATTRAPPE') !== '') {
    $idp = OidcAttrappe::laden((string) getenv('OIDC_ATTRAPPE'));
    $kopf = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
    $antwort = $idp->bearbeiten((string) $_SERVER['REQUEST_METHOD'], (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH),
        $_GET, $_POST, $kopf, (string) file_get_contents('php://input'));
    http_response_code($antwort['status']);
    foreach ($antwort['kopf'] as $name => $wert) {
        header($name . ': ' . $wert);
    }
    echo $antwort['rumpf'];
    return true;
}
