<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth\Auth;
use App\Auth\Sso\Anbieter;
use App\Auth\Sso\Authentik;
use App\Auth\Sso\Einstellungen;
use App\Auth\Sso\Konten;
use App\Auth\Sso\Kundenbereich;
use App\Auth\Sso\Schutz;
use App\Services\BenutzerService;
use App\Support\Database;
use App\Support\Flash;
use App\Support\Request;
use App\Support\Response;

/**
 * System → Anmeldung (SSO): Verbindung zum Anmeldedienst, „Verbindung
 * prüfen“, Ein-/Ausschalten, Optionen, Schutz (Verwaltung per SSO, MFA, „nur
 * SSO“ – nur mit allen Rechten), Kunden (Kundenzugänge über Gruppen),
 * Gruppen → Rollen bzw. → Kunden, Anmeldeanfragen und die verknüpften Konten.
 *
 * Die Route verlangt `sso.manage`. Was darüber hinausgeht, prüfen die
 * Klassen in App\Auth\Sso selbst: Gruppen Rollen zuordnen nur mit
 * `system.users.manage` und nur Rollen, die man selbst vergeben darf
 * (Konten::zuordnungFehler), Kundengruppen und `sso.kunden` nur mit
 * `kunden.manage` und nur für Kunden, deren Zugänge man ausgeben dürfte,
 * Anmeldeanfragen freischalten nur an Konten, die man verwalten darf, neue
 * Konten nur mit vergebbaren Rollen, „Vorhandene Konten über den
 * Benutzernamen verknüpfen“ einschalten nur mit allen Rechten und nur für die
 * Verbindung, die das Formular zeigte. Verknüpfungen lösen und SSO-Sitzungen
 * beenden geht über die Benutzerverwaltung (BenutzerController::sso –
 * `system.users.manage` und darfVerwalten), bei Kundenzugängen über die
 * Kundenseite (KundenController::zugang – `kunden.manage`).
 *
 * Eingaben nur aus dem Formular ($_POST), nie aus der Adresse – das Secret
 * schon gar nicht. Es erscheint nie in der Seite (Einstellungen::zustand()
 * nennt nur „hinterlegt“, „fehlt“ oder „gehört zu einer anderen Verbindung“).
 *
 * „Verbindung prüfen“ und „Einschalten“ warten auf den Anmeldedienst
 * (Discovery, Schlüssel, bis zu drei Token-Proben – zusammen bis 40 s; mit einer
 * Einrichtung über die API dazu Provider und Gruppen) und halten dabei
 * die Sitzung nicht (Controller::ohneSitzungssperre) – ebenso „In Authentik
 * einrichten“ und „Trennen“ (App\Auth\Sso\Authentik: API von Authentik,
 * je Instanz nur einmal zur Zeit). Das API-Token steht so wenig in der Seite
 * wie das Secret (Authentik::zustand nennt nur „hinterlegt“ usw.).
 */
final class SsoEinstellungenController extends Controller
{
    private const ZIEL = '/system/sso';

