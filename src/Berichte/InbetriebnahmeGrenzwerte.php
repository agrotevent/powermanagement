<?php
declare(strict_types=1);

namespace App\Berichte;

/**
 * Bewertung der Messwerte eines Inbetriebnahmeprotokolls „Stromerzeuger“ –
 * nur hier, auf dem Server; der Browser zeigt an, was das Autosave
 * zurückgibt.
 *
 * Die Parameter werden beim Anlegen nach `inhalt.grenzwerte` kopiert und
 * nicht mehr geändert. Stufen wie im Übergabebericht (Grenzwerte::STUFEN):
 * mangel > fehlt > manuell > hinweis > ok; '' = noch kein Wert. Gelesen und
 * verglichen wird mit den Hilfen aus Grenzwerte (lesen, vergleich, bereich,
 * stufe) – derselbe Umgang mit „>“/„<“ (unklar → selbst bewerten).
 *
 * Spannung: Abweichung über 5 % Hinweis, über 10 % Mangel (DIN EN 50160).
 * Frequenz im Leerlauf: über 2 % nur ein Hinweis – mechanisch geregelte
 * Aggregate laufen mit Statik (DIN ISO 8528-5, G1 bis 8 %) –, erst über
 * 10 % ein Mangel (etwa ein 60-Hz-Aggregat). Unter Last nur Hinweise.
 * Die Werte sind Vorgaben; die verantwortliche Elektrofachkraft bestätigt
 * sie vor der Einführung.
 */
final class InbetriebnahmeGrenzwerte
{
    public const QUELLE = 'DGUV I 203-032; DIN VDE 0100-551; DIN VDE 0100-600:2017-06 Tab. 6.1; DIN EN 50160; DIN ISO 8528-5';

    private const NAMEN = ['u12' => 'U L1-L2', 'u23' => 'U L2-L3', 'u31' => 'U L3-L1', 'u1n' => 'U L1-N', 'u2n' => 'U L2-N', 'u3n' => 'U L3-N',
        'f' => 'f', 'riso' => 'R_iso', 'rpe' => 'R_PE', 'idelta' => 'IΔ', 'ta' => 't_A', 'ub' => 'U_B', 'u_last' => 'U unter Last', 'f_last' => 'f unter Last'];

    /** Die Parameter – alles Strings, damit sie unverändert in den gehashten Inhalt passen. */
    public static function parameter(): array
    {
        return [
            'version'        => '1',
            'u_hinweis'      => '0.05',
            'u_mangel'       => '0.10',
            'u_last'         => '0.10',
            'f_hinweis'      => '0.02',
            'f_mangel'       => '0.10',
            'f_last'         => '0.02',
            'riso'           => ['250' => '1.0', '500' => '1.0', '1000' => '1.0'],
            'rcd'            => ['i_min' => '0.5', 'i_max' => '1.0', 'ta_max' => '300', 'ta_s_min' => '130', 'ta_s_max' => '500'],
            'ul'             => Einstellungen::wert('berichte.ul'),
            'erde_generator' => Einstellungen::wert('berichte.erde_generator'),
            'rpe_hinweis'    => Einstellungen::wert('berichte.rpe_hinweis'),
            'quelle'         => self::QUELLE,
        ];
    }

    /**
     * Alles auf einmal – so antwortet das Autosave.
     *
     * @return array{aggregate:array<string,array<string,mixed>>}
     */
    public static function alle(array $inhalt): array
    {
        $p = is_array($inhalt['grenzwerte'] ?? null) && $inhalt['grenzwerte'] !== [] ? $inhalt['grenzwerte'] : self::parameter();
        $out = [];
        foreach (is_array($inhalt['aggregate'] ?? null) ? $inhalt['aggregate'] : [] as $a) {
            if (is_array($a) && (string) ($a['z'] ?? '') !== '') {
                $out[(string) $a['z']] = self::aggregat($a, $p);
            }
        }
        return ['aggregate' => $out];
    }

