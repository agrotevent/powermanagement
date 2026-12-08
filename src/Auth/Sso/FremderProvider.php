<?php
declare(strict_types=1);

namespace App\Auth\Sso;

/**
 * Die hier gemerkte Provider-Nummer gehört in Authentik nicht (mehr) zu
 * dieser Einrichtung: dort gelöscht (status 404) oder mit einer anderen
 * Client-ID (status 0) – die Adresse zeigt auf ein anderes Authentik, oder es
 * wurde neu aufgesetzt und zählt wieder von 1. Dort nichts ändern oder löschen.
 */
final class FremderProvider extends AuthentikFehler
{
}
