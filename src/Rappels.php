<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Kintai\Contract\Notifications\Notificateur;
use RuntimeException;
use Throwable;

/**
 * Rappel hebdomadaire : une fois l'échéance de la semaine courante passée (heure locale du magasin) sans aucune photo, les
 * détenteurs de `store_photos.create` rattachés au magasin (rôle limité à ce magasin, membres actifs) sont prévenus, une
 * seule fois par magasin et par semaine. Idempotent : la ligne `store_photos_rappels` réserve l'envoi, levée si l'envoi échoue.
 */
final class Rappels
{
    public const TYPE = 'store-photos:rappel';

    /**
     * Un magasin en échec n'arrête pas les autres ; l'échec est relevé à la fin pour que l'exécuteur du noyau le compte.
     *
     * @return int nombre de rappels envoyés
     *
     * @throws RuntimeException si au moins un magasin a échoué
     */
    public static function verifier(CarbonImmutable $maintenant): int
    {
        $envoyes = 0;
        $echecs = 0;

        foreach (DB::table('stores')->whereNull('deleted_at')->where('actif', true)->orderBy('id')->get(['id', 'nom', 'fuseau', 'semaine_debut', 'created_at']) as $magasin) {
            try {
                $envoyes += self::verifierMagasin((int) $magasin->id, (string) $magasin->nom, (string) $magasin->fuseau, (int) $magasin->semaine_debut, $magasin->created_at === null ? null : (string) $magasin->created_at, $maintenant);
            } catch (Throwable $e) {
                $echecs++;
                Log::warning("store-photos : rappel du magasin #{$magasin->id} en échec (".$e::class.').');
            }
        }

        if ($echecs > 0) {
            throw new RuntimeException("store-photos : {$echecs} magasin(s) en échec.");
        }

        return $envoyes;
    }

    private static function verifierMagasin(int $magasinId, string $nom, string $fuseau, int $semaineDebut, ?string $creation, CarbonImmutable $maintenant): int
    {
        $local = $maintenant->setTimezone($fuseau);
        $debut = Semaine::debut($local, $semaineDebut);
        $echeance = Semaine::echeance($debut);

        // Avant l'échéance, ou magasin créé après elle : rien à reprocher cette semaine.
        if ($local < $echeance || ($creation !== null && CarbonImmutable::parse($creation, 'UTC') > $echeance)) {
            return 0;
        }

        $cle = $debut->format('Y-m-d');

        $aDesPhotos = DB::table('store_photos_envois as e')
            ->join('store_photos_images as i', 'i.envoi_id', '=', 'e.id')
            ->where('e.store_id', $magasinId)->where('e.semaine_debut', $cle)->exists();

        if ($aDesPhotos) {
            return 0;
        }

        $destinataires = Destinataires::gerants('store_photos.create', $magasinId);

        if ($destinataires === []) {
            return 0;
        }

        $horodatage = $maintenant->utc()->format('Y-m-d H:i:s');
        $reserve = DB::table('store_photos_rappels')->insertOrIgnore(['store_id' => $magasinId, 'semaine_debut' => $cle, 'created_at' => $horodatage, 'updated_at' => $horodatage]);

        if ($reserve !== 1) {
            return 0;
        }

        try {
            app(Notificateur::class)->envoyer(
                $destinataires,
                self::TYPE,
                'store_photos.notif_rappel',
                ['magasin' => $nom, 'semaine' => $cle],
                '/extensions/store-photos/magasins/'.$magasinId.'/envoyer',
            );
        } catch (Throwable $e) {
            DB::table('store_photos_rappels')->where('store_id', $magasinId)->where('semaine_debut', $cle)->delete();

            throw $e;
        }

        DB::table('store_photos_rappels')->where('store_id', $magasinId)->where('semaine_debut', $cle)->update(['envoye_le' => $horodatage]);

        return 1;
    }
}
