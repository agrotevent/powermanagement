<?php
declare(strict_types=1);

namespace App\Auth\Sso;

/**
 * Ein Fehler der API von Authentik (App\Auth\Sso\Authentik). Die Meldung ist
 * für Menschen und ohne Geheimnisse – nie der Rumpf der Antwort, nie Token
 * oder Secret. $status: der HTTP-Status, 0 ohne (nicht erreichbar, Pfad nicht
 * erlaubt, kein Token).
 */
class AuthentikFehler extends \RuntimeException
{
    public function __construct(string $meldung, public readonly int $status = 0)
    {
        parent::__construct($meldung);
    }
}
