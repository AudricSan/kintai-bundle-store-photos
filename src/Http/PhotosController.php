<?php

declare(strict_types=1);

namespace Kintai\Bundles\StorePhotos\Http;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Kintai\Bundles\StorePhotos\Acces;
use Kintai\Bundles\StorePhotos\Envois;
use Kintai\Bundles\StorePhotos\ImagePhoto;
use Kintai\Bundles\StorePhotos\Suivi;
use Kintai\Contract\Droits\DroitsMagasin;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Pages et actions des photos de magasin. Le contrôleur ne décide rien : magasin et droits sont dans `Acces`, les règles dans
 * `Envois`, `Suivi` et `ImagePhoto` (qui lèvent 403/404/422, rendus par le noyau). Jour, semaine et chemins sont calculés
 * côté serveur.
 */
final class PhotosController
{
    public function __construct(private readonly Factory $vues, private readonly DroitsMagasin $droits) {}

    public function index(Request $request): Response
    {
        $utilisateur = $this->utilisateur($request);
        $lisibles = Acces::magasinsLisibles($utilisateur);
        $maintenant = CarbonImmutable::now();

        // Filtres : un magasin hors périmètre ou un jour mal formé sont ignorés (jamais d'erreur qui révèle un magasin).
        $filtreMagasin = (int) $request->query('magasin');
        $filtreMagasin = isset($lisibles[$filtreMagasin]) ? $filtreMagasin : null;
        $jour = (string) $request->query('jour');
        $jour = preg_match('/^\d{4}-\d{2}-\d{2}$/', $jour) === 1 && strtotime($jour) !== false ? $jour : null;

        $suivi = [];

        foreach ($lisibles as $magasin) {
            $ligne = DB::table('stores')->where('id', $magasin['id'])->first(['semaine_debut', 'created_at']);
            $suivi[$magasin['id']] = Suivi::semaines([
                'id' => $magasin['id'], 'fuseau' => $magasin['fuseau'], 'semaine_debut' => (int) $ligne->semaine_debut,
                'created_at' => $ligne->created_at === null ? null : (string) $ligne->created_at,
            ], $maintenant);
        }

        return $this->reponse('index', [
            'magasins' => $lisibles,
            'suivi' => $suivi,
            'jours' => Envois::parJour($filtreMagasin === null ? array_keys($lisibles) : [$filtreMagasin], $jour),
            'peut_envoyer' => array_filter($lisibles, fn (array $m): bool => $this->droits->peut($utilisateur, 'store_photos.create', $m['id'])),
            'filtre_magasin' => $filtreMagasin,
            'filtre_jour' => $jour,
        ]);
    }

    public function form(Request $request): Response
    {
        $magasin = Acces::ouvrir($this->utilisateur($request), $this->identifiant($request, 'magasin'), 'create');

        return $this->reponse('envoyer', ['magasin' => $magasin, 'max_mo' => (int) (ImagePhoto::OCTETS_MAX / 1048576), 'max_fichiers' => Envois::FICHIERS_MAX]);
    }

    public function store(Request $request): RedirectResponse
    {
        $magasin = Acces::ouvrir($this->utilisateur($request), $this->identifiant($request, 'magasin'), 'create');
        $contenus = [];

        foreach ((array) $request->file('photos', []) as $fichier) {
            if (! $fichier instanceof UploadedFile || ! $fichier->isValid() || ($fichier->getSize() ?: 0) > ImagePhoto::OCTETS_MAX) {
                throw ValidationException::withMessages(['photos' => __('store_photos.error_size', ['max' => (int) (ImagePhoto::OCTETS_MAX / 1048576)])]);
            }

            $contenus[] = (string) file_get_contents($fichier->getPathname());
        }

        $resultat = Envois::ajouter($magasin['id'], $this->utilisateur($request), $contenus, $request->input('notes'), CarbonImmutable::now());

        return redirect()->route('bundle.store-photos.show', $resultat['envoi_id'])->with('statut', __('store_photos.sent', ['n' => $resultat['ajoutees']]));
    }

    public function show(Request $request): Response
    {
        $utilisateur = $this->utilisateur($request);
        $envoi = $this->envoi($request, $utilisateur);
        $magasin = Acces::ouvrir($utilisateur, (int) $envoi->store_id);
        $jours = Envois::parJour([$magasin['id']], substr((string) $envoi->date_locale, 0, 10));

        return $this->reponse('detail', [
            'magasin' => $magasin,
            'jour' => substr((string) $envoi->date_locale, 0, 10),
            'envoi' => collect($jours[0]['envois'] ?? [])->firstWhere('id', (int) $envoi->id),
            'peut_supprimer' => $this->droits->peut($utilisateur, 'store_photos.delete', $magasin['id']),
        ]);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $utilisateur = $this->utilisateur($request);
        $envoi = $this->envoi($request, $utilisateur);
        Acces::ouvrir($utilisateur, (int) $envoi->store_id, 'delete');
        Envois::supprimerEnvoi((int) $envoi->id);

        return redirect()->route('bundle.store-photos.index')->with('statut', __('store_photos.deleted'));
    }

    public function destroyImage(Request $request): RedirectResponse
    {
        $utilisateur = $this->utilisateur($request);
        $image = DB::table('store_photos_images as i')
            ->join('store_photos_envois as e', 'e.id', '=', 'i.envoi_id')
            ->where('i.id', $this->identifiant($request, 'image'))
            ->first(['i.id', 'i.envoi_id', 'e.store_id']);

        // Photo inconnue ou d'un magasin illisible : même 404.
        if ($image === null) {
            throw new NotFoundHttpException(__('store_photos.error_not_found'));
        }

        Acces::ouvrir($utilisateur, (int) $image->store_id, 'delete');
        $envoiId = (int) $image->envoi_id;
        Envois::supprimerImage((int) $image->id);

        $reste = DB::table('store_photos_envois')->where('id', $envoiId)->exists();

        return ($reste ? redirect()->route('bundle.store-photos.show', $envoiId) : redirect()->route('bundle.store-photos.index'))->with('statut', __('store_photos.deleted'));
    }

    private function envoi(Request $request, int $utilisateur): object
    {
        $envoi = DB::table('store_photos_envois')->where('id', $this->identifiant($request, 'envoi'))->first();

        if ($envoi === null || ! isset(Acces::magasinsLisibles($utilisateur)[(int) $envoi->store_id])) {
            throw new NotFoundHttpException(__('store_photos.error_not_found'));
        }

        return $envoi;
    }

    private function utilisateur(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }

    private function identifiant(Request $request, string $parametre): int
    {
        return (int) $request->route($parametre);
    }

    /** @param  array<string, mixed>  $donnees */
    private function reponse(string $vue, array $donnees): Response
    {
        return response($this->vues->make('store-photos::'.$vue, $donnees)->render());
    }
}
