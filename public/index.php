<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use App\Controllers\AnlagenController;
use App\Controllers\ApiController;
use App\Controllers\AuditController;
use App\Controllers\AufbauController;
use App\Controllers\AuthController;
use App\Controllers\BereichController;
use App\Controllers\BerichtController;
use App\Controllers\BenutzerController;
use App\Controllers\DashboardController;
use App\Controllers\DatenquellenController;
use App\Controllers\InstanzenController;
use App\Controllers\InbetriebnahmeController;
use App\Controllers\InventarController;
use App\Controllers\EinstellungenController;
use App\Controllers\GeraeteImportController;
use App\Controllers\GeraetepruefungController;
use App\Controllers\KarteController;
use App\Controllers\KatalogImportController;
use App\Controllers\KundenbereichController;
use App\Controllers\KundenController;
use App\Controllers\PruefnachweiseController;
use App\Controllers\LocationController;
use App\Controllers\ManifestController;
use App\Controllers\PruefberichteController;
use App\Controllers\PruefgeraeteController;
use App\Controllers\PrueflingeController;
use App\Controllers\MqttZugaengeController;
use App\Controllers\SchnittstelleController;
use App\Controllers\SsoController;
use App\Controllers\SsoEinstellungenController;
use App\Controllers\StandortController;
use App\Controllers\StatistikController;
use App\Controllers\SteckerController;
use App\Controllers\SteuerungController;
use App\Controllers\TankController;
use App\Controllers\VerteilerAbgleichController;
use App\Controllers\VorschlaegeController;
use App\Support\Request;
use App\Support\Router;
use App\Support\Session;

/*
 * Die Schnittstelle für andere Instanzen (/api/v1) läuft vor Sitzung und
 * Router: ohne Cookie, ohne CSRF-Token, ohne Weiterleitung auf die
 * Anmeldung – jede Anfrage meldet sich mit ihrem Token selbst an und
 * bekommt JSON zurück.
 */
$anfrage = new Request();
if (ApiController::zustaendig($anfrage->path())) {
    (new ApiController())->bearbeiten($anfrage);
    return;
}

Session::start();

$router = new Router();

// ---------------------------------------------------------------- Anmeldung
$router->get('/manifest', [ManifestController::class, 'manifest']);
$router->get('/login', [AuthController::class, 'showLogin']);
$router->post('/login', [AuthController::class, 'login']);
$router->post('/logout', [AuthController::class, 'logout']);
$router->get('/profil', [AuthController::class, 'profile']);
$router->post('/profil/passwort', [AuthController::class, 'changePassword']);

// ---------------------------------------------------------------- Anmeldung über SSO (OpenID Connect)
/*
 * Optional. Start, Verbinden und Bestätigen sind Links (GET), keine
 * Formulare: CSP form-action 'self' gälte in Chromium sonst auch für die
 * Weiterleitung zum Anbieter. Der Rückruf kommt als GET (response_mode=query,
 * das Sitzungs-Cookie ist SameSite=Lax) und ist durch state (Sitzung,
 * einmalig), PKCE und nonce geschützt – ein CSRF-Token gibt es dort nicht.
 * Ziele außerhalb dieser Seite kommen nur aus der geprüften Discovery. Ohne
 * Recht an der Route: Start und Rückruf gehen ohne Anmeldung, /abgemeldet nur
 * abgemeldet; Verbinden (erst das Kennwort per POST, dann der Link) und
 * Bestätigen (nur von dieser Seite, Sec-Fetch-Site) und Lösen im Profil
 * prüfen die Anmeldung selbst. HEAD verbraucht nirgends etwas. Bestätigen und Rückruf
 * sind auch im Kundenmodus offen (Kundenmodus::erlaubt) – dort nur für das
 * Entsperren genau dieses Berichts.
 */
$router->get('/login/sso', [SsoController::class, 'start']);
$router->get('/login/sso/rueckruf', [SsoController::class, 'rueckruf']);
$router->post('/profil/sso/verbinden', [SsoController::class, 'verbindenVorbereiten']);  // angemeldet mit Kennwort; Kennwort noch einmal
$router->get('/login/sso/verbinden', [SsoController::class, 'verbinden']);      // danach, höchstens fünf Minuten
$router->get('/login/sso/bestaetigen', [SsoController::class, 'bestaetigen']);  // angemeldet; Step-up
$router->get('/abgemeldet', [SsoController::class, 'abgemeldet']);
$router->post('/profil/sso/loesen', [SsoController::class, 'profilLoesen']);

// ---------------------------------------------------------------- Kundenbereich
/*
 * Nur für Kundenzugänge (users.kunde_id); Personal bekommt 403. Kein Recht an
 * der Route – Kundenzugänge haben keine Rechte; KundenbereichController::kunde()
 * prüft das Konto, KundenSicht jede ID gegen den Kunden (fremd = nicht
 * vorhanden = 404). Kundenzugänge erreichen nichts anderes (Tor im Router,
 * Kundenbereich::erlaubt). Was Kunden sehen, kommt aus Freigaben am Kunden
 * (nur Standorte) und aus ausdrücklicher Zuordnung – nie aus dem Standort
 * allein. Rentalmanagement wird von hier aus nie gefragt.
 */
