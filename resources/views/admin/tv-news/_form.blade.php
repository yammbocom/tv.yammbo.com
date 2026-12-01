{{-- Formulario de novedad (crear y editar). Recibe $news, $action, $method y $submit. --}}
<form method="POST" action="{{ $action }}" class="form">
    @csrf
    @if($method !== 'POST') @method($method) @endif

    <div class="form-grid" style="align-items:start">
        <div class="field full">
            <label for="title">Título</label>
            <input type="text" id="title" name="title" class="input" value="{{ old('title', $news->title) }}" required maxlength="120">
        </div>

        <div class="field full">
            <label for="body">Mensaje</label>
            <textarea id="body" name="body" class="textarea" rows="3" required maxlength="600">{{ old('body', $news->body) }}</textarea>
            <p class="help">Hasta 600 caracteres.</p>
        </div>

        <div class="field full">
            <label for="image_url">Imagen (opcional)</label>
            <input type="url" id="image_url" name="image_url" class="input" value="{{ old('image_url', $news->image_url) }}" placeholder="https://...">
            <p class="help">Horizontal (16:9) se ve mejor. Por ejemplo, el fondo de una película de TMDB.</p>
            <img id="image_url_preview" alt="Vista previa de la imagen"
                 style="display:none;width:100%;max-width:320px;aspect-ratio:16/9;object-fit:cover;border-radius:12px">
        </div>

        <div class="field">
            <label for="action">Botón</label>
            <select id="action" name="action" class="select">
                @foreach(\App\Http\Controllers\Admin\TvNewsController::ACTIONS as $k => $label)
                    <option value="{{ $k }}" @selected(old('action', $news->action) === $k)>{{ $label }}</option>
                @endforeach
            </select>
        </div>

        <div class="field">
            <label for="action_value">Podcast (solo si abre uno concreto)</label>
            <input type="text" id="action_value" name="action_value" class="input mono" value="{{ old('action_value', $news->action_value) }}" placeholder="MPSP...">
            <p class="help">Identificador del podcast; empieza por MPSP.</p>
        </div>

        <div class="field">
            <label for="audience">Quién la ve</label>
            <select id="audience" name="audience" class="select">
                @foreach(\App\Support\TvAudience::LABELS as $k => $label)
                    <option value="{{ $k }}" @selected(old('audience', $news->audience) === $k)>{{ $label }}</option>
                @endforeach
            </select>
        </div>

        <div class="field">
            <label for="genre">Solo a quien le guste (opcional)</label>
            <input type="text" id="genre" name="genre" class="input" list="tv-genres" maxlength="60" value="{{ old('genre', $news->genre) }}" placeholder="Por ejemplo: Acción">
            <datalist id="tv-genres">
                @foreach($genres ?? [] as $g)
                    <option value="{{ $g }}">
                @endforeach
            </datalist>
            <p class="help">Vacío = todos. Con un género, solo la reciben los perfiles que más ven ese género.</p>
        </div>

        <div class="field">
            <label for="starts_at">Desde (opcional)</label>
            <input type="datetime-local" id="starts_at" name="starts_at" class="input" value="{{ old('starts_at', $news->starts_at?->format('Y-m-d\TH:i')) }}">
        </div>

        <div class="field">
            <label for="ends_at">Hasta (opcional)</label>
            <input type="datetime-local" id="ends_at" name="ends_at" class="input" value="{{ old('ends_at', $news->ends_at?->format('Y-m-d\TH:i')) }}">
        </div>

        <div class="field full">
            <label class="check"><input type="checkbox" name="popup" value="1" @checked(old('popup', $news->popup))> Mostrar como aviso al abrir la app</label>
            <label class="check"><input type="checkbox" name="active" value="1" @checked(old('active', $news->active))> Publicada</label>
        </div>
    </div>

    <div class="form-actions">
        @if($method !== 'POST')
            <a href="{{ route('panel.tv-news.index') }}" class="btn btn-ghost">Cancelar</a>
        @endif
        <button type="submit" class="btn btn-primary">{{ $submit }}</button>
    </div>
</form>

@push('scripts')
<script>
(function () {
    // Vista previa de la imagen al escribir o pegar la URL.
    var input = document.getElementById('image_url'), img = document.getElementById('image_url_preview');
    if (!input || !img) return;
    function show() {
        var v = input.value.trim();
        if (/^https?:\/\//i.test(v)) { img.src = v; } else { img.style.display = 'none'; img.removeAttribute('src'); }
    }
    img.addEventListener('load', function () { img.style.display = 'block'; });
    img.addEventListener('error', function () { img.style.display = 'none'; });
    input.addEventListener('input', show);
    show();
})();
</script>
@endpush
