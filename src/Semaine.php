<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos;

use Carbon\CarbonImmutable;

/**
 * Semaine d'un magasin : elle commence le jour `stores.semaine_debut` (1 lundi … 7 dimanche). L'échéance de la photo est le
 * lendemain du début de semaine à midi, heure locale du magasin (le mardi pour une semaine qui commence le lundi).
 */
final class Semaine
{
    /** Premier jour (minuit local) de la semaine qui contient `$local`. */
    public static function debut(CarbonImmutable $local, int $semaineDebut): CarbonImmutable
    {
        $semaineDebut = min(7, max(1, $semaineDebut));

        return $local->startOfDay()->subDays(($local->dayOfWeekIso - $semaineDebut + 7) % 7);
    }

    /** Échéance de la semaine commençant à `$debut` (heure locale). */
    public static function echeance(CarbonImmutable $debut): CarbonImmutable
    {
        return $debut->startOfDay()->addDay()->setTime(12, 0);
    }
}
