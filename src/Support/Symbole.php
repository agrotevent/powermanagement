<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Liniensymbole der Oberfläche des Personals – dieselbe Formensprache wie
 * in Rentalmanagement (public/js/ui.js dort): 24er-Raster, nur Striche in
 * currentColor (Farbe, Stärke und Größe setzt app.css über .symbol bzw.
 * .nav-symbol).
 *
 * Inline ausgeliefert, kein Sprite: kein weiterer Abruf, keine IDs im
 * Dokument. Die Pfade sind feste Zeichenketten aus dieser Datei, nie aus
 * einer Anfrage oder der Datenbank.
 *
 * Nur für das Personal (Navigation, Kopfleiste). Der Kundenbereich hat
 * eigene Symbole in seinem Layout und nutzt diese Liste nie – er teilt
 * nichts mit den Seiten des Personals (tests/kundenbereich.php).
 */
final class Symbole
{
    /** Name => Inhalt des <svg> (viewBox 0 0 24 24). */
    public const PFADE = [
        // Übersicht
        'uebersicht'    => '<path d="M3 11 12 4l9 7"/><path d="M5 10v10h14V10"/><path d="M10 20v-6h4v6"/>',
        'karte'         => '<path d="M9 4 3 6v14l6-2 6 2 6-2V4l-6 2z"/><path d="M9 4v14M15 6v14"/>',
        'aufbau'        => '<rect x="4" y="4" width="16" height="17" rx="2"/><path d="M9 3h6v3H9z"/><path d="M8 12h8M8 16h5"/>',
        'bericht'       => '<path d="M6 3h8l5 5v13H6z"/><path d="M14 3v5h5"/><path d="M9.5 15.5 11 17l3.5-3.5"/>',
        // Anlagen
        'anlagen'       => '<path d="m12 3 9 5-9 5-9-5z"/><path d="m3 13 9 5 9-5"/>',
        'feststrom'     => '<rect x="7" y="3" width="10" height="16" rx="1.5"/><path d="M4 21h16"/><path d="m12.8 6.5-2.3 4h3l-2.3 4"/>',
        'verteilung'    => '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8v4M12 8v4M16 8v4"/><path d="M8 16h8"/>',
        'generator'     => '<rect x="3" y="6" width="18" height="12" rx="2"/><path d="m12.8 8.5-2.3 3.5h3l-2.3 3.5"/><path d="M7 18v2M17 18v2"/>',
        'wechselrichter' => '<rect x="3" y="7" width="16" height="10" rx="2"/><path d="M21 10.5v3"/><path d="M7 12h3M8.5 10.5v3M13 12h3"/>',
        'tank'          => '<path d="M12 3s6 6.4 6 11a6 6 0 0 1-12 0c0-4.6 6-11 6-11z"/>',
        'verteilbaum'   => '<rect x="9" y="3" width="6" height="5" rx="1"/><rect x="3" y="16" width="6" height="5" rx="1"/><rect x="15" y="16" width="6" height="5" rx="1"/><path d="M12 8v4M6 16v-4h12v4"/>',
        'katalog'       => '<rect x="3" y="4" width="18" height="5" rx="1"/><path d="M5 9v11h14V9"/><path d="M10 13h4"/>',
        'inventar'      => '<path d="m3 7 9-4 9 4-9 4z"/><path d="M3 7v10l9 4 9-4V7"/><path d="M12 11v10"/>',
        'abgleich'      => '<path d="M20 11a8 8 0 0 0-14.6-4.5L4 8"/><path d="M4 4v4h4"/><path d="M4 13a8 8 0 0 0 14.6 4.5L20 16"/><path d="M20 20v-4h-4"/>',
        'stecker'       => '<path d="M9 3v5M15 3v5"/><path d="M6 8h12v3a6 6 0 0 1-12 0z"/><path d="M12 17v4"/>',
        // Auswertung
        'statistik'     => '<path d="M4 20V11M10 20V5M16 20v-8M21 20H3"/>',
        'bereiche'      => '<path d="M12 3a9 9 0 1 0 9 9h-9z"/><path d="M15 3.5a9 9 0 0 1 5.5 5.5H15z"/>',
        'schalten'      => '<path d="M12 3v8"/><path d="M6.3 7.3a8 8 0 1 0 11.4 0"/>',
        // Messtechnik
        'datenquellen'  => '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5"/><path d="M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>',
        'liste'         => '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
        'schluessel'    => '<circle cx="8" cy="15" r="4"/><path d="m11 12 9-9M17 6l3 3M15 8l2 2"/>',
        // Standorte
        'standorte'     => '<path d="M4 21V5l8-2v18"/><path d="M12 9h8v12"/><path d="M7 8h2M7 12h2M7 16h2M15 13h2M15 17h2"/><path d="M2 21h20"/>',
        'git'           => '<circle cx="6" cy="5" r="2"/><circle cx="6" cy="19" r="2"/><circle cx="18" cy="7" r="2"/><path d="M6 7v10"/><path d="M18 9c0 5-12 3-12 8"/>',
        'instanzen'     => '<rect x="3" y="4" width="18" height="7" rx="1.5"/><rect x="3" y="13" width="18" height="7" rx="1.5"/><path d="M7 7.5h.01M7 16.5h.01"/>',
        'eingang'       => '<path d="M3 13h5l1.5 3h5L16 13h5"/><path d="M5 5h14l2 8v6H3v-6z"/>',
        // Kunden
        'kunden'        => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.6-3.6 3.2-5.5 6.5-5.5s5.9 1.9 6.5 5.5"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7"/><path d="M18 14.6c2 .7 3.2 2.5 3.5 5.4"/>',
        'pruefung'      => '<path d="M12 3 4 6v6c0 4.5 3.4 8.3 8 9 4.6-.7 8-4.5 8-9V6z"/><path d="m9 12 2 2 4-4"/>',
        // System
        'benutzer'      => '<circle cx="12" cy="8" r="4"/><path d="M4 21c.8-4.2 4-6.5 8-6.5s7.2 2.3 8 6.5"/>',
        'rollen'        => '<rect x="5" y="11" width="14" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        'einstellungen' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/>',
        'code'          => '<path d="m8 8-4 4 4 4M16 8l4 4-4 4M14 5l-4 14"/>',
        'anmelden'      => '<path d="M14 4h4a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1h-4"/><path d="m10 8 4 4-4 4"/><path d="M14 12H4"/>',
        'verlauf'       => '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l3 2"/>',
        'update'        => '<path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M4 19h16"/>',
        // Kopfleiste
        'abmelden'      => '<path d="M15 4h4v16h-4"/><path d="M10 8 6 12l4 4"/><path d="M6 12h11"/>',
        'neu'           => '<path d="M20 11a8 8 0 0 0-14.6-4.5L4 8"/><path d="M4 4v4h4"/><path d="M4 13a8 8 0 0 0 14.6 4.5L20 16"/><path d="M20 20v-4h-4"/>',
        'menue'         => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16"/><path class="pfeil" d="m16 10-2 2 2 2"/>',
        'punkt'         => '<circle cx="12" cy="12" r="2"/>',
    ];

    /** Ein Symbol als <svg>, für Vorleseprogramme verborgen (die Beschriftung steht daneben). */
    public static function svg(string $name, string $klasse = 'symbol'): string
    {
        $inhalt = self::PFADE[$name] ?? self::PFADE['punkt'];
        return '<svg class="' . View::e($klasse) . '" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . $inhalt . '</svg>';
    }
}
