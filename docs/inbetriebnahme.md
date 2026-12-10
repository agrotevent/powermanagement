# Inbetriebnahmeprotokolle „Stromerzeuger“

Bevor ein Stromerzeugungsaggregat am Einsatzort Strom liefert, prüft die
Elektrofachkraft es: Aufstellung, Abgas, Kraftstoffanlage, Schutzleiter und
Sternpunkt, Not-Aus, RCD bzw. Isolationsüberwachung, Spannung und Frequenz,
ein Probelauf unter Last. PowerManagement macht daraus ein
**Inbetriebnahmeprotokoll** – ein Protokoll für einen oder mehrere
Generatoren, am Tablet oder Telefon ausgefüllt, von Prüfer und Kunde am
Gerät unterschrieben, als PDF für den Kunden.

Es ist eine zweite Art neben dem [Übergabebericht](berichte.md) und läuft
über dieselben Wege: Autosave, Prüfen, Unterschrift mit Einfrieren, Kette
und Siegel, Kundenmodus, Korrektur, Kundenbereich, Aufbewahrung. Die
Nummern zählen gemeinsam (siehe [Nummern](#nummern)). Was hinter dem
Generator kommt – Verteiler, Stromkreise, Zusatzschutz der Endstromkreise –
gehört in den Übergabebericht.

> Diese Seite beschreibt, was die Software tut, und nennt die Grundlagen,
> auf denen sie aufbaut. Sie ist **keine Rechtsberatung**. Prüfpunkte,
> Grenzwerte und Texte sind Vorgaben – die verantwortliche Elektrofachkraft
> bestätigt sie vor der Einführung und passt Texte in den Einstellungen an.

## Ablauf vor Ort

1. **Anlegen.** *Übergabeberichte → + Inbetriebnahme*, an einer
   Generator-Anlage (*Inbetriebnahme*), an einem Generator im Inventar oder
   im Aufbau (Karte „Übergabeberichte“). Erst **wo**: ein Standort, auf dem
   du „bearbeiten“ hast – oder **ohne Standort** (Lager, Depot, ein Ort, der
   nicht in der App geplant ist). Dann **welche Generatoren**, als Kacheln
   mit Suchfeld (eine Spalte am Telefon):
   - *Am Standort* – die Generator-Anlagen, die du siehst;
   - *Aus dem Inventar* – Generatoren aus dem Inventar (nur mit „Datenquellen
     ansehen“; ein defektes Stück ist wählbar, der Hinweis steht dann am
     Prüfpunkt „Zustand“);
   - *Ohne Bestand* – bis zu fünf Generatoren „von Hand“, etwa ein
     Fremdgerät.

   Steckt ein Inventar-Generator in einer gewählten Anlage, ist er mit ihr
   gewählt – Anlage und Stück ergeben **ein** Aggregat. Aus einem Aufbau sind
   dessen mobile Generatoren vorausgewählt, von der Anlage bzw. dem
   Inventarstück genau dieses. Je Kachel steht „zuletzt in Betrieb genommen:
   IB-… am …“. Ein Protokoll fasst höchstens 20 Generatoren.

   ![Generatoren wählen am Telefon: Standort, Kacheln mit Suche, Inventar, von Hand](bilder/inbetriebnahme-auswahl.png)

2. **Ausfüllen.** Oben die Abschnittsleiste *Kopf & Kunde · Aggregate (n) ·
   Ergebnis · Abschluss* mit dem Stand je Abschnitt (✓, Zahl der offenen
   Punkte, ! bei Mangel) und dem Speicherstand. Je Aggregat eine
   aufklappbare Karte mit Bewertung im Kopf (immer Symbol und Wort):
   Stammdaten, Netz und Schutzmaßnahme, Besichtigung und Erprobung (Kurzliste
   plus „Weitere Prüfpunkte“, *Übrige Kurzliste auf i.O.*), Messung,
   Probelauf und Ablesewerte, Bewertung, Bemerkung.

   ![Formular am Tablet: Abschnittsleiste, ein Aggregat mit Stammdaten „aus Anlage“, Netzform, Prüfpunkten und Messwerten](bilder/inbetriebnahme-formular.png)

3. **Generatoren dazu oder weg.** *+ Generator hinzufügen* speichert und
   führt zur Auswahl; was schon im Protokoll steht, ist dort angehakt und
   gesperrt. *Aggregat entfernen* speichert, fragt nach und nimmt das
   Aggregat samt Eingaben heraus; Mängel, die auf es zeigten, verlieren den
   Bezug. Generatoren kommen und gehen **nur** so – nie über das Autosave.

4. **Prüfen und unterschreiben**, dann **an den Kunden übergeben** – wie
   beim [Übergabebericht](berichte.md#prüfen-unterschrift-und-beweiswert).

Gespeichert wird ohne Knopf wie im Übergabebericht: 1,5 s nach der letzten
Eingabe, spätestens alle 20 s, mit lokalem Entwurf bei schwacher Verbindung;
während eines Updates (503) gleich noch einmal. Ein „Aggregat entfernen“,
das an einem Update oder einer Änderung auf einem anderen Gerät scheitert,
meldet das – es versucht nie von selbst noch einmal.

## Felder

| Abschnitt | Inhalt |
|---|---|
| Kopf | Veranstaltung, Zeitraum, Auftrag-/Projekt-Nr., Prüfdatum, Ort der Prüfung, **Einsatzort**, Prüfer (aus dem Konto), Prüfung nach (Normen), Grund, Kunde (Freitext oder aus einem früheren Protokoll beider Arten), Projektleiter Kunde, Anlagenverantwortlicher, Bereitschaft |
| Stammdaten je Aggregat | Bezeichnung, Kennung, Hersteller, Typ, Seriennummer, Baujahr, Leistung (kVA, kW), Nennspannung, Nennfrequenz, Phasen, Nennstrom, Kraftstoff, eingebauter Tankinhalt, Verbrauch, Steuerung, Schallleistungspegel, Anschlüsse, Aufstellort |
| Netz und Schutzmaßnahme | Netzform am Aggregat (TN-S, TN-C-S, TT, IT mit Isolationsüberwachung, Schutztrennung), Erder, RCD am Aggregat (Bezeichnung, Nennstrom, Typ, IΔn, selektiv), Ansprechwert der Isolationsüberwachung |
| Besichtigung | 10 Punkte der Kurzliste (Zustand, Aufstellung, Abgas, Kraftstoffanlage, Leckageschutz, Schutzleiter/Potentialausgleich, Sternpunkt, Steckvorrichtungen, Wiederholungsprüfung, Feuerlöscher) und 7 weitere |
| Erprobung | 7 Punkte der Kurzliste (Start/Stopp, Not-Aus, Hauptschalter, RCD, Isolationsüberwachung, Drehfeld, Probelauf) und 4 weitere |
| Messung | Leerlauf: U L1-L2, L2-L3, L3-L1 (U L-N aufklappbar), f, Drehfeld; R_iso mit Messspannung (oder „nicht gemessen, weil …“), R_PE, Erdungswiderstand mit Verfahren und Bezug, IΔ, t_A, U_B; Probelauf: Last, Dauer, U und f unter Last |
| Ablesewerte | Betriebsstunden, Kraftstoff bei Übergabe – nicht bewertet |
| Ergebnis | betriebsbereit ja/nein, mängelfrei, instand zu setzen bis, eingewiesen wurde, nächste Prüfung, Mängel (je Zeile mit Aggregat und Frist), Bemerkungen |

Jeder Punkt i.O., n.i.O. oder entf.; ein zweiter Tipp nimmt die Wahl
zurück. „>“ und „<“ am Messfeld heißen über bzw. unter dem Messbereich.
Prüfgeräte gelten für alle Aggregate eines Protokolls.

## Was die App vorbelegt – und was nie

Aus der **Anlage**: Name, Kennung, Hersteller, Modell, Seriennummer (sonst
die des eingesetzten Generator-Stücks), kVA, Nennstrom, Spannung, Phasen,
Kraftstoff, Tankinhalt, Verbrauch, Steuerung, Schallpegel, Anschlüsse
(Kurzform), Aufstellort „Standort · Etage“ und das oberste RCD aus den
Schutzorganen. Aus dem **Inventarstück**: Kennung, Name, Seriennummer und
die Werte seines Katalog-Typs; der Aufstellort nur, wenn das Stück in einer
Anlage steckt, die du siehst. Jedes vorbelegte Feld trägt die Marke **aus
Anlage** bzw. **aus Inventar**, bis du es änderst. Im Kopf: Veranstaltung
und Zeitraum aus dem Aufbau, Ort, Einsatzort (Name und Anschrift des
Standorts), Bereitschaft, Normen aus den Einstellungen, Grund
„Inbetriebnahme am Einsatzort“ mit Aufbau, die zuletzt benutzten
Prüfgeräte.

**Nie vorbelegt:** Mess- und Ablesewerte, Netzform, Prüfpunkte, Ergebnis,
Baujahr, kW. Die Netzform der letzten abgeschlossenen Inbetriebnahme dieses
Generators steht nur als Knopf daneben („wie bei der letzten Inbetriebnahme
(IB-…): TN-S“) – gesetzt wird sie erst auf Tipp.

**Kein Tank.** Ins Protokoll kommen nur Stammdaten des Generators
(Kraftstoffart, eingebauter Tankinhalt). Der Kraftstoffstand bei Übergabe
wird von Hand eingetragen – nie aus einem Tank, einem Tanksensor oder der
InfluxDB, und ein Tank am Kraftstoffschlauch steht nirgends im Protokoll.

Hinweise am Prüfpunkt (nur Anzeige): Anlage oder Stück als defekt markiert
(*Zustand*), Wiederholungsprüfung laut [Geräteprüfung](geraetepruefung.md)
abgelaufen oder bald fällig (*Wiederholungsprüfung*), Stück steckt laut Plan
in einer anderen Anlage (*Aufstellung*), weitere RCDs am Aggregat, IT ohne
Ansprechwert.

## Grenzwerte und Bewertung

Bewertet wird nur auf dem Server; jedes Autosave bringt die Bewertung je
Aggregat mit. Die Werte werden beim Anlegen ins Protokoll kopiert und
gelten dort fest – eine spätere Einstellung ändert ein angelegtes Protokoll
nicht.

| Prüfung | Bewertung | Grundlage |
|---|---|---|
| U L-L gegen die Nennspannung, U L-N gegen U/√3 (einphasig gegen U) | über 5 % Abweichung Hinweis, über 10 % Mangel | DIN EN 50160 |
| f im Leerlauf | über 2 % Hinweis („Statik des Reglers prüfen“), über 10 % Mangel | DIN ISO 8528-5 (mechanisch geregelt bis 8 %) |
| U und f unter Last | außerhalb ±10 % bzw. ±2 % nur Hinweis (lässt „>“/„<“ es offen: Hinweis „bitte selbst prüfen“) | DIN ISO 8528-5 |
| Drehfeld | links: Mangel | DIN VDE 0100-600 |
| R_iso | unter 1,0 MΩ (250/500/1000 V) Mangel; ohne Messspannung „fehlt“ | DIN VDE 0100-600 Tab. 6.1 |
| R_PE | über dem eingestellten Wert (Vorgabe 1 Ω) Hinweis | – |
| Erdungswiderstand | wie im Übergabebericht: Generator im TN-System (Vorgabe 50 Ω), TT (R_A · IΔn ≤ U_L), eigener Grenzwert oder keiner; bei Schutztrennung nie ein Grenzwert | DGUV I 203-032 |
| RCD am Aggregat (TN/TT) | 0,5·IΔn < IΔ ≤ 1,0·IΔn; t_A ≤ 300 ms (selektiv 130–500 ms); U_B ≤ U_L – sonst Mangel | DIN VDE 0100-600 |
| TN/TT ohne RCD am Aggregat | Hinweis: Zusatzschutz (RCD ≤ 30 mA) muss nachgeschaltet sein – im Übergabebericht | DIN VDE 0100-551 |
| IT | Info; ohne Ansprechwert der Isolationsüberwachung Hinweis | DIN VDE 0100-410 |
| Schutztrennung | Info: kein Erder; mehrere Verbraucher nur mit ungeerdetem Schutzpotentialausgleich | DGUV I 203-032 |
| Pflichtwerte (sobald gemessen wird) | f; drehstrom U L1-L2, L2-L3, L3-L1 und Drehfeld; einphasig U L-N; R_iso oder Grund; IΔ/t_A, wenn ein RCD angegeben ist | – |

Stufen wie im Übergabebericht: Mangel vor „Wert fehlt“ vor „selbst
bewerten“ vor Hinweis vor i.O. Ein Wert mit „>“ oder „<“, der die Grenze
nicht klärt, heißt „selbst bewerten“ („< 40 ms“ bei höchstens 300 ms ist
dagegen i.O.). Der Prüfer kann je Aggregat i.O. oder n.i.O. wählen – i.O.
bei Mangel oder „selbst bewerten“ nur mit Begründung. „Abweichend
bewertet“ steht im PDF nur, wenn die Wahl der Bewertung widerspricht (i.O.
bei Mangel oder „selbst bewerten“, n.i.O. bei i.O. oder Hinweis). Die Wahl
bewertet gemessene Werte – ein fehlender Pflichtwert bleibt ein Fehler.
Ein n.i.O. an einem Prüfpunkt zählt beim Abschluss als Mangel.

## Prüfen und Unterschrift

*Prüfen* zeigt Fehler (mit Sprung zum Feld – auch in das richtige Aggregat)
und Warnungen zum Abhaken:

- Fehler: Kunde, Firmendaten, Prüfdatum (fehlt oder unplausibel), Ort,
  Einsatzort, Prüfgrundlage oder Grund fehlen; kein Generator; je Aggregat
  Bezeichnung, Hersteller/Typ oder Netzform fehlen, noch nichts gemessen
  oder ein Pflichtwert fehlt (auch neben einem Mangel), abweichende Bewertung ohne Begründung,
  „selbst bewerten“ ohne Wahl, IT ohne Antwort beim Punkt
  Isolationsüberwachung; Messwerte ohne Prüfgerät; Ergebnis fehlt; „ja“
  trotz Mangel, n.i.O. oder unbeantworteter Kurzliste; „nein“ ohne Frist und
  ohne Mängel; „mängelfrei: ja“ trotz Mängeln; Konto ohne
  Prüfer-Qualifikation; Korrektur ohne Grund.
- Warnungen: Kalibrierung abgelaufen, Prüfdatum in der Zukunft oder mehr
  als 30 Tage zurück, Seriennummer fehlt, als defekt markiert,
  Erdungswiderstand fehlt (TN/TT), Aggregate mit Hinweis, Probelauf i.O.
  ohne Dauer oder Last, bei „nein“ unbeantwortete Kurzliste.

Unterschrift, Einfrieren, Kette, Siegel und Beweiswert sind dieselben wie
beim [Übergabebericht](berichte.md#prüfen-unterschrift-und-beweiswert). Mit
der Prüfer-Unterschrift werden die Texte der Prüfpunkte, Normen, Gründe und
Netzformen, Firmendaten, Prüfgeräte, die Kunden-, Einweisungs- und
Datenschutztexte der Inbetriebnahme und die Bewertung im Inhalt
festgehalten; dazu `inhalt.art = "inbetriebnahme"`.

![PDF, Blatt 1: Kopf, Übersicht der Aggregate, Ergebnis und Unterschriften](bilder/inbetriebnahme-pdf-1.png)

Das **PDF** hat ein Blatt 1 mit Kopf, Übersicht der Aggregate (Symbol und
Wort), Messgeräten, Mängeln, Ergebnis und Unterschriften, dann je Aggregat
eine Seite „Aggregat n von N“ mit Stammdaten, Netz, Prüfpunkten,
Messwerten mit Grenzwert und Bewertung (ein Wert ohne Grenzwert – etwa IΔ
ohne IΔn am Aggregat – „nicht bewertet“, die Erdung im IT-System
„entfällt“), Probelauf und Bemerkung, am Ende die
Grenzwerte mit Quellen und den Prüfnachweis (Prüfsummen). Es kommt nur aus
dem eingefrorenen Inhalt (`InbetriebnahmePdf`, Erzeuger `pm-ib-pdf-1`):
zweimal erzeugt, dieselben Bytes.

## Nummern

Inbetriebnahmeprotokolle und Übergabeberichte zählen **gemeinsam** je Jahr
des Prüfdatums (`bericht_nummern`); nur das Kürzel unterscheidet sie:
`UB-2026-0001`, `UB-2026-0002`, `IB-2026-0003`, `UB-2026-0004` … In der
Folge der UB-Nummern fehlen also die IB-Nummern – das sind keine Lücken,
sondern Protokolle der anderen Art. Das Kürzel stellst du unter *System →
Einstellungen → Firma & Übergabeberichte* ein (Block
„Inbetriebnahmeprotokolle“, Vorgabe `IB`); es muss sich von dem der
Übergabeberichte unterscheiden.

## Kundenmodus und Kundenbereich

*An Kunden übergeben* sperrt das Gerät wie beim Übergabebericht. Der Kunde
liest das Protokoll (Leseansicht mit den Aggregaten) und bestätigt mit
Häkchen: **Protokoll erhalten** (Pflicht), Einweisung erhalten (Text aus den
Einstellungen, mit der Bereitschaft), Stromerzeuger übernommen – eine
Übergabe-/Dokumentbestätigung, nicht die des prüftechnischen Inhalts. Danach
entsteht das PDF.

Im [Kundenbereich](kundenbereich.md#protokolle-zuordnen) erscheint ein
Inbetriebnahmeprotokoll wie ein Übergabebericht: nur, wenn es dem Kunden
ausdrücklich zugeordnet und abgeschlossen ist, mit Leseansicht, gespeichertem
PDF und Prüfsumme; jeder Abruf wird festgehalten. Es enthält nur
Generatordaten.

## Korrektur, Integrität, Datenschutz, Aufbewahrung

Wie beim Übergabebericht. Eine Korrektur behält die Art und die Generatoren
(Zuordnung in `bericht_aggregate`). `bin/power berichte:pruefen`, `berichte:pdf`
und `berichte:aufbewahrung` gelten für beide Arten:

```bash
sudo -u www-data php /opt/powermanagement/bin/power berichte:pruefen IB-2026-0003 --pdf
sudo -u www-data php /opt/powermanagement/bin/power berichte:pdf IB-2026-0003 /tmp/IB-2026-0003.pdf
```

Maßgeblich für ein eingefrorenes Protokoll ist die Art im Inhalt; steht in
der Spalte `berichte.art` etwas anderes, meldet die Integritätsprüfung einen
Befund („Art des Protokolls passt nicht zum Inhalt“) – das PDF erzeugt sie
trotzdem nach der Art im Inhalt. Die tägliche Wartung meldet
Inbetriebnahmeprotokolle über der Aufbewahrungsfrist und liegende Entwürfe
getrennt von den Übergabeberichten.

Sehen dürfen ein Protokoll dieselben wie einen Übergabebericht: am Standort
mit Freigabe (abgeschlossen auch nur mit „ansehen“), ohne Standort nur, wer
es angelegt hat oder alle Standorte sieht. Datenschutzhinweis für die
Unterschrift des Kunden: eigener Text in den Einstellungen.

## Generatoren im Inventar

Im Inventar gibt es die Art **Generator** (*Inventar → + Generator*): Kennung
(z. B. `G-60-03`), Name, Generator-Typ aus dem Katalog, Seriennummer, defekt,
Notizen und Shellys an den Stellen „Ausgang (Erzeugung)“ bzw. den Abgängen
des Typs. Ein Generator aus dem Inventar wird nur in eine Generator-Anlage
eingesetzt – Kennung, Seriennummer und Typ gehen dann wie bei einem Verteiler
an die Anlage, ein Shelly misst über den Einsatz mit der Rolle „Erzeugung“.
Über den [Verteiler-Abgleich](bedienung.md#verteiler-abgleich) gehen
Inventar-Generatoren (noch) nicht.

## Rechte

| Recht | erlaubt |
|---|---|
| „Übergabeberichte und Inbetriebnahmeprotokolle ansehen“ (`berichte.view`) | Liste, Protokoll, PDF |
| „… anlegen, ausfüllen …“ (`berichte.manage`) | anlegen, ausfüllen, Generatoren hinzufügen und entfernen, Kundenmodus – am Standort nur mit „bearbeiten“ |
| „… als Prüfer unterschreiben …“ (`berichte.pruefen`) | unterschreiben, zurückziehen, ohne Kunde abschließen, Korrektur, verwerfen |
| „Datenquellen ansehen“ (`datenquellen.view`) | Generatoren aus dem Inventar wählen |
| „Inventar pflegen“ (`inventar.manage`) | Generatoren im Inventar anlegen und pflegen (einsetzen und abbauen an der Anlage mit „Anlagen ändern“ und *bearbeiten*) |

Siehe auch [rechte.md](rechte.md#übergabeberichte).

## Demo

`php bin/power demo:seed` legt nach den drei Übergabeberichten zwei
Inbetriebnahmeprotokolle an (Prüfer `technik`, erfundene Namen und
Unterschriften):

- **IB-…-0003, abgeschlossen** – Aggregat 1 (G-100-07) zum Aufbau
  „Sommerfestival 2026“, TN-S, Erder 12,4 Ω, alle Pflichtwerte und ein
  Probelauf unter Last, Unterschriften von Prüfer und Kunde, gespeichertes
  PDF; dem Demo-Kunden „Muster Events GmbH & Co. KG“ zugeordnet;
- **Entwurf** – der Generator SG 60 aus dem Inventar (`G-60-03`, im Lager)
  auf der Nordwiese, Stammdaten vorbelegt, erst wenige Punkte und Werte.

Dazu im Katalog der Generator-Typ „SG 60 – Stromerzeuger 60 kVA“. Kein
Inbetriebnahmeprotokoll wartet auf den Kunden – den Kundenmodus zum
Ausprobieren hat der Übergabebericht UB-…-0002.

## Prüfen

| Skript | prüft |
|---|---|
| `tests/inbetriebnahme.php` | Migration, Generatoren im Inventar, Auswahl (jede ID), Vorbelegung, Speichern, Grenzwerte, Abschluss-Prüfung, Einfrieren, Kundenmodus, Korrektur, Integrität, Sichtbarkeit, Aufbewahrung, Kommandozeile, Lösch-Haken |
| `tests/inbetriebnahme-pdf.php` | PDF (mit poppler-utils): Layout, Texte, gleiche Bytes, 20 Aggregate |
| `tests/web.php` | Auswahl, Formular, Autosave, Hinzufügen/Entfernen mit CSRF, Liste, Knöpfe, Unterschrift, Kundenmodus, Einstellungen |
| `tests/kundenbereich.php` | Inbetriebnahmeprotokolle im Kundenbereich nur über die Zuordnung, gleiche 404, kein Tank |
| `tests/sicherheit.php`, `tests/update.php` | Ansichten ohne Inline-Skript, kein `fetch(`, Abmelden im Capture, Kürzel IB ≠ UB, Schreibsperre |
| `tests/bericht-pdf.php`, `tests/berichte.php` | Festwerte: PDF, Kette und Siegel der Übergabeberichte unverändert |
