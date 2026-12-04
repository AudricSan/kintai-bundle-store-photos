<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Suivi des semaines d'un magasin : reçue (au moins une photo), en cours (semaine courante avant l'échéance) ou manquante
 * (échéance passée sans photo). Semaines et heures sont celles du magasin (fuseau, premier jour de la semaine).
 */
final class Suivi
{
    public const RECUE = 'recue';

    public const EN_COURS = 'en_cours';

    public const MANQUANTE = 'manquante';

    /** Nombre de semaines affichées, la courante comprise. */
    public const SEMAINES = 8;

    /**
     * De la plus récente à la plus ancienne ; pas de semaine antérieure à la création du magasin.
     *
     * @param  array{id: int, fuseau: string, semaine_debut: int, created_at: ?string}  $magasin
     * @return list<array{debut: string, fin: string, statut: string, photos: int}>
     */
    public static function semaines(array $magasin, CarbonImmutable $maintenant): array
    {
        $local = $maintenant->setTimezone($magasin['fuseau']);
        $courante = Semaine::debut($local, $magasin['semaine_debut']);
        $creation = $magasin['created_at'] === null ? null : CarbonImmutable::parse($magasin['created_at'], 'UTC')->setTimezone($magasin['fuseau'])->startOfDay();
        $premiere = $courante->subWeeks(self::SEMAINES - 1);

        $photos = DB::table('store_photos_envois as e')
            ->join('store_photos_images as i', 'i.envoi_id', '=', 'e.id')
            ->where('e.store_id', $magasin['id'])
            ->where('e.semaine_debut', '>=', $premiere->format('Y-m-d'))
            ->groupBy('e.semaine_debut')
            ->selectRaw('e.semaine_debut as semaine, count(i.id) as total')
            ->pluck('total', 'semaine');

        $semaines = [];

        for ($debut = $courante; $debut >= $premiere; $debut = $debut->subWeek()) {
            $fin = $debut->addDays(6);

            if ($creation !== null && $fin < $creation) {
                break;
            }

            $cle = $debut->format('Y-m-d');
            $total = (int) ($photos[$cle] ?? $photos[$cle.' 00:00:00'] ?? 0);
            $statut = match (true) {
                $total > 0 => self::RECUE,
                $debut->equalTo($courante) && $local < Semaine::echeance($debut) => self::EN_COURS,
                default => self::MANQUANTE,
            };

            $semaines[] = ['debut' => $cle, 'fin' => $fin->format('Y-m-d'), 'statut' => $statut, 'photos' => $total];
        }

        return $semaines;
    }
}