$router->get('/kundenbereich', [KundenbereichController::class, 'index']);
$router->get('/kundenbereich/locations', [KundenbereichController::class, 'locations']);
$router->get('/kundenbereich/locations/{id}', [KundenbereichController::class, 'location']);
$router->get('/kundenbereich/locations/{id}/plan/{etage}', [KundenbereichController::class, 'plan']);
$router->get('/kundenbereich/locations/{id}/plan/{etage}/vorschau', [KundenbereichController::class, 'planVorschau']);
$router->get('/kundenbereich/protokolle', [KundenbereichController::class, 'protokolle']);
$router->get('/kundenbereich/protokolle/{id}', [KundenbereichController::class, 'protokoll']);
$router->get('/kundenbereich/protokolle/{id}/pdf', [KundenbereichController::class, 'protokollPdf']);
// Prüfnachweise (DGUV V3): nur freigegebene des Kunden; das PDF als Datei (fremdes Dokument).
$router->get('/kundenbereich/pruefnachweise', [KundenbereichController::class, 'nachweise']);
$router->get('/kundenbereich/pruefnachweise/{id}/pdf', [KundenbereichController::class, 'nachweisPdf']);
$router->get('/kundenbereich/konto', [KundenbereichController::class, 'konto']);
$router->post('/kundenbereich/konto/kennwort', [KundenbereichController::class, 'kennwort']);
$router->get('/kundenbereich/hilfe', [KundenbereichController::class, 'hilfe']);
// Einmal-Link zum Festlegen des Kennworts: ohne Anmeldung – das Token ist die
// Berechtigung (einmal, mit Ablauf). Das Speichern ist ein POST mit CSRF-Token.
$router->get('/kundenbereich/einrichten/{token}', [KundenbereichController::class, 'einrichten']);
$router->post('/kundenbereich/einrichten/{token}', [KundenbereichController::class, 'einrichtenSpeichern']);

// ---------------------------------------------------------------- Kunden (Personal)
/*
 * Die Kundenverwaltung: ansehen mit „kunden.view“, pflegen mit
 * „kunden.manage“. Zugänge und Freigaben sieht nur, wer pflegen darf;
 * Standorte freigeben zusätzlich nur, wer alles sieht (prüft
 * KundenService). Jede {uid}, {fid}, {vid} und {nid} wird gegen den Kunden {id} geprüft.
 * Ein Link oder vorläufiges Kennwort steht nur in der Antwort auf das
 * Anlegen (no-store). Eine Firma in Rentalmanagement suchen und verknüpfen
 * zusätzlich nur mit „berichte.rental“ (prüft KundenService); die Suche
 * gleicht womöglich erst die Merkliste ab, ohne die Sitzung zu halten.
 * Frühere Eventworx-Vorgänge ({vid}) lassen sich nur noch lösen.
 */
$router->get('/kunden', [KundenController::class, 'index'], 'kunden.view');
$router->post('/kunden/speichern', [KundenController::class, 'speichern'], 'kunden.manage');
$router->get('/kunden/{id}', [KundenController::class, 'show'], 'kunden.view');
$router->post('/kunden/{id}/loeschen', [KundenController::class, 'loeschen'], 'kunden.manage');
$router->post('/kunden/{id}/zugang', [KundenController::class, 'zugangAnlegen'], 'kunden.manage');
$router->post('/kunden/{id}/zugang/{uid}', [KundenController::class, 'zugang'], 'kunden.manage');
$router->post('/kunden/{id}/freigabe', [KundenController::class, 'freigabeSpeichern'], 'kunden.manage');
$router->post('/kunden/{id}/freigabe/{fid}/loeschen', [KundenController::class, 'freigabeLoeschen'], 'kunden.manage');
$router->post('/kunden/{id}/rental/suche', [KundenController::class, 'rentalSuche'], 'kunden.manage');
$router->post('/kunden/{id}/rental/verknuepfen', [KundenController::class, 'rentalVerknuepfen'], 'kunden.manage');
$router->post('/kunden/{id}/rental/loesen', [KundenController::class, 'rentalLoesen'], 'kunden.manage');
$router->post('/kunden/{id}/vorgang/{vid}/loesen', [KundenController::class, 'vorgangLoesen'], 'kunden.manage');
// Prüfnachweise (DGUV V3) des Kunden: hinterlegen, korrigieren, freigeben,
// zurückziehen, löschen mit „kunden.nachweise“; die Datei ansehen mit
// „kunden.view“. Jede {nid} wird gegen den Kunden {id} geprüft. Neue Nachweise
// nur von Hand oder aus der Geräteprüfung.
$router->post('/kunden/{id}/nachweise/hochladen', [PruefnachweiseController::class, 'hochladen'], 'kunden.nachweise');
$router->post('/kunden/{id}/nachweise/{nid}/speichern', [PruefnachweiseController::class, 'speichern'], 'kunden.nachweise');
$router->post('/kunden/{id}/nachweise/{nid}/status', [PruefnachweiseController::class, 'status'], 'kunden.nachweise');
$router->post('/kunden/{id}/nachweise/{nid}/loeschen', [PruefnachweiseController::class, 'loeschen'], 'kunden.nachweise');
$router->get('/kunden/{id}/nachweise/{nid}/datei', [PruefnachweiseController::class, 'datei'], 'kunden.view');

