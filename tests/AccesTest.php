<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos\Tests;

use Kintai\Bundles\StorePhotos\Acces;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class AccesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->magasin(1);
        $this->magasin(2);
        $this->magasin(3, supprimeLe: '2027-01-01 00:00:00');
        foreach ([10 => 'Gérant du 1', 11 => 'Lecteur du 2', 12 => 'Propriétaire', 13 => 'Sans droit'] as $id => $nom) {
            $this->utilisateur($id, $nom);
        }
        $this->droits(10, ['store_photos.view', 'store_photos.create'], 1);
        $this->droits(11, ['store_photos.view'], 2);
        $this->droits(12, ['store_photos.view', 'store_photos.create', 'store_photos.delete']);
    }

    public function test_un_gerant_ne_voit_que_son_magasin(): void
    {
        $this->assertSame([1], array_keys(Acces::magasinsLisibles(10)));
        $this->assertSame([2], array_keys(Acces::magasinsLisibles(11)));
    }

    public function test_un_role_global_voit_tous_les_magasins_non_supprimes(): void
    {
        $this->assertSame([1, 2], array_keys(Acces::magasinsLisibles(12)));
    }

    public function test_sans_droit_aucun_magasin(): void
    {
        $this->assertSame([], Acces::magasinsLisibles(13));
    }

    public function test_un_magasin_hors_perimetre_ou_inconnu_repond_404_identique(): void
    {
        foreach ([2, 3, 999] as $magasin) {
            try {
                Acces::ouvrir(10, $magasin);
                $this->fail("magasin {$magasin} ouvert");
            } catch (NotFoundHttpException $e) {
                $this->assertSame(__('store_photos.error_not_found'), $e->getMessage());
            }
        }
    }

    public function test_un_droit_d_action_manquant_repond_403(): void
    {
        $this->assertSame(1, Acces::ouvrir(10, 1, 'create')['id']);

        $this->expectException(AccessDeniedHttpException::class);
        Acces::ouvrir(11, 2, 'create');
    }

    public function test_suppression_reservee_a_qui_detient_delete_dans_le_magasin(): void
    {
        $this->assertSame(2, Acces::ouvrir(12, 2, 'delete')['id']);

        $this->expectException(AccessDeniedHttpException::class);
        Acces::ouvrir(10, 1, 'delete');
    }
}
