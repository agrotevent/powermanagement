# Rentalmanagement: Kundendaten für Übergabeberichte, nur lesend

Ein Übergabebericht braucht Kunde, Anschrift, Ansprechpartner, Auftrags- und
Projektnummer, Veranstaltung und Zeitraum. Das steht meist schon in
**Rentalmanagement**. PowerManagement kann es von dort holen, statt es
abzutippen. In der [Kundenverwaltung](kundenbereich.md) lässt sich ein Kunde
außerdem mit seiner **Firma in Rentalmanagement verknüpfen** – dann schlägt
PowerManagement Übergabeberichte zu ihren Projekten für diesen Kunden vor.
Rentalmanagement ist für all das **nicht nötig**: Ohne werden die
Kundendaten als Freitext eingetragen.

```
 Übergabebericht ── Suche (Nummer/Text) ──► PowerManagement: Merkliste ◄── GET /projects, /firms, /quotes ── Rentalmanagement
                 ◄── Treffer ─────────────   (Nummern, Namen, Tage)        (seitenweise, danach nur Geändertes)
                 ── Projekt antippen ─────►  PowerManagement ── GET /projects/<id>, /firms/<id>?expand=contacts ─►
                 ◄── Kunde, Zeitraum ──────                  ◄── ein Projekt, sein Kunde mit Ansprechpartnern ──
```

PowerManagement **liest nur** – über die offene Schnittstelle
`/api/open/v1` mit einem technischen Schlüssel. Es schreibt nichts nach
Rentalmanagement und meldet sich dort auch nicht für Webhooks an. Die
übernommenen Werte werden in den Bericht **kopiert** und bleiben dort
änderbar. Der Kundenbereich selbst fragt Rentalmanagement **nie** – jede
Anfrage löst eine Person aus dem Personal aus (oder die nächtliche Wartung).

