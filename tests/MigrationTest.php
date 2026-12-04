<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class MigrationTest extends TestCase
{
    public function test_les_tables_ont_les_colonnes_attendues(): void
    {
        $this->assertEqualsCanonicalizing(
            ['id', 'store_id', 'date_locale', 'semaine_debut', 'notes', 'created_by', 'created_at', 'updated_at'],
            Schema::getColumnListing('store_photos_envois'),
        );
        $this->assertEqualsCanonicalizing(
            ['id', 'envoi_id', 'jeton', 'extension', 'mime', 'octets', 'largeur', 'hauteur', 'ordre', 'created_by', 'created_at'],
            Schema::getColumnListing('store_photos_images'),
        );
        $this->assertEqualsCanonicalizing(
            ['id', 'store_id', 'semaine_debut', 'envoye_le', 'created_at', 'updated_at'],
            Schema::getColumnListing('store_photos_rappels'),
        );
    }

    public function test_un_seul_envoi_par_magasin_et_par_jour(): void
    {
        DB::table('store_photos_envois')->insert(['store_id' => 10, 'date_locale' => '2027-03-11', 'semaine_debut' => '2027-03-08']);
        DB::table('store_photos_envois')->insert(['store_id' => 11, 'date_locale' => '2027-03-11', 'semaine_debut' => '2027-03-08']);

        $this->expectException(QueryException::class);
        DB::table('store_photos_envois')->insert(['store_id' => 10, 'date_locale' => '2027-03-11', 'semaine_debut' => '2027-03-08']);
    }

    public function test_un_seul_rappel_par_magasin_et_par_semaine(): void
    {
        DB::table('store_photos_rappels')->insert(['store_id' => 10, 'semaine_debut' => '2027-03-08']);

        $this->expectException(QueryException::class);
        DB::table('store_photos_rappels')->insert(['store_id' => 10, 'semaine_debut' => '2027-03-08']);
    }

    public function test_le_jeton_d_une_photo_est_unique(): void
    {
        $ligne = ['envoi_id' => 1, 'jeton' => str_repeat('a', 32), 'extension' => 'webp', 'mime' => 'image/webp', 'octets' => 1, 'largeur' => 1, 'hauteur' => 1];
        DB::table('store_photos_envois')->insert(['id' => 1, 'store_id' => 10, 'date_locale' => '2027-03-11', 'semaine_debut' => '2027-03-08']);
        DB::table('store_photos_images')->insert($ligne);

        $this->expectException(QueryException::class);
        DB::table('store_photos_images')->insert($ligne);
    }

    public function test_les_migrations_sont_prefixees_par_le_slug(): void
    {
        foreach (glob(dirname(__DIR__).'/database/migrations/*.php') ?: [] as $fichier) {
            $this->assertMatchesRegularExpression('/^\d{4}_\d{2}_\d{2}_\d{6}_store_photos_.+\.php$/', basename($fichier));
        }
    }

    public function test_la_migration_se_defait(): void
    {
        foreach (glob(dirname(__DIR__).'/database/migrations/*.php') ?: [] as $fichier) {
            (require $fichier)->down();
        }

        $this->assertFalse(Schema::hasTable('store_photos_envois'));
        $this->assertFalse(Schema::hasTable('store_photos_images'));
        $this->assertFalse(Schema::hasTable('store_photos_rappels'));
    }
}