// ---- Geräteprüfung
/*
 * DGUV V3 mit dem Prüfgerät BENNING ST 755+: Prüflinge (eigener Bestand und
 * Geräte der Kunden), Import und Export der Datenbank des Prüfgeräts,
 * Prüfabläufe, Prüfungen und Prüfberichte. Ansehen mit
 * „geraetepruefung.view“, pflegen mit „geraetepruefung.manage“,
 * unterschreiben mit „geraetepruefung.unterschreiben“ (dazu prüft der Service
 * vollen Namen und Qualifikation des Kontos). Prüflinge hängen an keinem
 * Standort – jede {id} prüft der Service selbst (fremd oder unbekannt = 404).
 * Einen Bericht als Prüfnachweis an einen Kunden geben braucht
 * „kunden.nachweise“ – auch den Entwurf, den das Unterschreiben anlegt (ohne
 * das Recht prüft der Service es und legt keinen an). Feste Pfade vor {id}:
 * {id} passt auf jedes Wort.
 */
$router->get('/geraetepruefung', [GeraetepruefungController::class, 'index'], 'geraetepruefung.view');
$router->get('/geraetepruefung/prueflinge', [PrueflingeController::class, 'index'], 'geraetepruefung.view');
$router->get('/geraetepruefung/prueflinge/neu', [PrueflingeController::class, 'neu'], 'geraetepruefung.manage');
$router->post('/geraetepruefung/prueflinge/speichern', [PrueflingeController::class, 'speichern'], 'geraetepruefung.manage');
$router->get('/geraetepruefung/prueflinge/{id}', [PrueflingeController::class, 'show'], 'geraetepruefung.view');
$router->get('/geraetepruefung/prueflinge/{id}/bearbeiten', [PrueflingeController::class, 'bearbeiten'], 'geraetepruefung.manage');
$router->post('/geraetepruefung/prueflinge/{id}/loeschen', [PrueflingeController::class, 'loeschen'], 'geraetepruefung.manage');
// Import: hochladen → Vorschau (abgelegt unter storage/cache, Kennung in der
// Sitzung) → übernehmen nur mit der Auswahl aus dem Formular, nie still.
$router->get('/geraetepruefung/import', [GeraeteImportController::class, 'index'], 'geraetepruefung.manage');
$router->post('/geraetepruefung/import/vorschau', [GeraeteImportController::class, 'vorschau'], 'geraetepruefung.manage');
$router->post('/geraetepruefung/import/uebernehmen', [GeraeteImportController::class, 'uebernehmen'], 'geraetepruefung.manage');
$router->post('/geraetepruefung/import/verwerfen', [GeraeteImportController::class, 'verwerfen'], 'geraetepruefung.manage');
$router->get('/geraetepruefung/export', [GeraeteImportController::class, 'export'], 'geraetepruefung.manage');
$router->post('/geraetepruefung/export', [GeraeteImportController::class, 'exportieren'], 'geraetepruefung.manage');
$router->get('/geraetepruefung/pruefablaeufe', [GeraeteImportController::class, 'pruefablaeufe'], 'geraetepruefung.view');
$router->post('/geraetepruefung/pruefablaeufe/{id}/speichern', [GeraeteImportController::class, 'pruefablaufSpeichern'], 'geraetepruefung.manage');
// Prüfungen und Prüfberichte: Unterschreiben friert ein (Nummer, Inhalt,
// Siegel, PDF in einem Schritt); eine Korrektur ist eine neue Fassung.
$router->get('/geraetepruefung/pruefungen', [PruefberichteController::class, 'index'], 'geraetepruefung.view');
$router->get('/geraetepruefung/pruefungen/{id}', [PruefberichteController::class, 'show'], 'geraetepruefung.view');
$router->post('/geraetepruefung/unterschreiben', [PruefberichteController::class, 'unterschreiben'], 'geraetepruefung.unterschreiben');
$router->post('/geraetepruefung/berichte/{id}/korrektur', [PruefberichteController::class, 'korrektur'], 'geraetepruefung.unterschreiben');
$router->post('/geraetepruefung/berichte/{id}/nachweis', [PruefberichteController::class, 'nachweis'], 'kunden.nachweise');
$router->get('/geraetepruefung/berichte/{id}/pdf', [PruefberichteController::class, 'pdf'], 'geraetepruefung.view');

// ---------------------------------------------------------------- Übersicht
$router->get('/', [DashboardController::class, 'start']);
$router->get('/dashboard', [DashboardController::class, 'index'], 'dashboard.view');
$router->get('/dashboard/live', [DashboardController::class, 'live'], 'dashboard.view');

// ---------------------------------------------------------------- Karte
/*
 * Die Karte ist der Grundriss aus MasterAdmin (dieselben Kacheln, dieselbe
 * Leaflet-Ansicht), belegt mit Anlagen, Kabeln, Kabelwegen und Kabelbrücken.
 * Lesen darf, wer die Karte sehen darf; die Anlagen darauf filtert
 * Zugriff nach den Freigaben.
 */
