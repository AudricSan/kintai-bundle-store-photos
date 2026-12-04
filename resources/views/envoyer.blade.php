@component('layouts.app', ['titre' => __('store_photos.send_title', ['magasin' => $magasin['nom']])])
    <h1>{{ __('store_photos.send_title', ['magasin' => $magasin['nom']]) }}</h1>

    @if ($errors->any())
        <ul role="alert">
            @foreach ($errors->all() as $erreur)
                <li>{{ $erreur }}</li>
            @endforeach
        </ul>
    @endif

    <p>{{ __('store_photos.send_hint', ['max' => $max_mo, 'nb' => $max_fichiers]) }}</p>

    <form method="post" action="{{ route('bundle.store-photos.store', $magasin['id']) }}" enctype="multipart/form-data">
        @csrf
        <p>
            <label for="photos">{{ __('store_photos.field_photos') }}</label>
            <input id="photos" type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required>
        </p>
        <p>
            <label for="notes">{{ __('store_photos.field_notes') }}</label>
            <textarea id="notes" name="notes" rows="3" maxlength="1000">{{ old('notes') }}</textarea>
        </p>
        <button type="submit">{{ __('store_photos.submit') }}</button>
    </form>

    <p><a href="{{ route('bundle.store-photos.index') }}">{{ __('store_photos.back') }}</a></p>
@endcomponent
