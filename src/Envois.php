<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Envois de photos : regroupement par jour (local au magasin) et par magasin, écriture sur disque, suppression. Le jour,
 * le magasin et les chemins viennent toujours du serveur ; les droits sont vérifiés par l'appelant (`Acces`).
 */
final class Envois
{
    /** Photos acceptées par requête. */
    public const FICHIERS_MAX = 10;

    /** Photos par jour et par magasin. */
    public const PAR_JOUR_MAX = 40;

    public const NOTES_MAX = 1000;

    /**
     * Ajoute des photos au regroupement du jour du magasin (le crée au besoin). Tout ou rien : une photo invalide, ou un
     * échec d'écriture, n'écrit rien (fichiers déjà posés retirés, base annulée).
     *
     * @param  list<string>  $contenus  octets des fichiers envoyés (jamais leur nom)
     * @return array{envoi_id: int, ajoutees: int, fusionne: bool}
     *
     * @throws ValidationException
     */
    public static function ajouter(int $magasinId, ?int $utilisateurId, array $contenus, ?string $notes, CarbonImmutable $maintenant): array
    {
        $magasin = DB::table('stores')->whereNull('deleted_at')->where('id', $magasinId)->first(['id', 'fuseau', 'semaine_debut']);

        if ($magasin === null) {
            throw ValidationException::withMessages(['magasin' => __('store_photos.error_not_found')]);
        }

        if ($contenus === []) {
            throw ValidationException::withMessages(['photos' => __('store_photos.error_no_photo')]);
        }

        if (count($contenus) > self::FICHIERS_MAX) {
            throw ValidationException::withMessages(['photos' => __('store_photos.error_too_many_files', ['max' => self::FICHIERS_MAX])]);
        }

        // Tout est validé et ré-encodé avant la moindre écriture.
        $traitees = [];
        $traitement = new ImagePhoto;

        foreach ($contenus as $rang => $octets) {
            try {
                $traitees[] = $traitement->traiter($octets);
            } catch (ImageInvalide $e) {
                throw ValidationException::withMessages(['photos' => __('store_photos.error_file', ['n' => $rang + 1, 'message' => $e->getMessage()])]);
            }
        }

        $local = $maintenant->setTimezone((string) $magasin->fuseau);
        $jour = $local->format('Y-m-d');
        $semaine = Semaine::debut($local, (int) $magasin->semaine_debut)->format('Y-m-d');
        $notes = self::notesPropres($notes);
        $horodatage = $maintenant->utc()->format('Y-m-d H:i:s');
        $ecrits = [];

        try {
            return DB::transaction(function () use ($magasinId, $utilisateurId, $traitees, $notes, $jour, $semaine, $horodatage, &$ecrits): array {
                // Le même jour, deux envois simultanés se retrouvent sur la même ligne (index unique).
                $cree = DB::table('store_photos_envois')->insertOrIgnore([
                    'store_id' => $magasinId, 'date_locale' => $jour, 'semaine_debut' => $semaine, 'notes' => null,
                    'created_by' => $utilisateurId, 'created_at' => $horodatage, 'updated_at' => $horodatage,
                ]) === 1;

                $envoi = DB::table('store_photos_envois')->where('store_id', $magasinId)->where('date_locale', $jour)->lockForUpdate()->first();
                $envoiId = (int) $envoi->id;
                $existantes = DB::table('store_photos_images')->where('envoi_id', $envoiId)->count();

                if ($existantes + count($traitees) > self::PAR_JOUR_MAX) {
                    throw ValidationException::withMessages(['photos' => __('store_photos.error_day_full', ['max' => self::PAR_JOUR_MAX])]);
                }

                $ordre = $existantes === 0 ? 0 : (int) DB::table('store_photos_images')->where('envoi_id', $envoiId)->max('ordre') + 1;

                foreach ($traitees as $photo) {
                    $jeton = Fichiers::nouveauJeton();
                    $chemin = Fichiers::chemin($magasinId, $envoiId, $jeton, $photo['extension'], false);
                    $miniature = Fichiers::chemin($magasinId, $envoiId, $jeton, $photo['extension'], true);

                    if ($chemin === null || $miniature === null) {
                        throw new \LogicException('Chemin de photo invalide.');
                    }

                    $disque = Fichiers::disque();

                    foreach ([$chemin => $photo['grande'], $miniature => $photo['miniature']] as $cible => $octets) {
                        $ecrits[] = $cible;

                        if (! $disque->put($cible, $octets)) {
                            throw new \RuntimeException('Écriture de la photo impossible.');
                        }
                    }

                    DB::table('store_photos_images')->insert([
                        'envoi_id' => $envoiId, 'jeton' => $jeton, 'extension' => $photo['extension'], 'mime' => $photo['mime'],
                        'octets' => strlen($photo['grande']), 'largeur' => $photo['largeur'], 'hauteur' => $photo['hauteur'],
                        'ordre' => $ordre++, 'created_by' => $utilisateurId, 'created_at' => $horodatage,
                    ]);
                }

                $mises = ['updated_at' => $horodatage];

                if ($notes !== null) {
                    $mises['notes'] = self::fusionnerNotes((string) $envoi->notes, $notes);
                }

                DB::table('store_photos_envois')->where('id', $envoiId)->update($mises);

                return ['envoi_id' => $envoiId, 'ajoutees' => count($traitees), 'fusionne' => ! $cree];
            });
        } catch (Throwable $e) {
            // Rien n'est gardé : les fichiers posés avant l'échec sont retirés.
            if ($ecrits !== []) {
                Fichiers::disque()->delete($ecrits);
            }

            throw $e;
        }
    }

