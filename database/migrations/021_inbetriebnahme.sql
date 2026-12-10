-- Inbetriebnahmeprotokolle „Stromerzeuger“: zweite Art Protokoll in berichte –
-- derselbe Lebenslauf wie der Übergabebericht (Entwurf, Prüfer-Unterschrift
-- friert ein, Kunde im Kundenmodus, PDF Byte für Byte, Korrektur als neue
-- Fassung, Aufbewahrung, Kundenbereich über kunde_id).
-- art  uebergabe (alle bisherigen, Vorgabe) | inbetriebnahme. Ein
--      Inbetriebnahmeprotokoll trägt die Art auch im Inhalt (inhalt.art, vom
--      inhalt_hash gedeckt); berichte:pruefen meldet eine Abweichung.
-- Nummern zählen gemeinsam (bericht_nummern; UNIQUE jahr/laufnr/fassung
-- bleibt): UB-2026-0042 und IB-2026-0042 gibt es nie beide.
ALTER TABLE berichte ADD COLUMN art VARCHAR(16) NOT NULL DEFAULT 'uebergabe'
;--split
-- Welche Generatoren ein Inbetriebnahmeprotokoll abdeckt – Index für „letzte
-- Inbetriebnahme“ an Anlage und Inventarstück und für die Lösch-Haken.
-- Maßgeblich ist der Inhalt (inhalt.aggregate[], Schlüssel z); diese Tabelle
-- folgt ihm in derselben Transaktion (nur Anlegen, Hinzufügen, Entfernen,
-- Korrektur). objekt_id/inventar_id werden NULL, wenn Anlage bzw. Stück
-- gelöscht werden. Ein Aggregat „von Hand“ hat beide NULL.
-- bericht_objekte bleibt den Übergabeberichten.
CREATE TABLE bericht_aggregate (
    id {{PK}},
    bericht_id INT NOT NULL,
    z VARCHAR(16) NOT NULL,
    objekt_id INT NULL,
    inventar_id INT NULL
){{ENGINE}}
;--split
CREATE UNIQUE INDEX idx_bericht_aggregate ON bericht_aggregate (bericht_id, z)
;--split
CREATE UNIQUE INDEX idx_bericht_aggregate_objekt ON bericht_aggregate (bericht_id, objekt_id)
;--split
CREATE UNIQUE INDEX idx_bericht_aggregate_inventar ON bericht_aggregate (bericht_id, inventar_id)
;--split
CREATE INDEX idx_bericht_aggregate_o ON bericht_aggregate (objekt_id)
;--split
CREATE INDEX idx_bericht_aggregate_i ON bericht_aggregate (inventar_id)
