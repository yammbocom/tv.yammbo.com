@extends('admin.layout')

@section('title', 'Anuncios de la app de TV')

@section('header')
    <div class="p-head">
        <div>
            <p class="p-crumb">App</p>
            <h1>Anuncios</h1>
            <p class="lead">Un video corto antes de una película o un capítulo (nunca en TV en vivo, tráileres ni podcasts), solo en la app de TV.</p>
        </div>
        <div class="actions"><a class="btn btn-primary" href="#nuevo">Nuevo anuncio</a></div>
    </div>
@endsection

@section('content')
    @php
        $filtered = $q !== '' || $estado;
        $chip = fn ($v) => request()->fullUrlWithQuery(['estado' => $v, 'page' => null]);
    @endphp

    <section class="section" style="margin-top:0">
        <header><h2>Anuncios</h2><span class="lead">{{ number_format($ads->total(), 0, ',', '.') }} {{ $ads->total() === 1 ? 'anuncio' : 'anuncios' }}</span></header>

        <form class="toolbar" method="get" action="{{ route('panel.tv-ads.index') }}">
            <label class="search">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <input class="input" type="search" name="q" value="{{ $q }}" placeholder="Buscar por nombre" aria-label="Buscar por nombre">
            </label>
            @if($estado)<input type="hidden" name="estado" value="{{ $estado }}">@endif
            <div class="chips">
                <a class="chip" href="{{ $chip(null) }}" @if(! $estado) aria-current="true" @endif>Todos</a>
                <a class="chip" href="{{ $chip('activas') }}" @if($estado === 'activas') aria-current="true" @endif>Activos</a>
                <a class="chip" href="{{ $chip('inactivas') }}" @if($estado === 'inactivas') aria-current="true" @endif>Pausados</a>
            </div>
        </form>

        @if($ads->isEmpty())
            <div class="card">
                <div class="empty">
                    @if($filtered)
                        <h3>Sin resultados</h3>
                        <p>Ningún anuncio coincide con el filtro.</p>
                        <p style="margin-top:14px"><a class="btn btn-sm" href="{{ route('panel.tv-ads.index') }}">Quitar filtros</a></p>
                    @else
                        <h3>Todavía no hay anuncios</h3>
                        <p>Mientras no haya ninguno activo, nadie ve anuncios.</p>
                        <p style="margin-top:14px"><a class="btn btn-primary btn-sm" href="#nuevo">Nuevo anuncio</a></p>
                    @endif
                </div>
            </div>
        @else
            <div class="grid g-3">
                @foreach($ads as $a)
                    <div class="card card-pad stack">
                        <video src="{{ $a->video_url }}#t=0.5" preload="metadata" muted playsinline
                               style="width:100%;aspect-ratio:16/9;object-fit:cover;border-radius:12px;background:#000"></video>
                        <div class="spread">
                            <h3 class="truncate" style="font-size:1.15rem">{{ Str::limit($a->name, 40) }}</h3>
                            @if(! $a->active)
                                <span class="badge">Pausado</span>
                            @elseif($a->ends_at && $a->ends_at->isPast())
                                <span class="badge">Terminado</span>
                            @elseif($a->starts_at && $a->starts_at->isFuture())
                                <span class="badge warn">Programado</span>
                            @else
                                <span class="badge ok">Activo</span>
                            @endif
                        </div>
                        <dl class="dl">
                            <dt>Quién lo ve</dt><dd>{{ \App\Support\TvAudience::LABELS[$a->audience] ?? $a->audience }}</dd>
                            <dt>Vistos</dt><dd class="num">{{ number_format($a->impressions) }}</dd>
                            <dt>Completos</dt><dd class="num">{{ number_format($a->completions) }}</dd>
                            <dt>Omitidos</dt><dd class="num">{{ number_format($a->skips) }}</dd>
                        </dl>
                        <div class="row">
                            <a href="{{ route('panel.tv-ads.edit', $a) }}" class="btn btn-sm">Editar</a>
                            <form method="POST" action="{{ route('panel.tv-ads.toggle', $a) }}">
                                @csrf
                                <button type="submit" class="btn btn-sm btn-ghost">{{ $a->active ? 'Pausar' : 'Activar' }}</button>
                            </form>
                            <form method="POST" action="{{ route('panel.tv-ads.destroy', $a) }}"
                                  data-confirm="Se borrará el anuncio y su video del servidor. No se puede deshacer."
                                  data-confirm-title="¿Eliminar este anuncio?" data-confirm-ok="Eliminar" data-confirm-danger>
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-danger">Eliminar</button>
                            </form>
                            <a href="{{ $a->video_url }}" target="_blank" rel="noopener" class="muted">Ver video</a>
                        </div>
                    </div>
                @endforeach
            </div>
            <div class="card" style="margin-top:16px">{{ $ads->links('admin.partials.pagination') }}</div>
        @endif
    </section>

    <section class="section">
        <header><h2>Ajustes</h2><span class="lead">Valen para todos los anuncios.</span></header>
        <div class="card card-pad">
            <form method="POST" action="{{ route('panel.tv-ads.settings') }}" class="form">
                @csrf
                <div class="form-grid" style="align-items:start">
                    <div class="field">
                        <label for="gap_minutes">Minutos mínimos entre anuncios en un mismo televisor</label>
                        <input type="number" id="gap_minutes" name="gap_minutes" class="input" min="0" max="1440" value="{{ $settings['gap_minutes'] }}" required>
                        <p class="help">Cada televisor ve como mucho un anuncio cada tantos minutos.</p>
                    </div>
                    <div class="field">
                        <span class="label">Estado general</span>
                        <label class="check"><input type="checkbox" name="enabled" value="1" @checked($settings['enabled'])> Anuncios activados</label>
                    </div>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-dark">Guardar ajustes</button>
                </div>
            </form>
        </div>
    </section>

    <section class="section" id="nuevo">
        <header><h2>Nuevo anuncio</h2></header>
        <div class="card card-pad">
            @include('admin.tv-ads._form', ['action' => route('panel.tv-ads.store'), 'method' => 'POST', 'submit' => 'Crear anuncio'])
        </div>
    </section>
@endsection
