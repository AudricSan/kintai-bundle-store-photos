<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos;

use Carbon\CarbonImmutable;
use Kintai\Contract\Cron\TacheCron;
use Kintai\Contract\Cron\TenantContext;

/**
 * Tâche cron du bundle : rappel des photos hebdomadaires manquantes. La fréquence est évaluée dans le fuseau de
 * l'application : la tâche tourne chaque heure et {@see Rappels} compare l'heure locale de chaque magasin à son échéance.
 * Idempotente (relancée, elle n'envoie rien de plus).
 */
final class VerifierPhotos implements TacheCron
{
    public function cle(): string
    {
        return 'verifier';
    }

    public function frequence(): string
    {
        return '0 * * * *';
    }

    public function executer(TenantContext $tenant): void
    {
        Rappels::verifier(CarbonImmutable::now());
    }
}
