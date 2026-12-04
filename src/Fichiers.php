<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Stockage des photos sur le disque privé `local` de l'organisation courante (façade Laravel : le noyau le re-racine par
 * organisation, y compris pendant une tâche cron). Écart assumé : le contrat n'a pas de service de fichiers, le nom du disque
 * est donc écrit ici. Le chemin se déduit toujours de la base (magasin, envoi, jeton) ; le nom du client n'est jamais utilisé.
 */
final class Fichiers
{
    public const DISQUE = 'local';

    private const RACINE = 'store-photos';

    public static function disque(): Filesystem
    {
        return Storage::disk(self::DISQUE);
    }

    /** Jeton aléatoire d'une photo : 32 caractères hexadécimaux. */
    public static function nouveauJeton(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function jetonValide(string $jeton): bool
    {
        return preg_match('/^[0-9a-f]{32}$/', $jeton) === 1;
    }

    public static function extensionValide(string $extension): bool
    {
        return in_array($extension, ['webp', 'jpg'], true);
    }

    /** Dossier d'un envoi (identifiants entiers issus de la base). */
    public static function dossier(int $magasinId, int $envoiId): string
    {
        return self::RACINE.'/'.$magasinId.'/'.$envoiId;
    }

    /** Chemin relatif au disque, ou null si le jeton ou l'extension ne sont pas ceux que le bundle écrit. */
    public static function chemin(int $magasinId, int $envoiId, string $jeton, string $extension, bool $miniature): ?string
    {
        if (! self::jetonValide($jeton) || ! self::extensionValide($extension)) {
            return null;
        }

        return self::dossier($magasinId, $envoiId).'/'.$jeton.($miniature ? '-m' : '').'.'.$extension;
    }
}
