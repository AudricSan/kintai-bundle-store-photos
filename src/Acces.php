<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos;

use Illuminate\Support\Facades\DB;
use Kintai\Contract\Droits\DroitsMagasin;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Accès par magasin. Le middleware du noyau ne dit que « permission détenue quelque part » : chaque page revérifie ici le
 * magasin visé. Un magasin hors du périmètre de lecture (`view` ou `create`) répond 404 comme un magasin inconnu (aucune
 * fuite sur son existence) ; un droit d'action manquant dans un magasin lisible répond 403.
 */
final class Acces
{
    /**
     * Magasins que l'utilisateur peut lire (non supprimés), par identifiant.
     *
     * @return array<int, array{id: int, nom: string, fuseau: string}>
     */
    public static function magasinsLisibles(int $utilisateurId): array
    {
        $requete = DB::table('stores')->whereNull('deleted_at')->orderBy('nom')->orderBy('id');

        $lecture = self::droits()->magasinsPour($utilisateurId, 'store_photos.view');
        $envoi = self::droits()->magasinsPour($utilisateurId, 'store_photos.create');

        // Périmètre nul = rôle global : tous les magasins ; sinon l'union des magasins de lecture et d'envoi.
        if ($lecture !== null && $envoi !== null) {
            $requete->whereIn('id', array_merge($lecture, $envoi));
        }

        $magasins = [];

        foreach ($requete->get(['id', 'nom', 'fuseau']) as $ligne) {
            $magasins[(int) $ligne->id] = ['id' => (int) $ligne->id, 'nom' => (string) $ligne->nom, 'fuseau' => (string) $ligne->fuseau];
        }

        return $magasins;
    }

    /**
     * Ouvre un magasin pour une action : `view` (lecture) ou un droit d'action (`create`, `delete`).
     *
     * @return array{id: int, nom: string, fuseau: string}
     *
     * @throws NotFoundHttpException
     * @throws AccessDeniedHttpException
     */
    public static function ouvrir(int $utilisateurId, int $magasinId, string $droit = 'view'): array
    {
        $magasin = self::magasinsLisibles($utilisateurId)[$magasinId] ?? throw new NotFoundHttpException(__('store_photos.error_not_found'));

        if ($droit !== 'view' && ! self::droits()->peut($utilisateurId, 'store_photos.'.$droit, $magasinId)) {
            throw new AccessDeniedHttpException(__('store_photos.error_forbidden'));
        }

        return $magasin;
    }

    /** Droits par magasin calculés par le noyau (contrat, révision 6). */
    private static function droits(): DroitsMagasin
    {
        return app(DroitsMagasin::class);
    }
}