$router->get('/karte', [KarteController::class, 'index'], 'karte.view');
$router->get('/karte/{id}/stand', [KarteController::class, 'stand'], 'karte.view');
$router->get('/karte/{id}/live', [KarteController::class, 'live'], 'karte.view');
$router->get('/karte/{id}/material', [KarteController::class, 'material'], 'karte.view');
$router->get('/karte/{id}/geojson', [KarteController::class, 'geojson'], 'karte.view');
$router->get('/karte/objekt/{id}', [KarteController::class, 'objekt'], 'karte.view');
$router->get('/karte/leitung/{id}', [KarteController::class, 'leitung'], 'karte.view');
$router->post('/karte/objekt/setzen', [KarteController::class, 'objektSetzen'], 'anlagen.manage');
$router->post('/karte/objekt/verschieben', [KarteController::class, 'objektVerschieben'], 'anlagen.manage');
$router->post('/karte/objekt/entfernen', [KarteController::class, 'objektEntfernen'], 'anlagen.manage');
$router->post('/karte/leitung/speichern', [KarteController::class, 'leitungSpeichern'], 'leitungen.manage');
$router->post('/karte/leitung/verlauf', [KarteController::class, 'leitungVerlauf'], 'leitungen.manage');
$router->post('/karte/leitung/ende', [KarteController::class, 'leitungEnde'], 'leitungen.manage');
$router->post('/karte/leitung/loeschen', [KarteController::class, 'leitungLoeschen'], 'leitungen.manage');
$router->post('/karte/massstab', [KarteController::class, 'massstab'], 'plans.manage');
$router->post('/karte/georeferenz', [KarteController::class, 'georeferenz'], 'plans.manage');
$router->get('/grundriss/{id}/datei', [KarteController::class, 'planDatei'], 'karte.view');
$router->get('/grundriss/{id}/kachel/{z}/{x}/{y}', [KarteController::class, 'planKachel'], 'karte.view');
// Plan neu rechnen: anstoßen (Recht „Grundrisse verwalten“, dazu „bearbeiten“ am Standort) und nachfragen, wie weit es ist.
$router->get('/grundriss/{id}/kacheln/stand', [KarteController::class, 'planStand'], 'karte.view');
$router->post('/grundriss/{id}/neu-rechnen', [KarteController::class, 'planNeuRechnen'], 'plans.manage');

// ---------------------------------------------------------------- Anlagen
$router->get('/anlagen', [AnlagenController::class, 'index'], 'anlagen.view');
$router->get('/anlagen/baum', [AnlagenController::class, 'baum'], 'anlagen.view');
$router->get('/anlagen/katalog', [AnlagenController::class, 'katalog'], 'anlagen.view');
// Katalog importieren (Standard-Verteiler und Aggregate aus einer Datei):
// dazu alle Standorte, für neue Steckertypen „stecker.manage“ – prüft der Controller.
$router->get('/anlagen/katalog/import', [KatalogImportController::class, 'index'], 'anlagen.manage');
$router->post('/anlagen/katalog/import/vorschau', [KatalogImportController::class, 'vorschau'], 'anlagen.manage');
$router->post('/anlagen/katalog/import/uebernehmen', [KatalogImportController::class, 'uebernehmen'], 'anlagen.manage');
$router->post('/anlagen/katalog/import/verwerfen', [KatalogImportController::class, 'verwerfen'], 'anlagen.manage');
$router->get('/anlagen/neu', [AnlagenController::class, 'neu'], 'anlagen.manage');
$router->post('/anlagen/speichern', [AnlagenController::class, 'speichern'], 'anlagen.manage');
$router->get('/anlagen/{id}', [AnlagenController::class, 'show'], 'anlagen.view');
$router->get('/anlagen/{id}/druck', [AnlagenController::class, 'druck'], 'anlagen.view');
$router->get('/anlagen/{id}/live', [AnlagenController::class, 'live'], 'anlagen.view');
$router->get('/anlagen/{id}/bearbeiten', [AnlagenController::class, 'bearbeiten'], 'anlagen.manage');
$router->post('/anlagen/{id}/loeschen', [AnlagenController::class, 'loeschen'], 'anlagen.manage');
$router->post('/anlagen/{id}/kopieren', [AnlagenController::class, 'kopieren'], 'anlagen.manage');
$router->post('/anlagen/{id}/anschluesse', [AnlagenController::class, 'anschluesseAnzahl'], 'anlagen.manage');
$router->post('/anlagen/{id}/anschluesse/details', [AnlagenController::class, 'anschluesseDetails'], 'anlagen.manage');
$router->post('/anlagen/{id}/schutz', [AnlagenController::class, 'schutzSpeichern'], 'anlagen.manage');
$router->post('/anlagen/{id}/schutz/loeschen', [AnlagenController::class, 'schutzLoeschen'], 'anlagen.manage');
$router->post('/anlagen/{id}/schutz/vorschlag', [AnlagenController::class, 'schutzVorschlag'], 'anlagen.manage');
// Tanks: Verlauf, Verbrauch je Tag und CSV des Füllstands, Peilung, Betankung
// und Kennlinie vor Ort. Den Tank (sichtbar, zum Eintragen mit „bearbeiten“), den Messpunkt
// (Füllstand dieses Tanks) und das Ereignis (dieses Tanks) prüft der Controller.
$router->get('/anlagen/{id}/tank/verlauf', [TankController::class, 'verlauf'], 'statistik.view');
$router->get('/anlagen/{id}/tank/tage', [TankController::class, 'tage'], 'statistik.view');
$router->get('/anlagen/{id}/tank/csv', [TankController::class, 'csv'], 'statistik.export');
$router->post('/anlagen/{id}/tank/peilung', [TankController::class, 'peilung'], 'anlagen.manage');
$router->post('/anlagen/{id}/tank/betankung', [TankController::class, 'betankung'], 'anlagen.manage');
$router->post('/anlagen/{id}/tank/betankung/auswerten', [TankController::class, 'betankungAuswerten'], 'anlagen.manage');
$router->post('/anlagen/{id}/tank/ereignis/loeschen', [TankController::class, 'ereignisLoeschen'], 'anlagen.manage');
$router->post('/anlagen/{id}/tank/kennlinie', [TankController::class, 'kennlinie'], 'anlagen.manage');
$router->post('/anlagen/{id}/tank/steigung', [TankController::class, 'steigung'], 'anlagen.manage');
// Aufbau-Modus: Plan festhalten, vor Ort bestätigen, danach abgleichen.
$router->get('/aufbau', [AufbauController::class, 'index'], 'anlagen.view');
$router->post('/aufbau/starten', [AufbauController::class, 'starten'], 'anlagen.manage');
$router->get('/aufbau/{id}', [AufbauController::class, 'show'], 'anlagen.view');
$router->post('/aufbau/{id}/posten', [AufbauController::class, 'posten'], 'anlagen.manage');
$router->post('/aufbau/{id}/fertig', [AufbauController::class, 'fertig'], 'anlagen.manage');
$router->post('/aufbau/{id}/beenden', [AufbauController::class, 'beenden'], 'anlagen.manage');
$router->post('/aufbau/{id}/loeschen', [AufbauController::class, 'loeschen'], 'anlagen.manage');
$router->get('/aufbau/{id}/abgleich', [AufbauController::class, 'abgleich'], 'anlagen.view');
$router->get('/aufbau/{id}/druck', [AufbauController::class, 'druck'], 'anlagen.view');

