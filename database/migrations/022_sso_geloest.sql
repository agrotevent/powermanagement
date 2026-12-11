-- Anmeldung über SSO: Wann die Verknüpfung eines Kontos zuletzt gelöst
-- wurde (Konten::loesen – Benutzerverwaltung, Profil, bin/power sso:loesen).
-- Ein Konto mit diesem Vermerk verknüpft „Vorhandene Konten über den
-- Benutzernamen verknüpfen“ (sso.verknuepfen_name) nie wieder von selbst –
-- nur noch von Hand (Anmeldeanfrage freischalten, Verbinden im Profil,
-- Kommandozeile). Sonst hieße Lösen bei eingeschalteter Option: Die nächste
-- Anmeldung mit diesem Namen bekommt das Konto sofort wieder. NULL = nie
-- gelöst.
ALTER TABLE users ADD COLUMN sso_geloest_am {{TS}} NULL
