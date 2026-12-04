<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos;

use Kintai\Contract\Bundle;
use Kintai\Contract\Navigation;

/**
 * Bundle officiel « photos de magasin » (révision 4 du contrat) : photos hebdomadaires de l'espace de vente, regroupées par
 * jour et par magasin, suivi des semaines manquantes, rappel par cron. Les fichiers vont sur le disque privé `local` par la
 * façade `Storage` (le contrat n'a pas de service de fichiers) ; l'accès passe uniquement par une route authentifiée du
 * bundle, limitée au magasin. Il lit `users`, `stores`, `store_user` et les rôles du noyau par requêtes.
 */
final class StorePhotosBundle extends Bundle
{
    public function routes(): string
    {
        return 'routes.php';
    }

    public function vues(): string
    {
        return 'resources/views';
    }

    public function langues(): string
    {
        return 'lang';
    }

    public function migrations(): string
    {
        return 'database/migrations';
    }

    /**
     * `view` : suivi et photos ; `create` : envoyer des photos et recevoir les rappels ; `delete` : supprimer. Chaque droit
     * s'évalue dans le magasin concerné.
     *
     * @return array<string, list<string>>
     */
    public function permissions(): array
    {
        return ['store_photos' => ['view', 'create', 'delete']];
    }

    /** @return list<Navigation> */
    public function navigation(): array
    {
        return [new Navigation('store_photos.nav', 'index', 'store_photos.view', 40)];
    }

    /** @return list<FonctionPhotos> */
    public function fonctionsMagasin(): array
    {
        return [new FonctionPhotos];
    }

    /** @return list<VerifierPhotos> */
    public function tachesCron(): array
    {
        return [new VerifierPhotos];
    }

    /** @return list<TypeNotification> */
    public function typesNotification(): array
    {
        return [new TypeNotification('rappel', 'store_photos.type_rappel')];
    }
}
