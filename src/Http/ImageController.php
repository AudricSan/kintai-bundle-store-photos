<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Kintai\Bundles\StorePhotos\Acces;
use Kintai\Bundles\StorePhotos\Fichiers;
use Kintai\Bundles\StorePhotos\ImagePhoto;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Sert une photo de l'organisation courante (route tenant, session obligatoire). Le fichier est déduit de la base (image,
 * envoi, magasin), jamais d'un chemin fourni ; une photo d'un magasin que l'utilisateur ne peut pas lire répond 404 comme une
 * photo inconnue. Type de contenu fixe, dérivé de l'extension que le serveur a lui-même écrite ; cache privé revalidé (ETag).
 */
final class ImageController
{
    public function show(Request $request): Response
    {
        $utilisateur = (int) $request->user()?->getAuthIdentifier();
        $image = DB::table('store_photos_images as i')
            ->join('store_photos_envois as e', 'e.id', '=', 'i.envoi_id')
            ->where('i.id', (int) $request->route('image'))
            ->first(['i.jeton', 'i.extension', 'i.envoi_id', 'e.store_id']);

        if ($image === null || ! isset(Acces::magasinsLisibles($utilisateur)[(int) $image->store_id])) {
            throw new NotFoundHttpException(__('store_photos.error_not_found'));
        }

        $chemin = Fichiers::chemin((int) $image->store_id, (int) $image->envoi_id, (string) $image->jeton, (string) $image->extension, $request->route('taille') === 'miniature');
        $disque = Fichiers::disque();

        if ($chemin === null || ! $disque->exists($chemin)) {
            throw new NotFoundHttpException(__('store_photos.error_not_found'));
        }

        $reponse = response((string) $disque->get($chemin), 200, [
            'Content-Type' => ImagePhoto::typeMime((string) $image->extension),
            'Content-Disposition' => 'inline; filename="photo.'.$image->extension.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Cache-Control' => 'private, no-cache',
        ]);
        $reponse->setEtag(sha1($chemin));
        $reponse->isNotModified($request);

        return $reponse;
    }
}