    public function index(Request $request): void
    {
        $admins = Einstellungen::schalter(Einstellungen::ADMINS);
        $rollen = [];
        foreach (BenutzerService::rollen() as $r) {
            $verwaltend = (int) $r['is_system'] === 1 || Schutz::verwaltend($r['permissions']);
            $rollen[] = [
                'id'         => (int) $r['id'],
                'name'       => (string) $r['name'],
                'verwaltend' => $verwaltend,
                // Wählbar nur, was man selbst vergeben darf (Rechte und Freigaben) und womit sich ein Mitglied auch anmelden kann.
                'waehlbar'   => BenutzerService::darfRolleVergeben((int) $r['id']) && (!$verwaltend || $admins),
                'freigaben'  => (int) Database::scalar("SELECT COUNT(*) FROM freigaben WHERE subject_type = 'role' AND subject_id = ?", [(int) $r['id']]),
            ];
        }
        $darfBenutzer = Auth::can('system.users.manage');
        // Freischalten an: Konten des Personals ohne Verknüpfung, die man verwalten darf.
        $konten = [];
        if ($darfBenutzer) {
            foreach (Database::select(
                'SELECT id, username, full_name FROM users WHERE kunde_id IS NULL AND id NOT IN (SELECT user_id FROM sso_identitaeten) ORDER BY username'
            ) as $k) {
                if (BenutzerService::darfVerwalten((int) $k['id'])) {
                    $konten[] = $k;
                }
            }
        }
        $verknuepfungen = array_map(static function (array $v) use ($darfBenutzer): array {
            $v['verwaltbar'] = $darfBenutzer && $v['kunde_id'] === null && BenutzerService::darfVerwalten((int) $v['user_id']);
            $v['anderer_aussteller'] = !hash_equals(Einstellungen::aussteller(), (string) $v['aussteller']);
            return $v;
        }, Konten::verknuepfungen());
        $darfKunden = Auth::can('kunden.manage');
        $this->view('sso/einstellungen', [
            'zustand'        => Einstellungen::zustand(),
            'authentik'      => Authentik::zustand(),
            'zuordnungen'    => array_values(array_filter(Konten::zuordnungen(), static fn (array $z): bool => $z['art'] === 'rolle')),
            'kunden'         => [
                'verfuegbar' => Kundenbereich::verfuegbar(),
                'darf'       => $darfKunden,
                'gruppen'    => Konten::kundengruppen(),
                // Zur Wahl nur aktive Kunden, deren Zugänge man selbst ausgeben dürfte.
                'waehlbar'   => $darfKunden ? array_values(array_filter(Kundenbereich::alle(), static fn (array $k): bool
                    => Kundenbereich::darfZugangAusgeben($k['id']))) : [],
            ],
            'rollen'         => $rollen,
            'anfragen'       => Konten::anfragen(),
            'konten'         => $konten,
            'verknuepfungen' => $verknuepfungen,
            'darfBenutzer'   => $darfBenutzer,
            // Warum der Angemeldete „über den Benutzernamen verknüpfen“ nicht einschalten darf (nur, solange es aus ist).
            'nameRecht'      => Einstellungen::nameVerknuepfen() ? null : Einstellungen::nameVerknuepfenRechtFehler(),
            'stern'          => Auth::can('*'),
            'schutz'         => [
                'vorbedingungen' => Schutz::nurSsoVorbedingungen(),
                'notzugaenge'    => array_map(static fn (array $u): string => (string) $u['username'], Schutz::notzugaenge()),
                'warnungen'      => Schutz::nurSsoWarnungen(),
            ],
        ]);
    }

    /** Aussteller, Client-ID, Secret (leer = unverändert, „-“ = entfernen) und Beschriftung. */
    public function verbindung(Request $request): void
    {
        $r = Einstellungen::verbindungSpeichern(self::feld('aussteller'), self::feld('client_id'), self::feld('client_secret'), self::feld('name'));
        if (!$r['ok']) {
            Flash::error($r['message']);
        } elseif (!empty($r['warnung'])) {
            Flash::warning($r['message']);
        } else {
            Flash::success($r['message']);
        }
        $this->redirect(self::ZIEL);
    }

    /** Adresse von Authentik und API-Token (leer = unverändert, „-“ = entfernen) – ohne Netz. */
    public function authentikZugang(Request $request): void
    {
        self::melden(Authentik::zugangSpeichern(self::feld('adresse'), self::feld('token')));
        $this->redirect(self::ZIEL . '#authentik');
    }

    /**
     * „In Authentik einrichten“: Provider und Anwendung dort anlegen, die
     * Verbindung hier eintragen, auf Wunsch gleich prüfen und einschalten –
     * alles ohne die Sitzung zu halten.
     */
    public function authentikEinrichten(Request $request): void
    {
        $slug = self::feld('slug');
        $anwendung = self::feld('anwendung');
        $einschalten = self::feld('einschalten') === '1';
        [$r, $angemeldet] = $this->ohneSitzungssperre(static function () use ($slug, $anwendung, $einschalten): array {
            $r = Authentik::einrichten($slug, $anwendung);
            if ($r['ok'] && $einschalten && empty($r['wartung'])) {
                $an = Einstellungen::einschalten();
                $r['message'] .= ' ' . $an['message'];
                if (!$an['ok']) {
                    $r['warnung'] = true;
                }
            }
            return $r;
        });
        if (!$angemeldet) {
            $this->redirect('/login');
            return;
        }
        self::melden($r);
        $this->redirect(self::ZIEL . '#authentik');
    }

    /** „Trennen“: SSO aus, in Authentik Provider und Anwendung dieser Einrichtung löschen, hier Client-ID und Secret entfernen. */
    public function authentikTrennen(Request $request): void
    {
        [$r, $angemeldet] = $this->ohneSitzungssperre(static fn (): array => Authentik::trennen());
        if (!$angemeldet) {
            $this->redirect('/login');
            return;
        }
        self::melden($r);
        $this->redirect(self::ZIEL . '#authentik');
    }