    /** Supprime une photo ; l'envoi qui n'a plus de photo disparaît avec elle. Renvoie false si elle n'existe pas. */
    public static function supprimerImage(int $imageId): bool
    {
        $image = DB::table('store_photos_images as i')
            ->join('store_photos_envois as e', 'e.id', '=', 'i.envoi_id')
            ->where('i.id', $imageId)
            ->first(['i.id', 'i.envoi_id', 'i.jeton', 'i.extension', 'e.store_id']);

        if ($image === null) {
            return false;
        }

        $magasinId = (int) $image->store_id;
        $envoiId = (int) $image->envoi_id;

        $vide = DB::transaction(function () use ($imageId, $envoiId): bool {
            DB::table('store_photos_images')->where('id', $imageId)->delete();

            if (DB::table('store_photos_images')->where('envoi_id', $envoiId)->exists()) {
                return false;
            }

            DB::table('store_photos_envois')->where('id', $envoiId)->delete();

            return true;
        });

        $chemins = array_filter([
            Fichiers::chemin($magasinId, $envoiId, (string) $image->jeton, (string) $image->extension, false),
            Fichiers::chemin($magasinId, $envoiId, (string) $image->jeton, (string) $image->extension, true),
        ]);
        self::retirerFichiers($chemins, $vide ? Fichiers::dossier($magasinId, $envoiId) : null, $imageId);

        return true;
    }

    /** Supprime un envoi, ses photos et son dossier (celui de cet envoi seulement). Renvoie false s'il n'existe pas. */
    public static function supprimerEnvoi(int $envoiId): bool
    {
        $envoi = DB::table('store_photos_envois')->where('id', $envoiId)->first(['id', 'store_id']);

        if ($envoi === null) {
            return false;
        }

        DB::transaction(function () use ($envoiId): void {
            DB::table('store_photos_images')->where('envoi_id', $envoiId)->delete();
            DB::table('store_photos_envois')->where('id', $envoiId)->delete();
        });

        self::retirerFichiers([], Fichiers::dossier((int) $envoi->store_id, $envoiId), $envoiId);

        return true;
    }

    /**
     * Envois visibles, du plus récent au plus ancien, avec leurs photos, regroupés par jour puis par magasin.
     *
     * @param  list<int>  $magasinIds
     * @return list<array{jour: string, envois: list<array{id: int, store_id: int, notes: string, images: list<array{id: int, largeur: int, hauteur: int}>}>}>
     */
    public static function parJour(array $magasinIds, ?string $jour = null, int $limite = 60): array
    {
        if ($magasinIds === []) {
            return [];
        }

        $requete = DB::table('store_photos_envois')->whereIn('store_id', $magasinIds)->orderByDesc('date_locale')->orderBy('store_id')->limit($limite);

        if ($jour !== null) {
            $requete->where('date_locale', $jour);
        }

        $lignes = $requete->get();
        $images = DB::table('store_photos_images')->whereIn('envoi_id', $lignes->pluck('id')->all())->orderBy('ordre')->orderBy('id')->get(['id', 'envoi_id', 'largeur', 'hauteur'])->groupBy('envoi_id');
        $jours = [];

        foreach ($lignes as $ligne) {
            $date = substr((string) $ligne->date_locale, 0, 10);
            $jours[$date]['jour'] = $date;
            $jours[$date]['envois'][] = [
                'id' => (int) $ligne->id,
                'store_id' => (int) $ligne->store_id,
                'notes' => (string) $ligne->notes,
                'images' => ($images[$ligne->id] ?? collect())->map(fn (object $i): array => ['id' => (int) $i->id, 'largeur' => (int) $i->largeur, 'hauteur' => (int) $i->hauteur])->all(),
            ];
        }

        return array_values($jours);
    }

    /** @param  list<string>  $chemins */
    private static function retirerFichiers(array $chemins, ?string $dossier, int $reference): void
    {
        try {
            if ($chemins !== []) {
                Fichiers::disque()->delete($chemins);
            }

            if ($dossier !== null) {
                Fichiers::disque()->deleteDirectory($dossier);
            }
        } catch (Throwable $e) {
            // La base est à jour : un fichier orphelin ne bloque pas la suppression.
            Log::warning("store-photos : fichiers de l'élément #{$reference} non supprimés (".$e::class.').');
        }
    }

    private static function notesPropres(?string $notes): ?string
    {
        $notes = trim((string) preg_replace('/[^\P{C}\n]+/u', '', (string) $notes));

        return $notes === '' ? null : mb_substr($notes, 0, self::NOTES_MAX);
    }

    private static function fusionnerNotes(string $anciennes, string $nouvelles): string
    {
        return mb_substr($anciennes === '' ? $nouvelles : $anciennes."\n".$nouvelles, 0, self::NOTES_MAX * 3);
    }
}
