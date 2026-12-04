<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos;

use Kintai\Contract\Notifications\TypeDeNotification;

/** Type de notification du bundle (réglable par l'utilisateur dans ses préférences). */
final class TypeNotification implements TypeDeNotification
{
    public function __construct(private readonly string $cle, private readonly string $libelle) {}

    public function cle(): string
    {
        return $this->cle;
    }

    public function libelle(): string
    {
        return $this->libelle;
    }
}
