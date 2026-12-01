@extends('admin.layout')

@section('title', 'Push')

@section('header')
    <div class="p-head">
        <div>
            <p class="p-crumb">App</p>
            <h1>Push</h1>
            <p class="lead">Aviso manual a un topic de Firebase (FCM) y registro de los últimos envíos.</p>
        </div>
    </div>
@endsection

@section('content')
    <div class="alert warn" role="note">
        <span>
            Ahora mismo ninguna app recibe estos avisos: ni la de TV ni la del teléfono están suscritas a este topic
            (comprobado el 26/11/2026). Para avisar a la gente usa <a href="{{ route('panel.tv-news.index') }}">Novedades</a>.
        </span>
    </div>

    <section class="section" style="margin-top:0">
        <header><h2>Enviar un push</h2><span class="lead">Llega a todos los aparatos suscritos al topic.</span></header>
        <div class="card card-pad">
            <form method="POST" action="{{ route('panel.push.store') }}" class="form"
                  data-confirm="Llegará a todos los aparatos suscritos al topic indicado. No se puede deshacer."
                  data-confirm-title="¿Enviar el push?" data-confirm-ok="Enviar push" data-confirm-danger>
                @csrf

                <div class="form-grid" style="align-items:start">
                    <div class="field">
                        <label for="topic">Topic FCM</label>
                        <input type="text" id="topic" name="topic" class="input" value="{{ old('topic', 'yammbo_news') }}" required>
                        <p class="help">Por defecto yammbo_news (todos los aparatos que abrieron la APK v29+).</p>
                    </div>

                    <div class="field">
                        <label for="title">Título</label>
                        <input type="text" id="title" name="title" class="input" value="{{ old('title') }}" required maxlength="120">
                    </div>

                    <div class="field full">
                        <label for="body">Mensaje</label>
                        <textarea id="body" name="body" class="textarea" rows="3" required maxlength="500">{{ old('body') }}</textarea>
                        <p class="help">Hasta 500 caracteres.</p>
                    </div>

                    <div class="field">
                        <label for="click_url">URL al tocar (opcional)</label>
                        <input type="url" id="click_url" name="click_url" class="input" value="{{ old('click_url') }}" placeholder="https://tv.yammbo.com/...">
                    </div>

                    <div class="field">
                        <label for="image_url">Imagen (opcional)</label>
                        <input type="url" id="image_url" name="image_url" class="input" value="{{ old('image_url') }}" placeholder="https://tv.yammbo.com/images/...">
                    </div>
                </div>

                <div class="form-actions">
                    <button type="submit" class="btn btn-primary">Enviar push</button>
                </div>
            </form>
        </div>
    </section>

    <section class="section">
        <header><h2>Últimos 30 envíos</h2></header>
        <div class="card">
            @if($logs->isEmpty())
                <div class="empty"><h3>Sin envíos todavía</h3><p>Los push que envíes aparecerán aquí con su resultado.</p></div>
            @else
                <div class="table-wrap">
                    <table class="table stack-sm">
                        <thead>
                            <tr>
                                <th>Enviado</th>
                                <th>Topic</th>
                                <th>Título</th>
                                <th>Mensaje</th>
                                <th>Resultado</th>
                                <th>Error</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($logs as $log)
                                <tr>
                                    <td data-label="Enviado" class="nowrap">{{ $log->created_at?->format('d/m/Y H:i') }}</td>
                                    <td data-label="Topic"><span class="badge plain mono">{{ $log->topic }}</span></td>
                                    <td class="primary ink">{{ Str::limit($log->title, 40) }}</td>
                                    <td data-label="Mensaje">{{ Str::limit($log->body, 60) }}</td>
                                    <td data-label="Resultado">
                                        @if($log->success)<span class="badge ok">Enviado</span>@else<span class="badge bad">Falló</span>@endif
                                    </td>
                                    <td data-label="Error" class="{{ $log->error ? 'accent' : 'muted' }}">{{ $log->error ? Str::limit($log->error, 60) : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>
@endsection
