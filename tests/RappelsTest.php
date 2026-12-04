<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Kintai\Bundles\StorePhotos\Envois;
use Kintai\Bundles\StorePhotos\Rappels;
use Kintai\Bundles\StorePhotos\VerifierPhotos;
use Kintai\Contract\Cron\TenantContext;
use RuntimeException;

final class RappelsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->magasin(1);
        $this->magasin(2);
        foreach ([10 => 'Gérant 1', 11 => 'Gérant 2', 12 => 'Propriétaire', 13 => 'Lecteur 1', 14 => 'Gérant 1 inactif'] as $id => $nom) {
            $this->utilisateur($id, $nom, $id !== 14);
        }
        $this->droits(10, ['store_photos.view', 'store_photos.create'], 1);
        $this->affecter(10, 1);
        $this->droits(11, ['store_photos.create'], 2);
        $this->affecter(11, 2);
        $this->droits(12, ['store_photos.view', 'store_photos.create', 'store_photos.delete']);
        $this->affecter(12, 1);
        $this->droits(13, ['store_photos.view'], 1);
        $this->affecter(13, 1);
        $this->droits(14, ['store_photos.create'], 1);
        $this->affecter(14, 1);
    }

    private function instant(string $s): CarbonImmutable
    {
        return CarbonImmutable::parse($s, 'UTC');
    }

    public function test_avant_l_echeance_rien_n_est_envoye(): void
    {
        $this->assertSame(0, Rappels::verifier($this->instant('2027-03-09 10:59:00')));
        $this->assertSame([], $this->notifications->envois);
    }

    public function test_apres_l_echeance_seuls_les_gerants_membres_du_magasin_sont_prevenus(): void
    {
        $this->assertSame(2, Rappels::verifier($this->instant('2027-03-09 11:00:00')));

        $envois = collect($this->notifications->envois)->keyBy(fn (array $e): string => (string) $e['params']['magasin']);
        // 12 : propriétaire (rôle global) membre actif du magasin 1, donc destinataire (écart assumé) ; ni lecteur ni compte inactif.
        $this->assertSame([10, 12], $envois['Magasin 1']['destinataires']);
        $this->assertSame([11], $envois['Magasin 2']['destinataires']);
        $this->assertSame('store-photos:rappel', $envois['Magasin 1']['type']);
        $this->assertSame('store_photos.notif_rappel', $envois['Magasin 1']['titre']);
        $this->assertSame('2027-03-08', $envois['Magasin 1']['params']['semaine']);
        $this->assertSame('/extensions/store-photos/magasins/1/envoyer', $envois['Magasin 1']['chemin']);
    }

    public function test_idempotent(): void
    {
        Rappels::verifier($this->instant('2027-03-09 11:00:00'));
        $this->assertSame(0, Rappels::verifier($this->instant('2027-03-09 12:00:00')));
        $this->assertSame(0, Rappels::verifier($this->instant('2027-03-12 12:00:00')));
        $this->assertCount(2, $this->notifications->envois);
        $this->assertSame(2, DB::table('store_photos_rappels')->whereNotNull('envoye_le')->count());
    }

    public function test_une_nouvelle_semaine_donne_un_nouveau_rappel(): void
    {
        Rappels::verifier($this->instant('2027-03-09 11:00:00'));
        $this->assertSame(2, Rappels::verifier($this->instant('2027-03-16 11:00:00')));
    }

    public function test_une_semaine_deja_recue_n_est_pas_rappelee(): void
    {
        Envois::ajouter(1, 10, [$this->image()], null, $this->instant('2027-03-08 09:00:00'));

        $this->assertSame(1, Rappels::verifier($this->instant('2027-03-09 11:00:00')));
        $this->assertSame([11], $this->notifications->envois[0]['destinataires']);
    }

    public function test_heure_locale_par_magasin(): void
    {
        DB::table('stores')->where('id', 2)->update(['fuseau' => 'Asia/Tokyo']);

        // 03:00 UTC = 12:00 à Tokyo (magasin 2), 04:00 à Paris (magasin 1, avant échéance).
        $this->assertSame(1, Rappels::verifier($this->instant('2027-03-09 03:00:00')));
        $this->assertSame('Magasin 2', $this->notifications->envois[0]['params']['magasin']);
    }

    public function test_magasin_supprime_ou_inactif_ou_sans_gerant_ignore(): void
    {
        DB::table('stores')->where('id', 1)->update(['deleted_at' => '2027-01-01 00:00:00']);
        DB::table('stores')->where('id', 2)->update(['actif' => false]);
        $this->assertSame(0, Rappels::verifier($this->instant('2027-03-09 11:00:00')));

        DB::table('stores')->update(['deleted_at' => null, 'actif' => true]);
        $this->magasin(5);
        $this->assertSame(2, Rappels::verifier($this->instant('2027-03-09 11:00:00')), 'le magasin 5 n\'a aucun détenteur de create');
    }

    public function test_un_magasin_cree_apres_l_echeance_n_est_pas_rappele(): void
    {
        DB::table('stores')->where('id', 1)->update(['created_at' => '2027-03-09 15:00:00']);

        $this->assertSame(1, Rappels::verifier($this->instant('2027-03-09 16:00:00')));
    }

    public function test_un_echec_d_envoi_leve_la_reservation_et_n_arrete_pas_les_autres(): void
    {
        $this->notifications->echoue = true;

        try {
            Rappels::verifier($this->instant('2027-03-09 11:00:00'));
            $this->fail('échec non relevé');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('2 magasin(s)', $e->getMessage());
        }

        $this->assertSame(0, DB::table('store_photos_rappels')->count(), 'nouvel essai au tour suivant');
        $this->assertTrue($this->journal->hasWarningThatContains('magasin #1'));
        $this->assertTrue($this->journal->hasWarningThatContains('magasin #2'));

        $this->notifications->echoue = false;
        $this->assertSame(2, Rappels::verifier($this->instant('2027-03-09 12:00:00')));
    }

    public function test_la_tache_cron_execute_la_verification(): void
    {
        $tache = new VerifierPhotos;
        $this->assertSame('verifier', $tache->cle());

        CarbonImmutable::setTestNow($this->instant('2027-03-09 11:00:00'));

        try {
            $tache->executer(new TenantContext('1', 'alpha'));
        } finally {
            CarbonImmutable::setTestNow();
        }

        $this->assertCount(2, $this->notifications->envois);
    }
}
