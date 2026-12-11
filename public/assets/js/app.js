// Kleine Helfer ohne Framework.

/*
 * PMNetz.post(adresse, FormData, ms[, { keepalive }]): POST mit Zeitgrenze.
 *
 * fetch kennt von sich aus keine Zeitgrenze – eine hängende Anfrage (Funkloch,
 * Proxy, der nicht antwortet) blockierte Autosave und Unterschrift sonst
 * minutenlang. Nach `ms` wird abgebrochen, und es geht weiter wie bei einem
 * Netzfehler (das Versprechen wird abgelehnt). Ergebnis: { status, erg } mit
 * der gelesenen JSON-Antwort. `.abbrechen()` am Versprechen bricht von Hand
 * ab (etwa „Abbrechen“ im Unterschriftsdialog).
 */
window.PMNetz = {
    post: function (adresse, daten, ms, optionen) {
        var steuerung = typeof window.AbortController === 'function' ? new window.AbortController() : null;
        var abbrechen = function () { if (steuerung) { steuerung.abort(); } };
        var uhr = window.setTimeout(abbrechen, ms || 15000);
        var anfrage = { method: 'POST', body: daten, credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
        if (steuerung) { anfrage.signal = steuerung.signal; }
        if (optionen && optionen.keepalive) { anfrage.keepalive = true; }
        var p = fetch(adresse, anfrage).then(function (antwort) {
            return antwort.json().then(function (erg) {
                return { status: antwort.status, erg: erg || {} };
            }, function (fehler) {
                if (steuerung && steuerung.signal.aborted) { throw fehler; }
                return { status: antwort.status, erg: { ok: false, message: 'Unerwartete Antwort des Servers (' + antwort.status + ').' } };
            });
        }).then(function (r) {
            window.clearTimeout(uhr);
            return r;
        }, function (fehler) {
            window.clearTimeout(uhr);
            throw fehler;
        });
        p.abbrechen = abbrechen;
        return p;
    }
};

/*
 * Kundenmodus in einem anderen Tab gestartet (bericht-kunde.js meldet es per
 * BroadcastChannel, ersatzweise über localStorage): dieser Tab zeigt dann
 * nichts mehr von dem, was er geladen hat – etwa Kundendaten eines anderen
 * Berichts –, sondern geht zur Kundenseite. Der Server sperrt jede neue
 * Anfrage ohnehin; hier geht es um das, was schon auf dem Bildschirm steht.
 */
(function () {
    function sperren(nachricht) {
        var id = nachricht && /^\d+$/.test(String(nachricht.bericht)) ? String(nachricht.bericht) : '';
        if (id === '') { return; }
        var ziel = '/berichte/' + id + '/kunde';
        if (window.location.pathname === ziel) { return; }
        var inhalt = document.querySelector('main') || document.body;
        if (inhalt) {
            while (inhalt.firstChild) { inhalt.removeChild(inhalt.firstChild); }
            var hinweis = document.createElement('p');
            hinweis.className = 'notice';
            hinweis.textContent = 'Kundenmodus aktiv – dieses Gerät ist gesperrt.';
            inhalt.appendChild(hinweis);
        }
        window.location.replace(ziel);
    }
    try {
        if (typeof window.BroadcastChannel === 'function') {
            new window.BroadcastChannel('pm-kundenmodus').onmessage = function (e) { sperren(e.data); };
        }
    } catch (e) { /* ohne BroadcastChannel bleibt localStorage */ }
    window.addEventListener('storage', function (e) {
        if (e.key !== 'pm-kundenmodus' || !e.newValue) { return; }
        try { sperren(JSON.parse(e.newValue)); } catch (x) { /* kaputt: nichts tun */ }
    });
}());

document.addEventListener('DOMContentLoaded', function () {
    /*
     * Navigation auf Tablet/Smartphone ein- und ausblenden.
     *
     * Auf und zu schaltet das Kästchen #nav-offen über seine beiden <label>
     * (Knopf in der Kopfleiste, Fläche daneben) – ohne Skript, siehe
     * layout/app.php. Hier nur, was ohne Skript nicht geht: Escape und ein
     * Eintrag schließen das Menü. Den Zustand sagt das Kästchen selbst an.
     */
    var navOffen = document.getElementById('nav-offen');
    var sidebar = document.querySelector('.sidebar');
    if (navOffen && sidebar) {
        var navSchliessen = function (fokusZurueck) {
            if (!navOffen.checked) { return; }
            navOffen.checked = false;
            // Der Fokus im Menü stünde gleich im Unsichtbaren – zurück auf den Schalter.
            if (fokusZurueck && sidebar.contains(document.activeElement)) { navOffen.focus(); }
        };
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') { navSchliessen(true); }
        });
        sidebar.querySelectorAll('a').forEach(function (link) {
            link.addEventListener('click', function () { navSchliessen(false); });
        });
    }

    /*
     * Abmelden räumt die lokalen Entwürfe der Übergabeberichte weg
     * (pm-bericht:<id>:<benutzer>): Tablets werden geteilt, und was hier
     * noch stünde, sähe der Nächste nach seiner Anmeldung nicht – es läge
     * aber im Speicher des Geräts.
     */
    document.querySelectorAll('form[action="/logout"]').forEach(function (formular) {
        formular.addEventListener('submit', function () {
            try {
                for (var i = window.localStorage.length - 1; i >= 0; i--) {
                    var schluessel = window.localStorage.key(i);
                    if (schluessel && schluessel.indexOf('pm-bericht:') === 0) { window.localStorage.removeItem(schluessel); }
                }
            } catch (e) { /* privater Modus: nichts gespeichert */ }
        });
    });

    // Port-Kacheln: Klick markiert die Checkbox – oder das Optionsfeld.
    document.querySelectorAll('.port input[type=checkbox], .port input[type=radio]').forEach(function (box) {
        var tile = box.closest('.port');
        var sync = function () { tile.classList.toggle('selected', box.checked); };
        box.addEventListener('change', function () {
            // Bei Optionsfeldern verlieren die übrigen der Gruppe ihre
            // Markierung, ohne dass dort ein Ereignis ankommt.
            if (box.type === 'radio' && box.name) {
                document.querySelectorAll('.port input[type=radio][name="' + box.name + '"]').forEach(function (other) {
                    var otherTile = other.closest('.port');
                    if (otherTile) { otherTile.classList.toggle('selected', other.checked); }
                });
                return;
            }
            sync();
        });
        sync();
    });

    // "Alle auswählen" in Tabellen und Port-Gittern. Mit data-toggle-name
    // nur die Kästchen dieses Namens (eine Spalte, etwa „sehen[]“).
    document.querySelectorAll('[data-toggle-all]').forEach(function (master) {
        master.addEventListener('change', function () {
            var scope = document.querySelector(master.dataset.toggleAll);
            if (!scope) { return; }
            scope.querySelectorAll('input[type=checkbox]:not([disabled])').forEach(function (box) {
                if (master.dataset.toggleName && box.name !== master.dataset.toggleName) { return; }
                box.checked = master.checked;
                box.dispatchEvent(new Event('change'));
            });
        });
    });

    /*
     * Auswahl per Knopf: `data-auswahl-an="<Selektor>"` hakt die passenden
     * Felder an (etwa „alle neuen“ im Katalog-Import), `data-auswahl-aus`
     * nimmt die Haken weg. `data-auswahl-zahl="<Selektor>"` zeigt, wie viele
     * davon angehakt sind.
     */
    var zaehler = document.querySelectorAll('[data-auswahl-zahl]');
    var zaehlen = function () {
        zaehler.forEach(function (feld) {
            var boxen = document.querySelectorAll(feld.dataset.auswahlZahl);
            var an = 0;
            boxen.forEach(function (box) { if (box.checked) { an++; } });
            feld.textContent = an + ' von ' + boxen.length + ' ausgewählt';
        });
    };
    document.querySelectorAll('[data-auswahl-an], [data-auswahl-aus]').forEach(function (knopf) {
        knopf.addEventListener('click', function () {
            var an = knopf.hasAttribute('data-auswahl-an');
            document.querySelectorAll(an ? knopf.dataset.auswahlAn : knopf.dataset.auswahlAus).forEach(function (box) {
                if (box.disabled || box.checked === an) { return; }
                box.checked = an;
                box.dispatchEvent(new Event('change', { bubbles: true }));
            });
            zaehlen();
        });
    });
    if (zaehler.length) {
        document.addEventListener('change', function (ereignis) {
            if (ereignis.target && ereignis.target.type === 'checkbox') { zaehlen(); }
        });
        zaehlen();
    }

    /*
     * Dateifelder mit Größengrenze: `data-max-bytes` (und `data-max-text`
     * für die Meldung) – beim Grundriss die Grenze, die der Server
     * wirklich annimmt (SiteService::uploadGrenze), beim Prüfnachweis
     * Pruefnachweise::MAX_BYTES (über 16 MB stünde sonst die englische
     * 413-Seite von nginx da); `data-max-rat` ersetzt den Rat für PDF und
     * Pläne (Geräteprüfung: Datenbank des Prüfgeräts). Geprüft wird beim Auswählen, also bevor
     * 100 MB über eine langsame Leitung gehen, um dann abgewiesen zu
     * werden. Die Meldung steht unter dem Feld, und setCustomValidity hält
     * das Formular an.
     *
     * Steht vor `data-confirm` und `data-laeuft` (weiter unten): Ihre
     * submit-Zuhörer hängen am selben Formular und laufen in der
     * Reihenfolge, in der sie dazukamen. Schickt der Browser trotz der
     * Grenze ab (`novalidate`, `formnovalidate`), hält der Zuhörer hier es
     * an, bevor `data-laeuft` Knöpfe sperrt und „läuft“ zeigt – sonst
     * stünde das Formular nach einer abgelehnten Datei gesperrt da.
     */
    var groesse = function (bytes) {
        if (bytes % 1048576 === 0) { return String(bytes / 1048576) + ' MB'; }
        // aufgerundet – sonst stünde bei einem Byte zu viel „100,0 MB“ da
        return (Math.ceil(bytes / 104857.6) / 10).toFixed(1).replace('.', ',') + ' MB';
    };
    document.querySelectorAll('input[type=file][data-max-bytes]').forEach(function (feld) {
        var grenze = Number(feld.dataset.maxBytes);
        var meldung = document.createElement('div');
        meldung.className = 'small datei-meldung';
        meldung.setAttribute('role', 'alert');
        meldung.hidden = true;
        feld.insertAdjacentElement('afterend', meldung);
        var pruefen = function () {
            var satz = '';
            Array.prototype.forEach.call(feld.files || [], function (datei) {
                if (satz === '' && grenze > 0 && datei.size > grenze) {
                    // `data-max-rat`: eigener Rat zum Feld (leer = keiner); sonst der für PDF und Pläne.
                    var rat = typeof feld.dataset.maxRat === 'string' ? feld.dataset.maxRat
                        : 'Ein PDF wird meist deutlich kleiner, wenn eingebettete Bilder mit geringerer Auflösung exportiert werden.';
                    satz = '„' + datei.name + '“ ist ' + groesse(datei.size) + ' groß – hochladen lassen sich höchstens '
                        + (feld.dataset.maxText || groesse(grenze)) + '.' + (rat !== '' ? ' ' + rat : '');
                }
            });
            feld.setCustomValidity(satz);
            meldung.textContent = satz;
            meldung.hidden = satz === '';
            return satz === '';
        };
        feld.addEventListener('change', pruefen);
        pruefen();
        if (feld.form) {
            feld.form.addEventListener('submit', function (ereignis) {
                if (pruefen()) { return; }
                ereignis.preventDefault();
                if (typeof feld.focus === 'function') { feld.focus(); }
            });
        }
    });

    // Sicherheitsabfragen.
    document.querySelectorAll('[data-confirm]').forEach(function (el) {
        el.addEventListener('submit', function (event) {
            // Schon angehalten (eine Datei über der Grenze, oben): nichts zu fragen.
            if (event.defaultPrevented) { return; }
            if (!window.confirm(el.dataset.confirm)) { event.preventDefault(); }
        });
        el.addEventListener('click', function (event) {
            if (el.tagName !== 'BUTTON') { return; }
            /*
             * Ein Knopf *in* einem Formular wurde hier übersprungen –
             * die Rückfrage fiel dann stillschweigend aus. Bei einem
             * Knopf, der löscht, ist das der gefährlichste Fall
             * überhaupt: alles sieht aus wie vorgesehen, nur fragt
             * niemand. Trägt das Formular selbst schon ein
             * `data-confirm`, bleibt es bei dessen Rückfrage – sonst
             * käme sie zweimal.
             */
            if (el.form !== null && el.form.hasAttribute('data-confirm')) { return; }
            if (!window.confirm(el.dataset.confirm)) { event.preventDefault(); }
        });
    });

    // Auth-Modus: Felder passend ein-/ausblenden.
    var authMode = document.querySelector('[data-auth-mode]');
    if (authMode) {
        var apply = function () {
            var mode = authMode.value;
            document.querySelectorAll('[data-when-password]').forEach(function (el) {
                el.style.display = (mode === 'password' || mode === 'both') ? '' : 'none';
            });
            document.querySelectorAll('[data-when-key]').forEach(function (el) {
                el.style.display = (mode === 'key' || mode === 'both') ? '' : 'none';
            });
        };
        authMode.addEventListener('change', apply);
        apply();
    }

    /*
     * Knöpfe, hinter denen etwas dauert.
     *
     * „Auf Updates prüfen" braucht gemessen 683 ms für die Anfrage allein,
     * über eine langsame Leitung ein Vielfaches. Solange passierte
     * sichtbar nichts, und man klickte noch einmal. Und noch einmal.
     *
     * Der erste Anlauf war zu einfach gedacht: Knopf beim Absenden sperren
     * und einen Streifen einblenden. Das kommt nie aufs Bild – gemessen
     * wirft Chromium das alte Dokument beim Absenden eines Formulars
     * sofort weg, samt aller Änderungen daran.
     *
     * Also wird nicht navigiert. Das Formular geht per fetch hinaus, die
     * Seite bleibt stehen und zeigt, dass gearbeitet wird; erst danach
     * wird neu geladen. Ohne JavaScript bleibt es beim gewöhnlichen
     * Formular mit Weiterleitung – langsam, aber nie kaputt.
     *
     * Ausnahme `data-laeuft-seite`: Dort antwortet der Server nicht mit
     * Meldung und Weiterleitung, sondern mit der Seite selbst – ein
     * Kennwort, das genau einmal angezeigt wird (MQTT-Zugänge: Gen1, „von
     * Hand“, „Neues Kennwort“). fetch holte sie, das Neuladen danach
     * verwürfe sie, und das Kennwort wäre weg. Solche Formulare schickt der
     * Browser selbst ab, wie die Links mit `data-laeuft` weiter unten; bis
     * die Antwort da ist, bleibt die alte Seite stehen und zeigt den
     * Hinweis (gemessen in Chromium 141 bei 3 s bis zur Antwort: er kommt
     * aufs Bild). Jeder weitere Klick auf so ein Formular oder einen
     * solchen Link wird solange abgefangen – er bräche das erste
     * Navigieren ab, und gezeigt würde die Antwort des zweiten.
     *
     * `data-laeuft-seite` braucht auch ein Formular, dessen Weiterleitung
     * woandershin führt als auf die Seite, auf der es steht („Zuordnen“ →
     * Übersicht der Instanz). Den Location-Kopf einer abgefangenen
     * Umleitung sieht fetch nicht; das Neuladen bliebe auf der alten
     * Adresse – dort stand wieder das Formular, das zum zweiten Übernehmen
     * einlud.
     *
     * Mit Strg, Umschalt oder Mittelklick (neuer Reiter) bleibt es beim
     * Browser, bei Formularen wie bei Links: Diese Seite bleibt offen.
     * Bricht das Navigieren ab (Stopp-Knopf, Esc), meldet die Navigation
     * API das mit `navigateerror` (Chromium: AbortError) – dann ist die
     * Seite wieder frei, statt jeden weiteren Klick stumm abzufangen. Ohne
     * Navigation API hilft dort nur neu laden.
     */
    var navigiert = false;
    var aufheben = null;

    /** Ab jetzt wird navigiert; `zuruecknehmen` stellt die Seite wieder her, falls es abbricht. */
    function sperren(zuruecknehmen) {
        navigiert = true;
        aufheben = zuruecknehmen;
    }

    window.addEventListener('pageshow', function (e) {
        // Zurück aus dem Verlauf (bfcache): frisch laden statt gesperrt stehen.
        if (e.persisted && navigiert) { window.location.reload(); }
    });
    if (window.navigation && typeof window.navigation.addEventListener === 'function') {
        window.navigation.addEventListener('navigateerror', function () {
            if (!navigiert) { return; }
            var zuruecknehmen = aufheben;
            navigiert = false;
            aufheben = null;
            if (zuruecknehmen) { zuruecknehmen(); }
        });
    }

    function laeuftAnzeigen(knopf, beschriftung, hinweis) {
        var anzeige = document.createElement('div');
        anzeige.className = 'knopf-laeuft';

        var balken = document.createElement('div');
        balken.className = 'progress gross unbestimmt';
        balken.setAttribute('role', 'progressbar');
        balken.setAttribute('aria-label', beschriftung || 'läuft');
        balken.appendChild(document.createElement('span'));

        var text = document.createElement('div');
        text.className = 'small muted';
        text.setAttribute('role', 'status');
        text.textContent = hinweis || 'Das dauert einen Moment. Bitte nicht noch einmal klicken.';

        anzeige.appendChild(balken);
        anzeige.appendChild(text);
        knopf.insertAdjacentElement('afterend', anzeige);
        return { element: anzeige, balken: balken, text: text };
    }

    document.querySelectorAll('form[data-laeuft]').forEach(function (formular) {
        /*
         * Strg- oder Umschalt-Klick auf den Knopf: Der Browser schickt das
         * Formular in einen neuen Reiter ab. Das submit-Ereignis kennt die
         * Tasten nicht, der click unmittelbar davor schon – auch bei Enter
         * im Feld, dann klickt der Browser selbst auf den ersten Knopf.
         */
        var neuerReiter = false;
        formular.addEventListener('click', function (ereignis) {
            var ziel = ereignis.target && ereignis.target.closest
                ? ereignis.target.closest('button, input[type=submit], input[type=image]') : null;
            if (!ziel || ziel.form !== formular) { return; }
            neuerReiter = ereignis.button !== 0 || ereignis.ctrlKey || ereignis.metaKey || ereignis.shiftKey || ereignis.altKey;
            window.setTimeout(function () { neuerReiter = false; }, 0);
        });

        formular.addEventListener('submit', function (ereignis) {
            /*
             * Hat die Rückfrage (`data-confirm`) abgebrochen, wird nichts
             * abgeschickt – dann gehört auch kein Balken hierher.
             * `preventDefault` hält andere Zuhörer nicht auf, also muss
             * hier nachgesehen werden.
             */
            if (ereignis.defaultPrevented) { return; }
            // Neuer Reiter: Hier wird nicht navigiert, also auch nichts gesperrt.
            if (neuerReiter) { return; }
            if (navigiert) { ereignis.preventDefault(); return; }

            /*
             * Der gedrückte Knopf – ein Formular kann mehrere haben
             * („Übernehmen“ und „Nur verknüpfen“). FormData nimmt seinen
             * Namen und Wert nicht mit; ohne sie käme beim Server die
             * falsche Aktion an. Gesperrt werden alle, sonst ginge der
             * andere Knopf während der Wartezeit noch hinaus.
             */
            var knoepfe = formular.querySelectorAll('button:not([type=button])');
            var knopf = ereignis.submitter && ereignis.submitter.form === formular ? ereignis.submitter : knoepfe[0];
            if (!knopf || knopf.disabled) { return; }

            /*
             * Der Hilfetext daneben erklärt, was der Knopf tut. Während
             * er es tut, sagt der Hinweis darunter dasselbe – zweimal
             * derselbe Satz liest sich wie ein Fehler.
             */
            var hilfe = formular.querySelector('.help');
            var beschriftung = knopf.dataset.laeuft || formular.dataset.laeuft || 'läuft …';

            var vorher = knopf.textContent;
            knopf.textContent = beschriftung;
            if (hilfe) { hilfe.hidden = true; }
            var anzeige = laeuftAnzeigen(knopf, beschriftung, formular.dataset.laeuftHinweis);
            var balken = anzeige.balken;
            var text = anzeige.text;
            // Navigieren abgebrochen: Knöpfe, Beschriftung und Hilfe wie vorher.
            var freigeben = function () {
                knoepfe.forEach(function (k) { k.disabled = false; });
                knopf.textContent = vorher;
                if (hilfe) { hilfe.hidden = false; }
                anzeige.element.remove();
            };

            if (formular.hasAttribute('data-laeuft-seite')) {
                // Der Browser schickt ab (kein preventDefault). Gesperrt
                // wird erst danach – ein gesperrter Knopf fehlte sonst in
                // den Formulardaten.
                sperren(freigeben);
                window.setTimeout(function () {
                    // Schon abgebrochen und freigegeben? Dann bleibt es so.
                    if (aufheben === freigeben) { knoepfe.forEach(function (k) { k.disabled = true; }); }
                }, 0);
                return;
            }

            ereignis.preventDefault();

            var daten = new FormData(formular);
            if (knopf.name) { daten.append(knopf.name, knopf.value); }
            knoepfe.forEach(function (k) { k.disabled = true; });

            fetch(formular.action, {
                method: (formular.method || 'post').toUpperCase(),
                /*
                 * Weder Accept: application/json noch X-Requested-With:
                 * Der Server soll antworten wie auf ein gewöhnliches
                 * Formular – Meldung und Weiterleitung. X-Requested-With
                 * galt früher als JSON-Wunsch; Controller::antwort() gab
                 * dann JSON ohne Meldung zurück, und das Neuladen zeigte
                 * nichts – auch keinen Fehler.
                 */
                body: daten,
                /*
                 * Der Umleitung wird hier NICHT gefolgt. Täte sie es,
                 * holte der Browser die Zielseite im Hintergrund – und
                 * die verbraucht die Meldung („Hochgeladen: …"), noch
                 * bevor jemand sie sieht. Das anschließende Neuladen
                 * zeigte dann eine Seite ohne jede Rückmeldung; genau
                 * das stand hier, bis es jemandem auffiel.
                 */
                redirect: 'manual',
            }).then(function (antwort) {
                // Was zurückkommt, zeigt die neu geladene Seite. Hier
                // zählt nur, dass es durch ist. Eine abgefangene
                // Umleitung kommt als undurchsichtige Antwort (Status 0)
                // zurück – das ist der Normalfall und kein Fehler.
                if (!antwort.ok && antwort.status >= 500) {
                    throw new Error('HTTP ' + antwort.status);
                }
                /*
                 * 413 kommt von nginx (oder einem Proxy davor), nicht von der
                 * App – es gibt keine Meldung, die das Neuladen zeigen könnte.
                 */
                if (antwort.status === 413) {
                    throw new Error('Die Anfrage ist für den Webserver zu groß (HTTP 413) – client_max_body_size in nginx'
                        + ' bzw. die Grenze eines Proxys davor ist kleiner als die der Anwendung');
                }
                // 429 ebenso von nginx (z. B. höchstens zwei Grundriss-Uploads je Adresse zugleich).
                if (antwort.status === 429) {
                    throw new Error('Der Webserver bremst gerade (HTTP 429) – von dieser Adresse läuft schon zu viel'
                        + ' zugleich, etwa zwei Uploads. Kurz warten');
                }
                /*
                 * Neu laden stellt die Scrollposition wieder her. Steht
                 * der Knopf weit unten und die Meldung ganz oben, bleibt
                 * sie ungesehen – gemessen auf den Einstellungen: 918 px
                 * tief, die Meldung 833 px über dem sichtbaren Bereich.
                 * Wer das nicht will, setzt `data-laeuft-oben`.
                 */
                if (formular.hasAttribute('data-laeuft-oben') && 'scrollRestoration' in window.history) {
                    window.history.scrollRestoration = 'manual';
                }
                // Das Neuladen ist auch ein Navigieren – „Repository
                // abfragen“ dazwischen bräche es ab.
                sperren(freigeben);
                window.location.reload();
            }).catch(function (fehler) {
                knoepfe.forEach(function (k) { k.disabled = false; });
                knopf.textContent = vorher;
                if (hilfe) { hilfe.hidden = false; }
                balken.remove();
                text.className = 'small';
                text.textContent = 'Das hat nicht geklappt: ' + (fehler && fehler.message ? fehler.message : fehler)
                    + ' – noch einmal versuchen.';
            });
        });
    });

    /*
     * Links, hinter denen etwas dauert: „Repository abfragen“ wartet auf
     * git, über eine langsame Leitung Minuten. Die Anfrage hält dabei die
     * Sitzung nicht mehr – ein zweiter Klick lief also neben dem ersten,
     * stieß an die Sperre der Arbeitskopie, und der Browser zeigte seine
     * Antwort: „wird gerade schon abgeglichen“ statt der Liste. Also zählt
     * der erste Klick; die Seite zeigt bis zur Antwort, dass gefragt wird.
     * Mit Strg, Umschalt oder Mittelklick (neuer Reiter) bleibt es beim
     * Browser.
     */
    document.querySelectorAll('a[data-laeuft]').forEach(function (link) {
        link.addEventListener('click', function (ereignis) {
            if (ereignis.defaultPrevented || ereignis.button !== 0
                || ereignis.ctrlKey || ereignis.metaKey || ereignis.shiftKey || ereignis.altKey) { return; }
            if (navigiert) { ereignis.preventDefault(); return; }
            var vorher = link.textContent;
            link.setAttribute('aria-disabled', 'true');
            link.textContent = link.dataset.laeuft || 'läuft …';
            var anzeige = laeuftAnzeigen(link, link.dataset.laeuft, link.dataset.laeuftHinweis);
            sperren(function () {
                link.removeAttribute('aria-disabled');
                link.textContent = vorher;
                anzeige.element.remove();
            });
        });
    });

    /*
     * Eigenes Gerät oder Fremdgerät.
     *
     * Bei einem Fremdgerät sind Zugangsdaten sinnlos – es wird nie
     * angesprochen. Sie stehen zu lassen wäre eine Einladung, sie
     * auszufüllen, und danach zu suchen, warum nichts passiert. Die
     * Pflicht auf der Adresse fällt mit weg: ohne sie ließe sich das
     * Formular sonst gar nicht abschicken.
     */
    var eigentum = document.querySelector('[data-eigentum]');
    if (eigentum) {
        var nachfuehrenEigentum = function () {
            var fremd = eigentum.value === 'foreign';
            document.querySelectorAll('[data-nur-fremd]').forEach(function (feld) {
                feld.hidden = !fremd;
            });
            document.querySelectorAll('[data-nur-eigen]').forEach(function (feld) {
                feld.hidden = fremd;
            });
            document.querySelectorAll('[data-eigen-pflicht]').forEach(function (feld) {
                feld.required = !fremd;
            });
        };
        eigentum.addEventListener('change', nachfuehrenEigentum);
        nachfuehrenEigentum();
    }

    /*
     * Menüleiste schmal stellen.
     *
     * Die Klasse setzt schon der Kopf der Seite (siehe layout/app.php),
     * damit nichts springt; hier wird nur noch umgeschaltet und gemerkt.
     * Schmal gestellt gibt es keine Überschriften – dann stehen alle
     * Gruppen offen, breit wieder die gemerkten und die der Seite
     * (PMMenue.gruppen() aus dem Skript nach der Leiste).
     */
    var menueSchalter = document.getElementById('menue-schalter');
    if (menueSchalter) {
        var nachfuehrenMenue = function () {
            var schmal = document.documentElement.classList.contains('menue-schmal');
            menueSchalter.setAttribute('aria-pressed', schmal ? 'true' : 'false');
            menueSchalter.setAttribute('aria-label', schmal ? 'Menü ausklappen' : 'Menü schmaler stellen');
        };
        menueSchalter.addEventListener('click', function () {
            var schmal = document.documentElement.classList.toggle('menue-schmal');
            try {
                localStorage.setItem('menue', schmal ? 'schmal' : 'breit');
            } catch (e) { /* privater Modus: gilt dann nur für diese Seite */ }
            nachfuehrenMenue();
            if (window.PMMenue) { window.PMMenue.gruppen(); }
            // Leaflet muss wissen, dass es mehr Platz hat – sonst bleibt
            // der Grundriss in der alten Breite stehen.
            window.dispatchEvent(new Event('resize'));
        });
        nachfuehrenMenue();
    }

    /*
     * Gruppen im Menü merken.
     *
     * Auf- und zuklappen kann der Browser selbst (<details>, partials/nav.php);
     * hier wird nur gemerkt, welche offen sind – nicht, welche zu sind. Kommt
     * später eine Gruppe dazu, ist sie damit zugeklappt und macht die Leiste
     * nicht ungefragt wieder länger. Gemerkt wird nur die Gruppe, die sich
     * ändert, nicht der ganze Stand: „toggle“ kommt auch, wenn das Skript
     * nach der Leiste Gruppen nach dem gemerkten Stand öffnet – das ändert
     * ihn nicht. Die Gruppe der Seite steht vom Server her offen; ihr
     * „toggle“ vom Laden kommt in Safari/WebKit erst nach DOMContentLoaded
     * an (in Chromium davor) – Öffnen der Gruppe der Seite wird deshalb nie
     * gemerkt, nur ihr Zuklappen. Schmal gestellt sind alle offen, weil es
     * keine Überschriften gibt – das ist kein Wunsch und wird nicht gemerkt.
     */
    document.querySelectorAll('details[data-nav-gruppe]').forEach(function (gruppe) {
        gruppe.addEventListener('toggle', function () {
            if (window.PMMenue && window.PMMenue.schmal()) { return; }
            if (gruppe.open && gruppe.querySelector('[data-nav-aktiv]')) { return; }
            try {
                var offen = JSON.parse(localStorage.getItem('menue-gruppen') || 'null');
                if (!Array.isArray(offen)) { offen = []; }
                var stelle = offen.indexOf(gruppe.dataset.navGruppe);
                if (gruppe.open === (stelle !== -1)) { return; }
                if (gruppe.open) {
                    offen.push(gruppe.dataset.navGruppe);
                } else {
                    offen.splice(stelle, 1);
                }
                localStorage.setItem('menue-gruppen', JSON.stringify(offen));
            } catch (e) { /* privater Modus: gilt dann nur für diese Seite */ }
        });
    });

    // Auswahlfelder mit Wirkung – als data-Attribut statt onchange="…": die
    // Content-Security-Policy lässt nur Skripte aus Dateien zu.
    // data-absenden: das Formular beim Ändern gleich absenden (Filter).
    document.querySelectorAll('[data-absenden]').forEach(function (el) {
        el.addEventListener('change', function () { if (el.form) { el.form.submit(); } });
    });
    // data-neu-laden="art": die Seite mit ?art=<Wert> neu laden (plus data-neu-laden-zusatz).
    document.querySelectorAll('[data-neu-laden]').forEach(function (el) {
        el.addEventListener('change', function () {
            var parameter = new URLSearchParams(el.dataset.neuLadenZusatz || '');
            parameter.set(el.dataset.neuLaden, el.value);
            window.location.search = '?' + parameter.toString();
        });
    });
    // data-fest-von-vorlage: „fest“ übernimmt der gewählte Katalog-Typ.
    document.querySelectorAll('[data-fest-von-vorlage]').forEach(function (el) {
        el.addEventListener('change', function () {
            var option = el.selectedOptions[0];
            var fest = el.form ? el.form.querySelector('#fest') : null;
            if (option && fest && option.dataset.fest !== undefined) { fest.checked = option.dataset.fest === '1'; }
        });
    });

    // data-auswaehlen: ein Feld zum Kopieren (Token) beim Antippen ganz markieren.
    document.querySelectorAll('[data-auswaehlen]').forEach(function (feld) {
        ['focus', 'click'].forEach(function (art) {
            feld.addEventListener(art, function () { if (feld.select) { feld.select(); } });
        });
    });

    // data-kopieren="#id": Text des Elements (bei Eingabefeldern ihr Wert) in
    // die Zwischenablage. Ohne sichere Verbindung (http im lokalen Netz) gibt
    // es navigator.clipboard nicht – dann markieren und den alten Weg nehmen.
    document.querySelectorAll('[data-kopieren]').forEach(function (knopf) {
        knopf.addEventListener('click', function () {
            var quelle = document.querySelector(knopf.dataset.kopieren);
            if (!quelle) { return; }
            var feld = quelle.tagName === 'INPUT' || quelle.tagName === 'TEXTAREA';
            var text = feld ? quelle.value : quelle.textContent;
            var gemeldet = function () {
                var vorher = knopf.textContent;
                knopf.textContent = 'kopiert';
                window.setTimeout(function () { knopf.textContent = vorher; }, 1500);
            };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(gemeldet);
                return;
            }
            if (feld) {
                quelle.focus();
                quelle.select();
            } else {
                var bereich = document.createRange();
                bereich.selectNodeContents(quelle);
                var auswahl = window.getSelection();
                auswahl.removeAllRanges();
                auswahl.addRange(bereich);
            }
            try {
                if (document.execCommand('copy')) { gemeldet(); }
            } catch (e) { /* markiert ist es – dann von Hand kopieren */ }
        });
    });

    // Laufende Aufträge alle 4 Sekunden nachladen.
    var live = document.querySelector('[data-job-live]');
    if (live) {
        setInterval(function () {
            fetch(live.dataset.jobLive, { headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data.job && ['success', 'failed', 'partial', 'cancelled'].indexOf(data.job.status) !== -1) {
                        window.location.reload();
                    }
                })
                .catch(function () { /* still */ });
        }, 4000);
    }
});
