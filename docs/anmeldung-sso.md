# Anmeldung über SSO (OpenID Connect, etwa Authentik)

PowerManagement kann die Anmeldung einem eigenen Anmeldedienst überlassen –
gebaut und geprüft für **Authentik**, mit jedem Anbieter, der OpenID Connect
nach dem Standard spricht (Keycloak, Entra ID …). Das ist **optional**:
Ohne Einrichtung bleibt alles, wie es ist, und auch mit SSO bleibt die
Anmeldung mit Benutzername und Kennwort möglich, bis jemand das ausdrücklich
anders will („nur SSO“, siehe unten).

Die Aufgaben sind klar verteilt:

| Wer | entscheidet |
|---|---|
| **Authentik** | wer sich überhaupt anmelden darf (Bindungen an die Anwendung), mit welchem zweiten Faktor, und in welchen Gruppen jemand ist |
| **PowerManagement** | welches Konto zu welcher Anmeldung gehört, welche **Rollen** aus welchen Gruppen kommen, welche **Freigaben** jemand hat (immer hier, nie aus Gruppen), welcher **Kunde** zu einer Kundengruppe gehört |

<img src="bilder/anmeldung-sso.png" alt="Anmeldeseite am Telefon: „Mit Authentik anmelden“, darunter die Anmeldung mit Kennwort" width="260">