// Übergabeberichte – das Recht prüft die Route, „woran“ BerichtService::sichtbar/darf*.
// Feste Pfade vor /berichte/{id}: {id} passt auf jedes Wort.
$router->get('/berichte', [BerichtController::class, 'index'], 'berichte.view');
$router->get('/berichte/neu', [BerichtController::class, 'neu'], 'berichte.manage');
$router->post('/berichte/anlegen', [BerichtController::class, 'anlegen'], 'berichte.manage');
// Inbetriebnahmeprotokolle „Stromerzeuger“: Generatoren wählen und anlegen; alles Weitere über /berichte/{id}
// (BerichtService verzweigt nach der Art). Generatoren kommen und gehen nur über /aggregate…, nie im Autosave.
// Ohne eigene Seite fiele /berichte/inbetriebnahme unter /berichte/{id} – etwa beim Rücksprung nach einer Schreibsperre (Router::hatSeite()).
$router->get('/berichte/inbetriebnahme', [InbetriebnahmeController::class, 'liste'], 'berichte.view');
$router->get('/berichte/inbetriebnahme/neu', [InbetriebnahmeController::class, 'neu'], 'berichte.manage');
$router->post('/berichte/inbetriebnahme/anlegen', [InbetriebnahmeController::class, 'anlegen'], 'berichte.manage');
$router->get('/berichte/pruefgeraete', [PruefgeraeteController::class, 'index'], 'berichte.view');
$router->post('/berichte/pruefgeraete/speichern', [PruefgeraeteController::class, 'speichern'], 'berichte.manage');
$router->get('/berichte/{id}', [BerichtController::class, 'show'], 'berichte.view');
$router->get('/berichte/{id}/pdf', [BerichtController::class, 'pdf'], 'berichte.view');
$router->post('/berichte/{id}/speichern', [BerichtController::class, 'speichern'], 'berichte.manage');
$router->post('/berichte/{id}/kreise', [BerichtController::class, 'kreise'], 'berichte.manage');
$router->post('/berichte/{id}/aggregate', [InbetriebnahmeController::class, 'hinzufuegen'], 'berichte.manage');
$router->post('/berichte/{id}/aggregate/entfernen', [InbetriebnahmeController::class, 'entfernen'], 'berichte.manage');
$router->post('/berichte/{id}/kunde-aus', [BerichtController::class, 'kundeAus'], 'berichte.manage');
// Kundendaten aus Rentalmanagement (nur lesend): Suche in der Merkliste, Projekt laden – beide ohne Sitzungssperre.
$router->post('/berichte/{id}/rental/suche', [BerichtController::class, 'rentalSuche'], 'berichte.rental');
$router->post('/berichte/{id}/rental/projekt', [BerichtController::class, 'rentalProjekt'], 'berichte.rental');
$router->post('/berichte/{id}/pruefen', [BerichtController::class, 'pruefen'], 'berichte.manage');
// Unterschriften: Prüfer friert ein und vergibt die Nummer; der Kunde unterschreibt im
// Kundenmodus am Gerät des Prüfers (der Router sperrt dann alles andere, siehe Kundenmodus).
$router->post('/berichte/{id}/unterschreiben', [BerichtController::class, 'unterschreiben'], 'berichte.pruefen');
$router->post('/berichte/{id}/zurueckziehen', [BerichtController::class, 'zurueckziehen'], 'berichte.pruefen');
$router->post('/berichte/{id}/kundenmodus', [BerichtController::class, 'kundenmodus'], 'berichte.manage');
$router->get('/berichte/{id}/kunde', [BerichtController::class, 'kunde'], 'berichte.manage');
$router->post('/berichte/{id}/kunde/unterschreiben', [BerichtController::class, 'kundeUnterschreiben'], 'berichte.manage');
$router->post('/berichte/{id}/kunde/beenden', [BerichtController::class, 'kundeBeenden'], 'berichte.manage');
$router->post('/berichte/{id}/ohne-kunde', [BerichtController::class, 'ohneKunde'], 'berichte.pruefen');
$router->post('/berichte/{id}/korrektur', [BerichtController::class, 'korrektur'], 'berichte.pruefen');
$router->post('/berichte/{id}/verwerfen', [BerichtController::class, 'verwerfen'], 'berichte.pruefen');
$router->post('/berichte/{id}/loeschen', [BerichtController::class, 'loeschen'], 'berichte.manage');
// Bericht ↔ Kunde des Kundenbereichs (auch nach dem Einfrieren; dazu BerichtService::sichtbar).
// Bewusst nicht /berichte/{id}/kunde…: dort liegt der Kundenmodus, und seine offenen Wege dürfen nie eine Zuordnung durchlassen.
$router->post('/berichte/{id}/kundenbereich', [KundenController::class, 'berichtZuordnen'], 'kunden.manage');

