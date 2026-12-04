<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos;

use GdImage;

/**
 * Validation stricte et ré-encodage d'une photo envoyée par un utilisateur. Mêmes règles que le traitement des avatars du
 * noyau (docs/dev.md, « Avatars ») mais code propre au bundle : le contrat n'expose aucun service de fichiers.
 *
 * Le contenu est décodé puis ré-encodé par GD : EXIF/GPS, commentaires et tout contenu ajouté après les données d'image
 * (polyglotte JPEG + PHP) disparaissent. Formats : JPEG, PNG, WebP (jamais SVG ni GIF), reconnus sur les octets et non sur
 * le nom ou le type annoncé par le client. Les limites sont vérifiées avant tout décodage (mémoire). Pas de recadrage : le
 * côté le plus long est borné, l'image n'est jamais agrandie.
 */
final class ImagePhoto
{
    public const OCTETS_MAX = 10 * 1024 * 1024;

    public const COTE_MIN = 100;

    public const COTE_MAX = 6000;

    public const PIXELS_MAX = 16_000_000;

    public const COTE_GRANDE = 2048;

    public const COTE_MINIATURE = 400;

    private const TYPES = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];

    /** Format de sortie : WebP si GD le gère, sinon JPEG. */
    public static function extensionSortie(): string
    {
        return function_exists('imagewebp') ? 'webp' : 'jpg';
    }

    public static function typeMime(string $extension): string
    {
        return $extension === 'webp' ? 'image/webp' : 'image/jpeg';
    }

    /**
     * @return array{grande: string, miniature: string, extension: string, mime: string, largeur: int, hauteur: int} octets ré-encodés
     *
     * @throws ImageInvalide
     */
    public function traiter(string $octets): array
    {
        if (! extension_loaded('gd')) {
            throw new ImageInvalide(__('store_photos.error_gd'));
        }

        if ($octets === '' || strlen($octets) > self::OCTETS_MAX) {
            throw new ImageInvalide(__('store_photos.error_size', ['max' => (int) (self::OCTETS_MAX / 1048576)]));
        }

        // Dimensions lues dans l'en-tête, avant tout décodage (une image géante épuiserait la mémoire).
        $infos = @getimagesizefromstring($octets);
        $type = is_array($infos) ? $infos[2] : null;

        if ($type === null || ! isset(self::TYPES[$type]) || $this->mimeReel($octets) !== self::TYPES[$type]) {
            throw new ImageInvalide(__('store_photos.error_type'));
        }

        [$largeur, $hauteur] = [$infos[0], $infos[1]];

        if ($largeur < self::COTE_MIN || $hauteur < self::COTE_MIN) {
            throw new ImageInvalide(__('store_photos.error_too_small', ['min' => self::COTE_MIN]));
        }

        if ($largeur > self::COTE_MAX || $hauteur > self::COTE_MAX || $largeur * $hauteur > self::PIXELS_MAX) {
            throw new ImageInvalide(__('store_photos.error_too_large', ['max' => self::COTE_MAX, 'mpx' => (int) (self::PIXELS_MAX / 1_000_000)]));
        }

        $source = @imagecreatefromstring($octets);

        if (! $source instanceof GdImage) {
            throw new ImageInvalide(__('store_photos.error_type'));
        }

        if ($type === IMAGETYPE_JPEG) {
            $source = $this->redresser($source, $octets);
        }

        $extension = self::extensionSortie();
        $grande = $this->borner($source, self::COTE_GRANDE);
        $miniature = $this->borner($source, self::COTE_MINIATURE);

        try {
            return [
                'grande' => $this->encoder($grande, $extension),
                'miniature' => $this->encoder($miniature, $extension),
                'extension' => $extension,
                'mime' => self::typeMime($extension),
                'largeur' => imagesx($grande),
                'hauteur' => imagesy($grande),
            ];
        } finally {
            unset($source, $grande, $miniature);
        }
    }

    private function mimeReel(string $octets): ?string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($octets);

        return is_string($mime) ? $mime : null;
    }

    /** Applique l'orientation EXIF (photos de téléphone) : les métadonnées elles-mêmes ne sont pas recopiées. */
    private function redresser(GdImage $image, string $octets): GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($octets));
        $angle = match (is_array($exif) ? ($exif['Orientation'] ?? 1) : 1) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $tourne = imagerotate($image, $angle, 0);

        return $tourne instanceof GdImage ? $tourne : $image;
    }

    /** Réduit pour que le côté le plus long ne dépasse pas `$cote` (copie si déjà plus petite). */
    private function borner(GdImage $source, int $cote): GdImage
    {
        $largeur = imagesx($source);
        $hauteur = imagesy($source);
        $echelle = min(1.0, $cote / max($largeur, $hauteur));
        $nouvelleLargeur = max(1, (int) round($largeur * $echelle));
        $nouvelleHauteur = max(1, (int) round($hauteur * $echelle));

        $sortie = imagecreatetruecolor($nouvelleLargeur, $nouvelleHauteur);
        imagealphablending($sortie, false);
        imagesavealpha($sortie, true);
        imagefill($sortie, 0, 0, (int) imagecolorallocatealpha($sortie, 255, 255, 255, 127));
        imagecopyresampled($sortie, $source, 0, 0, 0, 0, $nouvelleLargeur, $nouvelleHauteur, $largeur, $hauteur);

        return $sortie;
    }

    private function encoder(GdImage $image, string $extension): string
    {
        ob_start();

        if ($extension === 'webp') {
            imagewebp($image, null, 82);
        } else {
            // JPEG sans transparence : fond blanc.
            $fond = imagecreatetruecolor(imagesx($image), imagesy($image));
            imagefill($fond, 0, 0, (int) imagecolorallocate($fond, 255, 255, 255));
            imagealphablending($fond, true);
            imagecopy($fond, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
            imagejpeg($fond, null, 85);
        }

        $octets = (string) ob_get_clean();

        if ($octets === '') {
            throw new ImageInvalide(__('store_photos.error_type'));
        }

        return $octets;
    }
}
