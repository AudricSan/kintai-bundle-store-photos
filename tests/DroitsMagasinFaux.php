<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos\Tests;

use Illuminate\Support\Facades\DB;
use Kintai\Contract\Droits\DetenteursMagasin;
use Kintai\Contract\Droits\DroitsMagasin;

/**
 * Double du service de droits du noyau (révisions 6 et 7) pour les tests, avec la même sémantique : un octroi sans magasin est
 * un rôle global (`magasinsPour` renvoie null), sinon il est limité à son magasin ; sans `$storeId`, `peut` ne regarde
 * que le rôle global. `detenteurs` (révision 7) renvoie les comptes actifs de la table `users` qui ont la clé sur le magasin
 * (rôle de ce magasin ou global), triés, sans doublon.
 */
final class DroitsMagasinFaux implements DetenteursMagasin, DroitsMagasin
{
    /** @var list<array{utilisateur: int, cle: string, magasin: int|null}> */
    private array $octrois = [];

    /**
     * Accorde des clés à un utilisateur : globalement (`$magasinId` nul) ou sur un seul magasin.
     *
     * @param  list<string>  $cles
     */
    public function accorder(int $utilisateurId, array $cles, ?int $magasinId = null): void
    {
        foreach ($cles as $cle) {
            $this->octrois[] = ['utilisateur' => $utilisateurId, 'cle' => $cle, 'magasin' => $magasinId];
        }
    }

    /** Retire une clé à tout le monde (perte de permission). */
    public function retirer(string $cle): void
    {
        $this->octrois = array_values(array_filter($this->octrois, fn (array $octroi): bool => $octroi['cle'] !== $cle));
    }

    public function peut(int $utilisateurId, string $cle, ?int $storeId = null): bool
    {
        $magasins = $this->magasinsPour($utilisateurId, $cle);

        return $magasins === null || ($storeId !== null && in_array($storeId, $magasins, true));
    }

    public function magasinsPour(int $utilisateurId, string $cle): ?array
    {
        $magasins = [];

        foreach ($this->octrois as $octroi) {
            if ($octroi['utilisateur'] !== $utilisateurId || $octroi['cle'] !== $cle) {
                continue;
            }

            if ($octroi['magasin'] === null) {
                return null;
            }

            $magasins[$octroi['magasin']] = $octroi['magasin'];
        }

        sort($magasins);

        return $magasins;
    }

    public function detenteurs(string $cle, int $storeId): array
    {
        $actifs = DB::table('users')->where('actif', true)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $ids = [];

        foreach ($this->octrois as $octroi) {
            if ($octroi['cle'] === $cle && ($octroi['magasin'] === null || $octroi['magasin'] === $storeId) && in_array($octroi['utilisateur'], $actifs, true)) {
                $ids[$octroi['utilisateur']] = $octroi['utilisateur'];
            }
        }

        sort($ids);

        return $ids;
    }
}
