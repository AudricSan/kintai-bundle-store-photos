<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos;

use Kintai\Contract\Magasins\FonctionMagasin;

/**
 * Fonction « photos » des magasins. Aujourd'hui le noyau n'affiche aucune fonction de magasin (voir le plan 7.11, écart 2) :
 * elle est déclarée pour le jour où il le fera, l'accès réel est contrôlé par magasin dans le bundle.
 */
final class FonctionPhotos implements FonctionMagasin
{
    public function cle(): string
    {
        return 'photos';
    }

    public function libelle(): string
    {
        return 'store_photos.fonction';
    }

    public function permission(): string
    {
        return 'store_photos.view';
    }
}
