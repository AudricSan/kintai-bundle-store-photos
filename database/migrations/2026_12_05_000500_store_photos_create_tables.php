<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tables du bundle store-photos. Pas de clé étrangère vers `stores` (magasins supprimés en douceur) ; les photos suivent
 * leur envoi (suppression en cascade).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Un envoi = toutes les photos d'un magasin pour un jour local (unique : les envois du même jour fusionnent).
        Schema::create('store_photos_envois', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->date('date_locale');
            $table->date('semaine_debut');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['store_id', 'date_locale']);
            $table->index(['store_id', 'semaine_debut']);
        });

        // Le nom du fichier sur disque se déduit du jeton aléatoire ; le nom envoyé par le client n'est jamais gardé.
        Schema::create('store_photos_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('envoi_id')->constrained('store_photos_envois')->cascadeOnDelete();
            $table->string('jeton', 32)->unique();
            $table->string('extension', 4);
            $table->string('mime', 20);
            $table->unsignedInteger('octets');
            $table->unsignedSmallInteger('largeur');
            $table->unsignedSmallInteger('hauteur');
            $table->unsignedSmallInteger('ordre')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        // Réservation d'un rappel par magasin et par semaine (idempotence du cron).
        Schema::create('store_photos_rappels', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->date('semaine_debut');
            $table->dateTime('envoye_le')->nullable();
            $table->timestamps();

            $table->unique(['store_id', 'semaine_debut']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_photos_rappels');
        Schema::dropIfExists('store_photos_images');
        Schema::dropIfExists('store_photos_envois');
    }
};
