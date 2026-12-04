<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos;

use Illuminate\Support\Facades\DB;
use Kintai\Contract\Droits\DetenteursMagasin;

/**
 * Destinataires des rappels (gérants d'un magasin) : détenteurs de la clé selon le contrat (`DetenteursMagasin`, révision
 * 7 : comptes actifs, rôle du magasin ou rôle global) restreints aux membres actifs du magasin (`store_user`).
 *
 * Écart assumé (décision d'Audric) : un propriétaire à rôle global qui est aussi membre actif du magasin devient
 * destinataire des rappels de ce magasin. Avant le contrat, seul un rôle limité au magasin comptait. Un détenteur qui n'est
 * pas membre du magasin n'est jamais destinataire.
 */
final class Destinataires
{
    /**
     * Gérants d'un magasin : détenteurs de la clé (rôle du magasin ou global) qui sont membres actifs de ce magasin.
     *
     * @return list<int>
     */
    public static function gerants(string $cle, int $magasinId): array
    {
        $detenteurs = app(DetenteursMagasin::class)->detenteurs($cle, $magasinId);

        if ($detenteurs === []) {
            return [];
        }

        $membres = DB::table('store_user')->where('store_id', $magasinId)->where('actif', true)
            ->whereIn('user_id', $detenteurs)->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)->all();

        $ids = array_values(array_unique(array_intersect($detenteurs, $membres)));
        sort($ids);

        return $ids;
    }
}