- [Mit einem Klick einrichten (API-Token)](#mit-einem-klick-einrichten-api-token)
- [Einrichtung in Authentik](#einrichtung-in-authentik) (von Hand)
- [Einrichtung hier](#einrichtung-hier)
- [Konten verbinden](#konten-verbinden)
- [Vorhandene Konten über den Benutzernamen verknüpfen](#vorhandene-konten-über-den-benutzernamen-verknüpfen) (Option, Vorgabe aus)
- [Gruppen → Rollen](#gruppen--rollen)
- [Kunden über Authentik](#kunden-über-authentik)
- [Verwaltung per SSO, zweiter Faktor, nur SSO, Notzugang](#verwaltung-per-sso-zweiter-faktor-nur-sso-notzugang)
- [Abmelden](#abmelden)
- [Bestätigen über Authentik](#bestätigen-über-authentik)
- [Kommandozeile](#kommandozeile)
- [Fehlersuche](#fehlersuche)
- [Technik und Datenschutz](#technik-und-datenschutz)

## Mit einem Klick einrichten (API-Token)

Wie bei Rentalmanagement und Servermanager: PowerManagement legt Provider und
Anwendung in Authentik selbst an und trägt die Verbindung hier ein. Den Weg
von Hand beschreiben die beiden Abschnitte danach.

1. **`app.url`** in `config/config.php` setzen (siehe [Einrichtung
   hier](#einrichtung-hier), Schritt 1) – daraus entsteht die
   Rückruf-Adresse.
2. **API-Token in Authentik**: *Directory → Tokens and App passwords →
   Create*, Intent *API Token*, für einen Administrator – oder für ein
   Dienstkonto, das Flows, Property Mappings, Zertifikate und Gruppen lesen
   und Provider und Anwendungen anlegen, ändern und löschen darf.
3. ***System → Anmeldung (SSO)***, Karte **In Authentik einrichten** (Recht
   „Anmeldung über SSO einrichten“):
   - **Adresse von Authentik** – die öffentliche, unter der sich auch die
     Browser anmelden (`https://auth.example.com`, ohne Pfad) – und das
     **API-Token**, dann *Zugang speichern*. Das Token liegt verschlüsselt
     und gilt nur für genau diese Adresse; eine andere Adresse ohne neues
     Token entfernt es.
   - **Name der Anwendung** („PowerManagement“) und **Slug**
     (`powermanagement`), Häkchen *danach prüfen und einschalten*, dann
     **In Authentik einrichten**.
4. **Wer hinein darf**: in Authentik die Bindungen der Anwendung
   (*Applications → PowerManagement → Policy / Group / User Bindings*) –
   ohne Bindung dürfen alle, die Authentik kennt – oder hier die
   Pflichtgruppen. Gruppen → Rollen wie unten; die Gruppen aus Authentik
   stehen dabei als Vorschläge zur Wahl.

**Was in Authentik entsteht:** ein OAuth2/OpenID-Provider „Provider for
PowerManagement“ – vertraulicher Client, Grant-Typ *Authorization Code*,
genau die Rückruf-Adresse `https://pm.example.com/login/sso/rueckruf`
(*Strict*) und `https://pm.example.com/login` als Rücksprung nach dem
Abmelden (*Post Logout*; ein älteres Authentik ohne diesen Typ bekommt nur
die Rückruf-Adresse), Signaturschlüssel *authentik Self-signed
Certificate* (sonst das erste Zertifikat mit privatem Schlüssel), Scopes
`openid`, `email`, `profile`, Subjekt *gehashte Benutzer-ID*, Issuer je
Provider, Claims im ID-Token, Code eine Minute gültig, Flows
`default-provider-authorization-implicit-consent` und
`default-provider-invalidation-flow` – und die **Anwendung** mit Launch URL
`…/login/sso` (die Kachel im Portal meldet direkt an), Herausgeber „Setnetz“.
Hier stehen danach Aussteller, Client-ID und Secret wie nach einer
Einrichtung von Hand.

- **Scheitert** ein Schritt (Anwendung mit dem Slug oder Provider mit dem
  Namen gibt es schon, kein Zertifikat mit Schlüssel, Token ohne Rechte,
  die Anwendung wird abgelehnt …), löscht PowerManagement den schon
  angelegten Provider wieder und sagt, ob das ging; hier ändert sich
  nichts. Ebenso, wenn während des Wartens ein Update beginnt oder jemand
  die Verbindung hier ändert – aufgeräumt wird dann mit dem Token vom
  Start, ein inzwischen für eine andere Adresse eingetragenes geht nie an
  die alte. Kommt auf das Anlegen des Providers keine Antwort, sagt die
  Meldung, dass er dort trotzdem entstanden sein kann.
- **Verbindung prüfen**: Solange das Token gespeichert ist, ergänzt die
  Prüfung am Provider dieser Einrichtung einen fehlenden Grant-Typ
  *Authorization Code* (seit Authentik 2026.5 erlaubt ein Provider nur die
  angehakten – ohne ihn endet jede Anmeldung mit „The request is otherwise
  malformed“; andere Grant-Typen bleiben, Eintrag im Audit) und holt die
  Gruppen als Vorschläge. Während eines Updates und wenn die Verbindung
  seit der Einrichtung von Hand geändert ist, ändert sie in Authentik
  nichts.
- **Das Token darf danach weg** („-“ ins Feld, *Zugang speichern*) – die
  Anmeldung selbst braucht es nie. Ohne Token prüft „Verbindung prüfen“ den
  Provider nicht, und „Trennen“ löscht in Authentik nichts.
- **Trennen** schaltet die Anmeldung über SSO aus (laufende SSO-Sitzungen
  enden, Rollen aus Gruppen sind weg), entfernt Client-ID und Secret und
  löscht in Authentik Anwendung und Provider dieser Einrichtung.
  Verknüpfte Konten und Zuordnungen bleiben; eine neue Einrichtung mit
  demselben Slug hat denselben Aussteller, die Verknüpfungen gelten dann
  weiter.
- **Nur Eigenes**: Geändert oder gelöscht wird in Authentik nur der Provider
  mit der hier gemerkten Client-ID – zeigt die Adresse inzwischen auf ein
  anderes Authentik (oder wurde es neu aufgesetzt), kann dieselbe Nummer
  einem fremden Provider gehören; dann bleibt dort alles, und die Seite sagt
  es. Die Anwendung nur, wenn sie an diesem Provider hängt oder – ohne
  Provider – Herausgeber und Beschreibung dieser Einrichtung trägt (ein von
  Hand angelegtes Lesezeichen bleibt), und nie, wenn an ihr
  Backchannel-Provider hängen – die löschte Authentik mit. Die Meldung sagt,
  was dort wirklich gelöscht ist.
- **Erreichbarkeit**: Die API geht an dieselbe öffentliche Adresse; ohne
  Hairpin-NAT gilt `sso.verbinden_ueber` aus `config/config.php` auch für
  sie (Host und Port wie die des Ausstellers), eine interne CA über
  `sso.ca_datei`.

Die Verknüpfung der Konten bleibt dabei, wie sie ist: über Aussteller und
Subjekt, über den Benutzernamen nur mit der eigenen Option beim ersten
Anmelden, nie über die E-Mail ([Konten verbinden](#konten-verbinden)).

## Einrichtung in Authentik

Bezeichnungen wie in der englischen Oberfläche von Authentik (2025/2026).

1. **Gruppen** (*Directory → Groups → Create*), zum Beispiel:
   - `pm-personal` – wer überhaupt hinein darf,
   - `pm-planung`, `pm-technik` – daraus werden hier Rollen,
   - für Kunden `pm-kunde-<name>` (nur mit Kundenbereich, siehe unten).

   Im Claim `groups` stehen nur **direkte** Mitgliedschaften – keine
   Elterngruppen. Wer über eine Untergruppe in `pm-planung` ist, ist es für
   PowerManagement nicht.
2. **Anwendung mit Provider** (*Applications → Applications → Create with
   provider* bzw. *New Application*):
   - **Name** „PowerManagement“, **Slug** `powermanagement` (nicht
     `authorize`, `token`, `device`, `userinfo`, `introspect` oder `revoke` –
     die Pfade belegt Authentik selbst).
   - **Launch URL** `https://pm.example.com/login/sso` – die Kachel im
     Portal von Authentik meldet dann direkt an.
   - **Provider Type** *OAuth2/OpenID Provider*.
   - **Authorization flow** `default-provider-authorization-implicit-consent`
     (ohne Zustimmungsseite) oder `…-explicit-consent`.
   - **Client type** *Confidential*. *Client ID* und *Client Secret* nur in
     PowerManagement eintragen, nirgends sonst.
   - **Redirect URIs:**
     - ein Eintrag *Strict* mit `https://pm.example.com/login/sso/rueckruf`
       (die Adresse steht zum Kopieren unter *System → Anmeldung (SSO)*).
       Das Feld muss ausgefüllt sein – ohne Eintrag lehnt Authentik jede
       Anmeldung ab (`redirect_uri_no_match`).
     - optional ein zweiter vom Typ *Post Logout* mit `https://pm.example.com/login`
       für den Rücksprung nach dem Abmelden – dann hier „Rücksprung nach dem
       Abmelden ist eingetragen“ anhaken.
     - Das Feld *Logout URI* (Back-Channel) bleibt leer.
   - **Signing Key**: *authentik Self-signed Certificate* oder ein eigenes
     RSA- (ab 2048 Bit) bzw. EC-P-256-Zertifikat. **Ohne** Signing Key
     signiert Authentik mit HS256 und dem Client-Secret – das nimmt
     PowerManagement nicht an. *Encryption Key* bleibt leer.
   - **Advanced protocol settings:**
     - *Scopes* `openid`, `email`, `profile` (`profile` liefert bei Authentik
       auch `groups`); wer statt der Gruppen *Entitlements* der Anwendung
       nutzt, nimmt zusätzlich `entitlements` und stellt hier den
       Gruppen-Claim auf `entitlements`.
     - *Subject mode*: Standard *Based on the User's hashed ID* – **nicht**
       „username“ (ein Benutzername lässt sich umbenennen und neu vergeben).
     - *Include claims in id_token*: an.
     - *Issuer mode*: *Each provider has a different issuer, based on the
       application slug* (Standard).
     - *Access code validity*: 1 Minute genügt.
   - **Invalidation flow**: `default-provider-invalidation-flow` (beendet
     nur die Sitzung bei PowerManagement) oder `default-invalidation-flow`
     (meldet auch bei Authentik ganz ab – für geteilte Tablets).
3. **Wer hinein darf**: *Applications → PowerManagement → Policy / Group /
   User Bindings* – die Gruppe `pm-personal` (und Kundengruppen) binden.
   Ergänzend lassen sich hier „Pflichtgruppen“ eintragen.
4. **Zweiter Faktor** im Authentifizierungs-Flow (*Authenticator Validation
   Stage*). PowerManagement kann für Verwaltungskonten verlangen, dass
   Authentik einen zweiten Faktor meldet (`amr` = `mfa`). Eine Anmeldung nur
   mit Passkey meldet Authentik anders – sie zählt hier **nicht** als
   zweiter Faktor.
5. **Issuer kopieren**: *Applications → Providers → Provider for
   PowerManagement* (so nennt der Assistent den Provider) *→ OpenID
   Configuration Issuer*, etwa
   `https://auth.example.com/application/o/powermanagement/` – **mit** „/“ am
   Ende.
6. **Proxy vor Authentik**: Er gibt `Host` und `X-Forwarded-Proto: https`
   weiter. Authentik baut den Issuer aus der Anfrage – sonst passt `iss` im
   Token nicht zum eingetragenen Aussteller.
7. **Erreichbarkeit**: PowerManagement löst den Code **über die öffentliche
   Adresse** von Authentik ein (Hairpin-NAT oder ein interner DNS-Eintrag auf
   denselben Proxy) – ausgehendes HTTPS in der Firewall erlauben, nie die
   interne `:9000`-Adresse eintragen. Ohne Hairpin-NAT hilft
   `sso.verbinden_ueber` in `config/config.php` (siehe unten).
8. **Uhrzeit**: Ein LXC nutzt die Uhr des Proxmox-Hosts – dort chrony
   prüfen. Mehr als 60 Sekunden Abweichung lassen jede Anmeldung scheitern
   („Die Uhr … geht falsch“).

## Einrichtung hier

1. **`app.url`** in `config/config.php` setzen: `https://pm.example.com`
   (https, ohne Pfad – PowerManagement in einem Unterordner geht mit SSO
   nicht). Daraus entsteht die Rückruf-Adresse
   `https://pm.example.com/login/sso/rueckruf` – nie aus `Host` oder
   `X-Forwarded-*` der Anfrage. Die Installation lässt `app.url` leer, und
   ein Update fasst `config/config.php` nie an – also einmal von Hand, als
   root, im Block `'app' => [ … ]`:

   ```php
   'url'       => 'https://pm.example.com',
   ```

   PHP-FPM liest die Datei bei der nächsten Anfrage neu. Dieselbe Adresse
   (mit `/login/sso/rueckruf`) steht in Authentik am Provider unter
   *Redirect URIs* (Strict).
2. ***System → Anmeldung (SSO)*** (Recht „Anmeldung über SSO einrichten“,
   `sso.manage`) – oder mit einem API-Token über die Karte **In Authentik
   einrichten** ([oben](#mit-einem-klick-einrichten-api-token)):
   - Karte **Verbindung**: Aussteller (Issuer), Client-ID, Client-Secret und
     die Beschriftung des Knopfs („Mit Authentik anmelden“). Das Secret liegt
     verschlüsselt und gilt nur für genau diesen Aussteller und diese
     Client-ID; ändern sich die, ist es neu einzugeben. Gibt es schon
     Zuordnungen von Gruppen, stellt die Verbindung auf einen anderen
     Anmeldedienst nur um, wer jede dieser Zuordnungen selbst anlegen dürfte
     (sonst vergäbe der neue Anmeldedienst über sie Rollen, die man nicht
     vergeben darf); die Kommandozeile ist davon frei.
   - **Verbindung prüfen**: holt die Discovery und die Schlüssel frisch und
     probiert den Token-Endpunkt in drei Schritten aus – nie mit einem
     echten Code. Authentik beantwortet ein falsches Secret und eine nicht
     eingetragene Rückruf-Adresse gleich („invalid_client“); deshalb
     zuerst **ohne Code** (antwortet Authentik „invalid_grant“, stimmen
     Client-ID und Secret: „Client-Zugang angenommen“), dann dasselbe mit
     einem **erfundenen Secret** (das muss Authentik ablehnen – nimmt es
     beide gleich, prüft es kein Secret: Client type *Public* oder, ab
     2026.5, der Grant-Typ *Authorization Code* fehlt am Provider) und
     zuletzt mit einem erfundenen Code und der **Rückruf-Adresse**
     („Rückruf-Adresse angenommen“ – sonst ist sie unter *Redirect URIs*
     nicht genau so eingetragen). Ohne `app.url` entfällt der letzte
     Schritt; das Secret wird trotzdem geprüft. Andere Anbieter prüfen in
     anderer Reihenfolge (Keycloak, Authelia, Ory Hydra und Duende
     vergleichen die Rückruf-Adresse am Token-Endpunkt nur mit der des
     Codes, Gitea antwortet auf alles gleich): „Rückruf-Adresse angenommen“
     gibt es nur bei Authentik, was sich sonst nicht prüfen lässt, steht als
     Hinweis da und zeigt sich bei der ersten Anmeldung. Im Log von
     Authentik erscheint die Gegenprobe als Warnung „Invalid client
     secret“. Das Ergebnis steht unter „Letzte Prüfung“.
   - **Einschalten** prüft noch einmal und schaltet nur bei Erfolg ein. Ab
     dann steht auf der Anmeldeseite „Mit Authentik anmelden“.
3. Oder auf der Kommandozeile – das Secret **nur über die Standardeingabe**,
   nie als Argument, und als Anwendungsbenutzer (als root bricht
   `bin/power` ab):

   ```bash
   cd /opt/powermanagement
   printf '%s' "$SECRET" | runuser -u www-data -- php bin/power sso:einrichten https://auth.example.com/application/o/powermanagement/ <client-id>
   runuser -u www-data -- php bin/power sso:pruefen
   runuser -u www-data -- php bin/power sso:an
   ```

![System → Anmeldung (SSO): Zustand mit letzter Prüfung, Verbindung, Gruppen → Rollen, Anmeldeanfragen](bilder/sso-einstellungen.png)

**Optionen** (Karte „Anmeldung & Konten“):

| Option | Vorgabe | Bedeutung |
|---|---|---|
| Scopes | `openid profile email` | höchstens 8; `openid` muss dabei sein, `offline_access` nie |
| Gruppen-Claim | `groups` | oder `entitlements`, `roles` |
| Pflichtgruppen | leer | Personal muss in mindestens einer sein; leer = keine Prüfung hier (dann in Authentik binden, wer hinein darf) |
| Unbekannte automatisch anlegen | aus | siehe [Konten verbinden](#konten-verbinden) |
| Vorhandene Konten über den Benutzernamen verknüpfen | aus | siehe [unten](#vorhandene-konten-über-den-benutzernamen-verknüpfen) – nur einschalten, wenn in Authentik niemand seinen Benutzernamen selbst wählen oder ändern kann |
| Rücksprung nach dem Abmelden eingetragen | aus | nur anhaken, wenn die Redirect-URI vom Typ *Post Logout* in Authentik steht |
| Konten ohne SSO-Anmeldung deaktivieren nach … Tagen | 0 (nie) | die Wartung deaktiviert Konten „nur über SSO“, die sich so lange nicht angemeldet haben |

**Nur in `config/config.php`** (bestimmt, wohin das Secret geht – darum nie
aus der Oberfläche):

```php
'sso' => [
    // Ohne Hairpin-NAT: die Verbindung geht an 10.20.0.20:443, Name, SNI und
    // Zertifikatsprüfung bleiben auth.example.com (curl CONNECT_TO).
    'verbinden_ueber' => 'auth.example.com:443:10.20.0.20:443',
    // Eigene CA für Authentik (interne CA). Unter PHP-FPM nur im Programmordner (open_basedir).
    'ca_datei' => '/opt/powermanagement/config/authentik-ca.pem',
],
```

Beides braucht `php-curl`. Host und Port vorn in `verbinden_ueber` müssen
die des Ausstellers sein; was nicht taugt, nennt „Verbindung prüfen“ (und
schaltet dann nicht ein).

## Konten verbinden

Ein Konto hier gehört zu einer Anmeldung dort nur über **Aussteller und
Subjekt** (`iss` + `sub`) – laut OpenID Connect die einzigen beständigen
Angaben. **Die E-Mail-Adresse verknüpft nie von selbst, der Benutzername
nur mit einer eigenen Option** ([unten](#vorhandene-konten-über-den-benutzernamen-verknüpfen),
Vorgabe aus) und nur beim ersten Anmelden: Wer bei Authentik seinen Namen
oder seine Adresse ändern kann (oder sie jemandem gleich wählt), übernähme
sonst ein Konto hier. Authentik setzt `email_verified` ohnehin auf `false`.

Drei Wege (dazu, wenn eingeschaltet, der [Benutzername](#vorhandene-konten-über-den-benutzernamen-verknüpfen)):

1. **Selbst im Profil**: Wer mit Kennwort angemeldet ist, gibt unter
   *Profil → Anmeldung über Authentik* sein **Kennwort noch einmal** ein,
   tippt auf **Mit Authentik verbinden**, dann (innerhalb von fünf Minuten)
   auf **Weiter zu Authentik** und meldet sich dort einmal neu an. Danach
   geht die Anmeldung auch darüber. Das Kennwort verlangt PowerManagement,
   weil eine offene Sitzung allein nicht reicht: Wer an einem liegen
   gelassenen Tablet säße, hängte sonst seine eigene Anmeldung bei Authentik
   dauerhaft an das fremde Konto. Fünf falsche Kennwörter bremsen das
   Verbinden dieses Kontos (wie die Anmeldung, `security.lockout_*`).
2. **Anmeldeanfrage**: Meldet sich jemand an, den PowerManagement nicht
   kennt, steht dort „Für diese Anmeldung gibt es hier noch kein Konto …“,
   und unter *System → Anmeldung (SSO) → Anmeldeanfragen* erscheint eine
   Zeile mit Name, E-Mail (mit „bestätigt“, wenn Authentik es sagt),
   Gruppen und Zeitpunkt. Die Verwaltung (Recht „Benutzer verwalten“)
   **verknüpft** sie mit einem vorhandenen Konto (vorgeschlagen wird ein
   Konto gleichen Namens oder gleicher bestätigter E-Mail – nur als
   Vorauswahl), legt ein **neues Konto** an (nur Rollen, die sie selbst
   vergeben darf; das Konto meldet sich nur über SSO an) oder **verwirft**
   sie. Gespeichert sind nur die geprüften Angaben aus dem Token; die
   Werte kommen beim Freischalten aus dieser Zeile, nie aus dem Browser.
   Nach 30 Tagen räumt die Wartung eine Anfrage weg, höchstens 200 stehen da.
3. **Automatisch anlegen** (Option, Vorgabe aus): Wer über eine zugeordnete
   Gruppe eine Rolle bekäme, bekommt beim ersten Mal ein Konto – ohne
   Kennwort, „nur über SSO“, mit dem Benutzernamen von dort. Ist der Name
   hier schon vergeben (ohne Groß/Klein) oder ungültig, wird es eine
   Anfrage. Ohne zugeordnete Gruppe auch.

Lösen geht im Profil (nicht für Konten „nur über SSO“) und in der
Benutzerverwaltung bzw. unter *Verknüpfte Konten* („Lösen“, „Sitzungen
beenden“). Ein gelöstes Konto verknüpft die Option „über den
Benutzernamen“ nie wieder von selbst, nur noch ein Mensch (siehe unten).
Kundenzugänge mit Kennwort werden nie verknüpft – auch nicht per
Freischaltung.

## Vorhandene Konten über den Benutzernamen verknüpfen

Gibt es hier schon Konten für dieselben Leute, die sich nun über Authentik
anmelden sollen, braucht es ohne diese Option für jedes eine Freischaltung
(oder „Verbinden“ im Profil). Mit der Option (Karte **Anmeldung &
Konten**, Vorgabe **aus**) verknüpft PowerManagement eine Anmeldung, die es
noch nicht kennt, beim **ersten** Anmelden selbst mit dem Konto, das genau
so heißt wie der Benutzername bei Authentik (`preferred_username`, ohne
Groß/Klein). Ab dann zählen nur noch Aussteller und Subjekt: Eine spätere
Umbenennung in Authentik ändert nichts, und wer sich dort später so nennt,
bekommt das Konto nie – auch nicht, nachdem die Verknüpfung hier gelöst
wurde (Bedingung 3).

> **Nur einschalten, wenn in Authentik niemand seinen Benutzernamen selbst
> wählen oder ändern kann** – unter *System → Einstellungen* „Benutzern
> erlauben, ihren Benutzernamen zu ändern“ aus, und keine
> Selbstregistrierung (Enrollment), in der man den Namen frei wählt. Sonst
> übernimmt, wer sich dort wie ein Konto hier nennt, dieses Konto. Wer in
> Authentik Benutzer anlegt oder umbenennt, vergibt damit Konten hier – das
> gehört in dieselben Hände wie die Benutzerverwaltung hier.
> **Verwaltungskonten** verknüpft die Option nur mit „Verwaltung per SSO“.

Verknüpft wird nur, wenn **alles** gilt – sonst geht es weiter wie ohne
die Option (automatisch anlegen bzw. Anmeldeanfrage):

1. Der Benutzername dort ist nicht leer und passt **genau** zu **genau
   einem** Konto hier (ohne Groß/Klein; keine Ähnlichkeit, nie über die
   E-Mail-Adresse).
2. Es ist ein Konto des Personals – **nie ein Kundenzugang** – und aktiv und
   in seinem Zeitraum.
3. Es ist noch mit **keiner** Anmeldung verknüpft (bei keinem Aussteller),
   und seine Verknüpfung wurde **nie gelöst**: Lösen (Benutzerverwaltung,
   *Verknüpfte Konten*, Profil, `sso:loesen`) trennt eine Anmeldung dort
   vom Konto hier – danach verknüpft es nur noch ein Mensch (Freischaltung,
   Verbinden im Profil, Kommandozeile). Die Meldung beim Lösen und das
   Formular des Kontos sagen es. Lösungen von vor diesem Stand trägt
   Migration 022 aus dem Audit (`sso.geloest`) nach – soweit das Audit sie
   noch hat (die Wartung löscht es nach 400 Tagen; SSO gibt es seit
   Migration 017).
4. Die Anmeldung ist in **keiner Kundengruppe** (auch nicht, solange
   „Kundenzugänge über Gruppen“ aus ist) – eine Kundengruppe verknüpft nie
   ein Konto des Personals.
5. Ein Konto mit Verwaltungsrechten (wie bei „Verwaltung per SSO“, auch
   über eine Rolle, die erst später gilt) nur mit „Verwaltung per SSO“.
6. Es ist **nicht der letzte Notzugang** – auch nicht, solange „nur SSO“
   aus ist.
7. Hat das Konto hier eine E-Mail-Adresse und meldet Authentik eine
   **bestätigte** (`email_verified`), müssen beide gleich sein (ohne
   Groß/Klein). Fehlt eine davon, entscheidet der Name allein.

Danach gelten alle Schranken der Anmeldung wie für ein schon verknüpftes
Konto (Pflichtgruppe, „Verwaltung per SSO“, zweiter Faktor …). Scheitert
eine, ist auch die Verknüpfung nicht gespeichert. Gelingt es, steht nach
der Anmeldung „Über den Benutzernamen mit dem Konto „…“ verknüpft“, im
Audit `sso.verknuepft` mit Weg `benutzername` (nur IDs), unter *Verknüpfte
Konten* der Weg „über den Benutzernamen“; eine offene Anmeldeanfrage dazu
ist weg. Rollen aus Gruppen kommen wie bei jeder Anmeldung dazu.

Gibt es ein Konto gleichen Namens, aber eine Bedingung fehlt, wird es eine
**Anmeldeanfrage** mit dem Grund „nicht über den Benutzernamen verknüpft“;
die Liste der Anfragen sagt beim Vorschlag, warum (etwa „das Konto gleichen
Namens ist der letzte Notzugang – erst einen weiteren anlegen“) – oder dass
die nächste Anmeldung es inzwischen selbst verknüpft. Die Person beim
Anmelden liest nur „Für diese Anmeldung gibt es hier noch kein Konto …“ –
über die Konten hier erfährt sie nichts. Verbinden im Profil und Bestätigen
nutzen den Namen nie; während eines Updates wird nichts verknüpft.

Die Option gilt **nur für den Anmeldedienst, für den sie eingeschaltet
wurde** (Aussteller und Client-ID): Eine neue Verbindung schaltet sie aus –
im Formular *Verbindung*, auf der Kommandozeile (`sso:einrichten`), mit
„In Authentik einrichten“ und beim Trennen –, mit Meldung und im Audit.
Das gilt auch, wenn umstellt, wer nur „Anmeldung über SSO einrichten“
hat: Die Vorbedingung oben gilt für den bisherigen Anmeldedienst. Danach
wieder einschalten nur unter „Anmeldung & Konten“ mit den Rechten unten.
Ändert sich die Verbindung an der Oberfläche vorbei, wirkt die Option
nicht.

**Einschalten** darf nur, wer **alle Rechte** hat – wie „Verwaltung per
SSO“: Die Option verknüpft auch Konten, die erst später angelegt werden
oder mehr Rechte bekommen; eine Prüfung der Konten im Augenblick des
Einschaltens gälte für sie nicht. Eingeschaltet wird nur für die
Verbindung, die die Seite beim Laden zeigte (das Formular trägt ihren
Stand); hat sich die Verbindung inzwischen geändert, wird nichts
gespeichert („Seite neu laden“). Die Meldung und das Audit nennen den
Aussteller, für den die Option dann gilt. **Ausschalten** darf jeder mit
„Anmeldung über SSO einrichten“; schon verknüpfte Konten bleiben dabei
verknüpft.

## Gruppen → Rollen

Unter **Gruppen → Rollen** wird je Gruppe eine Rolle zugeordnet, etwa
`pm-planung` → *Stromplanung*, `pm-technik` → *Elektrotechnik vor Ort*.

- Bei jeder Anmeldung über SSO setzt PowerManagement die Rollen aus den
  Gruppen **neu**: Gruppe dazu → Rolle dazu, Gruppe weg → Rolle weg. Sie
  gelten bis zum Ende dieser Sitzung (höchstens `security.max_session`,
  ohne sie 12 Stunden) und stehen in der Benutzerverwaltung ausgegraut als
  „über Gruppe“. Eine Anmeldung **mit Kennwort** entfernt sie.
- Rollen, die jemand **von Hand** hat, bleiben unberührt.
- **Freigaben kommen nie aus Gruppen.** Wer eine Gruppe nur für bestimmte
  Standorte will, legt dafür eine eigene Rolle an und gibt *der Rolle* die
  Freigaben ([rechte.md](rechte.md#rollen-aus-authentik-gruppen)).
- Zuordnen darf nur, wer die Rolle selbst vergeben dürfte (dazu
  „Benutzer verwalten“). Rollen mit Verwaltungsrechten nur mit
  „Verwaltung per SSO“ (siehe unten).
- **Wer in Authentik Gruppen pflegt, vergibt damit Rollen hier.** Die
  Gruppen-Verwaltung in Authentik gehört deshalb in dieselben Hände wie die
  Benutzerverwaltung hier.

## Kunden über Authentik

Die **Vorgabe ist aus**: Kundenzugänge melden sich mit Benutzername und
Kennwort an ([kundenbereich.md](kundenbereich.md)). Wer Kunden in seinem
Authentik hat, kann es in der Karte **Kunden** einschalten (Recht „Kunden
pflegen“ zusätzlich zu `sso.manage`):

- Je Kunde eine **Kundengruppe**, etwa `pm-kunde-muster-events` → *Muster
  Events GmbH & Co. KG*. Wer in genau einer Kundengruppe ist, bekommt bei
  der ersten Anmeldung einen **Kundenzugang dieses Kunden** – ohne Kennwort,
  ohne Rolle, nur über SSO; danach meldet er sich darüber an und landet im
  Kundenbereich. Was er sieht, regeln wie immer die Freigaben am Kunden.
- Zuordnen und einschalten darf nur, wer die Zugänge dieses Kunden selbst
  ausgeben dürfte („Kunden pflegen“ und alles sehen, was der Kunde sieht).
- Abgelehnt werden: zwei Kundengruppen (`kunden_mehrere`), Kunden- und
  Personalgruppe zugleich (`gemischt`), ein beendeter Kunde
  (`kunde_inaktiv`), eine Kundengruppe eines anderen Kunden als beim
  ersten Mal (`kunde_abweichend` – der Kunde eines Zugangs ändert sich nie
  von selbst; die Verwaltung löscht den Zugang, die nächste Anmeldung legt
  ihn beim neuen Kunden an).
- Ein **lokaler** Kundenzugang (mit Kennwort) wird nie mit einer SSO-Anmeldung
  verknüpft, und eine Anmeldeanfrage aus einer Kundengruppe wird nie ein
  Konto des Personals.
- Ausschalten lässt die Kundengruppen stehen, beendet aber die laufenden
  SSO-Sitzungen der Kundenzugänge; sie kommen erst nach dem Wiedereinschalten
  wieder herein („Kundenzugänge über den Anmeldedienst sind hier
  ausgeschaltet“, `kunden_aus`). Eine Kundengruppe entfernen beendet die
  SSO-Sitzungen dieses Kunden sofort.

**Restrisiko**: Wer in Authentik einen Kunden in die falsche Gruppe legt,
gibt ihm hier die Sicht dieses Kunden. Darum: genau eine Gruppe je Kunde,
keine Mischung, und die Gruppen in Authentik nur von der Verwaltung pflegen.

## Verwaltung per SSO, zweiter Faktor, nur SSO, Notzugang

Diese Schalter (Karte **Schutz**) ändert nur, wer **alle Rechte** hat.

- **Verwaltung per SSO** (Vorgabe aus): Konten mit Verwaltungsrechten
  (alle Rechte, „Benutzer verwalten“, „Einstellungen“, „Anmeldung über
  SSO“, „Schnittstelle“, „PowerManagement aktualisieren“) melden sich **nur mit Kennwort** an, und Rollen mit
  solchen Rechten lassen sich keiner Gruppe zuordnen – sonst beherrschte,
  wer Authentik beherrscht, auch PowerManagement. Ausschalten beendet ihre
  SSO-Sitzungen und entfernt solche Rollen aus Gruppen sofort.
- **Zweiter Faktor für Verwaltungskonten** (Vorgabe aus): dann nur, wenn
  Authentik `amr` mit `mfa` (oder `sc`) meldet. Aus einer SSO-Sitzung ohne
  zweiten Faktor lässt sich das nicht einschalten – die eigene Sitzung
  endete sonst sofort.
- **Nur SSO**: Verknüpfte Konten melden sich nur noch über Authentik an;
  eine laufende Kennwort-Sitzung eines verknüpften Kontos endet mit der
  nächsten Anfrage. Konten ohne Verknüpfung (Kundenzugänge mit Kennwort,
  der Notzugang) bleiben bei Benutzername und Kennwort – auf der
  Anmeldeseite liegt das Kennwortformular dann eingeklappt unter dem Knopf
  („Mit Benutzername und Kennwort (Kunden, Notzugang)“). Einzelne Konten
  lassen sich in der Benutzerverwaltung auch ohne den globalen Schalter auf
  „nur über SSO“ stellen. Einschalten geht nur:
  - aus einer Sitzung, die selbst über SSO angemeldet ist (es geht also),
  - mit „Verwaltung per SSO“ und einer erfolgreichen letzten Prüfung,
  - mit mindestens einem **Notzugang** ohne Enddatum,
  - mit eingetipptem „nur SSO“.
- **Notzugang** ist kein eigener Schalter, sondern abgeleitet: ein aktives
  Konto mit allen Rechten, das mit keiner Anmeldung verknüpft ist und nicht
  „nur über SSO“. Anlegen:

  ```bash
  cd /opt/powermanagement
  runuser -u www-data -- php bin/power user:add notfall admin
  ```

  Nie verknüpfen, das Kennwort offline verwahren. Seine Anmeldung ist
  laut: Hinweis auf jeder Seite, Weg `notzugang` im Audit, ein Eintrag im
  Fehlerprotokoll. Den **letzten** Notzugang zu verknüpfen, zu
  deaktivieren, zu löschen, ihm alle Rechte zu nehmen oder ein Enddatum zu
  geben (am Konto oder an seiner Rolle) wird abgelehnt, solange „nur SSO“
  an ist. Als „letzter“ zählt er, solange es keinen anderen Notzugang
  **ohne Enddatum** gibt – ein befristeter verschwindet an seinem Tag still.
- **Notausgang**, wenn niemand mehr hereinkommt (Authentik weg, Notzugang
  verloren):

  ```bash
  cd /opt/powermanagement
  runuser -u www-data -- php bin/power sso:aus --nur-sso     # nur „nur SSO“ aus – SSO bleibt an
  runuser -u www-data -- php bin/power sso:aus               # SSO ganz aus
  runuser -u www-data -- php bin/power user:password <name> <kennwort>
  ```

Fällt Authentik aus, öffnet das nie still die Kennwort-Anmeldung – dafür
gibt es Notzugang und Notausgang.

## Abmelden

- **Abmelden** beendet die Sitzung hier wie bisher. War sie über SSO – oder
  wurde in ihr über Authentik bestätigt oder verbunden (dann ist im Browser
  ebenfalls eine Sitzung bei Authentik offen) –, kommt danach eine
  Zwischenseite: „Sie sind hier abgemeldet. Bei Authentik
  sind Sie womöglich noch angemeldet“ – mit **Auch bei Authentik abmelden**
  (ein Link zum `end_session_endpoint` von Authentik, mit Rücksprung zur
  Anmeldeseite, wenn er eingetragen ist). Neu laden führt zur Anmeldeseite.
- **Geteilte Tablets**: Die nächste SSO-Anmeldung in diesem Browser
  verlangt bei Authentik eine neue Anmeldung (`prompt=login`, 12 Stunden
  lang) – so meldet ein Tipp nicht still den Vorgänger an. Das gilt auch,
  wenn ein Bestätigen oder Verbinden erst nach der Anmeldung bei Authentik
  scheiterte (eine andere Person, ohne zweiten Faktor, während eines
  Updates); nur die Zwischenseite fehlt dann, ihr Link braucht das ID-Token
  einer gelungenen Anmeldung. Für Tablets am Stand empfiehlt sich in
  Authentik der Invalidation flow `default-invalidation-flow`.
- **Restrisiko Kundenmodus**: Während ein Kunde am Tablet unterschreibt, ist
  im Browser womöglich eine Sitzung bei Authentik offen. Über die
  Anmeldeseite von Authentik käme er in dessen Portal. Für Kiosk-Tablets
  eine kurze Sitzungsdauer in Authentik oder einen Kiosk-Browser nutzen.
- Abmelden aus Authentik heraus (Back-Channel-Logout) gibt es noch nicht;
  eine Sitzung über SSO endet spätestens nach `security.max_session` (ohne
  sie 12 Stunden), beim Ausschalten, beim Lösen, mit „Sitzungen beenden“
  und wenn das Konto hier deaktiviert wird.

## Bestätigen über Authentik

Wo PowerManagement das Kennwort noch einmal verlangt, geht das für Konten
„nur über SSO“ über Authentik – mit neuer Anmeldung dort (`prompt=login`,
`max_age=0`), frischem Anmeldezeitpunkt und **derselben Person** wie in der
Sitzung:

- **Kundenmodus entsperren** (Übergabeberichte): „Mit Authentik entsperren“
  statt des Kennwortfelds. Meldet sich dort jemand anderes an, bleibt das
  Gerät gesperrt, und es zählt als Fehlversuch (ab fünf wird gebremst).
- **Token anzeigen** (Schnittstelle): „Mit Authentik bestätigen“, danach
  einmal „Token jetzt anzeigen“.

Eine Bestätigung gilt einmal und fünf Minuten lang, nur für diesen Zweck
und dieses Konto. Für Verwaltungskonten gilt dieselbe Schranke wie bei der
Anmeldung (nur mit „Verwaltung per SSO“, mit der MFA-Pflicht nur mit
zweitem Faktor). Fehlversuche stehen im Audit als
`auth.bestaetigung_fehlversuch` mit dem Zweck (`kundenmodus:<id>`,
`token:<id>`, `verbinden` für ein falsches Kennwort beim Verbinden). Ignoriert der Anbieter die neue Anmeldung, wird nie still
bestätigt („Der Anmeldedienst hat nicht neu angemeldet“).

## Kommandozeile

Auf einer Installation als Anwendungsbenutzer:
`cd /opt/powermanagement && runuser -u www-data -- php bin/power sso:…`.
Als root bricht `bin/power` ab, solange `storage/` nicht root gehört (außer
`hilfe`) – sonst gehörten Datenbank und Log danach root.

```text
bin/power sso:zustand                        Verbindung, Schlüssel, Schalter, Verknüpfungen, Anfragen, Notzugänge – ohne Secret
bin/power sso:pruefen                        Verbindung frisch prüfen; Exit 1 bei einem Fehler
bin/power sso:einrichten <aussteller> <client-id> [--name=Authentik]
                                             Secret nur von der Standardeingabe (printf '%s' "$SECRET" | …); schaltet nicht ein
bin/power sso:an                             frisch prüfen und nur bei Erfolg einschalten
bin/power sso:aus [--nur-sso]                ausschalten bzw. nur „nur SSO“ aus (Notausgang)
bin/power sso:verknuepfungen [<benutzer>]    verknüpfte Konten: Weg, Name dort, zuletzt, Subjekt gekürzt
bin/power sso:loesen <benutzer> --ja         Verknüpfung lösen (beendet dessen SSO-Sitzungen)
bin/power sso:aussteller-umstellen <neu> --ja
                                             Verknüpfungen auf einen neuen Aussteller derselben Authentik-Installation
bin/power pruefen                            mit SSO: „SSO: OK – <Issuer>, n Schlüssel, Client-Zugang angenommen“
bin/power wartung                            abgelaufene Rollen aus Gruppen und alte Anfragen weg, inaktive Konten „nur über SSO“ deaktivieren
```

**Aussteller umstellen** nur, wenn sich der Issuer **derselben**
Authentik-Installation ändert (neuer Slug, anderer Issuer-Modus): Das
Subjekt „hashed user ID“ gilt dort installationsweit. Bei einem anderen
Anmeldedienst gehörten die Konten danach womöglich fremden Personen – dort
lösen und neu verbinden (ein gelöstes Konto verknüpft „Vorhandene Konten
über den Benutzernamen verknüpfen“ nie wieder von selbst, und eine neue
Verbindung schaltet die Option ohnehin aus). Ändert sich der Aussteller unter *Verbindung*,
nennen Seite und `sso:zustand` die Verknüpfungen, die nun nicht mehr
gelten.

Die Kommandozeile hat volles Vertrauen (wie `user:password`); im Audit steht
sie als `cli`.

## Während eines Updates

Solange ein Update läuft (von der Sicherung bis zur Prüfung, meist 1–3
Minuten; *System → Update*), nimmt PowerManagement keine Änderungen an. Für
SSO heißt das:

- **Anmelden über Authentik** geht in dieser Zeit nicht: Der Knopf führt
  zurück zur Anmeldeseite mit „Gerade wird das System aktualisiert – die
  Anmeldung über Authentik ist in etwa einer Minute wieder möglich“, ohne
  erst zu Authentik zu schicken. Wer schon bei Authentik war, als das Update
  begann, kommt mit demselben Hinweis zurück; danach einfach noch einmal
  anmelden (der alte Rückruf gilt nicht mehr). Ein Rückruf, der beim Beginn
  des Updates noch auf Authentik wartet, kommt ebenfalls mit dem Hinweis
  zurück; nur einer, der da schon schreibt, wird noch fertig (darauf wartet
  das Update, bevor es sichert).
- Geschrieben wird dabei nichts: kein Konto, keine Verknüpfung, keine
  Anmeldeanfrage, keine Rollen aus Gruppen, kein Fehlversuch und kein Eintrag
  im Audit. Ein Zurückrollen spielte sonst die Sicherung zurück – ein eben
  angelegtes Konto wäre weg, eine Anfrage verschwunden, Rollen aus Gruppen
  stünden mit dem Ende der vorigen Sitzung da.
- **Verbinden** und **Bestätigen** (Kundenmodus entsperren, Token anzeigen)
  melden dasselbe; der Kundenmodus bleibt an, ein eben bestätigtes Kennwort
  fürs Verbinden gilt danach noch (fünf Minuten). Wer sich dabei schon bei
  Authentik angemeldet hat, bleibt es dort: Abmelden hier verlangt danach in
  diesem Browser eine neue Anmeldung bei Authentik (siehe *Abmelden*).
- Die **Anmeldung mit Kennwort** (Notzugang, Kundenzugänge, Konten ohne „nur
  SSO“), das **Abmelden** – auch der Link zum Abmelden bei Authentik – und
  alles Lesen gehen weiter; laufende SSO-Sitzungen bleiben angemeldet.
  *System → Anmeldung (SSO)* lässt sich ansehen, aber nicht ändern.
- Einstellungen, Verknüpfungen und das verschlüsselte Client-Secret stehen in
  der Datenbank und sind damit Teil der Sicherung: Ein Zurückrollen bringt
  sie so zurück, wie sie vor dem Update waren. Migration 017 (SSO) läuft wie
  jede andere nach der Sicherung.
- Die automatischen Updates verschiebt SSO nie: Eine Anmeldung dauert
  Sekunden und lässt sich wiederholen, Sitzungen überstehen den Neustart der
  Dienste, und Authentik selbst ändert sich dabei nicht.

## Fehlersuche

Die Meldung nennt den Grund; im Audit steht er als
`auth.sso_fehlgeschlagen` mit `grund` und `zweck`, im Log
(`storage/logs/app.log`) Schritt, Status und Dauer – nie Code, Token oder
Secret.

| Meldung (Code) | Ursache | Abhilfe |
|---|---|---|
| Der Aussteller im Token passt nicht (`iss`, `discovery`) | Proxy ohne `Host`/`X-Forwarded-Proto`, Issuer ohne „/“, interne Adresse eingetragen | Proxy-Kopfzeilen setzen, Issuer genau kopieren |
| Discovery nicht gefunden (`discovery`) | Issuer-Modus „Same identifier for all providers“, Tippfehler im Slug | Issuer-Modus auf den Standard, Issuer kopieren |
| Der Anmeldedienst leitet um (`discovery`) | Issuer mit http statt https, ohne „/“ | Issuer genau so, wie Authentik ihn nennt |
| Der Anmeldedienst ist nicht erreichbar | DNS, Firewall, kein Hairpin-NAT, interne CA | ausgehendes HTTPS erlauben, `sso.verbinden_ueber`, `sso.ca_datei` |
| Authentik signiert ohne Schlüssel (HS256) – Signing Key wählen (`discovery`, `alg`) | kein Signing Key | in Authentik ein Zertifikat wählen, „Verbindung prüfen“ |
| Client-ID oder Secret falsch (`token`, Prüfung) | Secret falsch oder in Authentik neu erzeugt | neu eintragen |
| Die Rückruf-Adresse … ist beim Anmeldedienst nicht eingetragen (Prüfung) | in Authentik unter *Redirect URIs* fehlt sie oder steht anders (http, „/“ am Ende, anderer Host, Regex) | Adresse aus *System → Anmeldung (SSO)* kopieren, *Strict* |
| In config/config.php fehlt app.url (Prüfung) | `app.url` leer – die Installation setzt sie nicht | `'url' => 'https://…'` im Block `app` ([Einrichtung hier](#einrichtung-hier), Schritt 1) |
| Der Anmeldedienst prüft das Secret nicht (Probe und Gegenprobe mit erfundenem Secret: invalid_grant) (Prüfung) | am Provider Client type *Public*, oder (ab Authentik 2026.5) Grant-Typ *Authorization Code* nicht angehakt | Client type *Confidential*; Grant-Typ anhaken – mit API-Token ergänzt „Verbindung prüfen“ ihn selbst |
| Client-Zugang nicht abgelehnt (Prüfung) | der Anbieter antwortet mit dem echten Secret genauso wie auf ein erfundenes (Gitea) – bewiesen ist nichts | nichts – ob das Secret stimmt, zeigt die erste Anmeldung |
| Hinweis: Ob das Secret stimmt, prüft „Verbindung prüfen“ … erst mit app.url (Prüfung) | `app.url` fehlt, und der Anbieter lehnt ein erfundenes Secret ohne Code nicht als solches ab | `app.url` setzen, noch einmal prüfen |
| Hinweis: Auch ein erfundenes Secret lehnt der Anmeldedienst nicht als solches ab (Prüfung) | kein Authentik (Gitea antwortet auf alles gleich), oder ein Anbieter, der fehlende Angaben vor dem Secret beanstandet | nichts – ob das Secret stimmt, zeigt die erste Anmeldung |
| Client-ID oder Secret falsch (HTTP 401 …) (Prüfung) | kein Authentik (Keycloak, Kanidm melden ein falsches Secret so) | Secret beim Anmeldedienst nachsehen, neu eintragen |
| Hinweis: Die Rückruf-Adresse lässt sich … nicht prüfen (Prüfung) | kein Authentik: der Anbieter vergleicht sie am Token-Endpunkt nur mit der des Codes (Keycloak, Authelia, Ory Hydra, Duende) oder antwortet auf alles gleich (Gitea) | nichts – eine falsche Adresse zeigt die erste Anmeldung („Redirect URI“) |
| Der Anmeldedienst lehnt Client-ID, Secret oder die Rückruf-Adresse … ab (Prüfung) | wie oben, aber der Anbieter lässt die beiden nicht auseinanderhalten | Secret und *Redirect URIs* vergleichen |
| Anmeldecode nicht angenommen (`token`) | Rückruf-Adresse nicht *Strict* eingetragen, Grant fehlt, Code zu alt | Adresse aus *System → Anmeldung (SSO)* kopieren, Grant *Authorization Code* erlauben |
| Authentik verweigert den Zugriff (HTTP 403) – beim Einrichten | API-Token falsch, abgelaufen oder ohne Rechte | neues Token (Administrator oder Dienstkonto mit den Rechten oben) |
| In Authentik gibt es schon eine Anwendung „…“ | Slug belegt (auch von einer früheren Einrichtung von Hand) | dort löschen oder einen anderen Slug wählen |
| In Authentik gibt es schon einen Provider „Provider for …“ | Authentik lässt den Provider beim Löschen einer Anwendung stehen | den Provider dort löschen oder einen anderen Namen der Anwendung wählen |
| … kein Zertifikat mit privatem Schlüssel | *System → Certificates* leer | dort ein Zertifikat erzeugen (*Generate*) |
| Authentik leitet um / ist nicht erreichbar – beim Einrichten | Adresse mit http, Pfad oder interner Port; DNS, Firewall | die öffentliche https-Adresse ohne Pfad; `sso.verbinden_ueber` |
| authentik hat die Anmeldung abgebrochen: The request is otherwise malformed | Grant-Typ *Authorization Code* fehlt am Provider (Authentik 2026.5) | „Verbindung prüfen“ (mit Token) ergänzt ihn; sonst in Authentik am Provider anhaken |
| Die Uhr … geht falsch (`exp`, `iat`, `nbf`) | Zeitabweichung über 60 s | Zeitsynchronisation (chrony auf dem Host) |
| Das Anmeldetoken ist ungültig (`kid`, `signatur`) | Schlüssel in Authentik gewechselt | „Verbindung prüfen“ (lädt die Schlüssel neu) |
| Das Anmeldetoken ist ungültig (`alg`) | Signing Key in Authentik auf eine andere Art gewechselt (RSA ↔ EC) – die gespeicherte Discovery kennt das Verfahren noch nicht | geht meist von selbst: die Discovery wird dann einmal neu geholt (frühestens alle 5 Minuten); sonst „Verbindung prüfen“ |
| noch kein Konto (`kein_konto`, `name`) | unbekannt, Anlage aus oder Name hier vergeben | Anfrage freischalten |
| noch kein Konto (`name_…`, Grund „nicht über den Benutzernamen verknüpft“) | Option „über den Benutzernamen verknüpfen“ an, aber eine Bedingung fehlt – die Liste der Anfragen nennt sie | Anfrage freischalten oder die Bedingung beheben (dann verknüpft die nächste Anmeldung selbst) |
| Für PowerManagement fehlt die Gruppe (`pflichtgruppe`) | nicht in einer Pflichtgruppe | Gruppe in Authentik |
| Verwaltungskonten melden sich mit Kennwort an (`verwaltung`) | „Verwaltung per SSO“ aus | Kennwort nutzen oder Schalter |
| … verlangt einen zweiten Faktor (`mfa`) | Anmeldung ohne zweiten Faktor (auch nur Passkey) | MFA in Authentik |
| Kundenzugänge melden sich mit Benutzername und Kennwort an (`kunde_lokal`) | ein lokaler Kundenzugang gleichen Namens | mit Kennwort anmelden |
| Kundenzugänge über den Anmeldedienst sind ausgeschaltet (`kunden_aus`) | „Kunden“ aus | einschalten oder Zugang mit Kennwort |
| Kunden- und Personalgruppen zugleich (`gemischt`) | beides in Authentik | eine der Gruppen entfernen |
| Der Anmeldedienst hat nicht neu angemeldet (`nicht_neu`) | Anbieter übergeht `prompt=login` | Flow/Version prüfen |
| andere Person (`andere_person`) | beim Bestätigen hat sich jemand anderes angemeldet | als dieselbe Person bestätigen |
| abgelaufen oder schon benutzt (`state`) | über 10 Minuten, zweiter Tab, Zurück-Knopf | neu anmelden |
| Zu viele fehlgeschlagene Anmeldungen über SSO von dieser Adresse (`gebremst`) | Bremse je Adresse | die genannten Minuten abwarten (`security.lockout_minutes`) |
| … in einem anderen Fenster jemand an- oder abgemeldet (`sitzung`) | zwei Anmeldungen gleichzeitig im selben Browser | neu anmelden |

## Technik und Datenschutz

- **Ablauf**: Authorization Code mit PKCE (S256), `state` (einmalig, 10
  Minuten), `nonce`, `response_mode=query`. Der Code wird an der
  öffentlichen Adresse eingelöst (Client-Anmeldung *client_secret_basic*,
  sonst *client_secret_post*). Während PowerManagement auf Authentik wartet,
  hält es die Sitzung nicht.
- **ID-Token** wird immer ganz geprüft: Signatur RS256 oder ES256 über die
  Schlüssel des Anbieters (`kid`, Schlüsseltyp passend zum Verfahren,
  RSA ab 2048 Bit, EC P-256 – nie HS256 oder `none`), `iss` genau gleich,
  `aud` genau diese Client-ID, `azp`, `exp`/`iat`/`nbf` mit 60 Sekunden
  Spiel, `iat` höchstens 10 Minuten alt, `nonce`, `sub`; beim Verbinden und
  Bestätigen auch `auth_time`. Alle Adressen der Discovery müssen beim
  Aussteller liegen (gleiche Herkunft), Umleitungen werden nie verfolgt,
  Antworten höchstens 64 KiB.
- **Geheimnisse**: Das Client-Secret liegt verschlüsselt (`app.key`) und
  gilt nur für Aussteller + Client-ID. Code, Access-Token und ID-Token
  stehen nie in Log, Audit oder einer Antwort; das ID-Token liegt nur in der
  Sitzung, um beim Abmelden einmal als `id_token_hint` im Link zu stehen.
- **Benutzername**: Mit „Vorhandene Konten über den Benutzernamen
  verknüpfen“ entscheidet `preferred_username` einmal, beim ersten
  Anmelden – danach nur Aussteller und Subjekt; nie wieder nach dem Lösen
  (`users.sso_geloest_am`, Migration 022), nur für die Verbindung, für die
  die Option eingeschaltet wurde (`sso.verknuepfen_name_fuer`). Die E-Mail-Adresse
  verknüpft nie, sie kann eine Verknüpfung über den Namen nur verhindern.
- **Gespeichert** wird je Verknüpfung: Aussteller, Subjekt, Weg, der Name
  dort und die Gruppen der letzten Anmeldung (Anzeige), Zeitpunkte. Je
  Anmeldeanfrage: Name, E-Mail (mit „bestätigt“), Gruppen, Zahl und
  Zeitpunkte – höchstens 30 Tage. Beides geht mit dem Konto bzw. beim
  Freischalten/Verwerfen.
- **Bremse**: Fehlgeschlagene SSO-Anmeldungen zählen je Adresse mit den
  Grenzen der Kennwort-Bremse (`security.ip_attempts` in
  `security.lockout_minutes`), aber in einem eigenen Zähler. Gezählt wird
  erst ab einem gültigen `state` – unangemeldete Aufrufe des Rückrufs
  schreiben nichts ins Audit. Die Bremse `locked_until` eines Kontos (nach
  falschen Kennwörtern) sperrt seine SSO-Anmeldung nicht.
- **Zugriffslog**: `code` und `state` des Rückrufs stehen im Zugriffslog von
  nginx. Beide gelten genau einmal und nur mit dem PKCE-Verifier in der
  Sitzung – danach sind sie wertlos.
- **Schnittstelle**: Die API (`/api/v1`) nimmt keine OIDC-Tokens an. Ein
  Token an einem Konto „nur über SSO“ gilt, solange das Konto aktiv ist –
  für das Ausscheiden das Konto deaktivieren oder „Konten ohne
  SSO-Anmeldung deaktivieren nach … Tagen“ nutzen.
- **Prüfer-Qualifikation** (Übergabeberichte) kommt nie aus Gruppen; die
  Verwaltung trägt sie auch bei Konten aus SSO in der Benutzerverwaltung
  ein.

- **API von Authentik** (nur zum Einrichten, Prüfen und Trennen): nur eine
  feste Liste von Pfaden unter `/api/v3/`, nie eine Umleitung, höchstens
  512 KiB je Antwort, je Instanz nur ein Einrichten oder Trennen zur Zeit.
  Ins Log kommen nur Schritt, Status und Dauer, in Meldungen von Authentik
  nur Status, Feldnamen und eine gekürzte erste Meldung – nie Token,
  Secret oder der Rumpf der Antwort.

Nicht dabei: Back-Channel-Logout, Bindungen in Authentik anlegen,
OIDC-Tokens für `/api`, HS256/EdDSA/ES384 und verschlüsselte ID-Tokens.

## Prüfen

| Skript | prüft |
|---|---|
| `tests/sso.php` | ID-Token (RS256/ES256, `iss`/`aud`/`exp`/`iat`/`nonce`, `alg`-Verwechslung, Schlüsselwechsel), Discovery und Token-Proben in Stufen (Secret, Gegenprobe, Rückruf-Adresse; ohne app.url, Client type Public, ohne Grant-Typ, wie Keycloak, Gitea, Kanidm, fosite und Duende), Einstellungen, Verknüpfung über `iss`+`sub` (auch Groß/Klein), über den Benutzernamen nur mit der Option und allen Bedingungen (einschalten nur mit allen Rechten und dem Stand der Verbindung aus dem Formular, jede Bedingung einzeln, danach nur `iss`+`sub`, Prüfkette, Schreibsperre, eine neue Verbindung schaltet sie aus, nie wieder nach dem Lösen, auch frühere Lösungen aus dem Audit), Anfragen, automatische Konten, Gruppen → Rollen und Kunden, Prüfkette, Sitzung (auch Änderungen während des Wartens auf Authentik), nur SSO und Notzugang (auch Enddaten), Bestätigen (mit MFA-Pflicht; auch gescheitert zählt fürs Abmelden), Verwaltungsrechte (auch „PowerManagement aktualisieren“), Bremse, keine Geheimnisse, Kommandozeile, Wartung, `verbinden_ueber`/`ca_datei` mit echtem TLS, während eines Updates (nichts geschrieben, auch wenn das Update während des Wartens beginnt), Migration 017 nach der Sicherung und Zurückrollen, das Secret danach (eigene Instanz, OIDC-Attrappe) |
| `tests/sso-authentik.php` | Einrichten über die API von Authentik: Token verschlüsselt und an die Adresse gebunden, Provider und Anwendung wie verlangt, eine ganze Anmeldung danach, Fehlerfälle ohne Reste (auch Update und Änderung während des Wartens – das neue Token geht nie an die alte Adresse –, Doppelklick, feste Pfadliste), Prüfen ergänzt den Grant-Typ (nicht während eines Updates), Gruppen als Vorschläge, Trennen löscht nur Eigenes (auch keine Anwendung mit Backchannel-Providern), keine Geheimnisse, über HTTP mit CSRF und Recht (eigene Instanz, OIDC-Attrappe mit API, zwei PHP-Server) |
| `tests/sso-web.php` | im Browser-Ablauf: Anmeldung, `state` einmalig, Login-CSRF, HEAD verbraucht nichts, neue Sitzung, Abmelden mit `end_session`, Verbinden (erst das Kennwort), Anfrage, über den Benutzernamen verknüpfen (Warnung, Rechte, Hinweis in der Liste), Einstellungsseite, nur SSO, Bestätigen für Kundenmodus und Token, Kundenzugang, während eines Updates (Hinweise, nichts geschrieben, Abmelden danach mit `prompt=login`, danach neu) (eigene Instanz, zwei PHP-Server) |
| `tests/update.php` | `sso:*` als root abgelehnt (Wächter in `bin/power`), auch der Notausgang |
| `tests/sitzung.php` | Rückruf, Start, „Prüfen“ und „Einschalten“ halten die Sitzung nicht, während sie auf den Anmeldedienst warten |
