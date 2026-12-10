<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Auth\Auth;
use App\Auth\Zugriff;
use App\Berichte\BerichtService;
use App\Berichte\InbetriebnahmeSchema;
use App\Berichte\InbetriebnahmeVorbelegung;
use App\Services\AnlagenService;
use App\Services\AufbauService;
use App\Services\InventarService;
use App\Services\SiteService;
use App\Support\Database;
use App\Support\Flash;
use App\Support\Request;
use App\Support\Response;

/**
 * Inbetriebnahmeprotokolle „Stromerzeuger“: Generatoren wählen (mobil
 * zuerst), ein Protokoll anlegen, Generatoren hinzufügen und entfernen.
 * Alles Weitere (Formular, Autosave, Unterschriften, Kundenmodus, PDF)
 * läuft über die Wege der Übergabeberichte (BerichtController), die nach
 * der Art verzweigen.
 *
 * Dünn: woran jemand arbeiten darf und jede ID aus der Anfrage prüft
 * BerichtService bzw. InbetriebnahmeVorbelegung::auswahl(). Keine Anfrage
 * wartet auf etwas außerhalb – die Schreibsperre eines Updates prüft der
 * Router vor jedem POST.
 */
final class InbetriebnahmeController extends Controller
{
    /** Höchstens so viele Inventar-Generatoren in der Auswahl. */
    private const INVENTAR_HOECHSTENS = 500;

    /** Die Liste der Inbetriebnahmeprotokolle ist die gefilterte Liste der Protokolle. */
    public function liste(Request $request): void
    {
        $this->redirect('/berichte?art=inbetriebnahme');
    }

    /**
     * Wo? (Standort oder „ohne Standort“), welche Generatoren? Parameter:
     * site, aufbau, anlage, inventar, zu (ID eines Entwurfs, zu dem
     * Generatoren dazukommen).
     */
    public function neu(Request $request): void
    {
        $zu = null;
        if ($request->int('zu') > 0) {
            $zu = BerichtService::find($request->int('zu'));
            if ($zu === null || !BerichtService::sichtbar($zu) || !BerichtService::istInbetriebnahme($zu) || !BerichtService::darfBearbeiten($zu)) {
                Response::notFound('Diesen Entwurf gibt es nicht.');
                return;
            }
        }
        $anlage = $request->int('anlage') > 0 ? AnlagenService::find($request->int('anlage')) : null;
        if ($anlage !== null && ((int) $anlage['ist_vorlage'] === 1 || $anlage['art'] !== 'generator' || $anlage['site_id'] === null || !Zugriff::siehtObjekt($anlage))) {
            $anlage = null;
        }
        $aufbau = $request->int('aufbau') > 0 ? AufbauService::find($request->int('aufbau')) : null;
        $ohneStandort = $request->str('site') === 'ohne';
        $siteId = match (true) {
            $zu !== null      => $zu['site_id'],
            $anlage !== null  => (int) $anlage['site_id'],
            $aufbau !== null  => (int) $aufbau['site_id'],
            default           => $request->int('site') ?: null,
        };
        if ($zu === null && $aufbau !== null && $request->int('site') > 0 && (int) $aufbau['site_id'] !== $request->int('site')) {
            Response::forbidden('Der Aufbau gehört zu einem anderen Standort.');
            return;
        }
        $site = $siteId !== null ? SiteService::find((int) $siteId) : null;
        if ($site !== null && !Zugriff::darfStandortAendern((int) $siteId)) {
            Response::forbidden('Für diesen Standort fehlt eine Freigabe mit „bearbeiten“ – Protokolle legt an, wer dort ändern darf.');
            return;
        }
        $standorte = array_values(array_filter(SiteService::all(), static fn (array $s): bool => Zugriff::darfStandortAendern((int) $s['id'])));
        $gewaehlt = $site !== null || $ohneStandort || $zu !== null;

        $schon = ['objekte' => [], 'inventar' => []];
        if ($zu !== null) {
            foreach (Database::select('SELECT objekt_id, inventar_id FROM bericht_aggregate WHERE bericht_id = ?', [(int) $zu['id']]) as $r) {
                if ($r['objekt_id'] !== null) {
                    $schon['objekte'][(int) $r['objekt_id']] = true;
                }
                if ($r['inventar_id'] !== null) {
                    $schon['inventar'][(int) $r['inventar_id']] = true;
                }
            }
        }
        $aufbauten = [];
        if ($site !== null && $zu === null) {
            $aufbau ??= AufbauService::aktiv((int) $site['id']);
            $aufbauten = AufbauService::liste((int) $site['id']);
        }

        // Am Standort: Generatoren, die der Benutzer sieht.
        $anlagen = [];
        $mitStueck = [];
        if ($site !== null) {
            foreach (AnlagenService::liste(['site_id' => (int) $site['id'], 'art' => 'generator']) as $o) {
                if (!Zugriff::siehtObjekt($o)) {
                    continue;
                }
                $stueck = null;
                foreach (InventarService::einsaetzeAnObjekt((int) $o['id']) as $e) {
                    if ($e['inventar_art'] === 'generator') {
                        $stueck = $e;
                        $mitStueck[(int) $e['inventar_id']] = (int) $o['id'];
                        break;
                    }
                }
                $anlagen[] = ['objekt' => $o, 'stueck' => $stueck, 'schon' => isset($schon['objekte'][(int) $o['id']]),
                    'gewaehlt' => ($anlage !== null && (int) $anlage['id'] === (int) $o['id']) || ($anlage === null && $aufbau !== null && (int) $o['fest'] === 0 && $zu === null)];
            }
        }
        // Aus dem Inventar: nur mit „Datenquellen ansehen“, höchstens 500.
        $inventar = [];
        if (Auth::can('datenquellen.view') && $gewaehlt) {
            $vor = $request->int('inventar');
            foreach (array_slice(InventarService::fuerBetrachter(InventarService::liste(['art' => 'generator'])), 0, self::INVENTAR_HOECHSTENS) as $i) {
                $inventar[] = ['stueck' => $i, 'schon' => isset($schon['inventar'][(int) $i['id']]),
                    'mit_anlage' => $mitStueck[(int) $i['id']] ?? null, 'gewaehlt' => $vor > 0 && $vor === (int) $i['id']];
            }
        }
        $letzte = InbetriebnahmeVorbelegung::letzteJe(array_map(static fn (array $a): int => (int) $a['objekt']['id'], $anlagen),
            array_map(static fn (array $i): int => (int) $i['stueck']['id'], $inventar));

        $this->view('inbetriebnahme/neu', [
            'site'         => $site,
            'ohneStandort' => $ohneStandort && $site === null,
            'standorte'    => $standorte,
            'aufbau'       => $aufbau,
            'aufbauten'    => $aufbauten,
            'anlagen'      => $anlagen,
            'inventar'     => $inventar,
            'mitInventar'  => Auth::can('datenquellen.view'),
            'letzte'       => $letzte,
            'zu'           => $zu,
            'gewaehlt'     => $gewaehlt,
            'scripts'      => ['/assets/js/bericht-inbetriebnahme.js'],
        ]);
    }

