# Rechte, Freigaben und Zeitfenster

PowerManagement trennt zwei Fragen:

1. **Was darf jemand tun?** – über **Rollen** mit **Rechten** (Anlagen
   ansehen, Karte bearbeiten, Statistik exportieren, schalten …).
2. **Worauf und wann?** – über **Freigaben**: für alles, einen Standort,
   eine Anlage oder ein einzelnes Gerät, jeweils mit Gültigkeitszeitraum und
   eigenem Datenzeitraum.

Ein Recht allein zeigt noch nichts an. Wer „Statistik ansehen“ darf, aber
keine Freigabe hat, sieht eine leere Auswertung. Das Recht
`anlagen.scope.all` („alle Standorte“) ersetzt die Freigaben. Administration
und Stromplanung haben es.

## Rollen

| Rolle | gedacht für | Rechte (Auszug) |
|-------|-------------|-----------------|
| **Administration** | Betreiber | alles (`*`), auch die Schnittstelle zu anderen Instanzen |
| **Stromplanung** | Planer im Büro | Anlagen, Stecker, Karte, Grundrisse, Kabel, Statistik und Export, Datenquellen ansehen, Inventar pflegen, Locations holen, Übergabeberichte anlegen und ausfüllen (mit Rentalmanagement), Kunden und ihren Kundenbereich pflegen, Prüfnachweise hinterlegen, Geräteprüfung (Prüflinge, Import, Export). Sieht alle Standorte, **schaltet nicht**, **unterschreibt nicht als Prüfer**. |
| **Elektrotechnik vor Ort** | Elektriker auf dem Gelände | Anlagen und Kabel dokumentieren, Statistik, Datenquellen ansehen, **schalten** und Schaltprotokoll, Übergabeberichte ausfüllen und **als Prüfer unterschreiben** – nur auf freigegebenen Standorten. Kunden ansehen und Prüfnachweise hinterlegen. Geräteprüfung mit Import und Export, Prüfberichte **als Prüfer unterschreiben**. |
| **Kunde / Veranstalter** | Auftraggeber | Übersicht, Anlagen, Karte, Statistik und CSV-Export – nur Freigegebenes im freigegebenen Zeitraum. Keine Übergabeberichte (siehe unten). Der neuere Weg für Kunden ist der [Kundenbereich](#kunden--kundenbereich) – ohne Rolle. |

Rollen und ihre Rechte lassen sich unter **System → Rollen & Rechte** anpassen oder
neu anlegen. Die Rolle *Administration* behält immer alle Rechte.

**Rechte vergibt nur, wer sie selbst hat.** Wer „Benutzer verwalten“ darf,
aber nicht die Administration hat, kann:

- keine Rolle mit Rechten anlegen oder ändern, die er selbst nicht hat (und
  nie „alle Rechte“),
- keine solche Rolle zuweisen – auch nicht sich selbst,
- keine Rolle zuweisen, ändern oder löschen, deren Freigaben er selbst nicht
  vergeben dürfte (siehe unten): Wer eine Rolle bekommt, bekommt ihre
  Freigaben mit. Eine Rolle, die ein Konto schon hat – etwa von der
  Administration –, bleibt beim Speichern stehen, solange sie nicht
  verlängert wird,
- kein Konto ändern, sperren, entsperren, löschen, mit neuem Kennwort
  versehen oder mit einer Anmeldung über SSO verknüpfen, das Rechte hat, die
  ihm fehlen (etwa einen Administrator), oder Freigaben, die er nicht
  vergeben dürfte – am Konto oder an einer seiner Rollen, auch einer, die
  erst später gilt,
- Freigaben nur vergeben, wenn er selbst alle Standorte sieht, und keine auf
  „alles“ oder mit „schalten“ – die vergibt nur die Administration,
- ist sein eigener Zugang befristet (Konto oder die Rolle mit „Benutzer
  verwalten“), Konten und Rollen höchstens bis zu diesem Ende vergeben – ein
  neues Konto also nur mit Ende, eine neue Rolle an einem Konto ohne Ende
  nur mit eigenem Ende –, und das eigene Konto und die eigenen Rollen nicht
  verlängern (kürzen geht). Rollen aus Gruppen beim Anmeldedienst zählen
  dabei als unbefristet. Auch nicht über ein anderes Konto: Einer Rolle, die
  jemand über sein Ende hinaus (oder ohne Ende) hat, gibt er keine neuen
  Rechte, und ein Konto, das länger Benutzer verwaltet als er, verwaltet er
  nicht (kein Kennwort setzen, kein SSO anhängen).

Sonst wäre „Benutzer verwalten“ eine Hintertür zu allem.

Das Rechte-Verzeichnis steht in `src/Auth/Permissions.php`.

## Zeit an drei Stellen

| Wo | Wirkung |
|----|---------|
| **Benutzerkonto** *gültig ab/bis* | Außerhalb des Zeitraums ist keine Anmeldung möglich. Eine laufende Sitzung endet mit der nächsten Anfrage. |
| **Rollenzuweisung** *ab/bis* | Die Rolle – und damit ihre Rechte und die Freigaben der Rolle – gilt nur in diesem Zeitraum. |
| **Freigabe** *gültig ab/bis* | Die Freigabe wirkt nur in diesem Zeitraum. |
| **Freigabe** *Daten ab/bis* | Welche **Messdaten** sichtbar sind. Unabhängig davon, wann man hinschaut. |

Für **Kundenzugänge** (Kundenbereich) sind es ebenfalls drei Stellen: der
Zugang (*aktiv*, *gültig bis*), der **Kunde** (*aktiv*, „Zugänge enden
am“ – gilt für alle seine Zugänge) und die **Freigabe am Kunden** (*gültig
ab/bis* und *Daten ab/bis*, beide Pflicht). Rollen haben Kundenzugänge nicht.

Die Zeitpunkte gelten in der Zeitzone der Installation (Vorgabe
Europe/Berlin). Gespeichert wird UTC.

### Beispiel: „User A sieht die Statistik vom 1. bis 7. Juli, danach nicht mehr“

1. Benutzer anlegen, Rolle **Kunde / Veranstalter**.
2. **Freigaben** → *Gilt für: Standort* „Festivalgelände“,
   *gültig* 01.07. 00:00 – 07.07. 23:59, Haken **„Daten: genau der
   Gültigkeitszeitraum“**.

Ergebnis: Vom 1. bis 7. Juli sieht A den Standort und die Messwerte dieser
Tage. Ab dem 8. Juli ist die Freigabe abgelaufen, und A sieht nichts mehr,
auch nicht die Juli-Daten.

Soll A die Festivalwoche **auch danach** noch einsehen dürfen (etwa für die
Abrechnung), dann *gültig* bis Ende August und *Daten* 01.07. – 07.07.
setzen. A sieht dann bis Ende August genau diese Woche und keine Messwerte
davor oder danach.

Sicherheitshalber lässt sich zusätzlich das **Konto** befristen
(*gültig bis*). Dann ist nach Ablauf auch keine Anmeldung mehr möglich.

### Wie das Datenfenster durchgesetzt wird

Die Einschränkung geschieht **vor** der Abfrage. `Zugriff::begrenzen()`
schneidet den gewünschten Zeitraum auf die freigegebenen Intervalle zu. An
die InfluxDB gehen nur Abfragen innerhalb dieser Intervalle. Mehrere
Freigaben werden vereinigt, Lücken dazwischen bleiben leer. Das gilt für
Diagramme, Kennzahlen, Energie je Tag, CSV-Export und Livewerte. Livewerte
gibt es nur, wenn *jetzt* im Datenfenster liegt.

## Freigaben

**System → Benutzer & Freigaben** (je Benutzer) oder **System → Rollen &
Rechte → Freigaben** (gilt für alle mit dieser Rolle, solange die Zuweisung gilt).

| Feld | Bedeutung |
|------|-----------|
| *Gilt für* | **alles**, ein **Standort** (mit allen Anlagen darauf), eine **Anlage** oder ein **Gerät** (Datenquelle) |
| *nur Kanal* | nur bei Geräten: z. B. `switch:2`. Leer bedeutet alle Kanäle. |
| *darf Anlagen bearbeiten* | wirkt nur zusammen mit dem Recht „Anlagen ändern“ (bzw. „Kabel zeichnen“, „Grundrisse pflegen“). Beschränkt das Bearbeiten auf den freigegebenen Bereich. |
| *darf schalten* | wirkt nur zusammen mit dem Recht „Geräte schalten“ (`steuern`) |
| *gültig ab/bis* | wann die Freigabe wirkt |
| *Daten ab/bis* | welche Messdaten sichtbar sind (siehe oben) |

![Freigabe des Demo-Kontos „veranstalter“: nur das Festivalgelände, nur die Festivalwoche](bilder/freigaben.png)

**Sehen ist nicht ändern.** Was sich an einem Standort ändern lässt, braucht
eine Freigabe mit *bearbeiten* – nicht nur eine, die ihn sichtbar macht:

| Was | braucht |
|-----|---------|
| Anlage anlegen, verlegen (auch über die Etage), ins Inventar einsetzen | „Anlagen ändern“ + *bearbeiten* für den Standort (bzw. für die Anlage) |
| Kabel, Kabelweg, Kabelbrücke zeichnen, ändern, löschen | „Kabel zeichnen“ + *bearbeiten* für den Standort **oder** für eine Anlage an einem Kabelende; ein neues Kabelende steht auf der Etage des Kabels |
| Etagen, Grundriss, Maßstab, Georeferenz | „Grundrisse pflegen“ + *bearbeiten* für den Standort |
| Grundriss neu rechnen (Karte, Standorte) | „Grundrisse pflegen“ + *bearbeiten* für jeden Standort, dessen Etagen den Plan nutzen; den Zustand sieht jeder, der die Karte sieht |
| ein Messgerät einer Anlage zuordnen | es darf gerade an keiner Anlage messen, die man nicht bearbeiten darf; ohne „alle Standorte“ bzw. „Datenquellen verwalten“ zählen seine Messwerte erst ab der Zuordnung. Der Shelly eines Inventarstücks wird nie direkt zugeordnet (auch nicht von der Administration) – er misst über den Einsatz des Stücks |
| ein Inventarstück einsetzen, das gerade woanders steckt | *bearbeiten* auch dort, wo es herauskommt |
| ein Inventarstück einsetzen | keiner seiner Shellys darf gerade an einer Anlage messen, die man nicht bearbeiten darf (wie beim Zuordnen) |
| eine neue Anlage aus einer Vorlage | Vorlage ist nur ein Katalog-Typ – eine andere Anlage gibt ihre Anschlüsse und Notizen nicht her |
| eine Location aus dem Repository übernehmen | siehe [Location-Abgleich](#location-abgleich) |

Eine Anlage oder ein Kabel, das man nicht sieht, erscheint auch in Listen
und Fenstern nur als „nicht freigegeben“ – etwa als Ende eines Kabels oder
als Einsatzort eines Inventarstücks.

## Schalten – je Gerät einzeln

Ein Schaltbefehl (Shelly ein/aus, Victron Modus, ComAp Start/Stopp …) wird
nur ausgeführt, wenn **alle drei** Bedingungen erfüllt sind:

1. Der Benutzer hat das Recht **`steuern`** („Geräte schalten“).
2. An der Anlage ist die Steuerung **nicht gesperrt**. Die Sperre setzt man
   an der Anlage selbst, z. B. für das Aggregat, das nie aus der Ferne
   gestoppt werden darf. Sie gilt auch für Administratoren.
3. Es gibt eine **wirksame Freigabe mit „darf schalten“**, die das Gerät
   abdeckt. Das kann eine Freigabe für alles, für den Standort, für die
   Anlage oder **genau für dieses Gerät** sein, optional nur für einen
   **Kanal**. Ausnahme: `anlagen.scope.all` ersetzt diese Bedingung.
   Eine Freigabe für einen Kanal gilt nur für genau diesen – nicht für
   andere und nicht für Befehle ohne Kanal (etwa den Betriebsmodus eines
   Victron, wenn nur sein Relais freigegeben ist). Bei Modbus und ComAp
   zählt der Kanal, den der Befehl im Registerprofil hat.

So bekommt die Elektrikerin auf dem Gelände eine Schalt-Freigabe nur für den
Shelly der Geländebeleuchtung (oder nur dessen `switch:0`). Alles andere
sieht sie, kann es aber nicht schalten.

Misst ein Gerät an **mehreren Anlagen**, schaltet es über Freigaben für
Anlagen bzw. Standorte nur, wenn sie **jede** Anlage decken, an der das
Geschaltete hängt. Beim Shelly hat jeder Kanal sein eigenes Relais: Für
`switch:0` zählen die Anlagen, an denen ein Messpunkt mit `switch:0` (oder
einer ohne Kanal – das ganze Gerät) misst. Ohne Kanal, bei anderen Geräten
oder wenn der Kanal nirgends misst, zählt jede Anlage des Geräts. Eine
Freigabe genau für das Gerät (oder für alles) gilt für das Gerät selbst.

Jeder Versuch landet im **Schaltprotokoll** (*Auswertung → Schaltprotokoll*):
Benutzer, Gerät, Kanal, Befehl, Ergebnis. Abgelehnte Versuche werden
ebenfalls protokolliert. Schaltknöpfe erscheinen in der Oberfläche nur, wo
alle Bedingungen erfüllt sind. Die Prüfung läuft trotzdem serverseitig bei
jedem Befehl (`Steuerung::ausfuehren()` → `Zugriff::darfSteuern()`).

## Aufbau

Einen Aufbau und seinen Abgleich sieht, wer den Standort sieht; die Last
im Abgleich ist auf die Freigaben beschnitten wie überall. Starten, fertig
melden und beenden darf, wer auf dem Standort Anlagen anlegen darf. Eine
Anlage bestätigen darf, wer sie bearbeiten darf; ein Kabel, wer Kabel
zeichnen darf.

## Inventar

Das Inventar (Verteiler, Generatoren, Zwischenstecker und Tanksensoren mit
Shellys) gehört keinem Standort. Ansehen darf es, wer „Datenquellen ansehen“ hat (Planung,
Technik), pflegen, wer „Inventar pflegen“ hat. Ein Stück **einsetzen** oder
**abbauen** ist eine Änderung an der Anlage: dafür braucht es „Anlagen
ändern“ und eine Freigabe mit „bearbeiten“ für diese Anlage. Messgeräte aus
einem Einsatz zählen für Datenfenster und Schalt-Freigaben nur, solange sie
dort stecken.

## Location-Abgleich

Den Location-Abgleich sieht, wer „Locations und Verteiler übernehmen“ hat;
vom Bestand hier nur die Standorte, die er sieht. **Übernehmen** ändert den
Standort hier – Etagen, Grundrisse, Maßstab, Feststromanschlüsse samt
Schaltsperre und Messgeräten. Dafür braucht es dieselben Rechte wie von
Hand und über eine andere Instanz: „Grundrisse pflegen“ und *bearbeiten* am
Standort mit diesem Schlüssel; einen neuen Standort legt so nur an, wer alle
Standorte bearbeiten darf. Bringt die Location Feststromanschlüsse mit,
zusätzlich „Anlagen ändern“, „Kabel zeichnen“ und Anlegen auf dem Standort,
für fehlende Steckertypen „Steckverbinder-Katalog pflegen“ – sonst wird gar
nichts übernommen. Ohne diese Rechte zeigt die Liste nur „nur ansehen“.
Hochladen braucht „… ins Repository hochladen“ und einen Standort, den man
sieht. Die Kommandozeile (`bin/power location:uebernehmen`) handelt als
Betreiber.

## Verteiler-Abgleich

Den Verteiler-Abgleich sieht, wer „Locations und Verteiler übernehmen“ hat.
Übernehmen ändert den Katalog bzw. das Inventar hier – dafür braucht es
zusätzlich dasselbe Recht wie beim Bearbeiten von Hand: für Standard-Verteiler
„Steckverbinder-Katalog pflegen“ (oder „Anlagen ändern“ mit allen
Standorten), für das Inventar „Inventar pflegen“. Was jemand nicht pflegen
darf, wird übergangen und in der Meldung genannt. Hochladen und aus dem
Repository entfernen braucht „… ins Repository hochladen“.

## Schnittstelle (API)

Drei Rechte, ab Werk nur in der Rolle *Administration*. Was eine andere
Instanz mit einem Token sieht und darf, regeln **nicht** die Freigaben eines
Benutzers, sondern die Befugnisse und Standorte des Tokens – Einzelheiten in
[schnittstelle.md](schnittstelle.md).

| Recht | erlaubt | zusätzlich geprüft |
|-------|---------|--------------------|
| „Zugänge (Tokens) für andere Instanzen …“ (`api.manage`) | *System → Schnittstelle (API)*: Zugänge ansehen und widerrufen | Anlegen, Ändern, Anzeigen und Löschen nur mit „Alle Standorte, Anlagen und Messdaten“. Eine Befugnis vergibt nur, wer die Rechte dahinter hat: `plaene.lesen` „Karte ansehen“, `plaene.vorschlagen` und `plaene.schreiben` dazu „Grundrisse pflegen“, `feststrom` „Anlagen ansehen“, `plaene.schreiben` mit `feststrom` dazu „Anlagen ändern“ und „Kabel zeichnen“. Binden nur an das eigene Konto oder eines, das man verwalten darf; eine Bindung lösen oder umbinden nur, wer den bisher gebundenen Benutzer verwalten darf. Anzeigen nur mit dem eigenen Kennwort (nach fünf falschen in 15 Minuten wird es eine Weile nicht mehr geprüft, `security.lockout_*`) und nur, wer das Token mit allen Befugnissen und seiner Bindung selbst anlegen dürfte. Ohne „Alle Standorte …“ zeigt die Liste nur die Namen der eigenen Standorte, die übrigen als Anzahl. |
| „Andere Instanzen eintragen …“ (`api.partner`) | *Standorte → Andere Instanzen*: eintragen, prüfen, austragen, die Locations dort ansehen | Übernehmen, Zuordnen, Verknüpfen, Hochladen und Zurückschicken nur mit „Grundrisse pflegen“ und *bearbeiten* am Standort hier (ein neuer Standort: nur „Grundrisse pflegen“); Lösen mit *bearbeiten*, Austragen mit *bearbeiten* an allen verknüpften Standorten. Feststrom dazu „Anlagen ändern“, „Kabel zeichnen“ und Anlegen auf dem Standort, fehlende Steckertypen „Steckverbinder-Katalog pflegen“ – sonst wird gar nichts übernommen. Jede gewählte Etage muss zum Standort gehören. |
| „Änderungsvorschläge anderer Instanzen …“ (`api.vorschlaege`) | *Standorte → Änderungsvorschläge*: Vorschläge zu Standorten, die man **ganz** sieht (eine Freigabe für eine einzelne Anlage genügt nicht) | Annehmen: „Grundrisse pflegen“ und *bearbeiten* am Standort, für Feststrom dazu „Anlagen ändern“, „Kabel zeichnen“ und Anlegen auf dem Standort, für neue Steckertypen „Steckverbinder-Katalog pflegen“. Ablehnen: *bearbeiten* am Standort (ist er gelöscht: alle Standorte). |

Wer `api.partner` hat, lässt den Server Adressen abrufen, die er selbst
einträgt – auch im eigenen Netz. Das Recht nur vergeben, wo man das will.

Ein Token mit `plaene.schreiben` ändert hier ohne Bestätigung – aber nur auf
Standorten, die ihm *zum Bearbeiten* freigegeben sind, nur auf dem Stand,
den die andere Seite zuletzt abgerufen hat (oder ausdrücklich darüber
hinweg), und mit denselben Schutzregeln wie beim Annehmen: Namen,
Schaltsperre, Messpunkte und der gelernte Inhalt je mm eines Tanks bleiben; ein Maßstab oder eine Georeferenz hier
wird nie gelöscht (fehlt er in der Sendung, bleibt der hiesige); gelöscht
wird nichts, Steckertypen legt es nie an. Im Audit-Log steht das als
`api.schreiben` mit dem Akteur `api:<Name des Zugangs>`.

## Katalog importieren

Einen Katalog importieren (*Standard-Verteiler → Importieren …*) darf, wer
„Anlagen ändern“ **und** „Alle Standorte, Anlagen und Messdaten“ hat – der
Katalog gilt für alle Standorte. Benutzt ein ausgewählter Typ einen
Steckertyp, den es hier noch nicht gibt, braucht es dazu
„Steckverbinder-Katalog pflegen“ – sonst wird nichts übernommen, und die
Meldung nennt die Steckertypen und die Typen, die sie brauchen. Ohne dieses
Recht stehen solche Typen in der Vorschau ohne Haken da; Typen ohne neue
Stecker lassen sich trotzdem übernehmen. Danach gelten für die Typen
dieselben Rechte wie für jeden Standard-Verteiler.

## MQTT-Zugänge

Die Liste *Messtechnik → MQTT-Zugänge* sieht, wer „Datenquellen ansehen“
hat. Einrichten, prüfen, ein neues Kennwort vergeben und entfernen braucht
„Eigene MQTT-Zugänge der Shellys“ **und** „Alle Standorte, Anlagen und
Messdaten“: ein Zugang am Broker gilt für das ganze Gerät, und die
Umstellung sperrt den gemeinsamen Zugang darauf – das lässt sich nicht auf
einen Standort begrenzen. Kennwörter werden nie gespeichert und nie
protokolliert; das Audit-Log nennt nur Gerät und Schritt.

## Update

**System → Update** braucht das Recht „PowerManagement aktualisieren“
(`system.update`). Die Befehle `bin/power update:*` prüfen kein Recht –
maßgeblich ist, wer auf der Konsole als Anwendungsbenutzer arbeiten darf
(auf einer Installation lehnt `bin/power` als root ab, mit allen Befehlen). Von
sich aus hat das Recht nur die Rolle *Administration*; bestehende Rollen
bekommen es nicht nachträglich, und vergeben kann es nur, wer es selbst hat.
Ein Update startet die Dienste neu – Messung und Schalten sind für alle
Standorte 1–3 Minuten unterbrochen. Für die Anmeldung über SSO zählt es zu
den Verwaltungsrechten: Eine Rolle damit lässt sich einer Gruppe nur mit
„Verwaltung per SSO“ zuordnen, und Konten damit melden sich sonst nur mit
Kennwort an ([Rollen aus Authentik-Gruppen](#rollen-aus-authentik-gruppen)).

Kundenzugänge (Kundenbereich) bekommen das Recht nie – sie haben keine
Rechte, und das Tor lässt sie nicht nach *System → Update*. Abzeichen und
Hinweise zum Update sieht nur, wer das Recht hat; im Kundenbereich gibt
es keine. Läuft ein Update, lesen Kunden weiter; ein Kennwort, das sie
in dieser Zeit ändern wollen, wird nicht gespeichert, und der Kundenbereich
sagt ihnen das.

Das Recht ist bewusst eng: Es erlaubt, nach neuen Ständen zu suchen, einen
Stand **vorwärts** auf dem ausgecheckten Zweig einzuspielen – genau den
angezeigten – und die automatischen Updates einzustellen. Einen anderen
Zweig, einen älteren Stand, `--erzwingen` oder `--flows-ersetzen` gibt es
nur als root auf der Konsole. Dafür braucht niemand root oder das Token für
das Repository: Die Oberfläche legt nur einen Auftrag ab, den der
Update-Dienst (root) prüft und ausführt. root kann Updates aus der
Oberfläche ganz oder nur das automatische Einspielen abschalten
(`/etc/powermanagement/update.conf`,
[Installationsanleitung, Abschnitt 10](installation-debian-lxc.md#10--update)) –
daran ändert kein Recht in der Oberfläche etwas.

Im Audit-Log steht, wer einen Auftrag gestellt hat
(`system.update.anfordern`, auch von der Konsole und mit „trotz Betrieb“),
das Ergebnis jedes Laufs (`system.update.ergebnis`), wer die automatischen
Updates eingestellt hat (`system.update.automatik`) und was die Automatik
angefordert oder verschoben hat. Das Protokoll auf der Seite nennt keine
Zugangsdaten: Tokens und Benutzerteile in Adressen sind geschwärzt.

## Bereiche

Einen Bereich sieht, wer seinen Standort sieht. In die Summe kommen aber nur
Mitglieder, deren Anlage er sehen darf, und nur Messwerte aus dem
Datenfenster seiner Freigabe; fehlt etwas, steht das als Hinweis an der
Kachel („… nicht freigegeben – die Summe ist unvollständig“). Anlegen,
ändern und löschen darf, wer das Recht „Anlagen ändern“ hat und auf dem
Standort Anlagen anlegen darf. Verlauf und CSV brauchen wie sonst
„Statistik“ bzw. „Export“.

## Tanks

Ein Tank ist eine Anlage wie jede andere: Sehen darf ihn, wer ihn über eine
Freigabe sieht, ändern, wer „Anlagen ändern“ und eine Freigabe mit
„bearbeiten“ für ihn hat.

- **Füllstand, Verlauf, Verbrauch je Tag**: wie alle Messdaten nur im
  Datenfenster der Freigabe; live nur, solange die Freigabe jetzt gilt (sonst
  „gesperrt“). Peilungen, Betankungen und Fassungen der Kennlinie außerhalb
  des Datenfensters sieht niemand. Verlauf und Tage brauchen „Statistik
  ansehen“, die CSV „Statistik exportieren“ (im Audit).
- **Peilen, betanken, kalibrieren, löschen, Tanksensor ein- und ausbauen**:
  „Anlagen ändern“ und *bearbeiten* am Tank. Wer das nicht hat (etwa die
  Rolle *Kunde / Veranstalter*), sieht die Knöpfe nicht. Ein eigenes Recht „nur betanken“ gibt es
  nicht.
- **Eintragen nur im eigenen Datenfenster**: Peilen, betanken, kalibrieren,
  löschen und einen Tanksensor einbauen geht nur, solange das Datenfenster
  der Freigabe jetzt gilt; eine Betankung nur mit einem Ende darin. Sonst
  änderte man Werte, die man selbst nicht sehen darf.
- **Den Messpunkt eines Tanksensors** löscht niemand – er endet mit dem
  Ausbau, Verlauf und Kennlinie bleiben.
- **Rückwirkend** kalibrieren (*Erweitert*) nur mit unbegrenztem
  Datenfenster – sonst änderte man Werte, die man selbst nicht sehen darf.
  Es steht im Audit.
- **Tanksensor anlegen**: „Inventar pflegen“; den Shelly-Kanal nur, wer das
  Gerät zuordnen darf.
- **Kraftstoffschlauch**: „Kabel zeichnen“ und *bearbeiten* an beiden Enden
  (oder für den Standort) – er ändert Vorrat und Restlaufzeit aller Tanks am
  Generator. Beide Enden stehen auf der Etage des Schlauchs.
- **Restlaufzeit**: Es zählen nur Generatoren, die der Betrachter sieht und
  live sehen darf. Ein fremder Generator verrät weder Namen noch Leistung –
  dann kommt der Verbrauch aus dem Pegel.
- **Nie schalten**: Aus Tankwerten wird nie geschaltet, und einen Shelly, der
  an einem Tank misst, schaltet niemand – auch nicht die Administration.
- **Kundenmodus** (Übergabeberichte): Tankseite, Verlauf, Verbrauch je Tag,
  CSV, Peilung und Betankung sind gesperrt wie alles andere – auch eine CSV,
  die schon auf die InfluxDB wartete, als der Kundenmodus begann.
- **Kommandozeile**: `bin/power tank:liste` braucht `--als=<benutzer>` und
  zeigt genau, was dieses Konto sähe; ein gesperrtes oder abgelaufenes Konto
  wird abgelehnt. `tank:rechnen` zeigt nur die Kennlinie, keine Messwerte.
- **Kundenzugänge** (Kundenbereich) sehen keinen Tank – auch keinen festen
  auf ihrer Location, keinen Schlauch, keinen Sensor und keinen Wert daraus.
  Für sie deckt keine Freigabe am Kunden einen Tank (`Zugriff`), dazu Tor
  und fehlende Rechte; Begründung in
  [kundenbereich.md](kundenbereich.md#tanks).

## Übergabeberichte

Dieselben Rechte gelten für die **Inbetriebnahmeprotokolle „Stromerzeuger“**
([inbetriebnahme.md](inbetriebnahme.md)) – die Beschriftungen heißen
deshalb „Übergabeberichte und Inbetriebnahmeprotokolle …“, die Schlüssel
bleiben. Generatoren aus dem Inventar wählt nur, wer zusätzlich
„Datenquellen ansehen“ hat; Generatoren hinzufügen und entfernen gehört zu
„ausfüllen“ (mit *bearbeiten* am Standort).

| Recht | erlaubt |
|-------|---------|
| „Übergabeberichte und Inbetriebnahmeprotokolle ansehen“ (`berichte.view`) | Liste, Bericht und PDF. Ohne „ausfüllen“ nur **abgeschlossene** Berichte, nur mit Freigabe für den Standort und nur, wenn das Prüfdatum im Datenzeitraum der Freigabe liegt. |
| „… anlegen, ausfüllen, vom Kunden unterschreiben lassen“ (`berichte.manage`) | Entwürfe anlegen und ausfüllen (bei Inbetriebnahmen auch Generatoren hinzufügen und entfernen) und den Kundenmodus starten – nur auf Standorten mit Freigabe *bearbeiten* –, dazu die Prüfgeräte pflegen |
| „… als Prüfer unterschreiben …“ (`berichte.pruefen`) | unterschreiben, ohne Kunde abschließen, zurückziehen, Korrektur anlegen, verwerfen – nur mit hinterlegter **Prüfer-Qualifikation** im Konto und *bearbeiten* für den Standort |
| „Kundendaten aus Rentalmanagement …“ (`berichte.rental`) | im Formular nach Projekten suchen und Kundendaten übernehmen; mit „Kunden pflegen“ einen Kunden mit einer Firma in Rentalmanagement verknüpfen. Die Suche zeigt dabei alle Projekte und Firmen der Merkliste – deshalb nie für Kunden-Rollen. (Hieß früher „Kundendaten aus Eventworx …“, `berichte.eventworx`; Migration 020 hat es umbenannt.) |

**Sehen ist nicht ändern** gilt auch hier: Wer einen Standort nur sieht,
sieht dort (im Datenzeitraum) abgeschlossene Berichte, aber keine Entwürfe,
und kann nichts ausfüllen oder unterschreiben. Ein Bericht ohne Standort gehört dem, der ihn
angelegt hat (und wer „alle Standorte“ hat). Wird ein Standort gelöscht,
bleiben seine Berichte – sichtbar dann **nur noch mit „alle Standorte“**,
auch nicht mehr für den, der sie angelegt hat (seine Freigabe für den
Standort ist mit ihm weg). Wer „alle Standorte“ hat, sieht
und ändert Berichte überall – Freigaben braucht er dafür nicht.

**Kunden zeigen.** Die Rolle *Kunde / Veranstalter* hat das Recht nicht:
Auf einem Gelände arbeiten viele Veranstalter, und Berichte enthalten
Kundendaten. Der Weg für Kunden ist der **Kundenbereich**
([kundenbereich.md](kundenbereich.md)): Dort sieht ein Kunde nur Berichte,
die ihm **ausdrücklich zugeordnet** sind – nie über Standort und
Prüfdatum. Der ältere Weg geht weiterhin: „Übergabeberichte ansehen“
einzeln (eigene Rolle) und eine Freigabe für den Standort **mit
Datenzeitraum** – etwa genau die Festivalwoche. Dann sieht er nur Berichte,
deren Prüfdatum darin liegt. Eine Freigabe ohne Datenzeitraum zeigt alle
abgeschlossenen Berichte des Standorts, auch die anderer Veranstalter – und
auch mit Datenzeitraum die eines anderen Veranstalters, der im selben
Zeitraum geprüft hat.

Die Qualifikation („Elektrofachkraft für Veranstaltungstechnik“) trägt die
Benutzerverwaltung ein; im Profil ist sie nur zu lesen. Ändert jemand sie,
steht das im Audit-Log. Rechte vergibt auch hier nur, wer sie selbst hat.

## Kunden & Kundenbereich

Kunden mit eigenem Zugang ([kundenbereich.md](kundenbereich.md)) sind
**keine Benutzer mit einer Rolle**. Ein Kundenzugang ist ein Konto, das zu
einem Kunden gehört (`users.kunde_id`). Er hat **keine Rechte** – auch
nicht, wenn ihm jemand per SQL eine Rolle gibt – und erreicht nur
`/kundenbereich`: Ein Tor im Router schickt ihn von jeder anderen Adresse
dorthin zurück (JSON-Anfragen bekommen 403), noch bevor eine Route oder ein
Recht geprüft wird. Kundenzugänge stehen nicht in *Benutzer & Freigaben*,
bekommen dort keine Freigaben und lassen sich dort nicht ändern; sie werden
in der Kundenverwaltung gepflegt. An Tokens der Schnittstelle lassen sie
sich nicht binden. Tanks sehen sie nie ([Tanks](#tanks)).

Drei Rechte für das Personal:

| Recht | erlaubt | ab Werk |
|---|---|---|
| „Kunden mit ihren Protokollen und Prüfnachweisen ansehen“ (`kunden.view`) | Kundenliste, Kunde mit Übersicht („Der Kunde sieht derzeit …“), Stammdaten, Vorgänge, Protokolle, Prüfnachweise; die Karte „Kundenbereich“ am Übergabebericht | Stromplanung, Elektrotechnik |
| „Kunden und Kundenzugänge pflegen …“ (`kunden.manage`) | Kunden anlegen, ändern, beenden, löschen; Zugänge, Einrichtungslinks, vorläufige Kennwörter und Freigaben am Kunden (beides nur mit „Alle Standorte …“, siehe unten); Abrufe sehen; Übergabeberichte zuordnen; mit einer Firma in Rentalmanagement verknüpfen und lösen, frühere Eventworx-Vorgänge lösen | Stromplanung |
| „Prüfnachweise (DGUV V3) …“ (`kunden.nachweise`) | Prüfnachweise hochladen, freigeben, zurückziehen, löschen | Stromplanung, Elektrotechnik |

Dazu gilt jeweils:

- **Freigaben am Kunden** (Subjekt `kunde`) vergibt und entfernt nur, wer
  „Kunden pflegen“ hat **und** selbst alle Standorte sieht („Alle
  Standorte, Anlagen und Messdaten“). Sie gelten nur für Standorte, immer
  nur zum **Sehen** – „bearbeiten“, „schalten“, „alles“, eine einzelne Anlage
  oder ein Gerät gibt es für Kunden nicht, auch nicht per SQL. *gültig bis*
  und beide Datenenden sind Pflicht; fehlt ein Datenende doch, ist der
  Datenzeitraum leer, nie „ohne Grenze“.
- **Zugänge, Einrichtungslinks und vorläufige Kennwörter** gibt nur aus,
  wer selbst alles sieht, was der Kunde sieht: „Kunden pflegen“ **und**
  „Alle Standorte, Anlagen und Messdaten“, „Kunden ansehen“ und jedes
  Protokoll des Kunden. Ein Zugang erbt alles, was dem Kunden freigegeben
  und zugeordnet ist – mit weniger Rechten legte sich sonst jemand ein
  Kundenkonto an (oder übernähme eines) und läse dort, was er selbst nicht
  sieht. Dasselbe gilt, wenn ein Kunde oder Zugang wieder aktiv wird oder
  sein Ende später rückt.
- **Freigaben an der Rolle `kunde` oder am Konto** gelten für
  Kundenzugänge **nicht** – eine Freigabe an der Rolle gälte sonst für alle
  Kunden.
- Einen **Bericht zuordnen** darf, wer ihn selbst sieht und „Kunden pflegen“
  hat. **Eine Firma in Rentalmanagement verknüpfen** braucht zusätzlich
  „Kundendaten aus Rentalmanagement …“, denn die Suche zeigt alle Firmen
  der Merkliste.
- Ein **Inventarstück** am Prüfnachweis wählt nur, wer „Datenquellen
  ansehen“ hat.
- Rechte vergibt auch hier nur, wer sie selbst hat.

## Geräteprüfung

Die Geräteprüfung ([geraetepruefung.md](geraetepruefung.md)) hat eine
eigene Gruppe mit drei Rechten:

| Recht | erlaubt | ab Werk |
|---|---|---|
| „Geräteprüfung (DGUV V3): Prüflinge, Prüfungen und Prüfberichte ansehen und als PDF laden“ (`geraetepruefung.view`) | Übersicht, Prüflinge, Prüfungen, Prüfabläufe, PDFs der Prüfberichte; die Karte „DGUV V3“ am Inventarstück | Stromplanung, Elektrotechnik |
| „Prüflinge pflegen, Datenbank des Prüfgeräts importieren und exportieren, Vorlage und Prüfabläufe pflegen“ (`geraetepruefung.manage`) | Prüflinge anlegen, ändern, löschen; Import mit Vorschau und Zuordnung, Vorlage, Export; Norm und Zubehör der Prüfabläufe | Stromplanung, Elektrotechnik |
| „Prüfberichte der Geräteprüfung als Prüfer unterschreiben und Korrekturen anlegen …“ (`geraetepruefung.unterschreiben`) | unterschreiben (einzeln und gesammelt), Korrektur anfordern – nur mit **vollem Namen** und hinterlegter **Prüfer-Qualifikation** im Konto | Elektrotechnik |

Dazu gilt:

- **Prüflinge sind kein Standort-Bestand.** Freigaben spielen keine Rolle:
  Wer „ansehen“ hat, sieht alle Prüflinge, Prüfungen und Berichte – die des
  eigenen Bestands wie die der Kunden.
- Beim Import **neue Kunden anlegen** und leere Kontaktfelder vorhandener
  Kunden ergänzen braucht zusätzlich „Kunden pflegen“; ein
  **Inventarstück** verknüpfen „Datenquellen ansehen“ (nie ein Tanksensor).
- Einen Prüfbericht **als Prüfnachweis an einen Kunden geben** braucht
  „Prüfnachweise (DGUV V3) …“ – auch der Entwurf, den das Unterschreiben
  eines bestandenen Kundengeräts anlegt (ohne das Recht: Hinweis, nachholbar
  auf der Seite der Prüfung); freigegeben wird er wie jeder Nachweis in der
  Kundenverwaltung.
- Unterschreiben braucht im Konto einen **vollen Namen** und eine
  Prüfer-Qualifikation. Der Name beim Unterschreiben muss zum vollen Namen
  des angemeldeten Kontos passen; wo laut Prüfgerät jemand anderes geprüft
  hat, nur mit „Verantwortung übernehmen“.
- Prüfgeräte und Zubehör (etwa den Messadapter MA 4) pflegt, wer
  „Übergabeberichte anlegen …“ (`berichte.manage`) hat – unter
  *Übergabeberichte → Prüfgeräte*; „Geräteprüfung pflegen“ wählt sie nur als
  Zubehör eines Prüfablaufs.
- **Kundenzugänge** erreichen keine Seite der Geräteprüfung (Tor im
  Router), auch nicht mit einer Rolle per SQL. Sie sehen nur freigegebene
  Prüfnachweise im Kundenbereich; die Rolle *Kunde / Veranstalter* hat keins
  der drei Rechte.
- Rechte vergibt auch hier nur, wer sie selbst hat.

## Rollen aus Authentik-Gruppen

Mit der Anmeldung über SSO ([anmeldung-sso.md](anmeldung-sso.md)) können
Rollen auch aus **Gruppen beim Anmeldedienst** kommen:

- Unter *System → Anmeldung (SSO) → Gruppen → Rollen* wird je Gruppe eine
  Rolle zugeordnet. Bei jeder Anmeldung über SSO bekommt das Konto genau
  die Rollen seiner Gruppen – als eigene Zuweisung mit der **Quelle
  „über Gruppe“** und *bis* = Ende dieser Sitzung (höchstens
  `security.max_session`, ohne sie 12 Stunden). Fehlt eine Gruppe beim
  nächsten Mal, fehlt die Rolle. Eine Anmeldung **mit Kennwort** entfernt
  sie, Ausschalten von SSO auch.
- In der Benutzerverwaltung stehen sie ausgegraut; dort lassen sie sich
  nicht abwählen, und Speichern lässt sie stehen.
- Rollen, die ein Konto **von Hand** hat, bleiben immer unberührt.
- **Freigaben kommen nie aus Gruppen.** Sollen alle aus `pm-technik` einen
  Standort sehen, bekommt die Rolle die Freigabe – mit allen Zeitfenstern
  wie sonst auch. Wer eine Gruppe nur für einen Kunden oder ein Gelände
  will, legt eine eigene Rolle mit Rollen-Freigaben an.
- **Rechte vergibt nur, wer sie hat** – auch hier: Eine Gruppe einer Rolle
  zuordnen darf nur, wer „Benutzer verwalten“ hat und die Rolle selbst
  vergeben dürfte – ihre Rechte und jede ihrer Freigaben. Eine Rolle mit
  „alle Rechte“ nur mit allen Rechten, eine mit einer Freigabe auf „alles“
  oder mit „schalten“ ebenso.
- **Verwaltende Rollen** (mit „alle Rechte“, „Benutzer verwalten“,
  „Einstellungen“, „Anmeldung über SSO einrichten“, „Schnittstelle“ oder
  „PowerManagement aktualisieren“)
  lassen sich nur zuordnen, wenn „Verwaltung per SSO“ an ist; sonst
  übergeht die Anmeldung sie (Audit `sso.rolle_uebergangen`), und Konten
  mit solchen Rechten melden sich nur mit Kennwort an. Wer in Authentik
  Gruppen pflegt, vergibt damit Rollen hier.

| Recht | erlaubt | ab Werk |
|---|---|---|
| „Anmeldung über SSO einrichten …“ (`sso.manage`) | *System → Anmeldung (SSO)*: Verbindung, Prüfen, Ein-/Ausschalten, Optionen (zu einem anderen Anmeldedienst umstellen, solange es Zuordnungen gibt, nur, wer jede davon selbst anlegen dürfte); zusammen mit „Benutzer verwalten“ Gruppen → Rollen und Anmeldeanfragen (nur Rollen, die man selbst vergeben darf; nur Konten, die man verwalten darf) und „Vorhandene Konten über den Benutzernamen verknüpfen“ einschalten (nur, wer jedes so verknüpfbare Konto verwalten darf; ausschalten jeder mit `sso.manage`, eine neue Verbindung schaltet es aus); mit „Kunden pflegen“ die Kundengruppen. „Verwaltung per SSO“, zweiter Faktor und „nur SSO“ nur mit allen Rechten | nur Administration (`*`) |

Lösen, „Sitzungen beenden“ und „nur über SSO“ am Konto gehen in der
Benutzerverwaltung mit „Benutzer verwalten“ – für Konten, die man verwalten
darf, auch ohne `sso.manage`.

## Demo-Zugänge

Im Demo-Modus legt `bin/power demo:seed` diese Beispielkonten an:

| Benutzer | Kennwort | zeigt |
|----------|----------|-------|
| `veranstalter` | `Veranstalter2026!` | Rolle Kunde. Freigabe nur für das Festivalgelände und nur für die Festivalwoche. Konto läuft nach 10 Tagen ab. |
| `technik` | `Technik2026!!` | Rolle Elektrotechnik. Bearbeiten auf dem Festivalgelände (auch peilen und betanken), schalten nur beim Shelly der Geländebeleuchtung. Mit Prüfer-Qualifikation: unterschreibt Übergabeberichte und die Prüfberichte der Geräteprüfung (in der Demo schon einige, die übrigen Prüfungen sind offen). Mit einer (Demo-)Anmeldung bei Authentik verknüpft – SSO selbst ist in der Demo aus. |
| `muster-events` | `Kundenbereich2026!` | Kundenzugang von „Muster Events GmbH & Co. KG“: im Kundenbereich das Festivalgelände während des Sommerfestivals, ein Protokoll, Prüfnachweise. |
| `stadtmarketing` | `Stadtmarketing2026!` | Kundenzugang von „Stadtmarketing Musterstadt e. V.“: dasselbe Gelände erst in einem Monat, nichts von Muster Events. |
