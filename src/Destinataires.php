<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Destinataires des rappels (gérants d'un magasin). Les droits d'un utilisateur donné passent par `DroitsMagasin` du
 * contrat ; le contrat n'expose pas la liste des détenteurs d'une clé, donc cette classe la lit dans les rôles du noyau
 * (`role_assignments` + `role_permissions`). Même sémantique que le noyau : `store_id` nul = rôle global (toute
 * l'organisation), sinon rôle limité à ce magasin.
 */
final class Destinataires
{
    /**
     * Gérants d'un magasin : comptes actifs, membres actifs du magasin, qui détiennent la permission par un rôle limité à
     * ce magasin. Un rôle global (propriétaire) n'en fait pas un gérant : il ne reçoit pas les rappels de tous les magasins.
     *
     * @return list<int>
     */
    public static function gerants(string $cle, int $magasinId): array
    {
        $ids = self::detenteurs($cle)
            ->where('ra.store_id', $magasinId)
            ->whereIn('u.id', DB::table('store_user')->where('store_id', $magasinId)->where('actif', true)->select('user_id'))
            ->distinct()->orderBy('u.id')->pluck('u.id');

        return array_values(array_map(intval(...), $ids->all()));
    }

    private static function detenteurs(string $cle): Builder
    {
        return DB::table('role_assignments as ra')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'ra.role_id')
            ->join('users as u', 'u.id', '=', 'ra.user_id')
            ->where('rp.cle', $cle)
            ->where('u.actif', true);
    }
}
