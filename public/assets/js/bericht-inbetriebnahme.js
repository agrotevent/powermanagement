/**
 * Inbetriebnahmeprotokoll „Stromerzeuger“ ausfüllen – am Tablet und am
 * Telefon, auch bei schwacher Verbindung. Dieselben Wege wie der
 * Übergabebericht (bericht.js): Zustand nur in den Feldern (data-feld; in
 * einem Aggregat [data-aggregat] und einem Mangel [data-mangel] relativ),
 * gesendet als **ein** JSON-Feld `inhalt`; Autosave 1,5 s nach der letzten
 * Eingabe, spätestens alle 20 s, beim Verlassen mit keepalive; lokaler
 * Entwurf je Protokoll und Benutzer (pm-bericht:<id>:<benutzer>, app.js
 * räumt ihn beim Abmelden weg); 503 mit `wartung` heißt „gleich noch
 * einmal“ – nichts abgelehnt, nichts gestoppt.
 *
 * Generatoren kommen nie über das Autosave: „+ Generator hinzufügen“
 * speichert und geht dann zur Auswahl; „Aggregat entfernen“ speichert und
 * schickt dann _token, version und z – bei Erfolg neu laden, bei 503, 409
 * oder 423 eine Meldung, kein automatischer Neuversuch.
 *
 * Bewertet wird nur auf dem Server; hier wird angezeigt, was das Autosave
 * zurückgibt. Netz nur über PMNetz (app.js, mit Zeitgrenze), Texte aus
 * Antworten nur per textContent.
 *
 * Außerdem: der Filter der Auswahlseite ([data-ib-auswahl]).
 */