    /**
     * Ein Aggregat.
     *
     * @return array{auto:string, meldungen:list<array{code:string,stufe:string,text:string}>, grenzen:array<string,?string>, erdung:array<string,mixed>}
     */
    public static function aggregat(array $a, array $p): array
    {
        $meldungen = [];
        $grenzen = [];
        $melden = static function (string $code, string $stufe, string $text) use (&$meldungen): void {
            $meldungen[] = ['code' => $code, 'stufe' => $stufe, 'text' => $text];
        };
        $w = is_array($a['w'] ?? null) ? $a['w'] : [];
        $daten = is_array($a['daten'] ?? null) ? $a['daten'] : [];
        $netz = is_array($a['netz'] ?? null) ? $a['netz'] : [];
        $form = (string) ($netz['form'] ?? '');
        $tnTt = str_starts_with($form, 'TN') || $form === 'TT';
        $einphasig = (string) ($daten['phasen'] ?? '3') === '1';
        $zahl = static fn (string $schluessel, float $sonst): float => Grenzwerte::zahl($p[$schluessel] ?? null) ?? $sonst;

        $hatWerte = (string) ($w['drehfeld'] ?? '') !== '' || trim((string) ($w['riso_grund'] ?? '')) !== '';
        foreach (InbetriebnahmeSchema::MESSWERTE as $feld) {
            if ((string) ($w[$feld]['w'] ?? '') !== '') {
                $hatWerte = true;
            }
        }

        // ---------------------------------------------- Werte lesen
        $gelesen = [];
        foreach (InbetriebnahmeSchema::MESSWERTE as $feld) {
            if ($feld === 'erdung') {
                continue;
            }
            $gelesen[$feld] = Grenzwerte::lesen($w[$feld] ?? null);
            if ($gelesen[$feld] === false) {
                $melden('unlesbar_' . $feld, 'fehlt', sprintf('%s: „%s“ ist keine Zahl.', self::NAMEN[$feld], mb_substr((string) ($w[$feld]['w'] ?? ''), 0, 16)));
                $gelesen[$feld] = null;
            }
        }

        // ---------------------------------------------- Spannung im Leerlauf
        $un = Grenzwerte::zahl((string) ($daten['spannung'] ?? ''));
        $uh = $zahl('u_hinweis', 0.05);
        $um = $zahl('u_mangel', 0.10);
        $spannungen = $einphasig ? ['u1n' => $un] : ['u12' => $un, 'u23' => $un, 'u31' => $un, 'u1n' => null, 'u2n' => null, 'u3n' => null];
        if (!$einphasig && $un !== null) {
            $uln = $un / sqrt(3);
            $spannungen['u1n'] = $spannungen['u2n'] = $spannungen['u3n'] = $uln;
            $grenzen['uln_min'] = Grenzwerte::dez(round($uln * (1 - $uh), 6), 1);
            $grenzen['uln_max'] = Grenzwerte::dez(round($uln * (1 + $uh), 6), 1);
        }
        if ($un !== null && $un > 0) {
            $grenzen['u_min'] = Grenzwerte::dez(round($un * (1 - $uh), 6), 1);
            $grenzen['u_max'] = Grenzwerte::dez(round($un * (1 + $uh), 6), 1);
        }
        foreach ($spannungen as $feld => $nenn) {
            $wert = $gelesen[$feld] ?? null;
            if ($wert === null) {
                continue;
            }
            if ($nenn === null || $nenn <= 0) {
                $melden('u_nenn', 'fehlt', 'Nennspannung fehlt (Stammdaten) – ' . self::NAMEN[$feld] . ' nicht bewertbar.');
                continue;
            }
            $stufe = self::abweichung($wert, $nenn, $uh, $um);
            $text = sprintf('%s %s V weicht von %s V um mehr als %s %% ab.', self::NAMEN[$feld], Grenzwerte::komma($wert['w'], 1), Grenzwerte::komma($nenn, 1),
                Grenzwerte::komma(($stufe === 'mangel' ? $um : $uh) * 100));
            match ($stufe) {
                'mangel'  => $melden('u_' . $feld, 'mangel', $text),
                'hinweis' => $melden('u_' . $feld, 'hinweis', $text),
                'unklar'  => $melden('u_' . $feld, 'manuell', self::NAMEN[$feld] . ' außerhalb des Messbereichs – bitte selbst bewerten.'),
                default   => null,
            };
        }

        // ---------------------------------------------- Frequenz
        $fn = Grenzwerte::zahl((string) ($daten['frequenz'] ?? '')) ?? 50.0;
        $fh = $zahl('f_hinweis', 0.02);
        $fm = $zahl('f_mangel', 0.10);
        $grenzen['f_min'] = Grenzwerte::dez(round($fn * (1 - $fh), 6), 2);
        $grenzen['f_max'] = Grenzwerte::dez(round($fn * (1 + $fh), 6), 2);
        if ($gelesen['f'] !== null) {
            $stufe = self::abweichung($gelesen['f'], $fn, $fh, $fm);
            if ($stufe === 'mangel') {
                $melden('f', 'mangel', sprintf('Frequenz %s Hz weicht von %s Hz um mehr als %s %% ab.', Grenzwerte::komma($gelesen['f']['w']), Grenzwerte::komma($fn), Grenzwerte::komma($fm * 100)));
            } elseif ($stufe === 'hinweis') {
                $melden('f', 'hinweis', sprintf('Frequenz %s Hz weicht von %s Hz um mehr als %s %% ab – Statik des Reglers prüfen.', Grenzwerte::komma($gelesen['f']['w']),
                    Grenzwerte::komma($fn), Grenzwerte::komma($fh * 100)));
            } elseif ($stufe === 'unklar') {
                $melden('f', 'manuell', 'Frequenz außerhalb des Messbereichs – bitte selbst bewerten.');
            }
        }

        // ---------------------------------------------- Unter Last (nur Hinweise)
        $ul = $zahl('u_last', 0.10);
        $fl = $zahl('f_last', 0.02);
        // „außerhalb“ nur, wenn es feststeht; lässt der Operator es offen („> 400“ bei 360–440 V), sagt der Hinweis das.
        $mitOp = static fn (array $wert, int $stellen = 2): string => ($wert['op'] !== '' ? $wert['op'] . ' ' : '') . Grenzwerte::komma($wert['w'], $stellen);
        if ($gelesen['u_last'] !== null && $un !== null && $un > 0) {
            $stufe = self::abweichung($gelesen['u_last'], $un, $ul, INF);
            if ($stufe === 'hinweis') {
                $melden('u_last', 'hinweis', sprintf('Spannung unter Last %s V außerhalb %s V ± %s %%.', $mitOp($gelesen['u_last'], 1), Grenzwerte::komma($un, 1),
                    Grenzwerte::komma($ul * 100)));
            } elseif ($stufe === 'unklar') {
                $melden('u_last', 'hinweis', sprintf('Spannung unter Last %s V – ob innerhalb %s V ± %s %%, bitte selbst prüfen.', $mitOp($gelesen['u_last'], 1),
                    Grenzwerte::komma($un, 1), Grenzwerte::komma($ul * 100)));
            }
        }
        if ($gelesen['f_last'] !== null) {
            $stufe = self::abweichung($gelesen['f_last'], $fn, $fl, INF);
            if ($stufe === 'hinweis') {
                $melden('f_last', 'hinweis', sprintf('Frequenz unter Last %s Hz außerhalb %s Hz ± %s %%.', $mitOp($gelesen['f_last']), Grenzwerte::komma($fn),
                    Grenzwerte::komma($fl * 100)));
            } elseif ($stufe === 'unklar') {
                $melden('f_last', 'hinweis', sprintf('Frequenz unter Last %s Hz – ob innerhalb %s Hz ± %s %%, bitte selbst prüfen.', $mitOp($gelesen['f_last']),
                    Grenzwerte::komma($fn), Grenzwerte::komma($fl * 100)));
            }
        }

        // ---------------------------------------------- Drehfeld
        if (($w['drehfeld'] ?? '') === 'links') {
            $melden('drehfeld', 'mangel', 'Linksdrehfeld.');
        }

        // ---------------------------------------------- Isolationswiderstand
        $risoU = (string) ($w['riso_u'] ?? '');
        if ($gelesen['riso'] !== null) {
            $min = Grenzwerte::zahl($p['riso'][$risoU] ?? null);
            if ($risoU === '' || $min === null) {
                $melden('riso_u_fehlt', 'fehlt', 'Messspannung für R_iso fehlt.');
            } else {
                $grenzen['riso_min'] = Grenzwerte::dez($min);
                $ergebnis = Grenzwerte::vergleich($gelesen['riso'], $min, false);
                if ($ergebnis === 'ueber') {
                    $melden('riso_klein', 'mangel', sprintf('R_iso %s MΩ unter %s MΩ (bei %s V).', Grenzwerte::komma($gelesen['riso']['w']), Grenzwerte::komma($min), $risoU));
                } elseif ($ergebnis === 'unklar') {
                    $melden('riso_unklar', 'manuell', 'R_iso außerhalb des Messbereichs – bitte selbst bewerten.');
                }
            }
        } elseif (trim((string) ($w['riso_grund'] ?? '')) !== '') {
            $melden('riso_grund', 'info', 'R_iso nicht gemessen: ' . trim((string) $w['riso_grund']) . '.');
        }

        // ---------------------------------------------- Schutzleiter
        $rpeMax = Grenzwerte::zahl($p['rpe_hinweis'] ?? '');
        if ($rpeMax !== null) {
            $grenzen['rpe_max'] = Grenzwerte::dez($rpeMax);
            if ($gelesen['rpe'] !== null && Grenzwerte::vergleich($gelesen['rpe'], $rpeMax, true) === 'ueber') {
                $melden('rpe_hoch', 'hinweis', sprintf('R_PE %s Ω über %s Ω – Schutzleiter prüfen.', Grenzwerte::komma($gelesen['rpe']['w']), Grenzwerte::komma($rpeMax)));
            }
        }

        // ---------------------------------------------- Erdung (wie im Übergabebericht)
        $erdung = is_array($w['erdung'] ?? null) ? $w['erdung'] : [];
        $erdung = Grenzwerte::erdung(
            ['erdung' => ['op' => (string) ($erdung['op'] ?? ''), 'w' => (string) ($erdung['w'] ?? ''), 'methode' => (string) ($w['erdung_methode'] ?? ''),
                'basis' => $form === 'schutztrennung' ? 'keine' : (string) ($w['erdung_basis'] ?? ''), 'grenze' => (string) ($w['erdung_grenze'] ?? '')]],
            ['form' => $form, 'einspeisung' => 'generator'],
            [['rcd' => ['idn' => (string) ($netz['rcd']['idn'] ?? '')]]],
            $p
        );
        foreach ($erdung['meldungen'] as $em) {
            $meldungen[] = $em;
        }
        if ($erdung['grenze'] !== null) {
            $grenzen['erdung_max'] = $erdung['grenze'];
        }

        // ---------------------------------------------- Schutzmaßnahme
        $rcd = is_array($netz['rcd'] ?? null) ? $netz['rcd'] : [];
        $idn = Grenzwerte::zahl((string) ($rcd['idn'] ?? ''));
        if ($idn !== null && $idn <= 0) {
            $idn = null;
        }
        if ($tnTt && $idn !== null) {
            $rp = is_array($p['rcd'] ?? null) ? $p['rcd'] : [];
            $iMin = (Grenzwerte::zahl($rp['i_min'] ?? '0.5') ?? 0.5) * $idn;
            $iMax = (Grenzwerte::zahl($rp['i_max'] ?? '1.0') ?? 1.0) * $idn;
            $typS = ($rcd['s'] ?? '0') === '1';
            $taMin = $typS ? (Grenzwerte::zahl($rp['ta_s_min'] ?? '130') ?? 130.0) : null;
            $taMax = $typS ? (Grenzwerte::zahl($rp['ta_s_max'] ?? '500') ?? 500.0) : (Grenzwerte::zahl($rp['ta_max'] ?? '300') ?? 300.0);
            $ulGrenze = Grenzwerte::zahl($p['ul'] ?? '50') ?? 50.0;
            $grenzen['idelta_min'] = Grenzwerte::dez($iMin);
            $grenzen['idelta_max'] = Grenzwerte::dez($iMax);
            $grenzen['ta_min'] = $taMin !== null ? Grenzwerte::dez($taMin) : null;
            $grenzen['ta_max'] = Grenzwerte::dez($taMax);
            $grenzen['ub_max'] = Grenzwerte::dez($ulGrenze);
            if ($gelesen['idelta'] !== null) {
                $ergebnis = Grenzwerte::bereich($gelesen['idelta'], $iMin, false, $iMax);
                if ($ergebnis === 'aussen') {
                    $melden('idelta', 'mangel', sprintf('Auslösestrom IΔ %s mA außerhalb %s–%s mA.', Grenzwerte::komma($gelesen['idelta']['w']), Grenzwerte::komma($iMin), Grenzwerte::komma($iMax)));
                } elseif ($ergebnis === 'unklar') {
                    $melden('idelta_unklar', 'manuell', 'IΔ außerhalb des Messbereichs – bitte selbst bewerten.');
                }
            }
            if ($gelesen['ta'] !== null) {
                $ergebnis = Grenzwerte::bereich($gelesen['ta'], $taMin, true, $taMax);
                if ($ergebnis === 'aussen') {
                    $melden('ta', 'mangel', $typS
                        ? sprintf('Auslösezeit %s ms außerhalb %s–%s ms (selektiver RCD).', Grenzwerte::komma($gelesen['ta']['w']), Grenzwerte::komma((float) $taMin), Grenzwerte::komma($taMax))
                        : sprintf('Auslösezeit %s ms über %s ms.', Grenzwerte::komma($gelesen['ta']['w']), Grenzwerte::komma($taMax)));
                } elseif ($ergebnis === 'unklar') {
                    $melden('ta_unklar', 'manuell', 't_A außerhalb des Messbereichs – bitte selbst bewerten.');
                }
            }
            if ($gelesen['ub'] !== null) {
                $ergebnis = Grenzwerte::vergleich($gelesen['ub'], $ulGrenze, true);
                if ($ergebnis === 'ueber') {
                    $melden('ub', 'mangel', sprintf('Berührungsspannung %s V über %s V.', Grenzwerte::komma($gelesen['ub']['w']), Grenzwerte::komma($ulGrenze)));
                } elseif ($ergebnis === 'unklar') {
                    $melden('ub_unklar', 'manuell', 'U_B außerhalb des Messbereichs – bitte selbst bewerten.');
                }
            }
            if ($hatWerte && $gelesen['idelta'] === null && $gelesen['ta'] === null) {
                $melden('rcd_fehlt', 'fehlt', 'RCD-Werte fehlen (IΔ, t_A).');
            }
        } elseif ($tnTt) {
            $melden('rcd_nachgeschaltet', 'hinweis', 'Zusatzschutz (RCD ≤ 30 mA) muss nachgeschaltet sein – siehe Übergabebericht.');
        }
        if ($form === 'IT') {
            $melden('it', 'info', 'IT-System: Isolationsüberwachung mit Meldung bzw. Abschaltung; Abschaltung im Zweitfehlerfall im Übergabebericht bewerten.');
            if (trim((string) ($netz['imd_ran'] ?? '')) === '') {
                $melden('imd_ran', 'hinweis', 'Ansprechwert der Isolationsüberwachung fehlt.');
            }
        }
        if ($form === 'schutztrennung') {
            $melden('schutztrennung', 'info', 'Schutztrennung: kein Erder; mehrere Verbraucher nur mit ungeerdetem Schutzpotentialausgleich (DGUV I 203-032).');
        }

        // ---------------------------------------------- Pflichtwerte
        if ($hatWerte) {
            $pflicht = $einphasig ? ['f', 'u1n'] : ['f', 'u12', 'u23', 'u31'];
            foreach ($pflicht as $feld) {
                if ((string) ($w[$feld]['w'] ?? '') === '') {
                    $melden('fehlt_' . $feld, 'fehlt', self::NAMEN[$feld] . ' fehlt.');
                }
            }
            if (!$einphasig && (string) ($w['drehfeld'] ?? '') === '') {
                $melden('fehlt_drehfeld', 'fehlt', 'Drehfeld fehlt.');
            }
            if ((string) ($w['riso']['w'] ?? '') === '' && trim((string) ($w['riso_grund'] ?? '')) === '') {
                $melden('fehlt_riso', 'fehlt', 'Isolationswiderstand R_iso fehlt – oder „nicht gemessen, weil …“.');
            }
        }

        return [
            'auto'      => $hatWerte ? Grenzwerte::stufe($meldungen, 'ok') : '',
            'meldungen' => $meldungen,
            'grenzen'   => $grenzen,
            'erdung'    => ['auto' => (string) $erdung['auto'], 'basis' => (string) $erdung['basis'], 'bezug' => (string) $erdung['bezug'], 'grenze' => $erdung['grenze']],
        ];
    }

    /**
     * Abweichung eines Werts vom Nennwert: ok (höchstens $hinweis), hinweis,
     * mangel (über $mangel) oder unklar (der Operator lässt es offen). Die
     * Grenzen rechnen auf sechs Stellen gerundet – genau 10 % ist kein Mangel.
     *
     * @param array{op:string,w:float} $wert
     */
    private static function abweichung(array $wert, float $nenn, float $hinweis, float $mangel): string
    {
        $innen = Grenzwerte::bereich($wert, round($nenn * (1 - $hinweis), 6), true, round($nenn * (1 + $hinweis), 6));
        if ($innen === 'ok') {
            return 'ok';
        }
        if (is_infinite($mangel)) {
            return $innen === 'aussen' ? 'hinweis' : 'unklar';
        }
        $aussen = Grenzwerte::bereich($wert, round($nenn * (1 - $mangel), 6), true, round($nenn * (1 + $mangel), 6));
        return match (true) {
            $aussen === 'aussen' => 'mangel',
            $aussen === 'unklar' || $innen === 'unklar' => $wert['op'] !== '' ? 'unklar' : 'hinweis',
            default => 'hinweis',
        };
    }
}
