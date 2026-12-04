<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos\Tests;

use Kintai\Bundles\StorePhotos\Destinataires;

final class DestinatairesTest extends TestCase
{
    public function test_les_gerants_sont_les_detenteurs_membres_actifs_du_magasin(): void
    {
        foreach ([1, 2, 3, 4, 5, 6, 7] as $id) {
            $this->utilisateur($id, "U{$id}", $id !== 5);
        }
        $this->droits(1, ['store_photos.create'], 10);
        $this->droits(2, ['store_photos.create'], 11);
        $this->droits(3, ['store_photos.create']);
        $this->droits(4, ['store_photos.create'], 10);
        $this->droits(5, ['store_photos.create'], 10);
        $this->droits(6, ['store_photos.view'], 10);
        $this->droits(7, ['store_photos.create'], 10);
        $this->affecter(1, 10);
        $this->affecter(2, 11);
        $this->affecter(3, 10);
        $this->affecter(4, 10, false);
        $this->affecter(5, 10);
        $this->affecter(6, 10);

        // 2 : autre magasin ; 4 : appartenance inactive ; 5 : compte désactivé ; 6 : autre permission ;
        // 7 : détenteur non membre du magasin ; 3 : rôle global mais membre actif, donc inclus.
        $this->assertSame([1, 3], Destinataires::gerants('store_photos.create', 10));
        $this->assertSame([2], Destinataires::gerants('store_photos.create', 11));
    }

    public function test_un_membre_inactif_est_exclu(): void
    {
        $this->utilisateur(1, 'U1');
        $this->droits(1, ['store_photos.create'], 10);
        $this->affecter(1, 10, false);

        $this->assertSame([], Destinataires::gerants('store_photos.create', 10));
    }

    public function test_un_detenteur_non_membre_est_exclu(): void
    {
        $this->utilisateur(1, 'U1');
        $this->droits(1, ['store_photos.create'], 10);

        $this->assertSame([], Destinataires::gerants('store_photos.create', 10));
    }

    public function test_un_role_global_membre_actif_est_inclus_et_les_ids_sont_croissants(): void
    {
        $this->utilisateur(3, 'U3');
        $this->utilisateur(1, 'U1');
        $this->droits(3, ['store_photos.create']);
        $this->droits(1, ['store_photos.create'], 10);
        $this->affecter(3, 10);
        $this->affecter(1, 10);

        $this->assertSame([1, 3], Destinataires::gerants('store_photos.create', 10));
    }
}
