<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Périmètre des permissions d'un utilisateur, lu dans les rôles du noyau (`role_assignments` + `role_permissions`).
 * Le middleware `permission:` du noyau ne dit que « détenue quelque part » : le bundle a besoin de savoir où.
 * Même sémantique que le noyau : `store_id` nul = rôle global (toute l'organisation), sinon rôle limité à ce magasin.
 * Sert aussi à trouver les destinataires d'un envoi (gérants, responsables).
 */
final class Droits
{
    /** Permission détenue sur toute l'organisation (rôle global). */
    public static function global(int $userId, string $cle): bool
    {
        return self::requete($userId, $cle)->whereNull('ra.store_id')->exists();
    }

    /**
     * Magasins où la permission est détenue par un rôle limité à ce magasin (hors rôle global).
     *
     * @return list<int>
     */
    public static function magasins(int $userId, string $cle): array
    {
        $ids = self::requete($userId, $cle)->whereNotNull('ra.store_id')->distinct()->orderBy('ra.store_id')->pluck('ra.store_id');

        return array_values(array_map(intval(...), $ids->all()));
    }

    /** Permission détenue pour ce magasin (global ou propre à ce magasin) ; sans magasin : rôle global seulement. */
    public static function peut(int $userId, string $cle, ?int $magasinId): bool
    {
        return self::global($userId, $cle) || ($magasinId !== null && in_array($magasinId, self::magasins($userId, $cle), true));
    }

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

    /**
     * Responsables d'un magasin : comptes actifs qui détiennent la permission pour ce magasin, par un rôle limité à ce
     * magasin ou par un rôle global.
     *
     * @return list<int>
     */
    public static function responsables(string $cle, int $magasinId): array
    {
        $ids = self::detenteurs($cle)
            ->where(fn (Builder $q) => $q->where('ra.store_id', $magasinId)->orWhereNull('ra.store_id'))
            ->distinct()->orderBy('u.id')->pluck('u.id');

        return array_values(array_map(intval(...), $ids->all()));
    }

    private static function requete(int $userId, string $cle): Builder
    {
        return DB::table('role_assignments as ra')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'ra.role_id')
            ->where('ra.user_id', $userId)
            ->where('rp.cle', $cle);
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