    /** „Verbindung prüfen“: frisch, ohne die Sitzung zu halten; der Befund steht danach auf der Seite. */
    public function pruefen(Request $request): void
    {
        [$p, $angemeldet] = $this->ohneSitzungssperre(static fn (): array => Anbieter::pruefen());
        if (!$angemeldet) {
            $this->redirect('/login');
            return;
        }
        if ($p['ok']) {
            Flash::success('Verbindung geprüft – alles in Ordnung.' . (Einstellungen::schalter(Einstellungen::AKTIV) ? '' : ' Jetzt lässt sich die Anmeldung einschalten.'));
        } else {
            Flash::error('Verbindung geprüft – ' . self::ersterFehler($p['befunde']));
        }
        $this->redirect(self::ZIEL);
    }

    /** Einschalten (prüft frisch, ohne die Sitzung zu halten) bzw. Ausschalten (laufende SSO-Sitzungen enden). */
    public function schalten(Request $request): void
    {
        if (self::feld('an') === '1') {
            [$r, $angemeldet] = $this->ohneSitzungssperre(static fn (): array => Einstellungen::einschalten());
            if (!$angemeldet) {
                $this->redirect('/login');
                return;
            }
        } else {
            $r = Einstellungen::ausschalten();
        }
        $r['ok'] ? Flash::success($r['message']) : Flash::error($r['message']);
        $this->redirect(self::ZIEL);
    }

    /**
     * Scopes, Gruppen-Claim, Pflichtgruppen, automatische Anlage, Verknüpfung
     * über den Benutzernamen (einschalten nur mit allen Rechten, an nur mit
     * dem Stand der Verbindung, die das Formular zeigte – optionenSpeichern
     * prüft beides), Rücksprung, Tage ohne Anmeldung.
     */
    public function optionen(Request $request): void
    {
        $r = Einstellungen::optionenSpeichern([
            'scopes'            => self::feld('scopes'),
            'gruppen_claim'     => self::feld('gruppen_claim'),
            'pflichtgruppen'    => self::feld('pflichtgruppen'),
            'anlegen'           => self::feld('anlegen') === '1',
            'verknuepfen_name'  => self::feld('verknuepfen_name') === '1',
            'verbindung'        => self::feld('verbindung'),
            'abmelde_rueckkehr' => self::feld('abmelde_rueckkehr') === '1',
            'inaktiv_tage'      => self::feld('inaktiv_tage'),
        ]);
        $r['ok'] ? Flash::success($r['message']) : Flash::error($r['message']);
        $this->redirect(self::ZIEL . '#optionen');
    }

    /**
     * Der Schutz: Verwaltung per SSO, MFA-Pflicht für Verwaltungskonten,
     * „nur SSO“ – nur mit allen Rechten (sonst 403). Das Formular schickt alle
     * drei Häkchen (fehlt eins, ist es aus); „nur SSO“ einschalten verlangt
     * die Vorbedingungen und das Eintippen (Einstellungen::schutzSpeichern).
     */
    public function schutz(Request $request): void
    {
        if (!Auth::can('*')) {
            Response::forbidden('Verwaltung per SSO, MFA und „nur SSO“ ändert nur, wer alle Rechte hat.');
            return;
        }
        $r = Einstellungen::schutzSpeichern([
            'admins'         => self::feld('admins') === '1',
            'mfa_verwaltung' => self::feld('mfa_verwaltung') === '1',
            'nur_sso'        => self::feld('nur_sso') === '1',
        ], self::feld('bestaetigung'));
        $r['ok'] ? Flash::success($r['message']) : Flash::error($r['message']);
        $this->redirect(self::ZIEL . '#schutz');
    }

    /**
     * Kundenzugänge über Gruppen (`sso.kunden`) an/aus – nur mit „Kunden
     * pflegen“ (sonst 403); Einstellungen::kundenSchalten prüft den Rest.
     */
    public function kunden(Request $request): void
    {
        if (!Auth::can('kunden.manage')) {
            Response::forbidden('Kundenzugänge über Gruppen schaltet nur, wer Kunden pflegen darf.');
            return;
        }
        $r = Einstellungen::kundenSchalten(self::feld('kunden') === '1');
        $r['ok'] ? Flash::success($r['message']) : Flash::error($r['message']);
        $this->redirect(self::ZIEL . '#kunden');
    }