Eventworx gibt es nicht mehr (seit November 2026 führt Rentalmanagement).
Was früher aus Eventworx kam, bleibt lesbar, siehe
[Früher: Eventworx](#früher-eventworx).

## Voraussetzungen

- **Rentalmanagement mit offener Schnittstelle** (ab 0.4.143). Sie ist
  ab Werk ausgeschaltet und wird unter *Verwaltung → Schnittstelle*
  eingeschaltet.
- **Ein technischer Schlüssel** „PowerManagement“ (nicht der einer Person:
  der sähe nur, was die Person sieht, und endete mit ihr) mit den Scopes
  `projects:read`, `firms:read` und `quotes:read`, für Ansprechpartner dazu
  `firms:contacts`. **Keine** Feldrechte „Preise“ und „Einkauf“;
  „Personal“ nur, wenn die Namen der Ansprechpartner mitkommen sollen.
  Rentalmanagement zeigt den Schlüssel nur einmal – gleich kopieren.
- **Netz.** Der Server von PowerManagement muss die Adresse von
  Rentalmanagement über HTTPS erreichen. Steht dort ein Reverse-Proxy mit
  Anmeldung (Authentik o. Ä.) davor, muss er `/api/open/v1/` **ohne
  Anmeldung** durchlassen – die Schnittstelle meldet sich mit dem Schlüssel
  an, eine Anmeldeseite davor sieht PowerManagement als Umleitung.

## Einrichten

*System → Einstellungen → Rentalmanagement* (Recht „Einstellungen ändern“):

1. **Adresse** eintragen, etwa `https://rental.example.com` – mit oder ohne
   `/api/open/v1`, auch mit einem Pfad davor (`https://example.com/rm`).
   Erlaubt ist nur https, ohne Benutzer und Kennwort, ohne „?“ und „#“.
2. **Schlüssel** einfügen (`rm_<8 Zeichen>_<Geheimnis>`) und **Speichern**.
3. **Prüfen.** PowerManagement fragt `GET /me` und sagt, welche Scopes
   wirken, was für den Übergabebericht fehlt und was im Schlüssel steht,
   aber ohne das Recht dazu nicht wirkt. Erfolg sieht so aus: „Verbunden mit
   Rentalmanagement 0.4.143 – Projekte, Firmen und Aufträge lesbar, mit
   Ansprechpartnern.“ Ein Partner-Schlüssel wird abgelehnt; der Schlüssel
   einer Person, Feldrechte „Preise“/„Einkauf“ oder ein fehlendes
   `firms:contacts` ergeben eine Warnung.
4. **Abgleichen.** Liest Firmen, Projekte und Aufträge in die
   [Merkliste](#die-merkliste) – beim ersten Mal alles, das kann bei vielen
   Projekten eine Weile dauern.

Dasselbe auf dem Server:

```bash
sudo -u www-data php bin/power rental:pruefen           # Exitcode 1, wenn es nicht klappt
sudo -u www-data php bin/power rental:abgleichen [--voll]
```

![Karte „Rentalmanagement“ in den Einstellungen (Demo-Modus)](bilder/einstellungen-rental.png)

Für den Schlüssel gilt:

- Er wird **verschlüsselt** abgelegt (mit `app.key`) und nie wieder
  angezeigt – nur sein Präfix („hinterlegt (rm_a1b2c3d4_…)“).
- Er gilt **nur für die Adresse, für die er eingetragen wurde**
  (`Settings::BINDUNG`). Wer die Adresse ändert, ohne einen neuen Schlüssel
  einzugeben, verliert den alten: „Für die neue Adresse bitte den Schlüssel
  neu eintragen – der bisherige ist entfernt.“ Wird die Adresse an der
  Oberfläche vorbei geändert, gibt PowerManagement ihn nicht heraus. So
  kann niemand den Schlüssel durch Ändern der Adresse an einen fremden
  Server schicken.
- `-` im Schlüsselfeld entfernt ihn. Eine leere Adresse entfernt die ganze
  Anbindung.
- Im Audit-Log steht nur die Adresse und ob der Schlüssel gesetzt, entfernt
  oder unverändert ist – nie der Schlüssel, auch nicht sein Präfix.

Ein Testserver über `http://127.0.0.1` geht nur mit `'rental' =>
['lokal_http' => true]` in `config/config.php` – das ist für Prüfskripte
gedacht, nicht für den Betrieb.

## Die Merkliste

Rentalmanagement kennt **keine Suche** über die Schnittstelle. Deshalb liest
PowerManagement Firmen, Projekte und Aufträge seitenweise in eine Merkliste
und sucht dort:

- **Was drinsteht:** je Firma Nummer (`KO-…`, auch frühere zusammengeführter
  Kontakte), Name, Kunde ja/nein, archiviert; je Projekt Nummer (`P-…`),
  Titel, Kunde, Stand, Tage, Bestellnummer; je Auftrag Nummer (`AU-…`),
  Projekt, Status, Mietzeit, Referenz. **Keine Anschriften, keine
  Kontaktwege, keine Ansprechpartner, keine Beträge.**
- **Wann abgeglichen wird:** beim ersten Mal alles (`archived=all`, Seiten
  zu 200), danach nur, was sich seit dem letzten Abgleich geändert hat
  (`changed_since`, fünf Minuten Sicherheitsabstand). Spätestens nach sieben
  Tagen – oder mit „voll“ – wieder alles; dann fällt auch weg, was es in
  Rentalmanagement nicht mehr gibt. Vor einer Suche wird abgeglichen, wenn
  der letzte Abgleich älter als zehn Minuten ist (höchstens 45 Sekunden,
  sonst wird im bisherigen Stand gesucht), dazu nachts in `bin/power
  wartung` und auf Knopfdruck.
- **Nur einer zur Zeit.** Ein zweiter Abgleich (Doppelklick, zweiter Reiter,
  Suche) wartet nicht, sondern meldet „wird gerade schon abgeglichen“.
- **Während eines Updates** schreibt der Abgleich nichts: Vor jeder Seite
  fragt er die Schreibsperre; steht sie, hört er auf, und das nächste Mal
  geht es vom alten Stand weiter.
- **Neue Adresse oder neuer Schlüssel** (anderes Präfix): Die Merkliste wird
  geleert – sie gehörte zu einem anderen Zugang.

Die Mietzeiten der Aufträge liefert Rentalmanagement in Ortszeit
(Europe/Berlin) mit einem falschen „Z“ („08:00:00Z“ heißt 08:00 in Berlin).
PowerManagement liest sie als Ortszeit und speichert sie in UTC.

## Im Übergabebericht

Im Bericht hat der Abschnitt Kunde drei Reiter: **Freitext |
Rentalmanagement | Aus früherem Bericht**. Ist Rentalmanagement nicht
eingerichtet oder fehlt das Recht, ist der Reiter grau und nennt den Grund.

1. **Suchen:** Projekt- oder Auftragsnummer, Titel, Kunde oder KO-Nummer
   eintippen, dann Knopf oder Enter. Es gibt keine Live-Suche beim Tippen.
   Genaue Nummern stehen oben, dann die neuesten Projekte; archivierte nur
   mit Häkchen.
2. **Projekt antippen:** PowerManagement liest das Projekt und seinen
   Kunden frisch und zeigt, was es eintragen würde, je Gruppe mit Häkchen:
   Veranstaltung, Kunde, Ansprechpartner (zur Wahl, wenn es mehrere gibt)
   und Zeitraum. Weicht ein Feld vom bisherigen Eintrag ab, stehen beide
   Werte nebeneinander.
3. **Übernehmen:** Die Felder werden gefüllt und bleiben änderbar. Der
   Bericht merkt sich den Verweis auf das Projekt (Adresse, Kennung, Nummer,
   Zeit) und die Firma des Projekts – Letztere nur für den Vorschlag im
   Kundenbereich, nie im PDF. Beim Abschluss kommt der Verweis als
   `kopf.rental` in den eingefrorenen Inhalt.

![Übernahme aus dem Demo-Projekt P-1042: je Gruppe ein Häkchen, abweichende Werte nebeneinander](bilder/bericht-rental.png)

Den Verweis übernimmt das Autosave nur für ein Projekt, das in **dieser
Sitzung** geladen wurde (höchstens die letzten fünf je Bericht); eine
Kennung aus dem Browser allein genügt nicht. „Verweis entfernen“ löst ihn,
die Felder bleiben.

Rentalmanagement gibt es nur in einem Bericht, den man ändern darf (Recht
„Kundendaten aus Rentalmanagement suchen und übernehmen“). Das Recht zeigt
alle Projekte und Firmen der Merkliste und gehört deshalb nicht zu
Kunden-Rollen.

### Was übernommen wird – und was nicht

| aus Rentalmanagement | im Bericht |
|---|---|
| Projekt: `title`, `number`; der erste nicht stornierte Auftrag: `number` | Veranstaltung, Projekt-Nr., Auftrags-Nr. |
| Kunde des Projekts (`/firms/<id>`): `name`, `number` (KO-…) | Kunde, Kundennummer |
| Rechnungsanschrift, sonst Postanschrift (Land nur außerhalb Deutschlands) | Anschrift |
| Ansprechpartner der Firma (`expand=contacts`, nur mit `firms:contacts`): Name (nur mit Feldrecht „Personal“, sonst die Rolle) und Rolle, geschäftliches Telefon bzw. Mobil, geschäftliche E-Mail; dazu Telefon und E-Mail der Firma allgemein | Ansprechpartner, Telefon, E-Mail |
| Projekt: `starts_on`/`ends_on`; ohne die: Mietzeit des Auftrags | Zeitraum |

**Nie übernommen** werden Privat- und Lieferanschrift, private Kontaktwege,
Preise, Beträge, Positionen und Notizen. Steuer- und Richtungszeichen werden
entfernt.

**Gibt die Schnittstelle nicht her:** die gedruckte Kundennummer (statt
ihrer kommt die Kontaktnummer `KO-…`), Ort bzw. Location, Aufbau und Abbau
und den Anlagenverantwortlichen. Die bleiben von Hand – der Dialog sagt das.

Gibt es den Kunden des Projekts in Rentalmanagement nicht mehr
(zusammengeführt), kommt das Projekt ohne Kundendaten, mit Hinweis.

## Kunde mit einer Firma verknüpfen

In der Kundenverwaltung (*Kunden → Kunde → Stammdaten*, Karte
„Rentalmanagement“, Rechte „Kunden pflegen“ und „Kundendaten aus
Rentalmanagement …“):

1. **Suchen** nach Name oder KO-Nummer – auch einer früheren. Gesucht wird
   in der Merkliste (vorher abgeglichen, wenn sie älter als zehn Minuten
   ist). Jeder Treffer sagt, ob die Firma schon mit diesem oder einem anderen
   Kunden verknüpft ist.
2. **Verknüpfen** – ohne Netz, nur aus der Merkliste. Heißt die Firma anders
   als der Kunde hier, erst nach einer Rückfrage. Eine Firma gehört
   höchstens einem Kunden, ein Kunde hat höchstens eine Firma. Gespeichert
   werden Adresse, Kennung und Name der Firma (zur Kontrolle).
3. **Danach:** Übergabeberichte mit einem Projekt dieser Firma stehen unter
   *Protokolle* als Vorschlag („Rentalmanagement nennt beim Projekt P-1042
   die mit diesem Kunden verknüpfte Firma.“). Zugeordnet wird nur von Hand.
4. **Lösen** wirkt sofort; zugeordnete Berichte bleiben zugeordnet.

![Karte „Rentalmanagement“ am Demo-Kunden Muster Events: verknüpft mit der Firma KO-1004](bilder/kunden-rental.png)

Aufträge oder Projekte einzeln verknüpfen gibt es nicht, und Prüfnachweise
kommen nicht aus Rentalmanagement (die Schnittstelle hat keine Dateien zu
Projekten) – sie werden von Hand hochgeladen oder kommen aus der
[Geräteprüfung](geraetepruefung.md).

## Was PowerManagement an Rentalmanagement schickt

- Nur **GET**, und nur an diese Routen unter `/api/open/v1/`: `me`,
  `projects`, `projects/<id>`, `firms`, `firms/<id>` (nur `expand=contacts`)
  und `quotes` (nur `kind=order`). Jeder Parameter hat ein festes Muster
  (`limit` bis 200, `cursor`, `changed_since` in UTC, `archived`). Andere
  Pfade oder Parameter lehnt das Programm ab, bevor etwas ins Netz geht.
- Kopfzeilen `Authorization: Bearer rm_…`, `Accept: application/json`,
  `User-Agent: PowerManagement`.
- **Keine Umleitungen.** Eine 3xx-Antwort wird nicht verfolgt, damit der
  Schlüssel nicht an ein anderes Ziel geht.
- Höchstens **1 MiB je Antwort** und 15 Sekunden je Anfrage; in einer
  Web-Anfrage alle zusammen nicht über deren Frist.
- Höchstens **vier Anfragen je Sekunde**, über alle PHP-Prozesse zusammen
  (Rentalmanagement erlaubt fünf). Wer länger als zwei Sekunden warten
  müsste, bekommt „gerade viele Anfragen – bitte gleich noch einmal“. Ein
  429 mit kurzem `Retry-After` (bis fünf Sekunden) wird einmal abgewartet;
  ist das Tageskontingent des Schlüssels aufgebraucht, sagt die Meldung, wann
  es wieder geht.
- Ins Log (`storage/logs/app.log`) kommen je Anfrage nur Routenschablone
  (`projects/{id}`), HTTP-Status, Fehlercode und Dauer – nie Kennungen,
  Suchtext, Antwort oder Schlüssel.
- Wer auf Rentalmanagement wartet (Suche, Projekt, Prüfen, Abgleichen),
  hält die Sitzung nicht fest: andere Tabs derselben Anmeldung laufen
  weiter.

## Fehlermeldungen

Jede Meldung ist ein eigener Satz von PowerManagement – den Text, den
Rentalmanagement mitschickt (`detail`), zeigt es nie.

| Meldung | Ursache und Abhilfe |
|---|---|
| Rentalmanagement ist nicht eingerichtet (Systemeinstellungen). | Adresse oder Schlüssel fehlt, oder der Schlüssel gehört zu einer anderen Adresse: neu eintragen. |
| Rentalmanagement ist nicht erreichbar – Adresse, DNS und ausgehendes HTTPS prüfen. | Kein Netz, DNS, Zertifikat, Zeitüberschreitung. |
| Rentalmanagement leitet um – … | Antwort 3xx: meist schickt ein Reverse-Proxy `/api/open/v1` auf eine Anmeldeseite. Dort ohne Anmeldung durchlassen. |
| Rentalmanagement lehnt den Schlüssel ab (unbekannt, abgelaufen oder deaktiviert) – … | 401. Schlüssel in Rentalmanagement prüfen bzw. neu anlegen. |
| Die Schnittstelle ist in Rentalmanagement ausgeschaltet – … | 403 `disabled`: unter *Verwaltung → Schnittstelle* einschalten. |
| Dem Schlüssel fehlt der Scope … (oder das Recht dazu) – … | 403 `scope_missing`: Scope am Schlüssel ankreuzen. |
| Unter dieser Adresse antwortet keine Schnittstelle von Rentalmanagement (HTTP 404) – stimmt die Adresse? | 404 ohne JSON: falsche Adresse. |
| Rentalmanagement kennt diese Abfrage nicht – ist es eine ältere Fassung ohne offene Schnittstelle? | 404 `not_found` auf eine Liste. |
| In Rentalmanagement nicht (mehr) vorhanden. | Das Projekt gibt es nicht mehr. |
| Das Tageskontingent des Schlüssels in Rentalmanagement ist aufgebraucht – … | 429 mit langem `Retry-After`: warten oder dort „Anfragen je Tag“ anheben. |
| Rentalmanagement: gerade zu viele Anfragen / gerade viele Anfragen – bitte gleich noch einmal. | 429 bzw. die eigene Drossel. |
| Rentalmanagement ist gerade ausgelastet (HTTP 503) – … | 503 `busy`. |
| Rentalmanagement meldet einen Serverfehler (HTTP 5xx). | Störung bei Rentalmanagement. |
| Rentalmanagement antwortet nicht mit JSON – stimmt die Adresse (ohne Anmeldeseite davor)? | Statt der Schnittstelle kam eine Webseite. |
| Die Antwort von Rentalmanagement ist zu groß (über 1 MiB) – abgebrochen. | |
| Gerade läuft ein Update – die Merkliste ist nicht (weiter) abgeglichen. … | Schreibsperre eines Updates; in etwa einer Minute noch einmal. |

Bei jeder Meldung im Bericht bleiben die Freitextfelder nutzbar.

## Datenschutz

- Übernommen wird nur, was der Bericht braucht (Art. 5 Abs. 1 lit. c DSGVO):
  Firma, Anschrift, Ansprechpartner mit geschäftlichem Telefon und E-Mail,
  Zeitraum und Nummern. Keine Finanzdaten, keine Privatanschrift.
- Die Merkliste hält nur Geschäftsdaten (Nummern, Firmennamen, Projekttitel,
  Tage) – keine Personen, keine Anschriften, keine Kontaktwege. Bei einer
  Person als Kunde steht ohne Feldrecht „Personal“ nur ihre Nummer darin.
- Das Ergebnis von „Prüfen“ wird ohne den Namen des Schlüssels gemerkt.
- Die Übernahme gehört in das Verzeichnis der Verarbeitungstätigkeiten,
  unter derselben Tätigkeit wie die Übergabeberichte; die Verknüpfung von
  Kunden unter die des Kundenbereichs
  ([kundenbereich.md](kundenbereich.md#datenschutz)).

## Demo-Modus

Im Demo-Modus (`app.demo`) fragt PowerManagement Rentalmanagement nie. Die
Merkliste kommt aus erfundenen Daten: drei Firmen (darunter „Muster Events
GmbH & Co. KG“, `KO-1004`, früher `KO-1077`), drei Projekte (darunter
`P-1042` „Sommerfestival 2026“ mit Auftrag `AU-260122` und einem
stornierten) und drei Aufträge. `demo:seed` füllt Bericht 1 aus `P-1042` und
verknüpft den Demo-Kunden Muster Events mit seiner Firma.

## Früher: Eventworx

Bis November 2026 kamen Kundendaten aus Eventworx. Was davon in der
Datenbank steht, bleibt – angezeigt als Text, ohne Netz:

- **Übergabeberichte** mit einem Eventworx-Vorgang zeigen „Verknüpft mit
  Eventworx (früher): AU-…“; der Verweis lässt sich entfernen, neu entsteht
  keiner. Eingefrorene Berichte tragen `kopf.eventworx` im Inhalt, das PDF
  bleibt Byte für Byte gleich (die Auftragsnummer aus dem Verweis steht
  weiter darin).
- **Kunden** mit verknüpften Eventworx-Vorgängen haben den Reiter
  *Vorgänge* – nur noch zum Ansehen und Lösen; ohne Vorgänge fehlt er.
  Die Vorgänge tragen weiter Vorschläge für alte Berichte.
- **Prüfnachweise** aus Eventworx bleiben mit ihrer Herkunft („aus
  Eventworx-Auftrag AU-…“) und im Kundenbereich sichtbar; neue kommen nicht
  mehr hinzu.
- Mandant und API-Token von Eventworx löscht die Migration 020, das Recht
  „Kundendaten aus Eventworx“ wird zu „Kundendaten aus Rentalmanagement“.
  `eventworx.basis` in `config/config.php` wird nicht mehr gelesen und kann
  weg.

## Prüfen

`php tests/rentalmanagement.php` prüft die Anbindung in einer eigenen
Instanz ohne Netz, mit einer nachgestellten Schnittstelle
(`tests/hilfen/rental-api.php`): Adresse und Schlüssel, Routen- und
Parameterliste, Form der Anfragen, Takt, jede Fehlerantwort, „Prüfen“, die
Merkliste (Seiten, `changed_since`, ganz neu, Schreibsperre, Sperre),
Suche, Laden und Abbilden, das PDF mit Verweisen, Kunden verknüpfen,
Migration 020, Demo und über HTTP Einstellungen, Kundenkarte und Bericht –
und dass Schlüssel, `detail` und Kundendaten nirgends auftauchen.
`tests/berichte.php` prüft Verweis und Einfrieren (auch alte
Eventworx-Berichte), `tests/sitzung.php`, dass Suche, Projekt, Prüfen und
Abgleichen die Sitzung nicht halten, `tests/update.php`, dass ein Abgleich
während eines Updates nichts schreibt.
