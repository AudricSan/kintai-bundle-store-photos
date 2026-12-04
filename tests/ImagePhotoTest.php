<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos\Tests;

use Kintai\Bundles\StorePhotos\ImageInvalide;
use Kintai\Bundles\StorePhotos\ImagePhoto;

final class ImagePhotoTest extends TestCase
{
    /** @return array{grande: string, miniature: string, extension: string, mime: string, largeur: int, hauteur: int} */
    private function traiter(string $octets): array
    {
        return (new ImagePhoto)->traiter($octets);
    }

    /** @param  array<string, mixed>  $params */
    private function refuse(string $octets, string $cle, array $params = []): void
    {
        try {
            $this->traiter($octets);
            $this->fail('image acceptée');
        } catch (ImageInvalide $e) {
            $this->assertSame(__($cle, $params), $e->getMessage());
        }
    }

    public function test_jpeg_png_et_webp_sont_acceptes_et_reencodes(): void
    {
        foreach (['jpeg', 'png', 'webp'] as $format) {
            $sortie = $this->traiter($this->image($format, 300, 200));

            $this->assertSame(ImagePhoto::extensionSortie(), $sortie['extension'], $format);
            $this->assertSame([300, 200], [$sortie['largeur'], $sortie['hauteur']], $format);
            $infos = getimagesizefromstring($sortie['grande']);
            $this->assertIsArray($infos);
            $this->assertSame($sortie['mime'], $infos['mime']);
        }
    }

    public function test_le_cote_long_est_borne_sans_recadrage_ni_agrandissement(): void
    {
        $grande = $this->traiter($this->image('jpeg', 3000, 1500));
        $this->assertSame([2048, 1024], [$grande['largeur'], $grande['hauteur']]);

        $miniature = getimagesizefromstring($grande['miniature']);
        $this->assertSame([400, 200], [$miniature[0], $miniature[1]]);

        $petite = $this->traiter($this->image('jpeg', 150, 120));
        $this->assertSame([150, 120], [$petite['largeur'], $petite['hauteur']]);
    }

    public function test_un_fichier_texte_ou_php_nomme_jpg_est_refuse(): void
    {
        $this->refuse('<?php echo 1;', 'store_photos.error_type');
        $this->refuse("Bonjour, ceci n'est pas une image.", 'store_photos.error_type');
    }

    public function test_svg_et_gif_sont_refuses(): void
    {
        $this->refuse('<svg xmlns="http://www.w3.org/2000/svg" width="200" height="200"><script>alert(1)</script></svg>', 'store_photos.error_type');
        $this->refuse($this->image('gif', 200, 200), 'store_photos.error_type');
    }

    public function test_un_polyglotte_jpeg_php_ne_garde_rien_d_actif(): void
    {
        $polyglotte = $this->image('jpeg').'<?php system($_GET["c"]); ?>';
        $sortie = $this->traiter($polyglotte);

        foreach (['grande', 'miniature'] as $cle) {
            $this->assertStringNotContainsString('<?php', $sortie[$cle]);
            $this->assertStringNotContainsString('system(', $sortie[$cle]);
        }
    }

    public function test_les_commentaires_jpeg_disparaissent(): void
    {
        $im = imagecreatetruecolor(200, 200);
        ob_start();
        imagejpeg($im);
        $jpeg = (string) ob_get_clean();
        // Segment COM (commentaire) inséré juste après le marqueur SOI.
        $commentaire = "\xFF\xFE".pack('n', 2 + strlen('SECRET-GPS')).'SECRET-GPS';
        $avec = substr($jpeg, 0, 2).$commentaire.substr($jpeg, 2);
        $this->assertStringContainsString('SECRET-GPS', $avec);

        $sortie = $this->traiter($avec);
        $this->assertStringNotContainsString('SECRET-GPS', $sortie['grande']);
    }

    public function test_trop_lourd_trop_petit_trop_grand(): void
    {
        $this->refuse('', 'store_photos.error_size', ['max' => 10]);
        $this->refuse(str_repeat('a', ImagePhoto::OCTETS_MAX + 1), 'store_photos.error_size', ['max' => 10]);
        $this->refuse($this->image('png', 50, 50), 'store_photos.error_too_small', ['min' => 100]);
        $this->refuse($this->image('png', 99, 400), 'store_photos.error_too_small', ['min' => 100]);
    }

    public function test_les_dimensions_sont_controlees_avant_le_decodage(): void
    {
        // PNG de 7000 x 7000 px dont seul l'en-tête est valide : refusé sans décodage (sinon erreur de mémoire).
        $ihdr = pack('NNCCCCC', 7000, 7000, 8, 2, 0, 0, 0);
        $png = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.$ihdr.pack('N', crc32('IHDR'.$ihdr)).pack('N', 0).'IEND'.pack('N', crc32('IEND'));
        $this->refuse($png, 'store_photos.error_too_large', ['max' => 6000, 'mpx' => 16]);

        // 5000 x 4000 = 20 millions de pixels : sous la limite de côté mais au-dessus de la limite de surface.
        $ihdr = pack('NNCCCCC', 5000, 4000, 8, 2, 0, 0, 0);
        $png = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.$ihdr.pack('N', crc32('IHDR'.$ihdr)).pack('N', 0).'IEND'.pack('N', crc32('IEND'));
        $this->refuse($png, 'store_photos.error_too_large', ['max' => 6000, 'mpx' => 16]);
    }

    public function test_l_orientation_exif_est_appliquee(): void
    {
        if (! function_exists('exif_read_data')) {
            $this->markTestSkipped('Extension exif absente.');
        }

        $jpeg = $this->image('jpeg', 300, 200);
        // Segment APP1 EXIF minimal (TIFF petit-boutiste) avec Orientation = 6 (rotation de 90 degrés).
        $tiff = "II\x2A\x00\x08\x00\x00\x00\x01\x00\x12\x01\x03\x00\x01\x00\x00\x00\x06\x00\x00\x00\x00\x00\x00\x00";
        $exif = "Exif\x00\x00".$tiff;
        $app1 = "\xFF\xE1".pack('n', 2 + strlen($exif)).$exif;
        $avec = substr($jpeg, 0, 2).$app1.substr($jpeg, 2);

        $sortie = $this->traiter($avec);
        $this->assertSame([200, 300], [$sortie['largeur'], $sortie['hauteur']]);
    }
}
