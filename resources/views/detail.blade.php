@component('layouts.app', ['titre' => __('store_photos.detail_title', ['magasin' => $magasin['nom'], 'jour' => $jour])])
    <h1>{{ __('store_photos.detail_title', ['magasin' => $magasin['nom'], 'jour' => $jour]) }}</h1>

    @if (session('statut'))
        <p role="status">{{ session('statut') }}</p>
    @endif

    <p><a href="{{ route('bundle.store-photos.index') }}">{{ __('store_photos.back') }}</a></p>

    @if ($envoi['notes'] !== '')
        <h2>{{ __('store_photos.notes') }}</h2>
        <p>{!! nl2br(e($envoi['notes'])) !!}</p>
    @endif

    @foreach ($envoi['images'] as $rang => $image)
        <figure>
            <a href="{{ route('bundle.store-photos.image', [$image['id'], 'grande']) }}"><img src="{{ route('bundle.store-photos.image', [$image['id'], 'miniature']) }}" alt="{{ __('store_photos.photo_alt', ['n' => $rang + 1, 'magasin' => $magasin['nom'], 'jour' => $jour]) }}" width="240" loading="lazy"></a>
            @if ($peut_supprimer)
                <form method="post" action="{{ route('bundle.store-photos.image.destroy', $image['id']) }}">
                    @csrf
                    <button type="submit">{{ __('store_photos.delete_photo') }}</button>
                </form>
            @endif
        </figure>
    @endforeach

    @if ($peut_supprimer)
        <form method="post" action="{{ route('bundle.store-photos.destroy', $envoi['id']) }}">
            @csrf
            <button type="submit">{{ __('store_photos.delete_envoi') }}</button>
        </form>
    @endif
@endcomponent