    public function anlegen(Request $request): void
    {
        $siteId = $request->int('site_id') ?: null;
        $aufbauId = $request->int('aufbau_id') ?: null;
        $e = BerichtService::inbetriebnahmeAnlegen($siteId, $aufbauId, $request->arr('objekte'), $request->arr('inventar'), $request->int('von_hand'));
        if (!$e['ok']) {
            Flash::error($e['message']);
            $this->redirect('/berichte/inbetriebnahme/neu' . ($siteId !== null ? '?site=' . $siteId : ($request->str('ohne') === '1' ? '?site=ohne' : '')));
            return;
        }
        Flash::success($e['message'] . ' Eingaben werden laufend gespeichert.');
        foreach ($e['hinweise'] ?? [] as $h) {
            Flash::info($h);
        }
        $this->redirect('/berichte/' . (int) $e['id'] . '#aggregat-' . (string) $e['z']);
    }

    /** Generatoren zu einem Entwurf hinzufügen (Formular der Auswahlseite mit `zu`). */
    public function hinzufuegen(Request $request, array $params): void
    {
        $id = ctype_digit((string) ($params['id'] ?? '')) ? (int) $params['id'] : 0;
        $e = BerichtService::aggregateHinzufuegen($id, $request->int('version', -1), $request->arr('objekte'), $request->arr('inventar'), $request->int('von_hand'));
        if ($request->wantsJson()) {
            $status = (int) ($e['status'] ?? 200);
            unset($e['status']);
            $this->json($e, $status);
            return;
        }
        if (!$e['ok']) {
            if ((int) ($e['status'] ?? 0) === 404) {
                Response::notFound((string) $e['message']);
                return;
            }
            Flash::error($e['message']);
            $this->redirect('/berichte/inbetriebnahme/neu?zu=' . $id);
            return;
        }
        Flash::success($e['message']);
        foreach ($e['hinweise'] ?? [] as $h) {
            Flash::info($h);
        }
        $this->redirect('/berichte/' . $id . '#aggregat-' . (string) $e['z']);
    }

    /** Einen Generator entfernen – JSON: _token, version, z. Kein automatischer Neuversuch im Browser. */
    public function entfernen(Request $request, array $params): void
    {
        $id = ctype_digit((string) ($params['id'] ?? '')) ? (int) $params['id'] : 0;
        $z = $request->str('z');
        if (preg_match(InbetriebnahmeSchema::ZEILE, $z) !== 1) {
            $this->json(['ok' => false, 'message' => 'Diesen Generator gibt es im Protokoll nicht.'], 404);
            return;
        }
        $e = BerichtService::aggregatEntfernen($id, $request->int('version', -1), $z);
        $status = (int) ($e['status'] ?? 200);
        unset($e['status']);
        $this->json($e, $status);
    }
}
