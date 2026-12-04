<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Kintai\Bundles\StorePhotos\Envois;
use Kintai\Bundles\StorePhotos\Fichiers;

final class EnvoisTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->magasin(1);
        $this->magasin(2);
        $this->magasin(3, 'Asia/Tokyo');
    }

    private function maintenant(string $instant = '2027-03-10 10:00:00'): CarbonImmutable
    {
        return CarbonImmutable::parse($instant, 'UTC');
    }

    /** @return list<string> */
    private function fichiers(): array
    {
        return array_map(fn (string $f): string => str_replace('\\', '/', $f), Fichiers::disque()->allFiles('store-photos'));
    }

    public function test_le_premier_envoi_du_jour_cree_le_regroupement(): void
    {
        $r = Envois::ajouter(1, 7, [$this->image(), $this->image('png')], 'Vitrine refaite', $this->maintenant());

        $this->assertFalse($r['fusionne']);
        $this->assertSame(2, $r['ajoutees']);

        $envoi = DB::table('store_photos_envois')->first();
        $this->assertSame('2027-03-10', substr((string) $envoi->date_locale, 0, 10));
        $this->assertSame('2027-03-08', substr((string) $envoi->semaine_debut, 0, 10));
        $this->assertSame('Vitrine refaite', $envoi->notes);
        $this->assertSame(7, (int) $envoi->created_by);
        $this->assertSame(2, DB::table('store_photos_images')->count());
        $this->assertCount(4, $this->fichiers(), 'grande + miniature par photo');
    }

    public function test_un_second_envoi_le_meme_jour_fusionne(): void
    {
        Envois::ajouter(1, 7, [$this->image()], 'Matin', $this->maintenant('2027-03-10 08:00:00'));
        $r = Envois::ajouter(1, 8, [$this->image(), $this->image()], 'Soir', $this->maintenant('2027-03-10 16:00:00'));

        $this->assertTrue($r['fusionne']);
        $this->assertSame(1, DB::table('store_photos_envois')->count());
        $this->assertSame("Matin\nSoir", DB::table('store_photos_envois')->value('notes'));
        $this->assertSame([0, 1, 2], DB::table('store_photos_images')->orderBy('id')->pluck('ordre')->map(intval(...))->all());
    }

    public function test_un_autre_jour_ou_un_autre_magasin_fait_un_autre_regroupement(): void
    {
        Envois::ajouter(1, 7, [$this->image()], null, $this->maintenant('2027-03-10 08:00:00'));
        Envois::ajouter(1, 7, [$this->image()], null, $this->maintenant('2027-03-11 08:00:00'));
        Envois::ajouter(2, 7, [$this->image()], null, $this->maintenant('2027-03-10 08:00:00'));

        $this->assertSame(3, DB::table('store_photos_envois')->count());
    }

    public function test_le_jour_est_celui_du_fuseau_du_magasin(): void
    {
        // 20:00 UTC le 10 mars = 05:00 le 11 mars à Tokyo, mais 21:00 le 10 mars à Paris.
        Envois::ajouter(3, 7, [$this->image()], null, $this->maintenant('2027-03-10 20:00:00'));
        Envois::ajouter(1, 7, [$this->image()], null, $this->maintenant('2027-03-10 20:00:00'));

        $this->assertSame('2027-03-11', substr((string) DB::table('store_photos_envois')->where('store_id', 3)->value('date_locale'), 0, 10));
        $this->assertSame('2027-03-10', substr((string) DB::table('store_photos_envois')->where('store_id', 1)->value('date_locale'), 0, 10));
    }

    public function test_la_semaine_suit_le_premier_jour_du_magasin(): void
    {
        DB::table('stores')->where('id', 2)->update(['semaine_debut' => 7]);
        Envois::ajouter(2, 7, [$this->image()], null, $this->maintenant('2027-03-10 10:00:00'));

        $this->assertSame('2027-03-07', substr((string) DB::table('store_photos_envois')->value('semaine_debut'), 0, 10));
    }

    public function test_tout_ou_rien_une_photo_invalide_n_ecrit_rien(): void
    {
        try {
            Envois::ajouter(1, 7, [$this->image(), '<?php echo 1;'], 'x', $this->maintenant());
            $this->fail('envoi accepté');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('2', $e->errors()['photos'][0]);
        }

        $this->assertSame(0, DB::table('store_photos_envois')->count());
        $this->assertSame(0, DB::table('store_photos_images')->count());
        $this->assertSame([], $this->fichiers());
    }

    public function test_un_echec_apres_ecriture_retire_les_fichiers_et_annule_la_base(): void
    {
        DB::statement("create trigger casse before update on store_photos_envois begin select raise(abort, 'panne'); end");

        try {
            Envois::ajouter(1, 7, [$this->image(), $this->image()], 'x', $this->maintenant());
            $this->fail('envoi accepté');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('panne', $e->getMessage());
        }

        $this->assertSame(0, DB::table('store_photos_envois')->count());
        $this->assertSame(0, DB::table('store_photos_images')->count());
        $this->assertSame([], $this->fichiers());
    }

    public function test_aucune_photo_trop_de_fichiers_magasin_inconnu(): void
    {
        foreach ([
            [1, [], 'photos'],
            [1, array_fill(0, Envois::FICHIERS_MAX + 1, 'x'), 'photos'],
            [99, [$this->image()], 'magasin'],
        ] as [$magasin, $contenus, $champ]) {
            try {
                Envois::ajouter($magasin, 7, $contenus, null, $this->maintenant());
                $this->fail('envoi accepté');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($champ, $e->errors());
            }
        }

        $this->assertSame(0, DB::table('store_photos_envois')->count());
    }

    public function test_le_plafond_par_jour_est_applique(): void
    {
        $dix = array_fill(0, 10, $this->image('jpeg', 100, 100));

        for ($i = 0; $i < 4; $i++) {
            Envois::ajouter(1, 7, $dix, null, $this->maintenant());
        }

        $this->assertSame(Envois::PAR_JOUR_MAX, DB::table('store_photos_images')->count());
        $fichiers = count($this->fichiers());

        try {
            Envois::ajouter(1, 7, [$this->image()], null, $this->maintenant());
            $this->fail('envoi accepté');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('photos', $e->errors());
        }

        $this->assertSame(Envois::PAR_JOUR_MAX, DB::table('store_photos_images')->count());
        $this->assertCount($fichiers, $this->fichiers(), 'les fichiers du refus sont retirés');
    }

    public function test_les_chemins_viennent_de_la_base_et_jamais_du_client(): void
    {
        $r = Envois::ajouter(1, 7, [$this->image()], '../../etc/passwd', $this->maintenant());

        foreach ($this->fichiers() as $chemin) {
            $this->assertMatchesRegularExpression('#^store-photos/1/'.$r['envoi_id'].'/[0-9a-f]{32}(-m)?\.(webp|jpg)$#', $chemin);
        }

        $image = DB::table('store_photos_images')->first();
        $this->assertTrue(Fichiers::disque()->exists('store-photos/1/'.$r['envoi_id'].'/'.$image->jeton.'.'.$image->extension));
    }

    public function test_chemin_refuse_un_jeton_ou_une_extension_hors_format(): void
    {
        $this->assertNull(Fichiers::chemin(1, 1, '../../x', 'webp', false));
        $this->assertNull(Fichiers::chemin(1, 1, str_repeat('a', 31), 'webp', false));
        $this->assertNull(Fichiers::chemin(1, 1, str_repeat('A', 32), 'webp', false));
        $this->assertNull(Fichiers::chemin(1, 1, str_repeat('a', 32), 'php', false));
        $this->assertNotNull(Fichiers::chemin(1, 1, str_repeat('a', 32), 'jpg', true));
    }

    public function test_supprimer_une_photo_retire_ses_fichiers_et_l_envoi_vide(): void
    {
        $a = Envois::ajouter(1, 7, [$this->image(), $this->image()], null, $this->maintenant());
        $autre = Envois::ajouter(2, 7, [$this->image()], null, $this->maintenant());
        $avant = count($this->fichiers());
        [$premiere, $seconde] = DB::table('store_photos_images')->where('envoi_id', $a['envoi_id'])->orderBy('id')->pluck('id')->all();

        $this->assertTrue(Envois::supprimerImage((int) $premiere));
        $this->assertCount($avant - 2, $this->fichiers());
        $this->assertTrue(DB::table('store_photos_envois')->where('id', $a['envoi_id'])->exists());

        $this->assertTrue(Envois::supprimerImage((int) $seconde));
        $this->assertFalse(DB::table('store_photos_envois')->where('id', $a['envoi_id'])->exists(), 'envoi sans photo supprimé');
        $this->assertFalse(Fichiers::disque()->exists('store-photos/1/'.$a['envoi_id']));
        $this->assertTrue(DB::table('store_photos_envois')->where('id', $autre['envoi_id'])->exists());
        $this->assertCount(2, $this->fichiers(), 'les fichiers de l\'autre magasin sont intacts');
        $this->assertFalse(Envois::supprimerImage(9999));
    }

    public function test_supprimer_un_envoi_ne_touche_pas_aux_autres_magasins(): void
    {
        $a = Envois::ajouter(1, 7, [$this->image(), $this->image()], null, $this->maintenant());
        $b = Envois::ajouter(2, 7, [$this->image()], null, $this->maintenant());
        // Même numéro d'envoi dans un autre magasin : les dossiers restent distincts.
        $this->assertNotSame(Fichiers::dossier(1, $a['envoi_id']), Fichiers::dossier(2, $b['envoi_id']));

        $this->assertTrue(Envois::supprimerEnvoi($a['envoi_id']));

        $this->assertSame(0, DB::table('store_photos_images')->where('envoi_id', $a['envoi_id'])->count());
        $this->assertSame(1, DB::table('store_photos_images')->where('envoi_id', $b['envoi_id'])->count());
        $this->assertCount(2, $this->fichiers());
        $this->assertFalse(Envois::supprimerEnvoi($a['envoi_id']));
    }

    public function test_une_panne_de_suppression_de_fichier_est_journalisee_sans_bloquer(): void
    {
        $a = Envois::ajouter(1, 7, [$this->image()], null, $this->maintenant());
        // Le disque est remplacé par un double qui échoue à la suppression.
        $double = new class
        {
            /** @param  list<mixed>  $args */
            public function __call(string $nom, array $args): mixed
            {
                throw new \RuntimeException('disque en panne');
            }
        };
        Storage::set('local', $double);

        $this->assertTrue(Envois::supprimerEnvoi($a['envoi_id']));
        $this->assertFalse(DB::table('store_photos_envois')->where('id', $a['envoi_id'])->exists());
        $this->assertTrue($this->journal->hasWarningThatContains('non supprimés'));
    }

    public function test_par_jour_regroupe_par_jour_puis_par_magasin_et_respecte_le_perimetre(): void
    {
        Envois::ajouter(1, 7, [$this->image()], 'a', $this->maintenant('2027-03-10 08:00:00'));
        Envois::ajouter(2, 7, [$this->image(), $this->image()], 'b', $this->maintenant('2027-03-10 08:00:00'));
        Envois::ajouter(1, 7, [$this->image()], 'c', $this->maintenant('2027-03-11 08:00:00'));

        $tout = Envois::parJour([1, 2]);
        $this->assertSame(['2027-03-11', '2027-03-10'], array_column($tout, 'jour'));
        $this->assertSame([1, 2], array_column($tout[1]['envois'], 'store_id'));
        $this->assertCount(2, $tout[1]['envois'][1]['images']);

        $seulUn = Envois::parJour([1]);
        $this->assertSame([1, 1], array_merge(...array_map(fn (array $j): array => array_column($j['envois'], 'store_id'), $seulUn)));
        $this->assertSame([], Envois::parJour([]));
        $this->assertCount(1, Envois::parJour([1, 2], '2027-03-11'));
    }
}
