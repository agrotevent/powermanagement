-- Rentalmanagement statt Eventworx – nur lesend.
--
-- Eventworx ist abgeschaltet; Aufträge, Projekte und Kunden führt
-- Rentalmanagement (offene Schnittstelle /api/open/v1, App\Services\Rentalmanagement).
-- Hier nur, was dazukommt: Alte Eventworx-Spalten und -Tabellen (014, 016)
-- bleiben stehen – eingefrorene Übergabeberichte tragen kopf.eventworx im
-- Inhalt (inhalt_hash), und alte Verweise an Berichten, Kunden, Vorgängen und
-- Prüfnachweisen werden weiter angezeigt (nur Text, ohne Netz).
--
-- Merkliste: Rentalmanagement kennt keine Suche. Deshalb liest
-- PowerManagement Firmen, Projekte und Aufträge seitenweise (beim ersten Mal
-- alle, danach nur Geändertes) und sucht hier. Nur Geschäftsdaten – keine
-- Anschriften, keine Kontaktwege, keine Ansprechpartner (die kommen erst beim
-- Laden eines Projekts und stehen dann nur im Bericht, den jemand ausfüllt).
-- Die Merkliste gilt für genau eine Adresse und einen Schlüssel
-- (rental.merkliste_fuer); wechselt eines davon, wird sie geleert.
--
-- rm_id               Kennung in Rentalmanagement (Ganzzahl als Text)
-- fruehere_nummern    JSON-Liste früherer KO-Nummern zusammengeführter Kontakte
-- von, bis            Projekt: Ortsdatum JJJJ-MM-TT; Auftrag: Mietzeit in UTC
--                     (Rentalmanagement liefert Ortszeit Europe/Berlin mit „Z“)
-- geaendert_am        updated_at in Rentalmanagement (UTC)
CREATE TABLE rm_firmen (
    id {{PK}},
    rm_id VARCHAR(20) NOT NULL,
    nummer VARCHAR(64) NOT NULL DEFAULT '',
    fruehere_nummern {{JSON}} NULL,
    name VARCHAR(255) NOT NULL DEFAULT '',
    kunde {{BOOL}} NOT NULL DEFAULT 0,
    archiviert {{BOOL}} NOT NULL DEFAULT 0,
    geaendert_am {{TS}} NULL
){{ENGINE}}
;--split
CREATE UNIQUE INDEX idx_rm_firmen ON rm_firmen (rm_id)
;--split
CREATE TABLE rm_projekte (
    id {{PK}},
    rm_id VARCHAR(20) NOT NULL,
    nummer VARCHAR(64) NOT NULL DEFAULT '',
    titel VARCHAR(255) NOT NULL DEFAULT '',
    firma_id VARCHAR(20) NOT NULL DEFAULT '',
    stand VARCHAR(32) NOT NULL DEFAULT '',
    stand_text VARCHAR(64) NOT NULL DEFAULT '',
    von VARCHAR(10) NULL,
    bis VARCHAR(10) NULL,
    bestellnummer VARCHAR(64) NOT NULL DEFAULT '',
    archiviert {{BOOL}} NOT NULL DEFAULT 0,
    geaendert_am {{TS}} NULL
){{ENGINE}}
;--split
CREATE UNIQUE INDEX idx_rm_projekte ON rm_projekte (rm_id)
;--split
CREATE INDEX idx_rm_projekte_firma ON rm_projekte (firma_id)
;--split
CREATE TABLE rm_auftraege (
    id {{PK}},
    rm_id VARCHAR(20) NOT NULL,
    nummer VARCHAR(64) NOT NULL DEFAULT '',
    projekt_id VARCHAR(20) NOT NULL DEFAULT '',
    status VARCHAR(16) NOT NULL DEFAULT '',
    von {{TS}} NULL,
    bis {{TS}} NULL,
    referenz VARCHAR(190) NOT NULL DEFAULT '',
    geaendert_am {{TS}} NULL
){{ENGINE}}
;--split
CREATE UNIQUE INDEX idx_rm_auftraege ON rm_auftraege (rm_id)
;--split
CREATE INDEX idx_rm_auftraege_projekt ON rm_auftraege (projekt_id)
;--split
-- Übergabebericht ↔ Projekt in Rentalmanagement – außerhalb von inhalt und
-- inhalt_hash (wie ewx_*); beim Einfrieren kommt kopf.rental in den Inhalt.
-- Nur aus einem Projekt, das in dieser Sitzung geladen wurde.
-- rm_host       Adresse von Rentalmanagement beim Laden
-- rm_firma_id   Firma des Projekts (nur Vorschlag im Kundenbereich, nie automatisch)
ALTER TABLE berichte ADD COLUMN rm_host VARCHAR(190) NOT NULL DEFAULT ''
;--split
ALTER TABLE berichte ADD COLUMN rm_projekt_id VARCHAR(20) NOT NULL DEFAULT ''
;--split
ALTER TABLE berichte ADD COLUMN rm_nummer VARCHAR(64) NOT NULL DEFAULT ''
;--split
ALTER TABLE berichte ADD COLUMN rm_am {{TS}} NULL
;--split
ALTER TABLE berichte ADD COLUMN rm_firma_id VARCHAR(20) NOT NULL DEFAULT ''
;--split
CREATE INDEX idx_berichte_rm ON berichte (rm_host, rm_firma_id)
;--split
-- Kunde ↔ Firma in Rentalmanagement: eine Firma gehört höchstens einem
-- Kunden hier (NULL zählt nicht). rm_firma_name: der Name, den die Merkliste
-- beim Verknüpfen nannte (nur zur Kontrolle).
ALTER TABLE kunden ADD COLUMN rm_host VARCHAR(190) NOT NULL DEFAULT ''
;--split
ALTER TABLE kunden ADD COLUMN rm_firma_id VARCHAR(20) NULL
;--split
ALTER TABLE kunden ADD COLUMN rm_firma_name VARCHAR(255) NOT NULL DEFAULT ''
;--split
CREATE UNIQUE INDEX idx_kunden_rm ON kunden (rm_host, rm_firma_id)
;--split
-- Das Recht zieht um: wer Kundendaten aus Eventworx übernehmen durfte, darf es
-- jetzt aus Rentalmanagement (Neuinstallation: Permissions::standardRollen).
INSERT INTO role_permissions (role_id, permission) SELECT role_id, 'berichte.rental' FROM role_permissions WHERE permission = 'berichte.eventworx'
;--split
DELETE FROM role_permissions WHERE permission = 'berichte.eventworx'
;--split
-- Mandant und API-Token von Eventworx werden nicht mehr gebraucht – das Token
-- (verschlüsselt) soll nicht ungenutzt liegen bleiben.
DELETE FROM settings WHERE setting_key IN ('eventworx.host', 'eventworx.token_host', 'eventworx.token_enc')
