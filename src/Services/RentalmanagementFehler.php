<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Was bei Rentalmanagement schiefging – als eigener deutscher Satz, der so in
 * die Oberfläche darf.
 *
 * Die Meldung trägt nie den Rumpf der Antwort und nie `detail` von
 * Rentalmanagement (dort stehen womöglich Namen oder Scopes in Klartext),
 * kein `Location`, keinen Schlüssel und keinen Suchtext; dazu `status` (HTTP,
 * 0 = keine Antwort) und `fehlercode` (nur ein Bezeichner wie `disabled`,
 * `scope_missing` oder ein eigener wie `umleitung`). Der Name ist nicht
 * `code`: den hat \Exception schon als Zahl.
 */
final class RentalmanagementFehler extends \RuntimeException
{
    public function __construct(string $meldung, public readonly int $status = 0, public readonly string $fehlercode = '')
    {
        parent::__construct($meldung);
    }
}