// Inventar: Verteiler und Zwischenstecker mit Shellys, Einsatz beim Aufbau.
$router->get('/inventar', [InventarController::class, 'index'], 'datenquellen.view');
$router->get('/inventar/neu', [InventarController::class, 'neu'], 'inventar.manage');
$router->post('/inventar/speichern', [InventarController::class, 'speichern'], 'inventar.manage');
$router->get('/inventar/{id}', [InventarController::class, 'show'], 'datenquellen.view');
$router->get('/inventar/{id}/bearbeiten', [InventarController::class, 'bearbeiten'], 'inventar.manage');
$router->post('/inventar/{id}/loeschen', [InventarController::class, 'loeschen'], 'inventar.manage');
$router->post('/anlagen/{id}/einsetzen', [InventarController::class, 'einsetzen'], 'anlagen.manage');
$router->post('/einsatz/{id}/beenden', [InventarController::class, 'beenden'], 'anlagen.manage');
$router->post('/anlagen/{id}/messpunkt', [AnlagenController::class, 'messpunktSpeichern'], 'anlagen.manage');
$router->post('/anlagen/{id}/messpunkt/loeschen', [AnlagenController::class, 'messpunktLoeschen'], 'anlagen.manage');

$router->get('/stecker', [SteckerController::class, 'index'], 'stecker.manage');
$router->post('/stecker/speichern', [SteckerController::class, 'speichern'], 'stecker.manage');
$router->post('/stecker/loeschen', [SteckerController::class, 'loeschen'], 'stecker.manage');

// ---------------------------------------------------------------- Standorte
$router->get('/standorte', [StandortController::class, 'index'], 'plans.manage');
$router->post('/standorte/speichern', [StandortController::class, 'speichern'], 'plans.manage');
$router->post('/standorte/loeschen', [StandortController::class, 'loeschen'], 'plans.manage');
$router->post('/standorte/etage', [StandortController::class, 'etageSpeichern'], 'plans.manage');
$router->post('/standorte/etage/loeschen', [StandortController::class, 'etageLoeschen'], 'plans.manage');
$router->post('/standorte/grundriss', [StandortController::class, 'grundriss'], 'plans.manage');

$router->get('/location', [LocationController::class, 'index'], 'inventory.pull');
$router->post('/location/uebernehmen', [LocationController::class, 'uebernehmen'], 'inventory.pull');
$router->post('/location/hochladen', [LocationController::class, 'hochladen'], 'inventory.push');
$router->get('/verteiler-abgleich', [VerteilerAbgleichController::class, 'index'], 'inventory.pull');
$router->post('/verteiler-abgleich/uebernehmen', [VerteilerAbgleichController::class, 'uebernehmen'], 'inventory.pull');
$router->post('/verteiler-abgleich/hochladen', [VerteilerAbgleichController::class, 'hochladen'], 'inventory.push');
$router->post('/verteiler-abgleich/entfernen', [VerteilerAbgleichController::class, 'entfernen'], 'inventory.push');

// ---------------------------------------------------------------- Auswertung
$router->get('/statistik', [StatistikController::class, 'index'], 'statistik.view');
$router->get('/statistik/daten', [StatistikController::class, 'daten'], 'statistik.view');
$router->get('/statistik/csv', [StatistikController::class, 'csv'], 'statistik.export');
$router->post('/auswertung/umschalten', [StatistikController::class, 'umschalten'], 'statistik.view');
$router->post('/auswertung/leeren', [StatistikController::class, 'leeren'], 'statistik.view');

// Bereiche: Last mehrerer Anlagen und Abgänge zusammen, Materialliste.
$router->get('/bereiche', [BereichController::class, 'index'], 'anlagen.view');
$router->get('/bereiche/live', [BereichController::class, 'live'], 'anlagen.view');
$router->get('/bereiche/neu', [BereichController::class, 'neu'], 'anlagen.manage');
$router->post('/bereiche/speichern', [BereichController::class, 'speichern'], 'anlagen.manage');
$router->get('/bereiche/{id}', [BereichController::class, 'show'], 'anlagen.view');
$router->get('/bereiche/{id}/bearbeiten', [BereichController::class, 'bearbeiten'], 'anlagen.manage');
$router->post('/bereiche/{id}/loeschen', [BereichController::class, 'loeschen'], 'anlagen.manage');
$router->get('/bereiche/{id}/daten', [BereichController::class, 'daten'], 'statistik.view');
$router->get('/bereiche/{id}/csv', [BereichController::class, 'csv'], 'statistik.export');
$router->get('/bereiche/{id}/material', [BereichController::class, 'material'], 'anlagen.view');