(function () {
    'use strict';

    // ======================================================== Auswahlseite

    var auswahl = document.querySelector('[data-ib-auswahl]');
    if (auswahl) {
        var filter = auswahl.querySelector('[data-ib-filter]');
        var kacheln = Array.prototype.slice.call(auswahl.querySelectorAll('label.port[data-suchtext]'));
        if (filter) {
            filter.addEventListener('input', function () {
                var woerter = filter.value.toLowerCase().split(/\s+/).filter(function (w) { return w !== ''; });
                kacheln.forEach(function (k) {
                    var text = k.getAttribute('data-suchtext') || '';
                    k.hidden = !woerter.every(function (w) { return text.indexOf(w) !== -1; });
                });
            });
            filter.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); } });
        }
        // Ein Stück in einer gewählten Anlage kommt mit ihr – einzeln wählbar nur ohne sie.
        auswahl.addEventListener('change', function (e) {
            var c = e.target;
            if (!(c instanceof HTMLInputElement) || !c.hasAttribute('data-stueck')) { return; }
            var stueck = auswahl.querySelector('input[data-mit-anlage="' + c.value + '"]');
            if (!stueck) { return; }
            var kachel = stueck.closest('.port');
            stueck.checked = c.checked;
            stueck.disabled = c.checked;
            if (kachel) {
                kachel.classList.toggle('selected', c.checked);
                var text = kachel.querySelector('[data-mit-anlage-text]');
                if (text) { text.hidden = !c.checked; }
            }
        });
    }

    // ======================================================== Formular

    var wurzel = document.querySelector('.bericht.ib-formular[data-bericht]');
    if (!wurzel) { return; }

    var berichtId = wurzel.dataset.bericht;
    var version = parseInt(wurzel.dataset.version, 10) || 0;
    var ADRESSE = '/berichte/' + berichtId;
    var LOKAL = 'pm-bericht:' + berichtId + ':' + (wurzel.dataset.benutzer || '0');
    var AKTUELL = LOKAL + ':aktuell';
    var VERZOEGERUNG = 1500;
    var ZEIT_SPEICHERN = 15000;
    var ZEIT_ANFRAGE = 30000;
    var TAKT = 20000;
    var LOKAL_TAKT = 500;
    var KEEPALIVE_HOECHSTENS = 60000;
    var WARTUNG_PAUSE = 30000;   // Retry-After der Schreibsperre eines Updates
    var VORLAGE = '__Z__';
    var OP_FOLGE = { '': '>', '>': '<', '<': '' };
    var OP_TEXT = { '': 'Messwert genau (=)', '>': 'über dem Messbereich (>)', '<': 'unter dem Messbereich (<)' };

    var bestaetigt = '';      // zuletzt vom Server bestätigter Stand (JSON)
    var gestoppt = false;     // nach 401/409/419/423: nicht weiter senden
    var abgelehnt = null;     // Stand, den der Server abgelehnt hat (422 …) – nicht noch einmal
    var uebernahme = false;   // ein lokaler Entwurf wird gerade übernommen (oder die Seite lädt neu)
    var lokalGesperrt = false;  // ein älterer lokaler Entwurf wartet auf Übernehmen/Verwerfen
    var unsicher = null;      // { json }: gesendet, aber ohne Antwort – geht beim nächsten Mal zuerst
    var wartungBis = 0;       // bis dahin läuft ein Update (503) – Speichern wartet so lange
    var zuletztWartung = false;
    var uebernahmeWartet = false;
    var kette = Promise.resolve();
    var speicherZeit = null;
    var lokalZeit = null;

    // ======================================================== Zustand aus dem DOM

    function setzen(ziel, pfad, wert) {
        var teile = pfad.split('.');
        var o = ziel;
        for (var i = 0; i < teile.length - 1; i++) {
            if (typeof o[teile[i]] !== 'object' || o[teile[i]] === null) { o[teile[i]] = {}; }
            o = o[teile[i]];
        }
        o[teile[teile.length - 1]] = wert;
    }

    function lesen(ziel, pfad) {
        var o = ziel;
        var teile = pfad.split('.');
        for (var i = 0; i < teile.length; i++) {
            if (o === null || typeof o !== 'object' || !(teile[i] in o)) { return undefined; }
            o = o[teile[i]];
        }
        return o;
    }

    /** Die Felder, die unmittelbar zu diesem Behälter gehören (null = oben, ohne Aggregate und Mängel). */
    function eigeneFelder(bereich, behaelter) {
        return Array.prototype.filter.call(bereich.querySelectorAll('[data-feld]'), function (el) {
            return el.closest('[data-aggregat], [data-mangel]') === behaelter;
        });
    }

    function wertVon(el) {
        if (el.type === 'checkbox') {
            return el.checked ? (el.dataset.an || '1') : (el.dataset.aus !== undefined ? el.dataset.aus : '0');
        }
        return el.value;
    }

    function sammeln(bereich, behaelter) {
        var out = {};
        var listen = {};
        eigeneFelder(bereich, behaelter).forEach(function (el) {
            var pfad = el.dataset.feld;
            if (el.hasAttribute('data-liste')) {
                if (!listen[pfad]) { listen[pfad] = []; setzen(out, pfad, listen[pfad]); }
                if (el.checked) { listen[pfad].push(el.value); }
                return;
            }
            if (el.type === 'radio') {
                if (el.checked) { setzen(out, pfad, el.value); } else if (lesen(out, pfad) === undefined) { setzen(out, pfad, ''); }
                return;
            }
            setzen(out, pfad, wertVon(el));
        });
        return out;
    }

    function aggregate() { return Array.prototype.slice.call(wurzel.querySelectorAll('[data-aggregat]')); }
    function feldIn(bereich, pfad) { return bereich.querySelector('[data-feld="' + pfad + '"]'); }

    function abgeleitet(agg) {
        return (agg.dataset.abgeleitet || '').split(' ').filter(function (p) { return p !== ''; });
    }

    function zustand() {
        var inhalt = sammeln(wurzel, null);
        inhalt.aggregate = aggregate().map(function (agg) {
            var a = sammeln(agg, agg);
            a.z = agg.dataset.aggregat;
            a.abgeleitet = abgeleitet(agg);
            return a;
        });
        inhalt.maengel = Array.prototype.map.call(wurzel.querySelectorAll('[data-mangel]'), function (m) { return sammeln(m, m); });
        return JSON.stringify(inhalt);
    }

    // ======================================================== Anzeige des Speicherstands

    var anzeige = wurzel.querySelector('[data-speicherstand]');
    var meldung = wurzel.querySelector('[data-speicher-meldung]');

    function leeren(el) { while (el.firstChild) { el.removeChild(el.firstChild); } }

    function uhrzeit(iso) {
        var d = iso ? new Date(iso) : new Date();
        if (isNaN(d.getTime())) { d = new Date(); }
        return d.toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit' });
    }

    function stand(art, text, zeit) {
        anzeige.className = 'speicherstand ' + art;
        leeren(anzeige);
        var wort = document.createElement('span');
        wort.className = zeit ? 'speicher-wort' : '';
        wort.textContent = text;
        anzeige.appendChild(wort);
        if (zeit) { anzeige.appendChild(document.createTextNode(' ' + zeit)); }
    }

    function meldungZeigen(text, knoepfe) {
        knoepfe = knoepfe || {};
        meldung.querySelector('[data-speicher-text]').textContent = text;
        meldung.querySelector('[data-erneut]').hidden = !knoepfe.erneut;
        meldung.querySelector('[data-anmelden]').hidden = !knoepfe.anmelden;
        meldung.querySelector('[data-neu-laden]').hidden = !knoepfe.neuLaden;
        meldung.hidden = false;
    }

    function meldungAus() { meldung.hidden = true; }

    function hinweiseZeigen(liste) {
        var box = wurzel.querySelector('[data-hinweise]');
        leeren(box);
        (liste || []).forEach(function (t) {
            var p = document.createElement('div');
            p.textContent = t;
            box.appendChild(p);
        });
        box.hidden = !liste || liste.length === 0;
    }

    // ======================================================== Lokaler Entwurf

    function lokalLesen(schluessel) {
        try {
            var roh = window.localStorage.getItem(schluessel || LOKAL);
            return roh ? JSON.parse(roh) : null;
        } catch (e) { return null; }
    }

    function lokalSchreiben(json) {
        if (uebernahme) { return false; }
        try {
            window.localStorage.setItem(lokalGesperrt ? AKTUELL : LOKAL, JSON.stringify({ basis_version: version, zeit: Date.now(), inhalt: json,
                unsicher: unsicher ? unsicher.json : null }));
            return true;
        } catch (e) { return false; /* voll oder privat – dann nur der Server */ }
    }

    function lokalLoeschen(schluessel) {
        try { window.localStorage.removeItem(schluessel || LOKAL); } catch (e) { /* privat */ }
    }

    function lokalBestaetigt() { lokalLoeschen(lokalGesperrt ? AKTUELL : LOKAL); }

    function lokalPlanen() {
        if (lokalZeit !== null) { return; }
        lokalZeit = setTimeout(function () { lokalZeit = null; lokalSofort(); }, LOKAL_TAKT);
    }

    function lokalSofort() {
        var json = zustand();
        if (json !== bestaetigt) { lokalSchreiben(json); }
    }

    // ======================================================== Speichern

    function planen(ms) {
        clearTimeout(speicherZeit);
        speicherZeit = setTimeout(function () { speichern(); }, ms);
    }

    /** In die Warteschlange – nie zwei Anfragen auf einmal, sonst stimmt die Version nicht. */
    function speichern(o) {
        kette = kette.then(function () { return senden(o || {}); }, function () { return senden(o || {}); });
        return kette;
    }

    function senden(o) {
        if (unsicher && !o.uebernahme && !o.nachtrag) {
            var u = unsicher;
            return einmal({ inhalt: u.json, nachtrag: true, keepalive: o.keepalive }).then(function (ok) {
                return ok ? einmal(o) : false;
            });
        }
        return einmal(o);
    }

    function wartet() { return wartungBis > Date.now(); }

    function einmal(o) {
        zuletztWartung = false;
        if (gestoppt || (uebernahme && !o.uebernahme)) { return Promise.resolve(false); }
        var json = o.inhalt || zustand();
        if (json === bestaetigt) {
            if (o.nachtrag) { unsicher = null; }
            if (anzeige.classList.contains('warn') && meldung.hidden) { stand('ok', 'gespeichert', uhrzeit(null)); }
            return Promise.resolve(true);
        }
        if (json === abgelehnt) { return Promise.resolve(false); }
        stand('laeuft', 'speichert …');
        var daten = new FormData();
        daten.append('_token', window.PM_TOKEN || '');
        daten.append('version', String(version));
        daten.append('inhalt', json);
        return window.PMNetz.post(ADRESSE + '/speichern', daten, ZEIT_SPEICHERN, { keepalive: !!o.keepalive && json.length < KEEPALIVE_HOECHSTENS })
            .then(function (r) {
                return verarbeiten(r, json, o.uebernahme || false);
            }, function () {
                if (!unsicher && !o.uebernahme) { unsicher = { json: json }; }
                ohneVerbindung();
                return false;
            });
    }

    function verarbeiten(r, json, ausLokal) {
        var erg = r.erg;
        if (r.status !== 0) { unsicher = null; }
        if (r.status === 200 && erg.ok) {
            version = erg.version;
            wurzel.dataset.version = String(version);
            bestaetigt = json;
            abgelehnt = null;
            wartungBis = 0;
            if (ausLokal) {
                lokalLoeschen(typeof ausLokal === 'string' ? ausLokal : LOKAL);
                stand('laeuft', 'übernommen – lädt neu …');
                window.location.reload();
                return true;
            }
            var jetzt = zustand();
            if (jetzt === json) { lokalBestaetigt(); } else { lokalSchreiben(jetzt); }
            bewertungZeigen(erg.bewertung);
            abschnitteZeigen(erg.abschnitte);
            hinweiseZeigen(erg.hinweise);
            meldungAus();
            if (jetzt === json) { stand('ok', 'gespeichert', uhrzeit(erg.gespeichert_am)); } else { stand('warn', 'ungespeichert'); }
            return true;
        }
        var gesichert = lokalSchreiben(zustand());
        if (r.status === 503 && erg.wartung) {
            // Gerade läuft ein Update (Schreibsperre): nichts abgelehnt, nichts verloren – gleich noch einmal.
            zuletztWartung = true;
            wartungBis = Date.now() + WARTUNG_PAUSE;
            stand('warn', 'Update läuft');
            if (ausLokal) {
                uebernahmeWartet = true;
                wurzel.inert = true;
                meldungZeigen('Gerade läuft ein Update – die Eingaben auf diesem Gerät sind gesichert und werden danach übernommen. '
                    + 'Bitte so lange warten.', {});
                setTimeout(function () { uebernahmeWartet = false; lokalUebernehmen(typeof ausLokal === 'string' ? ausLokal : LOKAL); }, WARTUNG_PAUSE);
                return false;
            }
            meldungZeigen('Gerade läuft ein Update – ' + (gesichert ? 'deine Eingaben sind auf diesem Gerät gesichert und werden'
                : 'deine Eingaben sind NICHT gesichert; bitte die Seite offen lassen, sie werden') + ' in etwa einer halben Minute noch einmal gespeichert.',
            { erneut: true });
            planen(WARTUNG_PAUSE);
            return false;
        }
        if (r.status === 401) {
            gestoppt = true;
            stand('fehler', 'abgemeldet');
            meldungZeigen(gesichert ? 'Abgemeldet – deine Eingaben sind auf diesem Gerät gesichert. Nach dem Anmelden geht es hier weiter.'
                : 'Abgemeldet – deine Eingaben sind NICHT gesichert. Bitte in einem neuen Tab anmelden und diese Seite offen lassen.', { anmelden: true });
            return false;
        }
        if (r.status === 409) {
            gestoppt = true;
            stand('fehler', 'Konflikt');
            meldungZeigen('Auf einem anderen Gerät geändert' + (erg.geaendert_von ? ' (von ' + erg.geaendert_von + ', ' + uhrzeit(erg.geaendert_am) + ')' : '')
                + ' – bitte neu laden. Deine Eingaben bleiben auf diesem Gerät und werden danach angeboten.', { neuLaden: true });
            return false;
        }
        if (r.status === 419 || r.status === 423) {
            gestoppt = true;
            stand('fehler', 'nicht gespeichert');
            meldungZeigen(erg.message || 'Bitte die Seite neu laden.', { neuLaden: true });
            return false;
        }
        if (r.status >= 500) {
            stand('warn', gesichert ? 'auf dem Gerät gesichert' : 'nicht gesichert');
            meldungZeigen((erg.message || 'Der Server hat nicht gespeichert.') + (gesichert ? ' Deine Eingaben sind auf diesem Gerät gesichert.'
                : ' Deine Eingaben sind NICHT gesichert – bitte die Seite offen lassen und gleich noch einmal versuchen.'), { erneut: true });
            return false;
        }
        abgelehnt = json;
        stand('fehler', 'nicht gespeichert');
        meldungZeigen(erg.message || 'Nicht gespeichert.', {});
        return false;
    }

    function ohneVerbindung() {
        if (lokalSchreiben(zustand())) {
            stand('warn', 'auf dem Gerät gesichert');
            meldungZeigen('Keine Verbindung – deine Eingaben sind auf diesem Gerät gesichert und gehen raus, sobald es wieder geht.', { erneut: true });
        } else {
            stand('fehler', 'nicht gesichert');
            meldungZeigen('Keine Verbindung – deine Eingaben sind NICHT gesichert (Speicher des Geräts nicht verfügbar). Bitte die Seite offen lassen, '
                + 'bis die Verbindung wieder steht.', { erneut: true });
        }
    }

    function geaendert(el) {
        if (el && el.dataset && el.dataset.feld) { abgeleitetEntfernen(el); }
        lokalPlanen();
        if (gestoppt) { return; }
        if (!anzeige.classList.contains('laeuft') && meldung.hidden) { stand('warn', 'ungespeichert'); }
        planen(wartet() ? wartungBis - Date.now() : VERZOEGERUNG);
    }

    /** Eine Eingabe in ein vorbelegtes Feld nimmt ihm die Marke „aus Anlage“ bzw. „aus Inventar“. */
    function abgeleitetEntfernen(el) {
        var agg = el.closest('[data-aggregat]');
        if (!agg) { return; }
        var pfad = el.dataset.feld;
        var liste = abgeleitet(agg);
        if (liste.indexOf(pfad) === -1) { return; }
        agg.dataset.abgeleitet = liste.filter(function (p) { return p !== pfad; }).join(' ');
        var marke = agg.querySelector('[data-abgeleitet-marke="' + pfad + '"]');
        if (marke) { marke.remove(); }
    }

    // ======================================================== Bewertung anzeigen

    function stufeText(auto, pruefer) {
        if (pruefer === 'io') { return ['ok', '✓ i.O. (Prüfer)']; }
        if (pruefer === 'nio') { return ['mangel', '✗ n.i.O. (Prüfer)']; }
        return {
            ok: ['ok', '✓ i.O.'], hinweis: ['hinweis', '! Hinweis'], mangel: ['mangel', '✗ Mangel'], fehlt: ['fehlt', '… Wert fehlt'],
            manuell: ['manuell', '? selbst bewerten'], entf: ['entf', '– nicht gemessen']
        }[auto] || ['offen', 'offen'];
    }

    /** Zahl mit Komma, höchstens zwei Stellen – wie Grenzwerte::komma(). */
    function komma(wert) {
        var n = parseFloat(wert);
        if (!isFinite(n)) { return ''; }
        var s = n.toFixed(2);
        if (s.indexOf('.') !== -1) { s = s.replace(/0+$/, '').replace(/\.$/, ''); }
        return s.replace('.', ',');
    }

    /** Wie $grenzeText in inbetriebnahme/_aggregat.php. */
    function grenzeText(feld, g) {
        var da = function (k) { return g && g[k] !== undefined && g[k] !== null; };
        var bereich = function (min, max, einheit) { return da(min) && da(max) ? komma(g[min]) + ' … ' + komma(g[max]) + ' ' + einheit : ''; };
        switch (feld) {
            case 'u': return bereich('u_min', 'u_max', 'V');
            case 'uln': return bereich('uln_min', 'uln_max', 'V');
            case 'f': return bereich('f_min', 'f_max', 'Hz');
            case 'riso': return da('riso_min') ? '≥ ' + komma(g.riso_min) + ' MΩ' : '';
            case 'rpe': return da('rpe_max') ? '≤ ' + komma(g.rpe_max) + ' Ω' : '';
            case 'idelta': return da('idelta_max') ? '> ' + (da('idelta_min') ? komma(g.idelta_min) : '') + ' … ≤ ' + komma(g.idelta_max) + ' mA' : '';
            case 'ta': return da('ta_max') ? (da('ta_min') ? komma(g.ta_min) + ' … ' + komma(g.ta_max) + ' ms' : '≤ ' + komma(g.ta_max) + ' ms') : '';
            case 'ub': return da('ub_max') ? '≤ ' + komma(g.ub_max) + ' V' : '';
        }
        return '';
    }

    function meldungenSetzen(liste, meldungen) {
        if (!liste) { return; }
        leeren(liste);
        (meldungen || []).forEach(function (m) {
            var li = document.createElement('li');
            li.className = m.stufe || '';
            li.textContent = m.text || '';
            liste.appendChild(li);
        });
    }

    function prueferWert(agg) {
        var r = agg.querySelector('input[data-feld="pruefer"]:checked');
        return r ? r.value : 'auto';
    }

    function badgeSetzen(badge, st) {
        if (!badge) { return; }
        badge.className = 'bewertung ' + st[0];
        badge.textContent = st[1];
    }

    function aggregatStufe(agg) {
        var st = stufeText(agg.dataset.stufe || '', prueferWert(agg));
        agg.className = agg.className.replace(/\bstufe-\S+/g, '').replace(/\s+/g, ' ').trim() + ' stufe-' + st[0];
        badgeSetzen(agg.querySelector('.aggregat-kopf [data-bewertung]'), st);
        badgeSetzen(agg.querySelector('[data-bewertung-aggregat] [data-bewertung]'), st);
    }

    function aggregatBewerten(agg, b) {
        agg.dataset.stufe = b ? (b.auto || '') : '';
        aggregatStufe(agg);
        meldungenSetzen(agg.querySelector('[data-bewertung-aggregat] [data-meldungen]'), b ? b.meldungen : []);
        agg.querySelectorAll('[data-grenze]').forEach(function (g) { g.textContent = grenzeText(g.dataset.grenze, b ? b.grenzen : null); });
        var erdung = agg.querySelector('[data-bewertung-erdung]');
        if (erdung) {
            var e = b && b.erdung ? b.erdung : { auto: '', grenze: null, bezug: '' };
            badgeSetzen(erdung.querySelector('[data-bewertung]'), stufeText(e.auto || '', 'auto'));
            erdung.querySelector('[data-erdung-bezug]').textContent = (e.grenze !== null && e.grenze !== undefined ? 'Grenzwert ≤ ' + komma(e.grenze) + ' Ω · ' : '')
                + (e.bezug || '');
        }
    }

    function bewertungZeigen(bw) {
        if (!bw) { return; }
        aggregate().forEach(function (agg) { aggregatBewerten(agg, bw.aggregate ? bw.aggregate[agg.dataset.aggregat] : null); });
        vorschlagZeigen();
    }

    function abschnitteZeigen(a) {
        if (!a) { return; }
        Object.keys(a).forEach(function (k) {
            var el = wurzel.querySelector('[data-stand="' + k + '"]');
            if (!el) { return; }
            var x = a[k];
            var art = x.mangel > 0 ? 'mangel' : (x.offen > 0 ? 'offen' : 'ok');
            el.className = 'stand ' + art;
            el.textContent = x.mangel > 0 ? '! ' + x.mangel : (x.offen > 0 ? String(x.offen) : '✓');
            el.title = art === 'ok' ? 'vollständig' : (art === 'mangel' ? 'Mangel' : 'offen');
        });
    }

    function aggregatTitel(agg) {
        var t = agg.querySelector('[data-aggregat-titel]');
        var f = feldIn(agg, 'daten.bezeichnung');
        var nr = agg.querySelector('.aggregat-nr');
        var text = f && f.value.trim() !== '' ? f.value.trim() : 'Aggregat ' + (nr ? nr.textContent : '');
        if (t) { t.textContent = text; }
        return text;
    }

    // ======================================================== Vorschlag und Mängel

    function befunde() {
        var liste = [];
        aggregate().forEach(function (agg) {
            var name = aggregatTitel(agg);
            agg.querySelectorAll('.punkt').forEach(function (p) {
                if (!p.querySelector('input[type=radio][value="nio"]:checked')) { return; }
                var text = p.querySelector('.punkt-text span').textContent;
                var bem = p.querySelector('[data-feld^="punkt_bemerkung."]');
                liste.push({ text: name + ': ' + text + (bem && bem.value.trim() !== '' ? ' – ' + bem.value.trim() : ''), aggregat: agg.dataset.aggregat });
            });
            var pr = prueferWert(agg);
            if (pr === 'nio' || (pr === 'auto' && agg.dataset.stufe === 'mangel')) {
                var texte = Array.prototype.map.call(agg.querySelectorAll('[data-bewertung-aggregat] [data-meldungen] li.mangel'), function (li) { return li.textContent; });
                liste.push({ text: name + ': ' + (texte.join(' ') || 'n.i.O.'), aggregat: agg.dataset.aggregat });
            }
        });
        return liste;
    }

    function vorschlagZeigen() {
        var box = wurzel.querySelector('[data-vorschlag]');
        if (!box) { return; }
        var n = befunde().length;
        var offen = aggregate().filter(function (agg) {
            // Ein fehlender Wert bleibt offen, auch neben einem Mangel – wie die Abschluss-Prüfung des Servers.
            return ['', 'fehlt'].indexOf(agg.dataset.stufe || '') !== -1 || agg.querySelector('[data-bewertung-aggregat] [data-meldungen] li.fehlt') !== null
                || (agg.dataset.stufe === 'manuell' && prueferWert(agg) === 'auto');
        }).length;
        box.classList.toggle('nein', n > 0);
        if (n > 0) {
            box.textContent = 'Vorschlag: „Nein“ – ' + n + (n === 1 ? ' Befund' : ' Befunde') + ' (n.i.O. oder Mangel). Mit „Aus den Befunden füllen“ in die Mängelliste. '
                + 'Das Ergebnis gilt erst, wenn du es wählst.';
        } else if (offen > 0) {
            box.textContent = 'Noch ' + offen + ' Aggregat' + (offen === 1 ? '' : 'e') + ' offen – der Vorschlag folgt, wenn alles gemessen ist.';
        } else {
            box.textContent = 'Vorschlag: „Ja“ – keine Mängel gefunden. Das Ergebnis gilt erst, wenn du es wählst.';
        }
    }

    function schluessel(vorsilbe) {
        var b = new Uint8Array(4);
        (window.crypto || window.msCrypto).getRandomValues(b);
        return vorsilbe + Array.prototype.map.call(b, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
    }

    function ausVorlage(id, z) {
        var vorlage = document.getElementById(id);
        var knoten = vorlage.content.firstElementChild.cloneNode(true);
        [knoten].concat(Array.prototype.slice.call(knoten.querySelectorAll('*'))).forEach(function (el) {
            ['id', 'for', 'name', 'data-feld-ziel'].forEach(function (a) {
                var v = el.getAttribute(a);
                if (v !== null && v.indexOf(VORLAGE) !== -1) { el.setAttribute(a, v.split(VORLAGE).join(z)); }
            });
        });
        return knoten;
    }

    function mangelNeu() {
        var m = ausVorlage('mangel-vorlage', schluessel('m'));
        wurzel.querySelector('[data-maengel]').appendChild(m);
        return m;
    }

    function maengelFuellen() {
        var vorhanden = Array.prototype.map.call(wurzel.querySelectorAll('[data-mangel]'), function (m) {
            return { text: feldIn(m, 'text').value.trim(), aggregat: feldIn(m, 'aggregat').value };
        });
        var neu = 0;
        befunde().forEach(function (b) {
            var schon = vorhanden.some(function (v) { return v.text.indexOf(b.text) === 0; });
            if (schon) { return; }
            var m = mangelNeu();
            feldIn(m, 'text').value = b.text;
            var wahl = feldIn(m, 'aggregat');
            wahl.value = b.aggregat;
            if (wahl.value !== b.aggregat) { wahl.value = ''; }
            neu++;
        });
        if (neu > 0) { geaendert(null); }
        return neu;
    }

    // ======================================================== Springen zum Feld

    function reiterZeigen(name) {
        wurzel.querySelectorAll('[data-reiter]').forEach(function (b) { b.setAttribute('aria-selected', b.dataset.reiter === name ? 'true' : 'false'); });
        wurzel.querySelectorAll('[data-reiter-feld]').forEach(function (p) { p.hidden = p.dataset.reiterFeld !== name; });
    }

    function sichtbarMachen(el) {
        var panel = el.closest('[data-reiter-feld]');
        if (panel && panel.hidden) { reiterZeigen(panel.dataset.reiterFeld); }
        for (var d = el.closest('details'); d; d = d.parentElement ? d.parentElement.closest('details') : null) { d.open = true; }
        var bem = el.closest('[data-punkt-bemerkung]');
        if (bem) { bem.hidden = false; }
    }

    /** „aggregate.<z>.<pfad>“ → das Feld im Aggregat; „punkte“ → der erste offene Punkt der Kurzliste. */
    function springen(feld) {
        var ziel = null;
        if (feld.indexOf('aggregate.') === 0) {
            var teile = feld.split('.');
            var agg = wurzel.querySelector('[data-aggregat="' + teile[1] + '"]');
            if (agg) {
                var rest = teile.slice(2).join('.');
                ziel = rest === '' ? agg : (agg.querySelector('[data-feld-ziel="' + rest + '"]') || agg.querySelector('[data-feld="' + rest + '"]:not([type=hidden])') || agg);
            }
        } else if (feld === 'punkte') {
            ziel = Array.prototype.filter.call(wurzel.querySelectorAll('.dreiwahl[data-kurz]'), function (g) { return !g.querySelector('input:checked'); })[0] || null;
        }
        if (!ziel) { ziel = wurzel.querySelector('[data-feld-ziel="' + feld + '"]') || wurzel.querySelector('[data-feld="' + feld + '"]:not([type=hidden])'); }
        if (!ziel) { ziel = wurzel.querySelector('[data-abschnitt="' + feld.split('.')[0] + '"]'); }
        if (!ziel) { return; }
        var rahmen = ziel.type === 'radio' ? ziel.closest('.dreiwahl') : ziel;
        sichtbarMachen(ziel);
        rahmen.scrollIntoView({ block: 'center', behavior: 'smooth' });
        var fokus = ziel.matches('input, select, textarea, button') ? ziel
            : (ziel.querySelector('input:not([type=hidden]), select, textarea') || ziel);
        setTimeout(function () {
            try { fokus.focus({ preventScroll: true }); } catch (e) { fokus.focus(); }
        }, 350);
        rahmen.classList.add('feld-markiert');
        setTimeout(function () { rahmen.classList.remove('feld-markiert'); }, 2500);
    }

    // ======================================================== Abfragen

    function anfrage(pfad, felder, zeit) {
        var daten = new FormData();
        daten.append('_token', window.PM_TOKEN || '');
        Object.keys(felder || {}).forEach(function (k) {
            var v = felder[k];
            if (Array.isArray(v)) { v.forEach(function (x) { daten.append(k + '[]', x); }); } else { daten.append(k, v); }
        });
        var netz = window.PMNetz.post(ADRESSE + pfad, daten, zeit || ZEIT_ANFRAGE);
        var p = netz.then(function (r) {
            if (r.status === 401) {
                gestoppt = true;
                stand('fehler', 'abgemeldet');
                meldungZeigen('Abgemeldet – deine Eingaben sind auf diesem Gerät gesichert.', { anmelden: true });
            }
            return r;
        }, function () { return { status: 0, erg: { ok: false, message: 'Keine Verbindung zum Server.' } }; });
        p.abbrechen = netz.abbrechen;
        return p;
    }

    // ---------------------------------------------------- Kunde aus früherem Protokoll

    function quelleSetzen(quelle, text) {
        var q = feldIn(wurzel, 'kopf.kunde.quelle');
        if (q) { q.value = quelle; }
        var hinweis = wurzel.querySelector('[data-quelle-text]');
        if (hinweis) { hinweis.textContent = text; }
    }

    function ausFrueherem() {
        var wahl = wurzel.querySelector('[data-quelle-wahl]');
        var meldungText = wurzel.querySelector('[data-quelle-meldung]');
        if (!wahl) { return; }
        var firma = feldIn(wurzel, 'kopf.kunde.firma');
        if (firma && firma.value.trim() !== '' && !window.confirm('Die eingetragenen Kundendaten ersetzen?')) { return; }
        meldungText.textContent = 'lädt …';
        anfrage('/kunde-aus', { quelle: wahl.value }).then(function (r) {
            if (!r.erg.ok) { meldungText.textContent = r.erg.message || 'Nicht möglich.'; return; }
            var k = r.erg.kunde || {};
            ['firma', 'anschrift', 'kundennummer', 'ansprechpartner', 'telefon', 'email'].forEach(function (f) {
                var el = feldIn(wurzel, 'kopf.kunde.' + f);
                if (el && typeof k[f] === 'string') { el.value = k[f]; }
            });
            var pl = feldIn(wurzel, 'kopf.projektleiter_kunde');
            if (pl && r.erg.projektleiter_kunde) { pl.value = r.erg.projektleiter_kunde; }
            meldungText.textContent = '';
            quelleSetzen('bericht', r.erg.message || 'Übernommen aus einem früheren Protokoll – änderbar.');
            reiterZeigen('freitext');
            geaendert(null);
            planen(0);
        });
    }

    // ---------------------------------------------------- Generatoren hinzufügen und entfernen

    /** Erst speichern, dann zur Auswahl – sonst gingen ungespeicherte Eingaben verloren. */
    function aggregatNeu(link) {
        if (link.dataset.laeuft === '1') { return; }
        link.dataset.laeuft = '1';
        speichern().then(function (ok) {
            if (ok && !gestoppt) {
                uebernahme = true;
                window.location.href = link.getAttribute('href');
                return;
            }
            link.dataset.laeuft = '';
            if (meldung.hidden) { meldungZeigen('Erst muss das Protokoll gespeichert sein – dann „+ Generator hinzufügen“ noch einmal.', { erneut: true }); }
        });
    }

    /**
     * Erst speichern, dann entfernen (mit der Version danach). Bei Erfolg neu
     * laden; bei 503 (Update), 409 oder 423 nur eine Meldung – kein Neuversuch.
     * Scheitert schon das Speichern, bleibt dessen Meldung stehen (mit „Neu
     * laden“, „Neu anmelden“ bzw. „Erneut senden“) – wie bei aggregatNeu().
     */
    function aggregatEntfernen(knopf) {
        var agg = knopf.closest('[data-aggregat]');
        if (!agg || knopf.disabled) { return; }
        knopf.disabled = true;
        speichern().then(function (ok) {
            if (!ok) { return null; }
            return anfrage('/aggregate/entfernen', { version: String(version), z: agg.dataset.aggregat });
        }).then(function (r) {
            if (!r) {
                knopf.disabled = false;
                if (meldung.hidden) { meldungZeigen('Das Protokoll ist nicht gespeichert – der Generator bleibt.', { erneut: true }); }
                return;
            }
            if (r.status === 200 && r.erg.ok) {
                gestoppt = true;
                uebernahme = true;
                lokalLoeschen();
                stand('laeuft', 'entfernt – lädt neu …');
                window.location.reload();
                return;
            }
            knopf.disabled = false;
            if (r.status === 401) { return; }
            var text = r.erg.message || 'Nicht entfernt.';
            if (r.status === 503) {
                text = 'Gerade läuft ein Update – der Generator ist nicht entfernt. Bitte in etwa einer Minute noch einmal „Aggregat entfernen“.';
            } else if (r.status === 409) {
                text = (r.erg.message || 'Auf einem anderen Gerät geändert.') + ' Bitte neu laden – der Generator ist nicht entfernt.';
            }
            meldungZeigen(text, { neuLaden: r.status === 409 || r.status === 423 || r.status === 419 });
        });
    }

    // ---------------------------------------------------- Prüfen

    function pruefen(knopf) {
        var ergebnis = wurzel.querySelector('[data-pruef-ergebnis]');
        var text = wurzel.querySelector('[data-pruef-text]');
        var liste = wurzel.querySelector('[data-pruef-fehler]');
        knopf.disabled = true;
        ergebnis.hidden = false;
        text.className = 'pruef-zusammenfassung';
        text.textContent = 'speichert und prüft …';
        leeren(liste);
        return speichern().then(function (ok) {
            if (!ok) { text.textContent = 'Erst muss das Protokoll gespeichert sein – siehe Meldung oben.'; return null; }
            return anfrage('/pruefen', {});
        }).then(function (r) {
            if (!r) { return null; }
            if (!r.erg.ok) { text.textContent = r.erg.message || 'Prüfen nicht möglich.'; return null; }
            (r.erg.fehler || []).forEach(function (f) {
                var li = document.createElement('li');
                var b = document.createElement('button');
                b.type = 'button';
                b.dataset.sprung = f.feld;
                b.textContent = f.text;
                li.appendChild(b);
                liste.appendChild(li);
            });
            warnungenZeigen(r.erg.warnungen || []);
            zusammenfassung(r.erg.fehler || []);
            return r;
        }).finally(function () { knopf.disabled = false; });
    }

    function warnungenZeigen(warnungen) {
        var box = wurzel.querySelector('[data-pruef-warnungen]');
        var schon = {};
        box.querySelectorAll('input[data-liste]').forEach(function (c) { if (c.checked) { schon[c.value] = true; } });
        warnungen.forEach(function (w) { if (w.bestaetigt) { schon[w.code] = true; } });
        leeren(box);
        var gezeigt = {};
        warnungen.forEach(function (w) {
            gezeigt[w.code] = true;
            box.appendChild(warnungFeld(w.code, w.text, !!schon[w.code], false));
        });
        Object.keys(schon).forEach(function (code) {
            if (!gezeigt[code]) { box.appendChild(warnungFeld(code, code, true, true)); }
        });
        box.dataset.anzahl = String(warnungen.length);
    }

    function warnungFeld(code, text, an, versteckt) {
        var label = document.createElement('label');
        label.className = 'check';
        label.hidden = versteckt;
        var c = document.createElement('input');
        c.type = 'checkbox';
        c.dataset.feld = 'abschluss.warnungen_bestaetigt';
        c.setAttribute('data-liste', '');
        c.value = code;
        c.checked = an;
        var s = document.createElement('span');
        s.textContent = versteckt ? code : 'Gesehen: ' + text;
        label.appendChild(c);
        label.appendChild(s);
        return label;
    }

    function zusammenfassung(fehler) {
        var text = wurzel.querySelector('[data-pruef-text]');
        var box = wurzel.querySelector('[data-pruef-warnungen]');
        var offen = Array.prototype.filter.call(box.querySelectorAll('label:not([hidden]) input[data-liste]'), function (c) { return !c.checked; }).length;
        fehler = fehler || Array.prototype.slice.call(wurzel.querySelectorAll('[data-pruef-fehler] [data-sprung]'));
        if (fehler.length > 0) {
            text.className = 'pruef-zusammenfassung';
            text.textContent = fehler.length + (fehler.length === 1 ? ' Punkt fehlt' : ' Punkte fehlen') + ' noch – antippen springt zum Feld.';
        } else if (offen > 0) {
            text.className = 'pruef-zusammenfassung';
            text.textContent = 'Nichts fehlt. Bitte ' + (offen === 1 ? 'die Warnung' : 'die ' + offen + ' Warnungen') + ' ansehen und abhaken.';
        } else {
            text.className = 'pruef-zusammenfassung bereit';
            text.textContent = '✓ Alles bereit für die Prüfer-Unterschrift.';
        }
    }

    // ---------------------------------------------------- Prüfer-Unterschrift

    var unterschrift = null;
    var laufendeUnterschrift = null;

    function unterschriftAuf(knopf) {
        var dlg = wurzel.querySelector('[data-unterschrift-dialog]');
        if (!dlg || !window.PMUnterschrift) { return; }
        if (!unterschrift) {
            unterschrift = window.PMUnterschrift.dialog(dlg, {
                senden: unterschreiben,
                abbrechen: function () { if (laufendeUnterschrift && laufendeUnterschrift.abbrechen) { laufendeUnterschrift.abbrechen(); } }
            });
        }
        knopf.disabled = true;
        pruefen(knopf).then(function (r) {
            if (!r || !r.erg.bereit) {
                wurzel.querySelector('[data-pruef-ergebnis]').scrollIntoView({ block: 'center', behavior: 'smooth' });
                return;
            }
            var ort = dlg.querySelector('[data-unterschrift-feld="ort"]');
            var kopfOrt = feldIn(wurzel, 'kopf.ort');
            if (ort && ort.value.trim() === '' && kopfOrt) { ort.value = kopfOrt.value; }
            unterschrift.oeffnen();
        });
    }

    function bestaetigteWarnungen() {
        return Array.prototype.filter.call(wurzel.querySelectorAll('[data-pruef-warnungen] input[data-liste]'), function (c) { return c.checked; })
            .map(function (c) { return c.value; });
    }

    function unterschreiben(werte) {
        var schl = 'pruefer:' + berichtId;
        var dlg = wurzel.querySelector('[data-unterschrift-dialog]');
        unterschrift.laeuft(true);
        unterschrift.meldung('speichert und unterschreibt …', false);
        speichern().then(function (ok) {
            if (!ok && zuletztWartung) { return { status: 503, erg: { ok: false, wartung: true } }; }
            if (!ok) { return { status: 0, erg: { ok: false, message: 'Das Protokoll ist nicht gespeichert – siehe Meldung oben.' } }; }
            laufendeUnterschrift = anfrage('/unterschreiben', {
                version: String(version), striche: unterschrift.daten(), name: werte.name || '', ort: werte.ort || '',
                anfrage: window.PMUnterschrift.schluessel(schl), geraet_am: new Date().toISOString(), warnungen: bestaetigteWarnungen()
            });
            return laufendeUnterschrift;
        }).then(function (r) {
            laufendeUnterschrift = null;
            if (r.status === 200 && r.erg.ok) {
                window.PMUnterschrift.schluesselLoeschen(schl);
                gestoppt = true;
                uebernahme = true;
                lokalLoeschen();
                unterschrift.meldung((r.erg.message || 'Unterschrieben.') + ' Lädt …', false);
                window.location.href = ADRESSE;
                return;
            }
            if (r.status === 503 && r.erg.wartung) {
                // Update: dieselbe Unterschrift geht mit demselben Idempotenzschlüssel gleich noch einmal hinaus.
                unterschrift.meldung('Gerade läuft ein Update – die Unterschrift bleibt stehen und wird in etwa einer halben Minute noch einmal gesendet.', false);
                var uhr = setTimeout(function () {
                    laufendeUnterschrift = null;
                    if (dlg && dlg.hasAttribute('open')) { unterschreiben(werte); } else { unterschrift.laeuft(false); }
                }, WARTUNG_PAUSE);
                laufendeUnterschrift = { abbrechen: function () { clearTimeout(uhr); } };
                return;
            }
            unterschrift.laeuft(false);
            if (r.status === 0) {
                unterschrift.meldung((r.erg.message || 'Keine Verbindung.') + ' Bitte noch einmal „Unterschreiben“ – es wird nichts doppelt angelegt.', true);
                return;
            }
            if (r.status === 409 && !r.erg.konflikt) {
                unterschrift.meldung((r.erg.message || 'Schon unterschrieben.') + ' Bitte die Seite neu laden.', true);
                return;
            }
            var offen = (r.erg.warnungen || []).filter(function (w) { return !w.bestaetigt; });
            if ((r.erg.fehler && r.erg.fehler.length > 0) || offen.length > 0) {
                unterschrift.schliessen();
                pruefen(wurzel.querySelector('[data-pruefen]'));
                return;
            }
            unterschrift.meldung(r.erg.message || 'Nicht unterschrieben.', true);
        });
    }

    // ======================================================== Abschnitte

    function kopfHoehe() {
        var kopf = document.querySelector('.topbar');
        if (kopf) { wurzel.style.setProperty('--kopf-hoehe', Math.round(kopf.getBoundingClientRect().height) + 'px'); }
    }

    function abschnitteBeobachten() {
        if (!('IntersectionObserver' in window)) { return; }
        var links = {};
        wurzel.querySelectorAll('[data-abschnitt-link]').forEach(function (a) { links[a.dataset.abschnittLink] = a; });
        var sichtbar = {};
        var beobachter = new IntersectionObserver(function (eintraege) {
            eintraege.forEach(function (e) { sichtbar[e.target.dataset.abschnitt] = e.isIntersecting; });
            var aktiv = Object.keys(links).filter(function (k) { return sichtbar[k]; })[0];
            if (!aktiv) { return; }
            Object.keys(links).forEach(function (k) { links[k].classList.toggle('aktiv', k === aktiv); });
            var a = links[aktiv];
            var leiste = a.parentElement;
            if (a.offsetLeft < leiste.scrollLeft || a.offsetLeft + a.offsetWidth > leiste.scrollLeft + leiste.clientWidth) {
                leiste.scrollTo({ left: Math.max(0, a.offsetLeft - 16), behavior: 'smooth' });
            }
        }, { rootMargin: '-30% 0px -60% 0px' });
        wurzel.querySelectorAll('[data-abschnitt]').forEach(function (s) { beobachter.observe(s); });
    }

    // ======================================================== Ereignisse

    function eingabe(e) {
        var el = e.target.closest ? e.target.closest('[data-feld]') : null;
        if (!el || el.closest('[data-unterschrift-dialog]')) { return; }
        var agg = el.closest('[data-aggregat]');
        if (agg && el.dataset.feld === 'daten.bezeichnung') { aggregatTitel(agg); }
        if (el.dataset.feld === 'abschluss.warnungen_bestaetigt') { zusammenfassung(null); }
        geaendert(el);
    }
    wurzel.addEventListener('input', eingabe);
    wurzel.addEventListener('change', eingabe);

    wurzel.addEventListener('click', function (e) {
        var t = e.target;
        // Eine Rückfrage (data-confirm, app.js) wurde verneint.
        if (e.defaultPrevented) { return; }

        // Segmentschalter: ein zweiter Tipp auf die gewählte Stufe leert sie.
        if (t instanceof HTMLInputElement && t.type === 'radio' && t.closest('.dreiwahl')) {
            var gruppe = t.closest('.dreiwahl');
            if (t.dataset.war === '1' && !gruppe.hasAttribute('data-fest')) {
                t.checked = false;
                t.dataset.war = '';
                geaendert(t);
            } else {
                gruppe.querySelectorAll('input[type=radio]').forEach(function (x) { x.dataset.war = ''; });
                t.dataset.war = '1';
            }
            var punkt = t.closest('.punkt');
            if (punkt && t.checked && t.value === 'nio') {
                punkt.querySelector('[data-punkt-bemerkung]').hidden = false;
                var knopfBem = punkt.querySelector('[data-bemerkung-auf]');
                if (knopfBem) { knopfBem.hidden = true; }
            }
            var aggR = t.closest('[data-aggregat]');
            if (aggR && t.dataset.feld === 'pruefer') { aggregatStufe(aggR); }
            vorschlagZeigen();
            return;
        }

        var op = t.closest('[data-op]');
        if (op) {
            var neu = OP_FOLGE[op.value] !== undefined ? OP_FOLGE[op.value] : '';
            op.value = neu;
            op.setAttribute('value', neu);
            op.textContent = neu === '' ? '=' : neu;
            op.setAttribute('aria-label', OP_TEXT[neu]);
            geaendert(op);
            return;
        }

        var link = t.closest('a[data-aggregat-neu]');
        if (link) {
            if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) { return; }
            e.preventDefault();
            aggregatNeu(link);
            return;
        }

        var knopf = t.closest('button, [data-reiter], [data-sprung]');
        if (!knopf || knopf.closest('[data-unterschrift-dialog]')) { return; }
        var d = knopf.dataset;

        if (d.reiter) { reiterZeigen(d.reiter); return; }
        if (d.sprung !== undefined) { springen(d.sprung); return; }
        if (knopf.hasAttribute('data-kurzliste-io')) {
            if (!window.confirm(d.frage || 'Übrige Punkte der Kurzliste auf i.O. setzen?')) { return; }
            var bereich = knopf.closest('[data-aggregat]') || wurzel;
            bereich.querySelectorAll('.dreiwahl[data-kurz]').forEach(function (g) {
                if (g.querySelector('input:checked')) { return; }
                var io = g.querySelector('input[value="io"]');
                if (io) { io.checked = true; io.dataset.war = '1'; }
            });
            geaendert(null);
            vorschlagZeigen();
            return;
        }
        if (knopf.hasAttribute('data-bemerkung-auf')) {
            var bem = knopf.closest('.punkt').querySelector('[data-punkt-bemerkung]');
            bem.hidden = false;
            knopf.hidden = true;
            var f = bem.querySelector('input, textarea');
            if (f) { f.focus(); }
            return;
        }
        if (d.setzen !== undefined) {
            var bereichS = knopf.closest('[data-aggregat]') || wurzel;
            var r = bereichS.querySelector('input[data-feld="' + d.setzen + '"][value="' + d.wert + '"]');
            if (r) { r.checked = true; r.dataset.war = '1'; geaendert(r); }
            knopf.hidden = true;
            return;
        }
        if (knopf.hasAttribute('data-aggregat-entfernen')) { aggregatEntfernen(knopf); return; }
        if (knopf.hasAttribute('data-mangel-neu')) {
            var m = mangelNeu();
            feldIn(m, 'text').focus();
            geaendert(null);
            return;
        }
        if (knopf.hasAttribute('data-mangel-entfernen')) {
            if (!window.confirm('Diesen Mangel aus der Liste nehmen?')) { return; }
            knopf.closest('[data-mangel]').remove();
            geaendert(null);
            return;
        }
        if (knopf.hasAttribute('data-maengel-fuellen')) {
            var n = maengelFuellen();
            knopf.textContent = n > 0 ? n + ' ergänzt' : 'nichts zu ergänzen';
            setTimeout(function () { knopf.textContent = 'Aus den Befunden füllen'; }, 2500);
            return;
        }
        if (knopf.hasAttribute('data-pruefen')) { pruefen(knopf); return; }
        if (knopf.hasAttribute('data-unterschrift-auf')) { unterschriftAuf(knopf); return; }
        if (knopf.hasAttribute('data-quelle-uebernehmen')) { ausFrueherem(); return; }
        if (knopf.hasAttribute('data-erneut')) { gestoppt = false; abgelehnt = null; speichern(); return; }
        if (knopf.hasAttribute('data-neu-laden')) { lokalSofort(); window.location.reload(); return; }
        if (knopf.hasAttribute('data-lokal-uebernehmen')) { lokalLoeschen(AKTUELL); lokalUebernehmen(); return; }
        if (knopf.hasAttribute('data-lokal-verwerfen')) {
            if (!window.confirm('Die Eingaben auf diesem Gerät verwerfen? Es gilt dann der Stand auf dem Server.')) { return; }
            lokalLoeschen();
            lokalGesperrt = false;
            var aktuellNoch = lokalLesen(AKTUELL);
            lokalLoeschen(AKTUELL);
            if (aktuellNoch && typeof aktuellNoch.inhalt === 'string' && zustand() !== bestaetigt) { lokalSchreiben(zustand()); }
            wurzel.querySelector('[data-lokal-leiste]').hidden = true;
        }
    });

    // Enter springt zum nächsten Feld (der Ziffernblock hat „Weiter“).
    wurzel.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' || e.isComposing) { return; }
        var el = e.target;
        if (!el.matches('input[data-feld]') || el.type === 'checkbox' || el.type === 'radio') { return; }
        e.preventDefault();
        var alle = Array.prototype.filter.call(wurzel.querySelectorAll('input[data-feld]:not([type=hidden]):not([type=checkbox]):not([type=radio]), select[data-feld], textarea[data-feld]'),
            function (x) { return x.offsetParent !== null; });
        var i = alle.indexOf(el);
        if (i >= 0 && alle[i + 1]) { alle[i + 1].focus(); }
    });

    /*
     * Abmelden: app.js räumt die lokalen Entwürfe weg (geteilte Tablets).
     * Dieser Zuhörer läuft vorher (Capture auf document) und sorgt dafür,
     * dass pagehide und visibilitychange danach nichts zurückschreiben.
     */
    document.addEventListener('submit', function (e) {
        var f = e.target;
        if (!f || typeof f.matches !== 'function' || !f.matches('form[action="/logout"]')) { return; }
        if (!gestoppt && !uebernahme && zustand() !== bestaetigt) { einmal({ keepalive: true }); }
        gestoppt = true;
        uebernahme = true;
        lokalGesperrt = true;
        clearTimeout(speicherZeit);
        clearTimeout(lokalZeit);
    }, true);

    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState !== 'hidden' || uebernahme) { return; }
        lokalSofort();
        if (!gestoppt && zustand() !== bestaetigt) { speichern({ keepalive: true }); }
    });
    window.addEventListener('pagehide', function () { if (!uebernahme) { lokalSofort(); } });
    window.addEventListener('online', function () {
        if (!gestoppt && zustand() !== bestaetigt) { speichern(); }
    });
    setInterval(function () {
        if (!gestoppt && !uebernahme && !wartet() && zustand() !== bestaetigt) { speichern(); }
    }, TAKT);
    window.addEventListener('resize', kopfHoehe);

    // ======================================================== Start: lokaler Entwurf?

    function lokalUebernehmen(schl) {
        schl = schl || LOKAL;
        var lokal = lokalLesen(schl);
        if (!lokal || typeof lokal.inhalt !== 'string') { return; }
        uebernahme = true;
        wurzel.querySelector('[data-lokal-leiste]').hidden = true;
        stand('laeuft', 'übernimmt Eingaben vom Gerät …');
        speichern({ inhalt: lokal.inhalt, uebernahme: schl }).then(function (ok) {
            if (!ok && !uebernahmeWartet) {
                uebernahme = false;
                wurzel.inert = false;
            }
        });
    }

    function aufDiesemStand(lokal) {
        return lokal.basis_version === version || (typeof lokal.unsicher === 'string' && lokal.unsicher === bestaetigt && lokal.basis_version === version - 1);
    }

    kopfHoehe();
    bestaetigt = zustand();
    (function () {
        var aktuell = lokalLesen(AKTUELL);
        if (aktuell && typeof aktuell.inhalt === 'string') {
            if (aktuell.inhalt === bestaetigt) {
                lokalLoeschen(AKTUELL);
            } else if (aufDiesemStand(aktuell)) {
                lokalUebernehmen(AKTUELL);
                return;
            } else {
                var alt = lokalLesen();
                if (!alt || (aktuell.zeit || 0) > (alt.zeit || 0)) {
                    try { window.localStorage.setItem(LOKAL, JSON.stringify(aktuell)); } catch (e) { /* voll oder privat */ }
                }
                lokalLoeschen(AKTUELL);
            }
        }
        var lokal = lokalLesen();
        if (!lokal || typeof lokal.inhalt !== 'string') { return; }
        if (lokal.inhalt === bestaetigt) { lokalLoeschen(); return; }
        if (aufDiesemStand(lokal)) {
            lokalUebernehmen();
            return;
        }
        lokalGesperrt = true;
        var leiste = wurzel.querySelector('[data-lokal-leiste]');
        var zeit = new Date(lokal.zeit || Date.now());
        leiste.querySelector('[data-lokal-zeit]').textContent = zeit.toLocaleString('de-DE', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
        leiste.hidden = false;
    })();
    vorschlagZeigen();
    abschnitteBeobachten();
}());
