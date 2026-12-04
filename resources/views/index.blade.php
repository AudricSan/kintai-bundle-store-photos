@component('layouts.app', ['titre' => __('store_photos.page_title')])
    <h1>{{ __('store_photos.page_title') }}</h1>
    <p>{{ __('store_photos.page_hint') }}</p>

    @if (session('statut'))
        <p role="status">{{ session('statut') }}</p>
    @endif

    @if ($magasins === [])
        <p>{{ __('store_photos.no_store') }}</p>
    @else
        @foreach ($magasins as $magasin)
            <section>
                <h2>{{ __('store_photos.tracking_title', ['magasin' => $magasin['nom']]) }}</h2>
                @if (isset($peut_envoyer[$magasin['id']]))
                    <p><a href="{{ route('bundle.store-photos.form', $magasin['id']) }}">{{ __('store_photos.send') }}</a></p>
                @endif
                <table>
                    <tbody>
                        @foreach ($suivi[$magasin['id']] as $semaine)
                            <tr>
                                <th scope="row">{{ __('store_photos.week_range', ['debut' => $semaine['debut'], 'fin' => $semaine['fin']]) }}</th>
                                <td>{{ __('store_photos.status_'.$semaine['statut']) }}</td>
                                <td>{{ __('store_photos.photos_count', ['n' => $semaine['photos']]) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endforeach

        <h2>{{ __('store_photos.days_title') }}</h2>
        <form method="get" action="{{ route('bundle.store-photos.index') }}">
            <label for="filtre-magasin">{{ __('store_photos.filter_store') }}</label>
            <select id="filtre-magasin" name="magasin">
                <option value="">{{ __('store_photos.filter_all') }}</option>
                @foreach ($magasins as $magasin)
                    <option value="{{ $magasin['id'] }}" @selected($filtre_magasin === $magasin['id'])>{{ $magasin['nom'] }}</option>
                @endforeach
            </select>
            <label for="filtre-jour">{{ __('store_photos.filter_day') }}</label>
            <input id="filtre-jour" type="date" name="jour" value="{{ $filtre_jour }}">
            <button type="submit">{{ __('store_photos.filter_apply') }}</button>
        </form>

        @forelse ($jours as $jour)
            <section>
                <h3>{{ $jour['jour'] }}</h3>
                @foreach ($jour['envois'] as $envoi)
                    <article>
                        <h4><a href="{{ route('bundle.store-photos.show', $envoi['id']) }}">{{ $magasins[$envoi['store_id']]['nom'] ?? '' }}</a>
                            ({{ __('store_photos.photos_count', ['n' => count($envoi['images'])]) }})</h4>
                        <p>
                            @foreach (array_slice($envoi['images'], 0, 6) as $rang => $image)
                                <a href="{{ route('bundle.store-photos.show', $envoi['id']) }}"><img src="{{ route('bundle.store-photos.image', [$image['id'], 'miniature']) }}" alt="{{ __('store_photos.photo_alt', ['n' => $rang + 1, 'magasin' => $magasins[$envoi['store_id']]['nom'] ?? '', 'jour' => $jour['jour']]) }}" width="120" loading="lazy"></a>
                            @endforeach
                        </p>
                    </article>
                @endforeach
            </section>
        @empty
            <p>{{ __('store_photos.no_photos') }}</p>
        @endforelse
    @endif
@endcomponent
