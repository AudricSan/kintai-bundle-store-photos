<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos\Tests;

use Kintai\Bundles\StorePhotos\Acces;
use Kintai\Contract\Droits\DroitsMagasin;

/**
 * Le bundle lit ses droits dans le service `DroitsMagasin` du contrat (faux ici, même sémantique que le noyau) :
 * périmètre nul = rôle global, liste = magasins du rôle, liste vide = aucun droit.
 */
final class DroitsTest extends TestCase
{
    public function test_global_par_magasin_et_aucun_droit(): void
    {
        $this->droits(1, ['store_photos.view']);
        $this->droits(2, ['store_photos.view'], 10);

        $droits = app(DroitsMagasin::class);

        $this->assertNull($droits->magasinsPour(1, 'store_photos.view'));
        $this->assertTrue($droits->peut(1, 'store_photos.view', 99));
        $this->assertSame([10], $droits->magasinsPour(2, 'store_photos.view'));
        $this->assertTrue($droits->peut(2, 'store_photos.view', 10));
        $this->assertFalse($droits->peut(2, 'store_photos.view', 11));
        $this->assertFalse($droits->peut(2, 'store_photos.create', 10));
        $this->assertFalse($droits->peut(3, 'store_photos.view', 10));
        $this->assertSame([], $droits->magasinsPour(3, 'store_photos.view'));
    }

    public function test_lecture_et_envoi_s_additionnent_dans_la_liste_des_magasins(): void
    {
        $this->magasin(10);
        $this->magasin(11);
        $this->magasin(12);
        $this->droits(1, ['store_photos.view'], 10);
        $this->droits(1, ['store_photos.create'], 11);

        $this->assertSame([10, 11], array_keys(Acces::magasinsLisibles(1)));

        // Un rôle global sur l'une des deux clés suffit à tout lire.
        $this->droits(1, ['store_photos.view']);
        $this->assertSame([10, 11, 12], array_keys(Acces::magasinsLisibles(1)));
    }
}
