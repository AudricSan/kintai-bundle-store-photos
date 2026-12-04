<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos\Tests;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Kintai\Bundles\StorePhotos\Envois;
use Kintai\Bundles\StorePhotos\Semaine;
use Kintai\Bundles\StorePhotos\Suivi;

final class SuiviTest extends TestCase
{
    private function instant(string $s): CarbonImmutable
    {
        return CarbonImmutable::parse($s, 'UTC');
    }

    /** @return array{id: int, fuseau: string, semaine_debut: int, created_at: ?string} */
    private function magasinSuivi(int $id, string $fuseau = 'Europe/Paris', int $debut = 1, ?string $creation = null): array
    {
        return ['id' => $id, 'fuseau' => $fuseau, 'semaine_debut' => $debut, 'created_at' => $creation];
    }

    public function test_debut_de_semaine_selon_le_premier_jour_du_magasin(): void
    {
        $mercredi = CarbonImmutable::parse('2027-03-10 15:30:00', 'Europe/Paris');

        $this->assertSame('2027-03-08', Semaine::debut($mercredi, 1)->format('Y-m-d'));
        $this->assertSame('2027-03-07', Semaine::debut($mercredi, 7)->format('Y-m-d'));
        $this->assertSame('2027-03-10', Semaine::debut($mercredi, 3)->format('Y-m-d'));
        $this->assertSame('2027-03-04', Semaine::debut($mercredi, 4)->format('Y-m-d'));
        $this->assertSame('2027-03-09 12:00', Semaine::echeance(Semaine::debut($mercredi, 1))->format('Y-m-d H:i'));
    }

    public function test_statuts_recue_manquante_et_en_cours(): void
    {
        $this->magasin(1);
        // Lundi 8 mars : échéance mardi 9 à 12:00 (Paris, UTC+1).
        Envois::ajouter(1, 7, [$this->image()], null, $this->instant('2027-02-24 10:00:00')); // semaine du 22 février

        $avant = Suivi::semaines($this->magasinSuivi(1), $this->instant('2027-03-09 10:59:00'));
        $this->assertSame(Suivi::SEMAINES, count($avant));
        $this->assertSame('2027-03-08', $avant[0]['debut']);
        $this->assertSame('2027-03-14', $avant[0]['fin']);
        $this->assertSame(Suivi::EN_COURS, $avant[0]['statut'], 'avant 12:00 locales le mardi');
        $this->assertSame(Suivi::MANQUANTE, $avant[1]['statut']);
        $this->assertSame('2027-02-22', $avant[2]['debut']);
        $this->assertSame(Suivi::RECUE, $avant[2]['statut']);
        $this->assertSame(1, $avant[2]['photos']);

        $apres = Suivi::semaines($this->magasinSuivi(1), $this->instant('2027-03-09 11:00:00'));
        $this->assertSame(Suivi::MANQUANTE, $apres[0]['statut'], 'à 12:00 locales');
    }

    public function test_l_echeance_suit_le_fuseau_du_magasin(): void
    {
        $this->magasin(3, 'Asia/Tokyo');
        // 02:59 UTC mardi = 11:59 à Tokyo : encore en cours ; 03:00 UTC = 12:00.
        $this->assertSame(Suivi::EN_COURS, Suivi::semaines($this->magasinSuivi(3, 'Asia/Tokyo'), $this->instant('2027-03-09 02:59:00'))[0]['statut']);
        $this->assertSame(Suivi::MANQUANTE, Suivi::semaines($this->magasinSuivi(3, 'Asia/Tokyo'), $this->instant('2027-03-09 03:00:00'))[0]['statut']);
    }

    public function test_pas_de_semaine_avant_la_creation_du_magasin(): void
    {
        $this->magasin(1);
        $semaines = Suivi::semaines($this->magasinSuivi(1, creation: '2027-03-02 09:00:00'), $this->instant('2027-03-10 10:00:00'));

        $this->assertSame(['2027-03-08', '2027-03-01'], array_column($semaines, 'debut'));
    }

    public function test_une_semaine_sans_photo_apres_suppression_redevient_manquante(): void
    {
        $this->magasin(1);
        Envois::ajouter(1, 7, [$this->image()], null, $this->instant('2027-03-03 10:00:00'));
        $maintenant = $this->instant('2027-03-10 10:00:00');
        $this->assertSame(Suivi::RECUE, Suivi::semaines($this->magasinSuivi(1), $maintenant)[1]['statut']);

        Envois::supprimerImage((int) DB::table('store_photos_images')->value('id'));
        $this->assertSame(Suivi::MANQUANTE, Suivi::semaines($this->magasinSuivi(1), $maintenant)[1]['statut']);
    }

    public function test_le_suivi_d_un_magasin_ignore_les_photos_des_autres(): void
    {
        $this->magasin(1);
        $this->magasin(2);
        Envois::ajouter(2, 7, [$this->image()], null, $this->instant('2027-03-10 10:00:00'));

        $this->assertSame(Suivi::EN_COURS, Suivi::semaines($this->magasinSuivi(1), $this->instant('2027-03-08 10:00:00'))[0]['statut']);
        $this->assertSame(Suivi::MANQUANTE, Suivi::semaines($this->magasinSuivi(1), $this->instant('2027-03-10 20:00:00'))[0]['statut']);
        $this->assertSame(Suivi::RECUE, Suivi::semaines($this->magasinSuivi(2), $this->instant('2027-03-10 20:00:00'))[0]['statut']);
    }
}