// ---------------------------------------------------------------- Messtechnik
$router->get('/datenquellen', [DatenquellenController::class, 'index'], 'datenquellen.view');
$router->post('/datenquellen/speichern', [DatenquellenController::class, 'speichern'], 'datenquellen.manage');
$router->post('/datenquellen/loeschen', [DatenquellenController::class, 'loeschen'], 'datenquellen.manage');
$router->post('/datenquellen/testen', [DatenquellenController::class, 'testen'], 'datenquellen.manage');
$router->post('/datenquellen/comap-einheiten', [DatenquellenController::class, 'comapEinheiten'], 'datenquellen.manage');
$router->get('/datenquellen/profile', [DatenquellenController::class, 'profile'], 'datenquellen.view');
$router->get('/datenquellen/profile/{id}', [DatenquellenController::class, 'profil'], 'datenquellen.view');
$router->post('/datenquellen/profile/speichern', [DatenquellenController::class, 'profilSpeichern'], 'datenquellen.manage');
$router->post('/datenquellen/profile/loeschen', [DatenquellenController::class, 'profilLoeschen'], 'datenquellen.manage');
// Eigene MQTT-Zugänge der Shellys: ändern nur mit „mqtt.zugaenge“ und allen
// Geräten (prüft der Controller).
$router->get('/datenquellen/mqtt-zugaenge', [MqttZugaengeController::class, 'index'], 'datenquellen.view');
foreach (['einrichten', 'uebertragen', 'pruefen', 'erneuern', 'entfernen'] as $aktion) {
    $router->post('/datenquellen/mqtt-zugaenge/' . $aktion, [MqttZugaengeController::class, $aktion], 'mqtt.zugaenge');
}

// Schalten: das Recht allein genügt nicht – der Controller prüft zusätzlich
// die Schalt-Freigabe für genau dieses Gerät (Zugriff::darfSteuern).
$router->post('/steuerung/schalten', [SteuerungController::class, 'schalten'], 'steuern');
$router->get('/steuerung/protokoll', [SteuerungController::class, 'protokoll'], 'steuern.protokoll');

// ---------------------------------------------------------------- System
$router->get('/system/benutzer', [BenutzerController::class, 'index'], 'system.users.manage');
$router->post('/system/benutzer/speichern', [BenutzerController::class, 'speichern'], 'system.users.manage');
$router->post('/system/benutzer/loeschen', [BenutzerController::class, 'loeschen'], 'system.users.manage');
$router->post('/system/benutzer/entsperren', [BenutzerController::class, 'entsperren'], 'system.users.manage');
// Anmeldung über SSO am Konto: Verknüpfung lösen, SSO-Sitzungen beenden (+ darfVerwalten).
$router->post('/system/benutzer/{id}/sso', [BenutzerController::class, 'sso'], 'system.users.manage');
$router->get('/system/freigaben', [BenutzerController::class, 'freigaben'], 'system.users.manage');
$router->post('/system/freigaben/speichern', [BenutzerController::class, 'freigabeSpeichern'], 'system.users.manage');
$router->post('/system/freigaben/loeschen', [BenutzerController::class, 'freigabeLoeschen'], 'system.users.manage');
$router->get('/system/rollen', [BenutzerController::class, 'rollen'], 'system.users.manage');
$router->post('/system/rollen/speichern', [BenutzerController::class, 'rolleSpeichern'], 'system.users.manage');
$router->post('/system/rollen/loeschen', [BenutzerController::class, 'rolleLoeschen'], 'system.users.manage');
// Update aus der Oberfläche: nur ein Auftrag an den root-Helfer (storage/update/soll), nie ein Prozess.
$router->get('/system/update', [\App\Controllers\UpdateController::class, 'index'], 'system.update');
$router->get('/system/update/stand', [\App\Controllers\UpdateController::class, 'stand'], 'system.update');
foreach (['suchen', 'starten', 'automatik'] as $aktion) {
    $router->post('/system/update/' . $aktion, [\App\Controllers\UpdateController::class, $aktion], 'system.update');
}

$router->get('/system/einstellungen', [EinstellungenController::class, 'index'], 'settings.manage');
$router->post('/system/einstellungen/speichern', [EinstellungenController::class, 'speichern'], 'settings.manage');
$router->post('/system/einstellungen/pruefen', [EinstellungenController::class, 'pruefen'], 'settings.manage');
// Adresse und Token des Location-Repositories setzt, wer hochladen darf.
// Adresse und Zweig des Repositorys: nur mit „Einstellungen ändern“ – wer die
// Adresse umstellt, lenkt das hinterlegte Token dorthin.
$router->post('/system/einstellungen/location', [EinstellungenController::class, 'location'], 'settings.manage');
// Firma & Übergabeberichte: Firmendaten für Kopf und Fuß, Nummernkürzel, Vorgaben, Texte.
$router->post('/system/einstellungen/firma', [EinstellungenController::class, 'firma'], 'settings.manage');
// Rentalmanagement (Kundendaten für Übergabeberichte und Kunden, nur lesend): Adresse, Schlüssel, Prüfen, Merkliste abgleichen.
$router->post('/system/einstellungen/rental', [EinstellungenController::class, 'rental'], 'settings.manage');
$router->post('/system/einstellungen/rental/pruefen', [EinstellungenController::class, 'rentalPruefen'], 'settings.manage');
$router->post('/system/einstellungen/rental/abgleichen', [EinstellungenController::class, 'rentalAbgleichen'], 'settings.manage');
// Kundenbereich: Datenschutzhinweis, Ansprechpartner, Gültigkeit der Einrichtungslinks, Aufbewahrung der Prüfnachweise.
$router->post('/system/einstellungen/kundenbereich', [EinstellungenController::class, 'kundenbereich'], 'settings.manage');

