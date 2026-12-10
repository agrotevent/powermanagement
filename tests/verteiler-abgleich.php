<?php
declare(strict_types=1);

/**
 * Verteiler-Abgleich gegen ein echtes Git-Repository: Standard-Verteiler und
 * Inventar hochladen (ein Stück nimmt seinen Typ mit), Änderungen einer
 * zweiten Installation erkennen und übernehmen, eigene Änderungen
 * hochladen, beide Seiten geändert, Shellys an einem eingesetzten Stück,
 * Rechte, Entfernen, Schlüssel als Pfad, Location-Abgleich lässt Typen in
 * Ruhe. Tanksensor mit Sensordaten und Tank-Typ ohne Anschlüsse hin und
 * zurück; Verteiler und Zwischenstecker behalten ihren Fingerabdruck.
 */

require __DIR__ . '/hilfen/pruefung.php';

use App\Services\AnlagenService;
use App\Services\InventarService;
use App\Services\LocationBundle;
use App\Services\LocationSync;
use App\Services\SchutzService;
use App\Services\SiteService;
use App\Services\UpdateService;
use App\Services\VerteilerBundle;
use App\Services\VerteilerSync;
use App\Support\Config;
use App\Support\Database;
use App\Support\Fingerabdruck;
use App\Support\Programm;
use App\Support\Settings;
use App\Tanks\TankRechnung;

if (Programm::finden('git') === null) {
    uebersprungen('verteiler-abgleich', 'git fehlt');
}

$tmp = sys_get_temp_dir() . '/pm-verteiler-' . bin2hex(random_bytes(4));
$fern = $tmp . '/fern.git';
$andere = $tmp . '/andere';
$sh = static function (string $befehl): string {
    $aus = [];
    exec($befehl . ' 2>&1', $aus, $rc);
    if ($rc !== 0) {
        throw new RuntimeException($befehl . ': ' . implode("\n", $aus));
    }
    return implode("\n", $aus);
};
$git = static fn (string $wo, string $was): string => $sh('git -C ' . escapeshellarg($wo) . ' -c user.name=Andere -c user.email=andere@local ' . $was);
$dortDatei = static fn (string $pfad): ?array => json_decode((string) @shell_exec('git --git-dir=' . escapeshellarg($fern) . ' show main:' . escapeshellarg($pfad) . ' 2>/dev/null'), true);

// Arbeitskopie, Einstellungen und Abgleich-Vermerke der Installation beiseitelegen
$kopie = LocationSync::arbeitsKopie();
$beiseite = is_dir(dirname($kopie)) ? dirname($kopie) . '.pruefung-' . bin2hex(random_bytes(3)) : null;
if ($beiseite !== null) {
    rename(dirname($kopie), $beiseite);
}
$alteUrl = Settings::get('inventory.repo_url');
$alterZweig = Settings::get('inventory.branch');
$vermerkeTypen = Database::select('SELECT id, sync_key, synced_hash, synced_at FROM objekte WHERE ist_vorlage = 1');
$vermerkeInventar = Database::select('SELECT id, sync_key, synced_hash, synced_at FROM inventar');

AnlagenService::grundbestand();
$stecker = [];
foreach (AnlagenService::steckertypen() as $t) {
    $stecker[(string) $t['schluessel']] = (int) $t['id'];
}
$k = 'pv' . bin2hex(random_bytes(3));
$K = strtoupper($k);
$siteId = null;
$objektId = null;

