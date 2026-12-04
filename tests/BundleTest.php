<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos\Tests;

use Kintai\Bundles\StorePhotos\StorePhotosBundle;
use Kintai\Contract\Cron\TacheCron;
use Kintai\Contract\Magasins\FonctionMagasin;
use Kintai\Contract\Manifest;
use Kintai\Contract\Notifications\TypeDeNotification;
use PHPUnit\Framework\TestCase as BaseTestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Le bundle respecte le contrat : manifeste valide, rien de l'application importé, langues alignées, déclarations conformes. */
final class BundleTest extends BaseTestCase
{
    private const RACINE = __DIR__.'/..';

    public function test_le_manifeste_est_valide_et_compatible(): void
    {
        $manifest = Manifest::fromFile(self::RACINE.'/bundle.json');

        $this->assertSame('store-photos', $manifest->slug);
        $this->assertSame('officiel', $manifest->confiance);
        $this->assertSame('0.1.0', $manifest->version);
        $this->assertSame(1, $manifest->contrat);
        $this->assertSame(7, $manifest->contratRevision);
        $this->assertSame(StorePhotosBundle::class, $manifest->classe);
        $this->assertNull($manifest->compatibleAvec('0.0.1'));
    }

    /** @return list<string> */
    private function fichiersPhpEtVues(): array
    {
        $fichiers = [self::RACINE.'/routes.php', ...glob(self::RACINE.'/database/migrations/*.php') ?: [], ...glob(self::RACINE.'/resources/views/*.blade.php') ?: []];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::RACINE.'/src')) as $fichier) {
            if ($fichier->isFile() && $fichier->getExtension() === 'php') {
                $fichiers[] = $fichier->getPathname();
            }
        }

        return $fichiers;
    }

    public function test_le_bundle_ne_depend_que_du_contrat_et_de_la_bibliotheque_illuminate(): void
    {
        foreach ($this->fichiersPhpEtVues() as $fichier) {
            $contenu = (string) file_get_contents($fichier);
            $this->assertDoesNotMatchRegularExpression('/^use App\\\\/m', $contenu, $fichier);
            $this->assertStringNotContainsString('App\\', str_replace('Kintai\\Bundles\\StorePhotos\\', '', $contenu), $fichier);
            $this->assertDoesNotMatchRegularExpression('/style\s*=|onclick\s*=|<script/i', $contenu, $fichier);
        }
    }

    public function test_les_declarations_sont_conformes(): void
    {
        $bundle = new StorePhotosBundle;
        $fr = $this->langue('fr');

        $this->assertSame(['store_photos' => ['view', 'create', 'delete']], $bundle->permissions());
        $this->assertArrayHasKey('permissions.category.store_photos', $fr);

        $this->assertCount(1, $bundle->navigation());
        $this->assertSame('store_photos.view', $bundle->navigation()[0]->permission);
        $this->assertArrayHasKey($bundle->navigation()[0]->libelle, $fr);

        $fonctions = $bundle->fonctionsMagasin();
        $this->assertCount(1, $fonctions);
        $this->assertInstanceOf(FonctionMagasin::class, $fonctions[0]);
        $this->assertMatchesRegularExpression('/^[a-z0-9_-]+$/', $fonctions[0]->cle());
        $this->assertArrayHasKey($fonctions[0]->libelle(), $fr);
        $this->assertSame('store_photos.view', $fonctions[0]->permission());

        $taches = $bundle->tachesCron();
        $this->assertCount(1, $taches);
        $this->assertInstanceOf(TacheCron::class, $taches[0]);
        $this->assertSame('0 * * * *', $taches[0]->frequence(), 'heure locale par magasin : jamais une heure fixe dans le fuseau de l\'application');

        $types = $bundle->typesNotification();
        $this->assertCount(1, $types);
        $this->assertInstanceOf(TypeDeNotification::class, $types[0]);
        $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]*$/', $types[0]->cle());
        $this->assertArrayHasKey($types[0]->libelle(), $fr);

        foreach (['routes.php', 'resources/views', 'lang', 'database/migrations'] as $chemin) {
            $this->assertFileExists(self::RACINE.'/'.$chemin);
        }
    }

    public function test_les_vues_n_ont_ni_style_ni_script_ni_gestionnaire_en_ligne(): void
    {
        foreach (glob(self::RACINE.'/resources/views/*.blade.php') ?: [] as $vue) {
            $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=|javascript:|\sstyle\s*=|<script|<style/i', (string) file_get_contents($vue), $vue);
        }
    }

    public function test_les_trois_langues_ont_les_memes_cles_et_parametres(): void
    {
        $fr = $this->langue('fr');

        foreach (['en', 'ja'] as $code) {
            $autre = $this->langue($code);
            $this->assertSame(array_keys($fr), array_keys($autre), "clés de {$code}");

            foreach ($fr as $cle => $texte) {
                preg_match_all('/:[a-z]+/', $texte, $attendus);
                preg_match_all('/:[a-z]+/', $autre[$cle], $obtenus);
                $this->assertEqualsCanonicalizing(array_unique($attendus[0]), array_unique($obtenus[0]), "paramètres de {$cle} en {$code}");
                $this->assertNotSame('', trim($autre[$cle]), "{$cle} vide en {$code}");
            }
        }
    }

    public function test_toute_cle_utilisee_existe(): void
    {
        $fr = $this->langue('fr');
        $permissions = ['store_photos.view', 'store_photos.create', 'store_photos.delete'];

        foreach ($this->fichiersPhpEtVues() as $source) {
            preg_match_all("/'(store_photos\\.[a-z_0-9]+|permissions\\.category\\.store_photos)'/", (string) file_get_contents($source), $trouvees);

            foreach ($trouvees[1] as $cle) {
                if (in_array($cle, $permissions, true) || str_ends_with($cle, '_')) {
                    continue;
                }

                $this->assertArrayHasKey($cle, $fr, "{$cle} utilisée dans ".basename($source));
            }
        }

        foreach (['recue', 'en_cours', 'manquante'] as $statut) {
            $this->assertArrayHasKey('store_photos.status_'.$statut, $fr);
        }
    }

    /** @return array<string, string> */
    private function langue(string $code): array
    {
        /** @var array<string, string> $textes */
        $textes = json_decode((string) file_get_contents(self::RACINE."/lang/{$code}.json"), true, flags: JSON_THROW_ON_ERROR);

        return $textes;
    }
}
