/*
 * Die Gruppen der Seitenleiste (<details>, partials/nav.php) in einem echten
 * Browser: Chromium über Playwright. Ergebnis als JSON auf der
 * Standardausgabe; ohne Playwright oder ohne dessen Chromium
 * {"uebersprungen": "…"}.
 *
 * 1. app.js kommt nicht an (wie hinter einem Proxy, der die Datei abbricht):
 *    Ein Klick auf „System“ öffnet die Gruppe, ein Eintrag darin ist zu sehen
 *    und führt auf seine Seite; schmal gestellt sind alle Einträge zu sehen
 *    (das Skript nach der Leiste).
 * 2. Mit app.js: Auf- und Zuklappen wird gemerkt (nach dem Neuladen derselbe
 *    Stand), die Gruppe der Seite steht offen, ohne gemerkt zu werden;
 *    schmal gestellt sind alle Einträge zu sehen, ohne dass das gemerkt wird;
 *    wieder breit gilt der gemerkte Stand. Unter 1000 px gilt der breite
 *    Zustand auch bei „schmal“, über die Grenze hinweg wechselt er.
 * 3. Am Telefon (390 × 844) ohne app.js: Das Menü (Kästchen #nav-offen mit
 *    seinen <label>) öffnet sich über den Knopf, „System“ klappt auf,
 *    „Einstellungen“ führt auf seine Seite; die Fläche daneben schließt;
 *    per Tastatur: Tab auf das Kästchen (Ring am Knopf), Leertaste öffnet,
 *    zu ist die Leiste nicht mehr in der Tabulatorfolge.
 * 4. Am Telefon mit app.js: Escape schließt (der Fokus geht zurück auf das
 *    Kästchen), ein Eintrag schließt.
 *
 * Aufruf: PM_KENNWORT=… node tests/hilfen/nav-gruppen.cjs <basis> <benutzer>
 */
const { execFileSync } = require('child_process');
const path = require('path');

const [basis, benutzer] = process.argv.slice(2);
const kennwort = process.env.PM_KENNWORT || '';