// Anmeldung über SSO (OpenID Connect): Verbindung, Prüfen, Ein-/Ausschalten,
// Optionen, Schutz, Kunden, Gruppen → Rollen/Kunden, Anmeldeanfragen. Gruppen
// Rollen zuordnen und Anfragen freischalten zusätzlich nur mit „Benutzer
// verwalten“ und nur, was man selbst vergeben bzw. verwalten darf
// (App\Auth\Sso\Konten); Kundenzugänge über Gruppen und Kundengruppen nur mit
// „Kunden pflegen“ und nur für Kunden, deren Zugänge man ausgeben dürfte; den
// Schutz (Verwaltung per SSO, MFA, „nur SSO“) nur mit allen Rechten. Feste
// Pfade vor {id}.
$router->get('/system/sso', [SsoEinstellungenController::class, 'index'], 'sso.manage');
foreach (['verbindung', 'pruefen', 'schalten', 'optionen', 'schutz', 'kunden', 'zuordnung'] as $aktion) {
    $router->post('/system/sso/' . $aktion, [SsoEinstellungenController::class, $aktion], 'sso.manage');
}
// In Authentik einrichten (App\Auth\Sso\Authentik): Adresse und API-Token, Provider und Anwendung anlegen, trennen.
$router->post('/system/sso/authentik', [SsoEinstellungenController::class, 'authentikZugang'], 'sso.manage');
$router->post('/system/sso/authentik/einrichten', [SsoEinstellungenController::class, 'authentikEinrichten'], 'sso.manage');
$router->post('/system/sso/authentik/trennen', [SsoEinstellungenController::class, 'authentikTrennen'], 'sso.manage');
$router->post('/system/sso/zuordnung/{id}/loeschen', [SsoEinstellungenController::class, 'zuordnungLoeschen'], 'sso.manage');
$router->post('/system/sso/anfrage/{id}/freischalten', [SsoEinstellungenController::class, 'anfrageFreischalten'], 'sso.manage');
$router->post('/system/sso/anfrage/{id}/anlegen', [SsoEinstellungenController::class, 'anfrageAnlegen'], 'sso.manage');
$router->post('/system/sso/anfrage/{id}/verwerfen', [SsoEinstellungenController::class, 'anfrageVerwerfen'], 'sso.manage');

// Schnittstelle (API): Zugänge für andere Instanzen. Anlegen, Ändern,
// Anzeigen und Löschen zusätzlich nur mit „Alle Standorte …“ (prüft der
// Controller); widerrufen darf jeder mit dem Recht – das nimmt nur weg.
$router->get('/system/schnittstelle', [SchnittstelleController::class, 'index'], 'api.manage');
$router->post('/system/schnittstelle/anlegen', [SchnittstelleController::class, 'anlegen'], 'api.manage');
$router->get('/system/schnittstelle/{id}', [SchnittstelleController::class, 'zugang'], 'api.manage');
foreach (['speichern', 'anzeigen', 'widerrufen', 'loeschen'] as $aktion) {
    $router->post('/system/schnittstelle/{id}/' . $aktion, [SchnittstelleController::class, $aktion], 'api.manage');
}

// Andere Instanzen (Seite B): Locations von dort übernehmen, zuordnen,
// verknüpfen, lösen und zurückschicken – woran, prüft PartnerAbgleich
// (Standort mit „bearbeiten“, Pläne, Anlagen, Kabel, Steckertypen).
$router->get('/instanzen', [InstanzenController::class, 'index'], 'api.partner');
$router->post('/instanzen/anlegen', [InstanzenController::class, 'anlegen'], 'api.partner');
$router->get('/instanzen/{id}', [InstanzenController::class, 'instanz'], 'api.partner');
$router->get('/instanzen/{id}/zuordnen', [InstanzenController::class, 'zuordnen'], 'api.partner');
foreach (['pruefen', 'loeschen', 'uebernehmen', 'loesen', 'zurueck'] as $aktion) {
    $router->post('/instanzen/{id}/' . $aktion, [InstanzenController::class, $aktion], 'api.partner');
}

// Änderungsvorschläge anderer Instanzen (Seite A): sehen nur mit dem ganzen
// Standort, annehmen nur mit „bearbeiten“ – prüft VorschlagService.
$router->get('/vorschlaege', [VorschlaegeController::class, 'index'], 'api.vorschlaege');
$router->get('/vorschlaege/{id}', [VorschlaegeController::class, 'vorschlag'], 'api.vorschlaege');
$router->get('/vorschlaege/{id}/datei', [VorschlaegeController::class, 'datei'], 'api.vorschlaege');
foreach (['annehmen', 'ablehnen'] as $aktion) {
    $router->post('/vorschlaege/{id}/' . $aktion, [VorschlaegeController::class, $aktion], 'api.vorschlaege');
}

$router->get('/audit', [AuditController::class, 'index'], 'audit.view');

// Während eines Updates (Sicherung bis Prüfung) keine Änderungen: ein Zurückrollen spielte
// die Datenbank von vorher zurück und verlöre sie. Vor dispatch() und nach allen Routen:
// zurück geht es auf die nächste Seite, die es als GET gibt (Router::hatSeite()).
\App\Services\UpdateService::wartungsSperre($router);

$router->dispatch($anfrage);
