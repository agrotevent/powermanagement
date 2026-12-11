-- Anmeldung über SSO: Wann die Verknüpfung eines Kontos zuletzt gelöst
-- wurde (Konten::loesen – Benutzerverwaltung, Profil, bin/power sso:loesen).
-- Ein Konto mit diesem Vermerk verknüpft „Vorhandene Konten über den
-- Benutzernamen verknüpfen“ (sso.verknuepfen_name) nie wieder von selbst –
-- nur noch von Hand (Anmeldeanfrage freischalten, Verbinden im Profil,
-- Kommandozeile). Sonst hieße Lösen bei eingeschalteter Option: Die nächste
-- Anmeldung mit diesem Namen bekommt das Konto sofort wieder. NULL = nicht
-- als gelöst bekannt.
ALTER TABLE users ADD COLUMN sso_geloest_am {{TS}} NULL
;--split
-- Was vor dieser Migration gelöst wurde, steht nur im Audit (sso.geloest,
-- target_type user, target_id = Konto-ID; seit 017): nachtragen, soweit das
-- Audit es noch hat (die Wartung löscht es nach 400 Tagen). Die Unterabfragen
-- lesen nicht aus users – so geht es auch unter MySQL (kein Fehler 1093).
-- Beide Seiten des Vergleichs per CAST in die Kollation der Verbindung:
-- unter MySQL 8 hat die Spalte utf8mb4_0900_ai_ci, die Verbindung
-- utf8mb4_general_ci – sonst Fehler 1267 („Illegal mix of collations“).
-- Ohne CAST vergliche MySQL über Zahlen (1292 bei Text in target_id).
UPDATE users SET sso_geloest_am = (SELECT MAX(a.created_at) FROM audit_log a
        WHERE a.action = 'sso.geloest' AND a.target_type = 'user' AND CAST(a.target_id AS CHAR) = CAST(users.id AS CHAR))
    WHERE EXISTS (SELECT 1 FROM audit_log a
        WHERE a.action = 'sso.geloest' AND a.target_type = 'user' AND CAST(a.target_id AS CHAR) = CAST(users.id AS CHAR))