    /**
     * Gruppe → Rolle oder → Kunde – Konten::zuordnungFehler entscheidet. Von
     * der Kundenseite (zurueck=kunde) geht es dorthin zurück, sonst zur Karte.
     */
    public function zuordnung(Request $request): void
    {
        $art = self::feld('art') === '' ? 'rolle' : self::feld('art');
        $zielId = self::zahl('ziel_id');
        $r = Konten::zuordnungSpeichern(self::feld('gruppe'), $art, $zielId);
        if (!$r['ok']) {
            Flash::error($r['message']);
        } else {
            Flash::success($r['message']);
            if (isset($r['hinweis'])) {
                Flash::warning($r['hinweis']);
            }
        }
        $this->redirect(self::zurueck($art, $zielId));
    }

    public function zuordnungLoeschen(Request $request, array $params): void
    {
        $r = Konten::zuordnungLoeschen(self::id($params));
        $r['ok'] ? Flash::success($r['message']) : Flash::error($r['message']);
        $this->redirect(self::zurueck((string) ($r['art'] ?? 'rolle'), (int) ($r['ziel_id'] ?? 0)));
    }

    /** Eine Anmeldeanfrage an ein bestehendes Konto freischalten – aus dem Browser kommen nur die beiden IDs. */
    public function anfrageFreischalten(Request $request, array $params): void
    {
        $r = Konten::anfrageFreischalten(self::id($params), self::zahl('user_id'));
        $r['ok'] ? Flash::success($r['message']) : Flash::error($r['message']);
        $this->redirect(self::ZIEL . '#anfragen');
    }

    /** Zu einer Anmeldeanfrage ein neues Konto anlegen (nur SSO, Rollen von Hand). */
    public function anfrageAnlegen(Request $request, array $params): void
    {
        $rollen = is_array($_POST['rollen'] ?? null) ? array_values(array_filter($_POST['rollen'], 'is_string')) : [];
        $r = Konten::anfrageAnlegen(self::id($params), [
            'username'    => self::feld('username'),
            'rollen'      => $rollen,
            'gueltig_bis' => self::feld('gueltig_bis'),
        ]);
        $r['ok'] ? Flash::success($r['message']) : Flash::error($r['message']);
        $this->redirect(self::ZIEL . '#anfragen');
    }

    public function anfrageVerwerfen(Request $request, array $params): void
    {
        $r = Konten::anfrageVerwerfen(self::id($params));
        $r['ok'] ? Flash::success($r['message']) : Flash::error($r['message']);
        $this->redirect(self::ZIEL . '#anfragen');
    }

    // ------------------------------------------------------------ intern

    /** @param array{ok:bool,message:string,warnung?:bool,wartung?:bool} $r */
    private static function melden(array $r): void
    {
        if (!$r['ok']) {
            !empty($r['wartung']) ? Flash::warning($r['message']) : Flash::error($r['message']);
        } elseif (!empty($r['warnung'])) {
            Flash::warning($r['message']);
        } else {
            Flash::success($r['message']);
        }
    }

    /** Ein Feld nur aus dem Formular – ein Array oder ein Wert aus der Adresse zählt als leer. */
    private static function feld(string $name): string
    {
        return is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
    }

    private static function zahl(string $name): int
    {
        $wert = trim(self::feld($name));
        return ctype_digit($wert) && strlen($wert) <= 10 ? (int) $wert : 0;
    }

    /** Wohin nach einer Zuordnung: die Kundenseite (nur mit zurueck=kunde, ID als Zahl) oder die passende Karte. */
    private static function zurueck(string $art, int $kundeId): string
    {
        if ($art === 'kunde' && $kundeId > 0 && self::feld('zurueck') === 'kunde') {
            return '/kunden/' . $kundeId . '?tab=zugaenge#sso-gruppen';
        }
        return self::ZIEL . ($art === 'kunde' ? '#kunden' : '#gruppen');
    }

    private static function id(array $params): int
    {
        $id = (string) ($params['id'] ?? '');
        return ctype_digit($id) && strlen($id) <= 10 ? (int) $id : 0;
    }

    /** @param list<array{ok:bool,text:string}> $befunde */
    private static function ersterFehler(array $befunde): string
    {
        foreach ($befunde as $b) {
            if (!$b['ok']) {
                return $b['text'];
            }
        }
        return 'nicht in Ordnung.';
    }
}
