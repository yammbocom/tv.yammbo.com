@extends('admin.layout')

@section('title', 'Novedades de la app de TV')

@section('header')
    <div class="p-head">
        <div>
            <p class="p-crumb">App</p>
            <h1>Novedades</h1>
            <p class="lead">Aparecen en la campana de la app de TV; las marcadas como aviso se muestran además al abrir la app (solo la más reciente que esa persona no haya visto). Aún no llegan a la app del teléfono.</p>
        </div>
        <div class="actions"><a class="btn btn-primary" href="#nueva">Nueva novedad</a></div>
    </div>
@endsection

@section('content')
    @php
        $filtered = $q !== '' || $estado;
        $chip = fn ($v) => request()->fullUrlWithQuery(['estado' => $v, 'page' => null]);
    @endphp

    <section class="section" style="margin-top:0">
        <header><h2>Publicadas</h2><span class="lead">{{ number_format($items->total(), 0, ',', '.') }} {{ $items->total() === 1 ? 'novedad' : 'novedades' }}</span></header>

        <form class="toolbar" method="get" action="{{ route('panel.tv-news.index') }}">
            <label class="search">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <input class="input" type="search" name="q" value="{{ $q }}" placeholder="Buscar por título" aria-label="Buscar por título">
            </label>
            @if($estado)<input type="hidden" name="estado" value="{{ $estado }}">@endif
            <div class="chips">
                <a class="chip" href="{{ $chip(null) }}" @if(! $estado) aria-current="true" @endif>Todas</a>
                <a class="chip" href="{{ $chip('activas') }}" @if($estado === 'activas') aria-current="true" @endif>Activas</a>
                <a class="chip" href="{{ $chip('inactivas') }}" @if($estado === 'inactivas') aria-current="true" @endif>Inactivas</a>
            </div>
        </form>

        <div class="card">
            @if($items->isEmpty())
                <div class="empty">
                    @if($filtered)
                        <h3>Sin resultados</h3>
                        <p>Ninguna novedad coincide con el filtro.</p>
                        <p style="margin-top:14px"><a class="btn btn-sm" href="{{ route('panel.tv-news.index') }}">Quitar filtros</a></p>
                    @else
                        <h3>Todavía no hay novedades</h3>
                        <p>Publica la primera para que aparezca en la campana de la app de TV.</p>
                        <p style="margin-top:14px"><a class="btn btn-primary btn-sm" href="#nueva">Nueva novedad</a></p>
                    @endif
                </div>
            @else
                <div class="table-wrap">
                    <table class="table stack-sm">
                        <thead>
                            <tr>
                                <th>Novedad</th>
                                <th>Fecha</th>
                                <th>Quién</th>
                                <th>Aviso</th>
                                <th>Estado</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($items as $n)
                                <tr>
                                    <td class="primary">
                                        <div class="row" style="flex-wrap:nowrap">
                                            @if($n->image_url)
                                                <img src="{{ $n->image_url }}" alt="" loading="lazy" style="width:96px;height:54px;object-fit:cover;border-radius:8px;flex:none">
                                            @endif
                                            <div style="min-width:0">
                                                <b class="ink">{{ Str::limit($n->title, 50) }}</b>
                                                <div class="muted">{{ Str::limit($n->body, 70) }}</div>
                                            </div>
                                        </div>
                                    </td>
                                    <td data-label="Fecha" class="nowrap">{{ ($n->starts_at ?: $n->created_at)?->format('d/m/Y H:i') }}</td>
                                    <td data-label="Quién">{{ \App\Support\TvAudience::LABELS[$n->audience] ?? $n->audience }}@if($n->genre)<span class="muted" style="display:block">Le gusta: {{ $n->genre }}</span>@endif</td>
                                    <td data-label="Aviso">{{ $n->popup ? 'Sí' : 'No' }}</td>
                                    <td data-label="Estado" class="nowrap">
                                        @if(! $n->active)
                                            <span class="badge">Oculta</span>
                                        @elseif($n->ends_at && $n->ends_at->isPast())
                                            <span class="badge">Terminada</span>
                                        @elseif($n->starts_at && $n->starts_at->isFuture())
                                            <span class="badge warn">Programada</span>
                                        @else
                                            <span class="badge ok">Visible</span>
                                        @endif
                                    </td>
                                    <td class="actions">
                                        <a href="{{ route('panel.tv-news.edit', $n) }}" class="btn btn-sm">Editar</a>
                                        <form method="POST" action="{{ route('panel.tv-news.toggle', $n) }}" style="display:inline">
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-ghost">{{ $n->active ? 'Ocultar' : 'Publicar' }}</button>
                                        </form>
                                        <form method="POST" action="{{ route('panel.tv-news.destroy', $n) }}" style="display:inline"
                                              data-confirm="Se quitará de la campana de la app de TV. No se puede deshacer."
                                              data-confirm-title="¿Eliminar esta novedad?" data-confirm-ok="Eliminar" data-confirm-danger>
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-danger">Eliminar</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                {{ $items->links('admin.partials.pagination') }}
            @endif
        </div>
    </section>

    <section class="section" id="nueva">
        <header><h2>Nueva novedad</h2></header>
        <div class="card card-pad">
            @include('admin.tv-news._form', ['action' => route('panel.tv-news.store'), 'method' => 'POST', 'submit' => 'Publicar'])
        </div>
    </section>
@endsection