$eintrag = static function (array $liste, string $bereich, string $schluessel): ?array {
    foreach ($liste[$bereich] as $e) {
        if ($e['schluessel'] === $schluessel) {
            return $e;
        }
    }
    return null;
};
$status = static function (string $bereich, string $schluessel) use ($eintrag): string {
    LocationSync::holen();
    return (string) ($eintrag(VerteilerSync::liste(VerteilerSync::dort()), $bereich, $schluessel)['status'] ?? 'fehlt');
};
$andereAendern = static function (string $pfad, callable $aendern, string $nachricht) use ($git, $andere): void {
    $git($andere, 'pull -q origin main');
    $datei = $andere . '/' . $pfad;
    $daten = is_file($datei) ? json_decode((string) file_get_contents($datei), true) : null;
    $daten = $aendern($daten);
    if (!is_dir(dirname($datei))) {
        mkdir(dirname($datei), 0775, true);
    }
    file_put_contents($datei, json_encode($daten, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $git($andere, 'add -A');
    $git($andere, 'commit -q -m ' . escapeshellarg($nachricht));
    $git($andere, 'push -q origin main');
};

try {
    // ------------------------------------------------ Bestand hier
    $typId = (int) AnlagenService::speichern(null, ['art' => 'verteilung', 'name' => $k . ' Foodtruck-Typ', 'modell' => $k . '-PD63',
        'hersteller' => 'Prüfbau', 'nennstrom_a' => 63, 'ist_vorlage' => 1, 'ohne_anschluesse' => true,
        'eigenschaften' => ['schutzart' => 'IP44', 'fi_typ' => 'A']])['id'];
    AnlagenService::anzahlSetzen($typId, ['eingang' => [$stecker['cee63'] => 1], 'abgang' => [$stecker['cee32'] => 2, $stecker['cee16'] => 3]]);
    SchutzService::vorschlagen($typId);
    $typSchluessel = VerteilerBundle::typSchluessel($typId);
    gleich($typSchluessel, $k . '-foodtruck-typ', 'Schlüssel des Typs aus seinem Namen');

    $stellen = array_keys(InventarService::stellen(['art' => 'verteilung', 'vorlage_id' => $typId]));
    $abgang = array_values(array_filter($stellen, static fn ($s) => str_starts_with($s, 'abgang:')))[0];
    $v = InventarService::speichern(null, ['art' => 'verteilung', 'kennung' => $K . '-V1', 'name' => 'Foodtruck', 'vorlage_id' => $typId,
        'messgeraete' => [
            ['geraet' => 'shellypro3em-' . $k, 'kanal' => 'em:0', 'stelle' => 'einspeisung'],
            ['geraet' => 'shellypro1pm-' . $k, 'kanal' => 'switch:0', 'stelle' => $abgang, 'bezeichnung' => 'Kühlung'],
        ]]);
    pruefe($v['ok'], 'Verteiler angelegt: ' . $v['message']);
    $vId = (int) $v['id'];
    $z = InventarService::speichern(null, ['art' => 'zwischenstecker', 'kennung' => $K . '-Z1', 'steckertyp_id' => $stecker['cee63'],
        'messgeraete' => [['geraet' => 'shellypro3em-' . $k . '-z', 'kanal' => 'em:0', 'stelle' => 'durchgang']]]);
    $zId = (int) $z['id'];
    $vKey = VerteilerBundle::stueckSchluessel($vId);
    $zKey = VerteilerBundle::stueckSchluessel($zId);
    gleich([$vKey, $zKey], [$k . '-v1', $k . '-z1'], 'Schlüssel der Stücke aus ihrer Inventarnummer');

    $ohne = VerteilerSync::liste(null);
    gleich($eintrag($ohne, 'inventar', $vKey)['status'] ?? '', 'nie', 'ohne Repository: noch nicht abgeglichen');

    // ------------------------------------------------ Repository
    mkdir($tmp, 0775, true);
    $sh('git init -q --bare -b main ' . escapeshellarg($fern));
    Settings::put('inventory.repo_url', 'file://' . $fern);
    Settings::put('inventory.branch', 'main');
    Config::set('inventory.repo_url', 'file://' . $fern);
    pruefe(LocationSync::hindernis() === null, 'ohne Token bereit (lokales Repository)');

    // Ein Stück hochladen: sein Typ geht mit, das leere Repository bekommt sein Gerüst
    $hoch = VerteilerSync::hochladen([['inventar', $vKey]], 'pruefung');
    pruefe($hoch['ok'], 'Verteiler hochgeladen: ' . $hoch['message']);
    $vDatei = $dortDatei('verteiler/inventar/' . $vKey . '.json');
    $tDatei = $dortDatei('verteiler/typen/' . $typSchluessel . '.json');
    pruefe($vDatei !== null && $tDatei !== null, 'Datei des Stücks und seines Typs im Repository');
    gleich($vDatei['stueck']['typ'] ?? null, $typSchluessel, 'Stück verweist über den Schlüssel auf seinen Typ');
    gleich(count($vDatei['stueck']['messgeraete'] ?? []), 2, 'Shellys des Stücks in der Datei');
    gleich(array_column($vDatei['stueck']['messgeraete'] ?? [], 'stelle'), ['einspeisung', $abgang], 'Stellen der Shellys');
    gleich(count($tDatei['typ']['anschluesse'] ?? []), 6, 'Anschlüsse des Typs in der Datei');
    pruefe(count($tDatei['typ']['schutzorgane'] ?? []) >= 2 && ($tDatei['typ']['eigenschaften']['schutzart'] ?? '') === 'IP44', 'Schutzorgane und Eigenschaften des Typs');
    pruefe(in_array('cee63', array_column($tDatei['steckertypen'] ?? [], 'schluessel'), true), 'Steckertypen des Typs dabei');
    pruefe($dortDatei('verteiler/inventar/' . $zKey . '.json') === null, 'Zwischenstecker nicht mitgeschickt');
    $readme = (string) @shell_exec('git --git-dir=' . escapeshellarg($fern) . ' show main:README.md 2>/dev/null');
    pruefe(str_contains($readme, 'verteiler/'), 'Gerüst des Repositories beschreibt den Ordner verteiler/');

    gleich($status('inventar', $vKey), 'aktuell', 'hochgeladenes Stück aktuell');
    gleich($status('typ', $typSchluessel), 'aktuell', 'mitgeschickter Typ aktuell');
    gleich($status('inventar', $zKey), 'nur_hier', 'Zwischenstecker nur hier');

    $alle = VerteilerSync::hochladen(null, 'pruefung');
    pruefe($alle['ok'], 'alle hochgeladen: ' . $alle['message']);
    gleich($status('inventar', $zKey), 'aktuell', 'Zwischenstecker nach „Alle hochladen“ aktuell');
    $nochmal = VerteilerSync::hochladen([['inventar', $vKey]], 'pruefung');
    pruefe($nochmal['ok'] && str_contains($nochmal['message'], 'nichts zu tun'), 'unverändertes Stück erzeugt keinen Commit');

    // ------------------------------------------------ Ein Update beginnt, während auf das Repository gewartet wird
    // Wie im Location-Abgleich (LocationSync::updateBegonnen()): nach dem Holen
    // nichts übernommen, geschoben oder entfernt; nach dem Push fehlen hier
    // nur die Vermerke, das nächste Hochladen trägt sie nach.
    $updOrdner = $tmp . '/update';
    mkdir($updOrdner . '/ist', 0775, true);
    $demoVorher = Config::isDemo();
    Config::set('app.demo', false);   // im Demo-Modus gibt es keine Schreibsperre
    Config::set('update.verzeichnis', $updOrdner);
    $sperre = static function (bool $an) use ($updOrdner): void {
        $an ? file_put_contents($updOrdner . '/ist/wartung', UpdateService::KOPF_WARTUNG . "\nseit " . time() . "\nkennung -\n")
            : @unlink($updOrdner . '/ist/wartung');
    };
    $fernKopf = static fn (): string => trim($sh('git --git-dir=' . escapeshellarg($fern) . ' rev-parse main'));
    $kopfVorher = $fernKopf();
    $sperre(true);
    $r = VerteilerSync::hochladen(null, 'pruefung');
    pruefe(!$r['ok'] && ($r['wartung'] ?? false) === true && $r['message'] === UpdateService::NICHTS_HOCHGELADEN && $fernKopf() === $kopfVorher,
        'Update beginnt beim Holen: nichts hochgeladen');
    $r = VerteilerSync::uebernehmen(null, ['typ' => true, 'inventar' => true]);
    pruefe(!$r['ok'] && ($r['wartung'] ?? false) === true && $r['message'] === UpdateService::NICHTS_UEBERNOMMEN, 'Update beginnt beim Holen: nichts übernommen');
    $r = VerteilerSync::entfernen('inventar', $zKey, 'pruefung');
    pruefe(!$r['ok'] && ($r['wartung'] ?? false) === true && $fernKopf() === $kopfVorher && $dortDatei('verteiler/inventar/' . $zKey . '.json') !== null,
        'Update beginnt beim Holen: nichts entfernt');
    $sperre(false);
    Database::execute('UPDATE inventar SET name = ? WHERE id = ?', ['Foodtruck (Update)', $vId]);
    $vermerk = static fn (): string => (string) Database::scalar('SELECT synced_hash FROM inventar WHERE id = ?', [$vId]);
    $vermerkVorher = $vermerk();
    $echtGit = (string) Programm::finden('git', ['--version']);
    $gitAttrappe = $tmp . '/git-attrappe';
    mkdir($gitAttrappe, 0700, true);
    file_put_contents($gitAttrappe . '/git', "#!/bin/sh\nif [ \"\$1\" = push ]; then printf '%s\\nseit %s\\nkennung -\\n' "
        . escapeshellarg(UpdateService::KOPF_WARTUNG) . ' "$(date +%s)" > ' . escapeshellarg($updOrdner . '/ist/wartung') . "; fi\nexec " . escapeshellarg($echtGit) . ' "$@"' . "\n");
    chmod($gitAttrappe . '/git', 0700);
    $pfadVorher = (string) getenv('PATH');
    putenv('PATH=' . $gitAttrappe . ':' . $pfadVorher);
    Programm::vergessen();
    $r = VerteilerSync::hochladen([['inventar', $vKey]], 'pruefung');
    putenv('PATH=' . $pfadVorher);
    Programm::vergessen();
    pruefe($r['ok'] && ($r['wartung'] ?? false) === true && str_contains($r['message'], UpdateService::VERMERK_FEHLT_VERTEILER) && $fernKopf() !== $kopfVorher
        && ($dortDatei('verteiler/inventar/' . $vKey . '.json')['stueck']['name'] ?? '') === 'Foodtruck (Update)', 'Update beginnt beim Push: dort angekommen – ' . $r['message']);
    gleich($vermerk(), $vermerkVorher, 'Update beginnt beim Push: hier kein Vermerk');
    $sperre(false);
    // Nach dem Update, wie die Meldung sagt: Ohne Abfrage gilt das Stück als
    // hier geändert (Knöpfe zum Hochladen gibt es dann nicht); „Repository
    // abfragen“ findet hier und dort gleich und trägt den Vermerk nach.
    gleich($eintrag(VerteilerSync::liste(null), 'inventar', $vKey)['status'] ?? '', 'geaendert', 'nach dem Update, ohne Abfrage: „geändert“');
    gleich($vermerk(), $vermerkVorher, 'nach dem Update, ohne Abfrage: noch kein Vermerk');
    pruefe($status('inventar', $vKey) === 'aktuell' && $vermerk() !== $vermerkVorher, 'nach dem Update „Repository abfragen“: „aktuell“, der Vermerk ist nachgetragen');
    $r = VerteilerSync::hochladen([['inventar', $vKey]], 'pruefung');
    pruefe($r['ok'] && str_contains($r['message'], 'nichts zu tun') && $status('inventar', $vKey) === 'aktuell', 'danach hochladen: nichts zu tun, „aktuell“');
    pruefe(str_contains(UpdateService::VERMERK_FEHLT_VERTEILER, '„Repository abfragen“') && !str_contains(UpdateService::VERMERK_FEHLT_VERTEILER, 'noch einmal hochladen'),
        'die Meldung schickt zum Abfragen, nicht zum Hochladen (dafür gibt es nach der Abfrage keinen Knopf)');
    Database::execute('UPDATE inventar SET name = ? WHERE id = ?', ['Foodtruck', $vId]);
    $r = VerteilerSync::hochladen([['inventar', $vKey]], 'pruefung');
    pruefe($r['ok'] && $status('inventar', $vKey) === 'aktuell', 'Name wieder wie vorher hochgeladen');
    Config::set('app.demo', $demoVorher);

    // ------------------------------------------------ Eine zweite Installation ändert
    $sh('git clone -q ' . escapeshellarg($fern) . ' ' . escapeshellarg($andere));
    $andereAendern('verteiler/inventar/' . $vKey . '.json', static function (array $d) use ($k): array {
        $d['stueck']['name'] = 'Foodtruck Nord';
        $d['stueck']['messgeraete'][1]['geraet'] = 'shellypro1pm-' . $k . '-neu';
        $d['von'] = 'PowerManagement Nord';
        return $d;
    }, 'Shelly getauscht');
    $andereAendern('verteiler/typen/' . $typSchluessel . '.json', static function (array $d) use ($k): array {
        $d['typ']['name'] = $k . ' Foodtruck-Typ XL';
        $d['typ']['nennstrom_a'] = 80;
        return $d;
    }, 'Typ umbenannt');
    // Neuer Typ und ein Stück davon – nur dort
    $fremdTyp = $k . '-fremdtyp';
    $andereAendern('verteiler/typen/' . $fremdTyp . '.json', static fn (): array => [
        'format' => 1, 'art' => 'verteiler-typ', 'schluessel' => $fremdTyp, 'stand' => gmdate('c'), 'von' => 'PowerManagement Nord',
        'typ' => ['art' => 'verteilung', 'fest' => false, 'name' => $k . ' Fremdtyp', 'hersteller' => '', 'modell' => $k . '-FT',
            'nennleistung_kva' => null, 'nennstrom_a' => 32, 'spannung_v' => 400, 'phasen' => 3, 'eigenschaften' => [],
            'steuerung_gesperrt' => false, 'notizen' => '',
            'schutzorgane' => [['ref' => 's1', 'art' => 'rcd', 'bezeichnung' => 'F1', 'nennstrom_a' => 40, 'charakteristik' => '', 'fehlerstrom_ma' => 30,
                'rcd_typ' => 'A', 'pole' => 4, 'vor' => null, 'notizen' => '']],
            'anschluesse' => [
                ['richtung' => 'eingang', 'stecker' => 'cee32', 'nr' => 1, 'bezeichnung' => 'X0', 'schutz' => null, 'phase' => '', 'notizen' => ''],
                ['richtung' => 'abgang', 'stecker' => 'cee16', 'nr' => 1, 'bezeichnung' => 'X1', 'schutz' => 's1', 'phase' => '', 'notizen' => ''],
                ['richtung' => 'abgang', 'stecker' => 'schuko', 'nr' => 2, 'bezeichnung' => 'X2', 'schutz' => 's1', 'phase' => 'L2', 'notizen' => ''],
            ]],
        'steckertypen' => [],
    ], 'Neuer Typ');
    $nKey = $k . '-n1';
    $andereAendern('verteiler/inventar/' . $nKey . '.json', static fn (): array => [
        'format' => 1, 'art' => 'verteiler-inventar', 'schluessel' => $nKey, 'stand' => gmdate('c'), 'von' => 'PowerManagement Nord',
        'stueck' => ['art' => 'verteilung', 'kennung' => $K . '-N1', 'name' => '', 'typ' => $fremdTyp, 'stecker' => null,
            'seriennummer' => 'SN-1', 'defekt' => false, 'notizen' => '',
            'messgeraete' => [['geraet' => 'shellyplus1pm-' . $k, 'kanal' => 'switch:0', 'stelle' => 'abgang:2', 'bezeichnung' => '']]],
        'steckertypen' => [],
    ], 'Neues Stück');

    // Hier ändert sich nur der Zwischenstecker
    InventarService::speichern($zId, ['art' => 'zwischenstecker', 'kennung' => $K . '-Z1', 'steckertyp_id' => $stecker['cee63'], 'defekt' => 1,
        'messgeraete' => [['geraet' => 'shellypro3em-' . $k . '-z', 'kanal' => 'em:0', 'stelle' => 'durchgang']]]);

    LocationSync::holen();
    $liste = VerteilerSync::liste(VerteilerSync::dort());
    $ev = $eintrag($liste, 'inventar', $vKey);
    gleich($ev['status'] ?? '', 'dort_neuer', 'Änderung der anderen Installation erkannt');
    pruefe(in_array('Name', $ev['unterschiede'] ?? [], true) && in_array('Shellys', $ev['unterschiede'] ?? [], true), 'Unterschiede benannt: ' . implode(', ', $ev['unterschiede'] ?? []));
    gleich($ev['dort_von'] ?? '', 'PowerManagement Nord', 'Absender der Änderung');
    gleich($eintrag($liste, 'typ', $typSchluessel)['status'] ?? '', 'dort_neuer', 'umbenannter Typ dort neuer');
    gleich($eintrag($liste, 'typ', $fremdTyp)['status'] ?? '', 'neu', 'neuer Typ nur im Repository');
    gleich($eintrag($liste, 'inventar', $nKey)['status'] ?? '', 'neu', 'neues Stück nur im Repository');
    gleich($eintrag($liste, 'inventar', $zKey)['status'] ?? '', 'hier_neuer', 'hier geänderter Zwischenstecker');
    pruefe($liste['uebernehmen'] >= 4 && $liste['hochladen'] >= 1, 'Zähler für „Alle übernehmen“ und „Alle hochladen“');

    // Alle übernehmen: nimmt das Neue und Neuere, lässt den hier geänderten Zwischenstecker
    $ueber = VerteilerSync::uebernehmen(null, ['typ' => true, 'inventar' => true]);
    pruefe($ueber['ok'], 'alle übernommen: ' . $ueber['message']);
    $vNeu = InventarService::find($vId);
    gleich($vNeu['name'], 'Foodtruck Nord', 'Name aus dem Repository');
    gleich(array_column(InventarService::messgeraete($vId), 'geraet'), ['shellypro3em-' . $k, 'shellypro1pm-' . $k . '-neu'], 'getauschter Shelly übernommen');
    $typNeu = AnlagenService::find($typId);
    gleich([$typNeu['name'], (float) $typNeu['nennstrom_a'], (int) $typNeu['ist_vorlage']], [$k . ' Foodtruck-Typ XL', 80.0, 1], 'Typ umbenannt, bleibt Katalog-Typ');
    $fremd = Database::first('SELECT * FROM objekte WHERE ist_vorlage = 1 AND sync_key = ?', [$fremdTyp]);
    pruefe($fremd !== null && $fremd['site_id'] === null, 'neuer Typ im Katalog');
    gleich(count(AnlagenService::anschluesse((int) $fremd['id'])), 3, 'Anschlüsse des neuen Typs');
    $fremdSchutz = SchutzService::liste((int) $fremd['id']);
    gleich([count($fremdSchutz), (int) ($fremdSchutz[0]['fehlerstrom_ma'] ?? 0)], [1, 30], 'Schutzorgan des neuen Typs');
    gleich((int) Database::scalar("SELECT COUNT(*) FROM anschluesse WHERE objekt_id = ? AND richtung = 'abgang' AND schutzorgan_id IS NULL", [(int) $fremd['id']]), 0, 'Abgänge hängen am RCD');
    $n = Database::first('SELECT * FROM inventar WHERE sync_key = ?', [$nKey]);
    pruefe($n !== null && (int) $n['vorlage_id'] === (int) $fremd['id'] && $n['kennung'] === $K . '-N1', 'neues Stück mit seinem Typ');
    gleich(array_column(InventarService::messgeraete((int) $n['id']), 'stelle'), ['abgang:2'], 'Shelly am Abgang des neuen Typs');
    gleich((int) InventarService::find($zId)['defekt'], 1, 'hier geänderter Zwischenstecker bleibt, wie er hier ist');

    // Genau abgebildet: nach dem Übernehmen gilt alles als aktuell
    LocationSync::holen();
    $liste = VerteilerSync::liste(VerteilerSync::dort());
    foreach ([['inventar', $vKey], ['inventar', $nKey], ['typ', $typSchluessel], ['typ', $fremdTyp]] as [$b, $s]) {
        gleich($eintrag($liste, $b, $s)['status'] ?? '', 'aktuell', 'nach dem Übernehmen aktuell: ' . $s);
    }

    $alle = VerteilerSync::hochladen(null, 'pruefung');
    pruefe($alle['ok'] && str_contains($alle['message'], '1 Inventarstück'), 'hier Geändertes hochgeladen: ' . $alle['message']);
    gleich($dortDatei('verteiler/inventar/' . $zKey . '.json')['stueck']['defekt'] ?? null, true, 'defekt im Repository');

    // ------------------------------------------------ Beide Seiten geändert
    InventarService::speichern($vId, ['art' => 'verteilung', 'kennung' => $K . '-V1', 'name' => 'Foodtruck Nord', 'vorlage_id' => $typId, 'notizen' => 'hier',
        'messgeraete' => InventarService::messgeraete($vId)]);
    $andereAendern('verteiler/inventar/' . $vKey . '.json', static function (array $d): array {
        $d['stueck']['seriennummer'] = 'SN-dort';
        return $d;
    }, 'Seriennummer');
    gleich($status('inventar', $vKey), 'beide', 'hier und dort geändert');
    VerteilerSync::uebernehmen(null, ['typ' => true, 'inventar' => true]);
    VerteilerSync::hochladen(null, 'pruefung');
    gleich((string) InventarService::find($vId)['notizen'], 'hier', '„Alle übernehmen“ überschreibt keine Änderung hier');
    gleich($dortDatei('verteiler/inventar/' . $vKey . '.json')['stueck']['seriennummer'] ?? '', 'SN-dort', '„Alle hochladen“ überschreibt keine Änderung dort');
    $entscheid = VerteilerSync::hochladen([['inventar', $vKey]], 'pruefung');
    pruefe($entscheid['ok'], 'ausdrücklich hochgeladen: ' . $entscheid['message']);
    $vDatei = $dortDatei('verteiler/inventar/' . $vKey . '.json');
    gleich([$vDatei['stueck']['notizen'] ?? '', $vDatei['stueck']['seriennummer'] ?? ''], ['hier', ''], 'Stand von hier gilt');
    gleich($status('inventar', $vKey), 'aktuell', 'danach aktuell');

    // ------------------------------------------------ Shelly getauscht an einem eingesetzten Stück
    $siteId = SiteService::saveSite(null, ['name' => 'Prüfung Verteiler ' . $k]);
    $floorId = SiteService::saveFloor(null, ['site_id' => $siteId, 'name' => 'Halle']);
    $objektId = (int) AnlagenService::speichern(null, ['art' => 'verteilung', 'name' => $k . ' Foodtruck-Verteiler', 'floor_id' => $floorId, 'vorlage_id' => $typId])['id'];
    $ein = InventarService::einsetzen($vId, $objektId);
    pruefe($ein['ok'], 'Stück eingesetzt: ' . $ein['message']);
    $andereAendern('verteiler/inventar/' . $vKey . '.json', static function (array $d) use ($k): array {
        $d['stueck']['messgeraete'][0]['geraet'] = 'shellypro3em-' . $k . '-tausch';
        return $d;
    }, 'Shelly an der Einspeisung getauscht');
    $ueber = VerteilerSync::uebernehmen([['inventar', $vKey]], ['typ' => true, 'inventar' => true]);
    pruefe($ueber['ok'], 'Tausch übernommen: ' . $ueber['message']);
    $aktiv = array_column(Database::select('SELECT geraet FROM messpunkte WHERE objekt_id = ? AND gueltig_bis IS NULL ORDER BY id', [$objektId]), 'geraet');
    pruefe(in_array('shellypro3em-' . $k . '-tausch', $aktiv, true) && !in_array('shellypro3em-' . $k, $aktiv, true), 'an der Anlage misst jetzt der neue Shelly');
    gleich((int) Database::scalar('SELECT COUNT(*) FROM messpunkte WHERE objekt_id = ? AND geraet = ? AND gueltig_bis IS NOT NULL', [$objektId, 'shellypro3em-' . $k]), 1,
        'der alte Shelly bleibt als früherer Messpunkt');

    // ------------------------------------------------ Ein Shelly, der hier schon in einem anderen Stück steckt
    $andereAendern('verteiler/inventar/' . $nKey . '.json', static function (array $d) use ($k): array {
        $d['stueck']['messgeraete'][0] = ['geraet' => 'shellypro3em-' . $k . '-z', 'kanal' => 'em:0', 'stelle' => 'einspeisung', 'bezeichnung' => ''];
        return $d;
    }, 'Shelly doppelt');
    $ueber = VerteilerSync::uebernehmen([['inventar', $nKey]], ['typ' => true, 'inventar' => true]);
    pruefe(!$ueber['ok'] && str_contains($ueber['message'], 'steckt schon in ' . $K . '-Z1'), 'doppelter Shelly abgelehnt: ' . $ueber['message']);
    gleich(array_column(InventarService::messgeraete((int) $n['id']), 'geraet'), ['shellyplus1pm-' . $k], 'Stück bleibt, wie es war');
    gleich($status('inventar', $nKey), 'dort_neuer', 'und bleibt „dort neuer“');

    // ------------------------------------------------ Rechte
    $andereAendern('verteiler/typen/' . $fremdTyp . '.json', static function (array $d): array {
        $d['typ']['notizen'] = 'geändert';
        return $d;
    }, 'Notiz');
    $ohneRecht = VerteilerSync::uebernehmen(null, ['typ' => false, 'inventar' => false]);
    pruefe(!$ohneRecht['ok'] && str_contains($ohneRecht['message'], 'Katalog pflegen darfst du nicht'), 'ohne Recht nichts übernommen: ' . $ohneRecht['message']);
    gleich((string) Database::scalar('SELECT notizen FROM objekte WHERE id = ?', [(int) $fremd['id']]), '', 'Typ unverändert');

    // ------------------------------------------------ Entfernen
    $weg = VerteilerSync::entfernen('inventar', $zKey, 'pruefung');
    pruefe($weg['ok'], 'aus dem Repository entfernt: ' . $weg['message']);
    pruefe($dortDatei('verteiler/inventar/' . $zKey . '.json') === null, 'Datei im Repository gelöscht');
    pruefe(InventarService::find($zId) !== null, 'hier bleibt das Stück');
    gleich($status('inventar', $zKey), 'dort_entfernt', 'Status „dort entfernt“');
    VerteilerSync::hochladen(null, 'pruefung');
    pruefe($dortDatei('verteiler/inventar/' . $zKey . '.json') === null, '„Alle hochladen“ holt Entferntes nicht zurück');

    // ------------------------------------------------ Kaputte und fremde Dateien, Schlüssel als Pfad
    $andereAendern('verteiler/inventar/' . $k . '-zukunft.json', static fn (): array => [
        'format' => 99, 'art' => 'verteiler-inventar', 'schluessel' => $k . '-zukunft', 'stueck' => ['kennung' => $K . '-ZUKUNFT'],
    ], 'Aus der Zukunft');
    gleich($status('inventar', $k . '-zukunft'), 'fehler', 'Datei aus einer neueren Fassung wird nicht gelesen');
    $zukunft = VerteilerSync::uebernehmen([['inventar', $k . '-zukunft']], ['typ' => true, 'inventar' => true]);
    pruefe(!$zukunft['ok'] && str_contains($zukunft['message'], 'neueren'), 'und nicht übernommen: ' . $zukunft['message']);
    $vorherStecker = (int) Database::scalar('SELECT COUNT(*) FROM steckertypen');
    $gesichert = LocationBundle::steckertypenSichern([['schluessel' => 'CEE63', 'name' => 'CEE 63 A (von Hand)', 'strom_a' => 63]]);
    gleich([$gesichert['CEE63'] ?? 0, (int) Database::scalar('SELECT COUNT(*) FROM steckertypen')], [$stecker['cee63'], $vorherStecker],
        'Steckertyp „CEE63“ aus einer Datei ist der vorhandene „cee63“');
    gleich(VerteilerSync::pfad('inventar', '../../etc/passwd'), null, 'Pfad als Schlüssel abgelehnt');
    gleich(VerteilerSync::pfad('inventar', 'PD63-07'), null, 'nur normalisierte Schlüssel');
    gleich(VerteilerSync::pfad('location', 'x'), null, 'nur bekannte Bereiche');
    pruefe(!VerteilerSync::entfernen('inventar', '../README', 'pruefung')['ok'], 'Entfernen mit Pfad abgelehnt');

    // ------------------------------------------------ Anderes Repository eingetragen
    $zweites = $tmp . '/zweites.git';
    $sh('git init -q --bare -b main ' . escapeshellarg($zweites));
    Settings::put('inventory.repo_url', 'file://' . $zweites);
    Config::set('inventory.repo_url', 'file://' . $zweites);
    $holen = LocationSync::holen();
    pruefe($holen['ok'], 'neues Repository geholt: ' . $holen['message']);
    gleich(trim($sh('git -C ' . escapeshellarg($kopie) . ' remote get-url origin')), 'file://' . $zweites, 'Arbeitskopie zeigt auf das neue Repository');
    $hoch = VerteilerSync::hochladen([['inventar', $vKey]], 'pruefung');
    pruefe($hoch['ok'], 'ins neue Repository hochgeladen: ' . $hoch['message']);
    gleich((int) trim($sh('git --git-dir=' . escapeshellarg($zweites) . ' rev-list --count main')), 1, 'das neue Repository bekommt nicht die Geschichte des alten');
    pruefe(trim($sh('git --git-dir=' . escapeshellarg($zweites) . ' ls-tree -r --name-only main -- verteiler/inventar')) === 'verteiler/inventar/' . $vKey . '.json',
        'im neuen Repository nur das hochgeladene Stück');
    Settings::put('inventory.repo_url', 'file://' . $fern);
    Config::set('inventory.repo_url', 'file://' . $fern);

    // ------------------------------------------------ Tanksensor und Tank-Typ
    $sensorDaten = ['prinzip' => 'hydrostatisch', 'feld' => 'u', 'signal' => '4-20mA', 'buerde_ohm' => '500', 'bereich_bis' => '100',
        'bereich_einheit' => 'mbar', 'schritt_roh' => '0,1'];
    $tsId = (int) InventarService::speichern(null, ['art' => 'tanksensor', 'kennung' => $K . '-TS1', 'eigenschaften' => $sensorDaten,
        'messgeraete' => [['geraet' => 'shellyplusuni-' . $k, 'kanal' => 'voltmeter:100', 'stelle' => 'fuellstand']]])['id'];
    $tsKey = VerteilerBundle::stueckSchluessel($tsId);
    $tankTypId = (int) AnlagenService::speichern(null, ['art' => 'tank', 'name' => $k . ' Tanktyp', 'modell' => $k . '-AG3000', 'ist_vorlage' => 1,
        'eigenschaften' => ['inhalt_l' => '3000', 'artikelnummer' => '1004093', 'tankanschluss' => '2 Anschlüsse']])['id'];
    $tankTypKey = VerteilerBundle::typSchluessel($tankTypId);
    $ohneSensordaten = static fn (int $id): bool => !array_key_exists('eigenschaften', VerteilerBundle::stueckLesen($id)['stueck']);
    pruefe($ohneSensordaten($vId) && $ohneSensordaten($zId), 'Verteiler und Zwischenstecker ohne Schlüssel „eigenschaften“ – ihr Fingerabdruck bleibt');
    $hoch = VerteilerSync::hochladen([['inventar', $tsKey], ['typ', $tankTypKey]], 'pruefung');
    pruefe($hoch['ok'], 'Tanksensor und Tank-Typ hochgeladen: ' . $hoch['message']);
    $tsDatei = $dortDatei('verteiler/inventar/' . $tsKey . '.json');
    $tankDatei = $dortDatei('verteiler/typen/' . $tankTypKey . '.json');
    gleich([$tsDatei['stueck']['art'] ?? null, $tsDatei['stueck']['eigenschaften'] ?? null, $tsDatei['stueck']['messgeraete'][0]['stelle'] ?? null],
        ['tanksensor', TankRechnung::sensorNormal($sensorDaten), 'fuellstand'], 'Tanksensor mit Sensordaten und Messkanal in der Datei');
    gleich([$tankDatei['typ']['art'] ?? null, $tankDatei['typ']['anschluesse'] ?? null, $tankDatei['typ']['schutzorgane'] ?? null, $tankDatei['typ']['eigenschaften']['inhalt_l'] ?? null],
        ['tank', [], [], 3000], 'Tank-Typ ohne Anschlüsse und Schutzorgane in der Datei');
    gleich([$status('inventar', $tsKey), $status('typ', $tankTypKey)], ['aktuell', 'aktuell'], 'nach dem Hochladen aktuell (Fingerabdruck hier = dort)');
    pruefe(str_contains(VerteilerBundle::kurzbeschreibung($tsDatei), 'Hydrostatisch 0–100 mbar') && str_contains(VerteilerBundle::kurzbeschreibung($tsDatei), '1 Messkanal'),
        'Kurzbeschreibung des Tanksensors: ' . VerteilerBundle::kurzbeschreibung($tsDatei));
    gleich(VerteilerBundle::kurzbeschreibung($tankDatei), 'Tank · ' . $k . '-AG3000 · 3.000 l', 'Kurzbeschreibung des Tank-Typs: Nennvolumen statt Anschlüssen');
    $andereAendern('verteiler/inventar/' . $tsKey . '.json', static function (array $d): array {
        $d['stueck']['eigenschaften']['buerde_ohm'] = 470;
        return $d;
    }, 'Bürde getauscht');
    $andereAendern('verteiler/typen/' . $tankTypKey . '.json', static function (array $d): array {
        $d['typ']['eigenschaften']['inhalt_l'] = 2850;
        return $d;
    }, 'Nennvolumen');
    gleich([$status('inventar', $tsKey), $status('typ', $tankTypKey)], ['dort_neuer', 'dort_neuer'], 'Änderungen an Sensordaten und Tank-Typ dort erkannt');
    $ueber = VerteilerSync::uebernehmen([['inventar', $tsKey], ['typ', $tankTypKey]], ['typ' => true, 'inventar' => true]);
    pruefe($ueber['ok'], 'übernommen: ' . $ueber['message']);
    gleich([InventarService::find($tsId)['eigenschaften']['buerde_ohm'] ?? null, (float) (AnlagenService::find($tankTypId)['eigenschaften']['inhalt_l'] ?? 0)], [470.0, 2850.0],
        'Bürde und Nennvolumen übernommen');
    gleich([$status('inventar', $tsKey), $status('typ', $tankTypKey)], ['aktuell', 'aktuell'], 'nach dem Übernehmen gleich');
    $andereAendern('verteiler/typen/' . $tankTypKey . '.json', static function (array $d): array {
        $d['typ']['anschluesse'] = [['richtung' => 'abgang', 'stecker' => 'cee16', 'nr' => 1, 'bezeichnung' => 'X1', 'schutz' => null, 'phase' => '', 'notizen' => '']];
        $d['typ']['nennleistung_kva'] = 100;
        return $d;
    }, 'Anschluss am Tank');
    VerteilerSync::uebernehmen([['typ', $tankTypKey]], ['typ' => true, 'inventar' => true]);
    $tankTyp = AnlagenService::find($tankTypId);
    gleich([count(AnlagenService::anschluesse($tankTypId)), $tankTyp['nennleistung_kva'], (int) $tankTyp['ist_vorlage']], [0, null, 1], 'ein Tank-Typ bleibt ohne Anschlüsse und Leistung');

    // ------------------------------------------------ Generator aus dem Inventar: (noch) nicht im Abgleich
    // Ältere Instanzen kennen die Art nicht – weder hinaus noch herein.
    $genStueck = (int) InventarService::speichern(null, ['art' => 'generator', 'kennung' => $K . '-G1', 'seriennummer' => 'SN-' . $k,
        'messgeraete' => [['geraet' => 'shellypro3em-gen-' . $k, 'kanal' => 'em:0', 'stelle' => 'erzeugung']]])['id'];
    $genKey = VerteilerBundle::stueckSchluessel($genStueck);
    pruefe(!isset(VerteilerBundle::hier()['inventar'][$genKey]) && isset(VerteilerBundle::hier()['inventar'][$tsKey]), 'Generator steht nicht unter „hier“ (Vergleich, Hochladen)');
    $hoch = VerteilerSync::hochladen([['inventar', $genKey]], 'pruefung');
    pruefe(!is_file($kopie . '/verteiler/inventar/' . $genKey . '.json') && $dortDatei('verteiler/inventar/' . $genKey . '.json') === null,
        'Generator nicht hochgeladen: ' . $hoch['message']);
    $genDaten = VerteilerBundle::stueckLesen($genStueck);
    $genDaten['schluessel'] = 'fremd-generator-' . $k;
    $an = VerteilerBundle::stueckAnwenden('fremd-generator-' . $k, $genDaten, static fn (string $s): ?int => null);
    pruefe(!$an['ok'] && str_contains($an['message'], 'Generatoren aus dem Inventar gehen noch nicht')
        && (int) Database::scalar('SELECT COUNT(*) FROM inventar WHERE sync_key = ?', ['fremd-generator-' . $k]) === 0, 'Generator aus einer Datei nicht übernommen');
    InventarService::loeschen($genStueck);

    // ------------------------------------------------ Verweise (Symlinks) im Repository
    // Die andere Installation macht verteiler/inventar zu einem Verweis auf
    // einen Ordner des App-Benutzers und eine Typ-Datei zu einem auf eine
    // seiner Dateien. Hochladen schriebe <schlüssel>.json dorthin. Der
    // Abgleich lehnt den Stand ab: Kanarienvögel unverändert, Meldung, nichts
    // hinaus.
    $kanariOrdner = dirname(__DIR__) . '/storage/pm-kanari-' . $k;
    mkdir($kanariOrdner, 0775, true);
    file_put_contents($kanariOrdner . '/vogel.txt', 'KANARIENVOGEL');
    $kanariZustand = static function () use ($kanariOrdner): array {
        clearstatcache();
        return [array_values(array_diff((array) scandir($kanariOrdner), ['.', '..'])), (string) file_get_contents($kanariOrdner . '/vogel.txt')];
    };
    try {
        $git($andere, 'pull -q origin main');
        $sh('rm -rf ' . escapeshellarg($andere . '/verteiler/inventar'));
        symlink('../../../pm-kanari-' . $k, $andere . '/verteiler/inventar');
        $sh('rm -f ' . escapeshellarg($andere . '/verteiler/typen/' . $typSchluessel . '.json'));
        symlink('../../../../pm-kanari-' . $k . '/vogel.txt', $andere . '/verteiler/typen/' . $typSchluessel . '.json');
        $git($andere, 'add -A');
        $git($andere, 'commit -q -m "Verweise"');
        $git($andere, 'push -q origin main');
        $dortVorher = LocationSync::fernerStand();
        $hoch = VerteilerSync::hochladen([['inventar', $vKey], ['typ', $typSchluessel]], 'pruefung');
        pruefe(!$hoch['ok'] && str_contains($hoch['message'], 'Verweis'), 'Verweis im Repository: Hochladen abgelehnt mit Meldung – ' . $hoch['message']);
        gleich([$kanariZustand(), LocationSync::fernerStand(), is_link($kopie . '/verteiler/inventar')], [[['vogel.txt'], 'KANARIENVOGEL'], $dortVorher, false],
            'Verweis im Repository: Ordner und Datei des App-Benutzers unverändert, nichts hochgeladen, kein Verweis ausgecheckt');
        pruefe(!VerteilerSync::uebernehmen(null, ['typ' => true, 'inventar' => true])['ok'] && !VerteilerSync::entfernen('inventar', $vKey, 'pruefung')['ok']
            && $kanariZustand() === [['vogel.txt'], 'KANARIENVOGEL'], 'Verweis im Repository: auch Übernehmen und Entfernen lehnen ab, ohne etwas anzufassen');
        $git($andere, 'revert --no-edit HEAD');
        $git($andere, 'push -q origin main');
        pruefe(LocationSync::holen()['ok'], 'Verweise aus dem Repository genommen: Holen geht wieder');
        // Die dritte Tür: ein Verweis in der Arbeitskopie selbst (ältere Fassung)
        $sh('rm -rf ' . escapeshellarg($kopie . '/verteiler/typen'));
        symlink($kanariOrdner, $kopie . '/verteiler/typen');
        pruefe(VerteilerSync::dort()['typ'] === [] && LocationSync::inKopieSchreiben('verteiler/typen/' . $typSchluessel . '.json', '{}') !== null
            && $kanariZustand() === [['vogel.txt'], 'KANARIENVOGEL'], 'Verweis in der Arbeitskopie: der Ordner wird weder gelesen noch beschrieben');
        pruefe(LocationSync::holen()['ok'] && !is_link($kopie . '/verteiler/typen') && is_file($kopie . '/verteiler/typen/' . $typSchluessel . '.json'),
            'das nächste Holen setzt den Ordner wieder ein');
    } finally {
        $sh('rm -rf ' . escapeshellarg($kanariOrdner));
    }

    // ------------------------------------------------ Fingerabdruck (gemeinsam mit der Schnittstelle)
    // Derselbe Inhalt gibt denselben Wert wie vor dem Umzug nach
    // Support\Fingerabdruck – sonst gälte nach einem Update jeder Verteiler
    // als „hier geändert“.
    $festerTyp = ['format' => 1, 'art' => 'verteiler-typ', 'schluessel' => 'x', 'stand' => '2026-01-01T00:00:00+00:00', 'von' => 'A',
        'typ' => ['name' => 'Prüf-Typ', 'art' => 'verteilung', 'nennstrom_a' => 63.0, 'eigenschaften' => ['schutzart' => 'IP44', 'fi_typ' => 'A'],
            'schutzorgane' => [['ref' => 's1', 'art' => 'rcd', 'vor' => null], ['ref' => 's2', 'art' => 'ls', 'vor' => 's1']],
            'anschluesse' => [['richtung' => 'abgang', 'nr' => 2, 'stecker' => 'cee16'], ['richtung' => 'eingang', 'nr' => 1, 'stecker' => 'cee63'],
                ['richtung' => 'abgang', 'nr' => 1, 'stecker' => 'schuko']]]];
    gleich(VerteilerBundle::fingerabdruck($festerTyp), '0e4afd7584060417d6a977402b9fa961269f6f2bdfa94ef2154a44508546c60b', 'Fingerabdruck eines Typs unverändert');
    $umsortiert = $festerTyp;
    $umsortiert['typ'] = array_reverse($umsortiert['typ'], true);
    $umsortiert['typ']['anschluesse'] = array_reverse($umsortiert['typ']['anschluesse']);
    gleich(VerteilerBundle::fingerabdruck($umsortiert), VerteilerBundle::fingerabdruck($festerTyp), 'Reihenfolge von Feldern und Anschlüssen zählt nicht');
    gleich(Fingerabdruck::geordnet(['b' => 1, 'a' => [3, 1, 2]]), ['a' => [3, 1, 2], 'b' => 1], 'Maps sortiert, Listen nicht');
    pruefe(Fingerabdruck::von(['m' => 40, 'g' => (object) ['x' => 1]]) === Fingerabdruck::von(['g' => ['x' => 1], 'm' => 40.0])
        && Fingerabdruck::von([1, 2]) !== Fingerabdruck::von([2, 1]), 'Fingerabdruck: 40 = 40.0, Objekt = Map, Listenfolge zählt');

    // ------------------------------------------------ Location-Abgleich lässt Katalog-Typen in Ruhe
    $strom = LocationBundle::stromAnwenden($siteId, ['format' => 2, 'art' => 'strom', 'anlagen' => [[
        'schluessel' => $typSchluessel, 'art' => 'anschluss', 'fest' => true, 'name' => $k . ' Säule', 'etage' => null,
        'schutzorgane' => [], 'anschluesse' => [],
    ]]]);
    pruefe($strom['ok'] && ($strom['anlagen'] ?? null) === 1, 'strom.json mit gleichem Schlüssel angewandt: ' . $strom['message']);
    $typDanach = AnlagenService::find($typId);
    gleich([(int) $typDanach['ist_vorlage'], $typDanach['name'], $typDanach['site_id']], [1, $k . ' Foodtruck-Typ XL', null], 'Katalog-Typ unverändert');
    pruefe(Database::first('SELECT id FROM objekte WHERE site_id = ? AND name = ? AND ist_vorlage = 0', [$siteId, $k . ' Säule']) !== null, 'Feststromanschluss daneben angelegt');
} finally {
    foreach (Database::select('SELECT id FROM inventar WHERE kennung LIKE ?', [$K . '-%']) as $i) {
        foreach (Database::select('SELECT id FROM einsaetze WHERE inventar_id = ? AND bis IS NULL', [(int) $i['id']]) as $e) {
            InventarService::beenden((int) $e['id']);
        }
        InventarService::loeschen((int) $i['id']);
    }
    if ($siteId !== null) {
        foreach (Database::select('SELECT id FROM objekte WHERE site_id = ?', [$siteId]) as $o) {
            AnlagenService::loeschen((int) $o['id']);
        }
        SiteService::deleteSite($siteId);
    }
    foreach (Database::select('SELECT id FROM objekte WHERE ist_vorlage = 1 AND name LIKE ?', [$k . ' %']) as $o) {
        AnlagenService::loeschen((int) $o['id']);
    }
    // Die Abgleich-Vermerke des übrigen Bestands wie vorher
    foreach ($vermerkeTypen as $r) {
        Database::execute('UPDATE objekte SET sync_key = ?, synced_hash = ?, synced_at = ? WHERE id = ?', [$r['sync_key'], $r['synced_hash'], $r['synced_at'], $r['id']]);
    }
    foreach ($vermerkeInventar as $r) {
        Database::execute('UPDATE inventar SET sync_key = ?, synced_hash = ?, synced_at = ? WHERE id = ?', [$r['sync_key'], $r['synced_hash'], $r['synced_at'], $r['id']]);
    }
    $alteUrl === null ? Settings::forget('inventory.repo_url') : Settings::put('inventory.repo_url', $alteUrl);
    $alterZweig === null ? Settings::forget('inventory.branch') : Settings::put('inventory.branch', $alterZweig);
    exec('rm -rf ' . escapeshellarg($tmp) . ' ' . escapeshellarg(dirname($kopie)));
    if ($beiseite !== null) {
        rename($beiseite, dirname($kopie));
    }
}

ende('verteiler-abgleich');
