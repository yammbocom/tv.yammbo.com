{{-- Formulario de anuncio (crear y editar). Recibe $ad, $action, $method y $submit. --}}
<form method="POST" action="{{ $action }}" enctype="multipart/form-data" class="form">
    @csrf
    @if($method !== 'POST') @method($method) @endif

    <div class="form-grid" style="align-items:start">
        <div class="field full">
            <label for="name">Nombre (solo para ti)</label>
            <input type="text" id="name" name="name" class="input" value="{{ old('name', $ad->name) }}" required maxlength="80">
        </div>

        <div class="field">
            <label for="video">Video MP4</label>
            <input type="file" id="video" name="video" class="input" accept="video/mp4">
            <p class="help">Hasta 96 MB. Recomendado: 1080p o 720p, H.264, entre 10 y 30 segundos.
                @if($ad->video_url) Actual: <a href="{{ $ad->video_url }}" target="_blank" rel="noopener">ver video</a>. Sube otro solo si quieres cambiarlo. @endif</p>
        </div>

        <div class="field">
            <label for="video_url">O URL del video (en vez de subirlo)</label>
            <input type="url" id="video_url" name="video_url" class="input" value="{{ old('video_url', str_starts_with((string) $ad->video_url, 'http') ? $ad->video_url : '') }}" placeholder="https://...">
            <p class="help">Tiene que empezar por https://.</p>
        </div>

        <div class="field full">
            <label for="link_text">Texto en pantalla (opcional)</label>
            <input type="text" id="link_text" name="link_text" class="input" value="{{ old('link_text', $ad->link_text) }}" maxlength="80" placeholder="Ej.: Pide ya en pedidos.ejemplo.com">
        </div>

        <div class="field">
            <label for="skip_after">Omitir tras (s)</label>
            <input type="number" id="skip_after" name="skip_after" class="input" min="0" max="60" value="{{ old('skip_after', $ad->skip_after) }}" required>
            <p class="help">0 = se puede omitir enseguida.</p>
        </div>

        <div class="field">
            <label for="audience">Quién lo ve</label>
            <select id="audience" name="audience" class="select">
                @foreach(\App\Support\TvAudience::LABELS as $k => $label)
                    <option value="{{ $k }}" @selected(old('audience', $ad->audience) === $k)>{{ $label }}</option>
                @endforeach
            </select>
        </div>

        <div class="field">
            <label for="weight">Peso</label>
            <input type="number" id="weight" name="weight" class="input" min="1" max="100" value="{{ old('weight', $ad->weight) }}" required>
            <p class="help">Con varios anuncios, más peso = sale más veces.</p>
        </div>

        <div class="field">
            <span class="label">Estado</span>
            <label class="check"><input type="checkbox" name="active" value="1" @checked(old('active', $ad->active))> Activo</label>
        </div>

        <div class="field">
            <label for="starts_at">Desde (opcional)</label>
            <input type="datetime-local" id="starts_at" name="starts_at" class="input" value="{{ old('starts_at', $ad->starts_at?->format('Y-m-d\TH:i')) }}">
        </div>

        <div class="field">
            <label for="ends_at">Hasta (opcional)</label>
            <input type="datetime-local" id="ends_at" name="ends_at" class="input" value="{{ old('ends_at', $ad->ends_at?->format('Y-m-d\TH:i')) }}">
        </div>
    </div>

    <div class="form-actions">
        @if($method !== 'POST')
            <a href="{{ route('panel.tv-ads.index') }}" class="btn btn-ghost">Cancelar</a>
        @endif
        <button type="submit" class="btn btn-primary">{{ $submit }}</button>
    </div>
</form>