function playwright() {
    try { return require('playwright'); } catch (e) { /* weiter unten */ }
    const wurzeln = [process.env.NPM_ROOT || ''];
    try { wurzeln.push(execFileSync('npm', ['root', '-g'], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim()); } catch (e) { /* kein npm */ }
    for (const wurzel of wurzeln.filter(Boolean)) {
        try { return require(path.join(wurzel, 'playwright')); } catch (e) { /* nächste */ }
    }
    return null;
}

const ergebnis = { fehler: [] };
const ausgeben = (daten) => { process.stdout.write(JSON.stringify(daten) + '\n'); };
// Hängt etwas, bricht die Frist ab – das Prüfskript wartet sonst ewig.
const frist = setTimeout(() => { ausgeben({ fehler: ['Frist von 120 s abgelaufen'], ...ergebnis }); process.exit(0); }, 120000);

/** Offen/zu je Gruppe, nach dem Namen der Gruppe. */
const zustand = (seite) => seite.evaluate(() => Object.fromEntries([...document.querySelectorAll('details[data-nav-gruppe]')]
    .map((d) => [d.querySelector('.nav-text').textContent.trim(), d.open])));

/** Einträge der Leiste, die nicht zu sehen sind (zugeklappt oder ohne Fläche). */
const verborgen = (seite) => seite.evaluate(() => [...document.querySelectorAll('.sidebar a.nav-item')]
    .filter((a) => { const r = a.getBoundingClientRect(); return !a.checkVisibility() || r.width === 0 || r.height === 0; })
    .map((a) => a.getAttribute('href')));

const gemerkt = (seite) => seite.evaluate(() => { try { return JSON.parse(localStorage.getItem('menue-gruppen') || 'null'); } catch (e) { return 'kein localStorage'; } });

const titel = (seite, name) => seite.locator('summary.nav-group-title', { hasText: new RegExp('^\\s*' + name + '\\s*$') });

// „toggle“ kommt erst nach dem Umschalten – dem Browser einen Augenblick lassen.
const kurz = (seite) => seite.waitForTimeout(200);

// Nach dem Ändern der Fenstergröße meldet matchMedia den Wechsel erst mit dem nächsten Bild:
// warten, bis alle Gruppen offen sind (bzw. nicht mehr alle) – höchstens 5 s, dann zählt der Stand.
const alleOffen = (seite, soll) => seite.waitForFunction((s) => [...document.querySelectorAll('details[data-nav-gruppe]')]
    .every((d) => d.open) === s, soll, { timeout: 5000 }).catch(() => {});

/** Das Menü am Telefon: Haken im Kästchen und ob die Leiste im Bild ist. */
const menue = (seite) => seite.evaluate(() => {
    const leiste = document.querySelector('.sidebar');
    const r = leiste.getBoundingClientRect();
    return { haken: document.getElementById('nav-offen').checked, sichtbar: getComputedStyle(leiste).visibility === 'visible' && r.left >= -1 && r.right > 1 };
});

/**
 * Warten, bis das Menü hineingeschoben bzw. hinausgeschoben und unsichtbar ist
 * (Übergang 0,2 s, danach visibility) – höchstens 5 s, dann zählt der Stand.
 */
const menueWarten = (seite, offen) => seite.waitForFunction((soll) => {
    const leiste = document.querySelector('.sidebar');
    const sicht = getComputedStyle(leiste).visibility;
    return soll ? sicht === 'visible' && leiste.getBoundingClientRect().left >= -1 : sicht === 'hidden';
}, offen, { timeout: 5000 }).catch(() => {});

const HANDY = { width: 390, height: 844 };

async function anmelden(browser, ohneApp, viewport = { width: 1280, height: 900 }) {
    const kontext = await browser.newContext({ viewport, locale: 'de-DE' });
    const seite = await kontext.newPage();
    seite.setDefaultTimeout(15000);
    seite.on('pageerror', (e) => ergebnis.fehler.push((ohneApp ? 'ohne app.js ' : '') + seite.url() + ': ' + e.message));
    if (ohneApp) {
        await seite.route('**/assets/js/app.js*', (r) => r.abort());
    }
    await seite.goto(basis + '/login');
    await seite.fill('#username', benutzer);
    await seite.fill('#password', kennwort);
    await Promise.all([seite.waitForNavigation(), seite.click('button[type=submit]')]);
    return { kontext, seite };
}

(async () => {
    const pw = playwright();
    if (pw === null) {
        ausgeben({ uebersprungen: 'Playwright fehlt' });
        process.exit(0);
    }
    let browser;
    try {
        browser = await pw.chromium.launch(process.env.CHROMIUM ? { executablePath: process.env.CHROMIUM } : {});
    } catch (e) {
        ausgeben({ uebersprungen: 'Chromium für Playwright fehlt (' + String(e.message).split('\n')[0].slice(0, 160) + ')' });
        process.exit(0);
    }
    try {
        // ------------------------------------------------ 1. ohne app.js
        {
            const { kontext, seite } = await anmelden(browser, true);
            await seite.goto(basis + '/dashboard');
            const o = ergebnis.ohneApp = {};
            o.appGeladen = await seite.evaluate(() => typeof window.PMNetz !== 'undefined');
            o.vorher = await zustand(seite);
            o.eintragVorher = await seite.locator('.sidebar a.nav-item[href="/system/einstellungen"]').isVisible();
            await titel(seite, 'System').click();
            o.nachher = await zustand(seite);
            const eintrag = seite.locator('.sidebar a.nav-item[href="/system/einstellungen"]');
            o.eintragNachher = await eintrag.isVisible();
            await Promise.all([seite.waitForNavigation(), eintrag.click()]);
            o.ziel = new URL(seite.url()).pathname;
            o.zielZustand = await zustand(seite);
            // Schmal gestellt (vom Kopf der Seite aus localStorage): das Skript nach der Leiste öffnet alle.
            await seite.evaluate(() => localStorage.setItem('menue', 'schmal'));
            await seite.goto(basis + '/dashboard');
            o.schmal = await seite.evaluate(() => document.documentElement.classList.contains('menue-schmal'));
            o.schmalZustand = await zustand(seite);
            o.schmalVerborgen = await verborgen(seite);
            o.schmalGemerkt = await gemerkt(seite);
            await kontext.close();
        }

        // ------------------------------------------------ 2. mit app.js
        {
            const { kontext, seite } = await anmelden(browser, false);
            const m = ergebnis.mitApp = {};
            await seite.goto(basis + '/dashboard');
            m.appGeladen = await seite.evaluate(() => typeof window.PMNetz !== 'undefined');
            m.start = await zustand(seite);
            m.startVerborgen = await verborgen(seite);   // Gegenprobe: zugeklappt zählt als verborgen
            await titel(seite, 'System').click();
            await titel(seite, 'Kunden').click();
            await kurz(seite);
            await titel(seite, 'Kunden').click();
            await kurz(seite);
            m.gemerkt = await gemerkt(seite);
            m.systemSchluessel = await seite.locator('details[data-nav-gruppe]', { has: titel(seite, 'System') }).getAttribute('data-nav-gruppe');
            await seite.reload();
            m.neuGeladen = await zustand(seite);
            // Andere Seite: deren Gruppe offen, „Übersicht“ (dort nur als Gruppe der Seite offen) wieder zu.
            await seite.goto(basis + '/anlagen?art=tank');
            m.anlagen = await zustand(seite);
            // Safari/WebKit schickt das „toggle“ der vom Server offenen Gruppe der Seite erst nach
            // DOMContentLoaded – hier nachgestellt: es darf nichts merken.
            m.vorSpaetemToggle = await gemerkt(seite);
            await seite.evaluate(() => {
                const aktiv = document.querySelector('details[data-nav-gruppe] [data-nav-aktiv]');
                if (aktiv) { aktiv.closest('details').dispatchEvent(new Event('toggle')); }
            });
            await kurz(seite);
            m.nachSpaetemToggle = await gemerkt(seite);
            await titel(seite, 'System').click();
            await kurz(seite);
            await seite.reload();
            m.zugeklappt = await zustand(seite);
            await titel(seite, 'System').click();
            await kurz(seite);
            m.vorSchmal = await zustand(seite);
            m.gemerktVorSchmal = await gemerkt(seite);
            // Schmal stellen: alle offen, alle Einträge zu sehen, nichts gemerkt.
            await seite.click('#menue-schalter');
            await kurz(seite);
            m.schmal = await zustand(seite);
            m.schmalVerborgen = await verborgen(seite);
            m.schmalGemerkt = await gemerkt(seite);
            await seite.reload();
            m.schmalNeu = await zustand(seite);
            m.schmalNeuVerborgen = await verborgen(seite);
            // Wieder breit: der gemerkte Stand, die Gruppe der Seite offen.
            await seite.click('#menue-schalter');
            await kurz(seite);
            m.breit = await zustand(seite);
            m.breitGemerkt = await gemerkt(seite);
            await seite.reload();
            m.breitNeu = await zustand(seite);
            // Unter 1000 px gilt der breite Zustand, auch wenn „schmal“ gemerkt ist; über die Grenze hinweg wechselt er.
            await seite.evaluate(() => localStorage.setItem('menue', 'schmal'));
            await seite.setViewportSize({ width: 900, height: 900 });
            await seite.reload();
            m.eng = await zustand(seite);
            await seite.setViewportSize({ width: 1280, height: 900 });
            await alleOffen(seite, true);
            m.engZuWeit = await zustand(seite);
            m.engZuWeitVerborgen = await verborgen(seite);
            await seite.setViewportSize({ width: 900, height: 900 });
            await alleOffen(seite, false);
            await kurz(seite);
            m.weitZuEng = await zustand(seite);
            m.engGemerkt = await gemerkt(seite);
            await kontext.close();
        }

        // ------------------------------------------------ 3. am Telefon ohne app.js
        {
            const { kontext, seite } = await anmelden(browser, true, HANDY);
            const h = ergebnis.handyOhneApp = {};
            await seite.goto(basis + '/dashboard');
            h.appGeladen = await seite.evaluate(() => typeof window.PMNetz !== 'undefined');
            h.vorher = await menue(seite);
            await seite.click('#nav-toggle');
            await menueWarten(seite, true);
            h.auf = await menue(seite);
            h.vorgelesen = await seite.getByRole('checkbox', { name: 'Navigation anzeigen' }).isChecked();
            await titel(seite, 'System').click();
            h.systemAuf = (await zustand(seite)).System;
            const eintrag = seite.locator('.sidebar a.nav-item[href="/system/einstellungen"]');
            h.eintragSichtbar = await eintrag.isVisible();
            await Promise.all([seite.waitForNavigation(), eintrag.click()]);
            h.ziel = new URL(seite.url()).pathname;
            h.danach = await menue(seite);
            // Die Fläche neben dem offenen Menü schließt es.
            await seite.click('#nav-toggle');
            await menueWarten(seite, true);
            await seite.mouse.click(HANDY.width - 30, HANDY.height / 2);
            await menueWarten(seite, false);
            h.nachFlaeche = await menue(seite);
            // Tastatur: das erste Ziel ist das Kästchen, der Ring steht am Knopf; zu ist die Leiste nicht in der Tabulatorfolge.
            await seite.goto(basis + '/dashboard');
            await seite.keyboard.press('Tab');
            h.fokus = await seite.evaluate(() => document.activeElement.id);
            h.ring = await seite.evaluate(() => getComputedStyle(document.getElementById('nav-toggle')).outlineStyle !== 'none');
            await seite.keyboard.press('Space');
            await menueWarten(seite, true);
            h.nachLeertaste = await menue(seite);
            await seite.keyboard.press('Tab');
            h.fokusImMenue = await seite.evaluate(() => document.querySelector('.sidebar').contains(document.activeElement));
            await seite.keyboard.press('Shift+Tab');
            await seite.keyboard.press('Space');
            await menueWarten(seite, false);
            h.nachZweiterLeertaste = await menue(seite);
            await seite.keyboard.press('Tab');
            h.fokusZuImMenue = await seite.evaluate(() => document.querySelector('.sidebar').contains(document.activeElement));
            await kontext.close();
        }

        // ------------------------------------------------ 4. am Telefon mit app.js
        {
            const { kontext, seite } = await anmelden(browser, false, HANDY);
            const h = ergebnis.handyMitApp = {};
            await seite.goto(basis + '/dashboard');
            h.appGeladen = await seite.evaluate(() => typeof window.PMNetz !== 'undefined');
            await seite.click('#nav-toggle');
            await menueWarten(seite, true);
            h.auf = await menue(seite);
            await seite.keyboard.press('Escape');
            await menueWarten(seite, false);
            h.nachEscape = await menue(seite);
            // Per Tastatur geöffnet, im Menü Escape: zu, der Fokus zurück auf dem Kästchen.
            await seite.goto(basis + '/dashboard');
            await seite.keyboard.press('Tab');
            await seite.keyboard.press('Space');
            await menueWarten(seite, true);
            await seite.keyboard.press('Tab');
            await seite.keyboard.press('Escape');
            await menueWarten(seite, false);
            h.tastaturEscape = await menue(seite);
            h.fokusNachEscape = await seite.evaluate(() => document.activeElement.id);
            // Ein Eintrag schließt (die Seite bleibt hier stehen, damit sich das prüfen lässt).
            await seite.click('#nav-toggle');
            await menueWarten(seite, true);
            const link = seite.locator('.sidebar a.nav-item[href="/karte"]');
            await link.evaluate((a) => a.addEventListener('click', (e) => e.preventDefault()));
            await link.click();
            await menueWarten(seite, false);
            h.nachLink = await menue(seite);
            await kontext.close();
        }
    } catch (e) {
        ergebnis.fehler.push(String(e.message).split('\n')[0].slice(0, 300));
    } finally {
        await browser.close();
    }
    clearTimeout(frist);
    ausgeben(ergebnis);
})();
