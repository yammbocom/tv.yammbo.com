@extends('admin.layout')

@section('title', 'Salud')

@section('header')
    <div class="p-head">
        <div>
            <p class="p-crumb">Sistema</p>
            <h1>Salud</h1>
            <p class="lead">Comprobaciones rápidas de lo que mantiene la app en pie. Si algo falla, aquí se ve primero.</p>
        </div>
    </div>
@endsection

@section('content')
    @php
        $word = ['ok' => 'Bien', 'warn' => 'Revisar', 'bad' => 'Fallo', '' => 'Info'];
        $bad = collect($checks)->where('tone', 'bad')->count();
        $warn = collect($checks)->where('tone', 'warn')->count();
    @endphp

    @if($bad > 0)
        <div class="alert bad"><div><b>{{ $bad }} {{ $bad === 1 ? 'comprobación falla' : 'comprobaciones fallan' }}.</b> Revisa las marcadas como «Fallo».</div></div>
    @elseif($warn > 0)
        <div class="alert warn"><div><b>{{ $warn }} {{ $warn === 1 ? 'comprobación pide' : 'comprobaciones piden' }} atención.</b> Nada roto, pero conviene mirarlo.</div></div>
    @else
        <div class="alert ok"><div><b>Todo en orden.</b> Ninguna comprobación avisa.</div></div>
    @endif

    <div class="card">
        <div class="table-wrap">
            <table class="table stack-sm">
                <thead>
                    <tr><th>Estado</th><th>Comprobación</th><th>Detalle</th><th class="right">Cuándo</th></tr>
                </thead>
                <tbody>
                    @foreach($checks as $c)
                        <tr>
                            <td data-label="Estado"><span class="badge {{ $c['tone'] }}">{{ $word[$c['tone']] }}</span></td>
                            <td class="primary ink" data-label="">{{ $c['title'] }}</td>
                            <td data-label="Detalle"><span>{{ $c['detail'] }}@if($c['link']) <a href="{{ $c['link'] }}">{{ $c['link_text'] ?? 'Ver' }}</a>@endif</span></td>
                            <td class="right nowrap" data-label="Cuándo">{{ $c['at'] ? $c['at']->locale('es')->diffForHumans() : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    <section class="section">
        <header>
            <h2>Últimos errores</h2>
            <span class="lead">Hoy y ayer, sin datos de contexto</span>
        </header>
        <div class="card">
            @if(count($recent) === 0)
                <div class="empty"><h3>Sin errores</h3><p>laravel.log no registra errores ni críticos hoy ni ayer.</p></div>
            @else
                <div class="table-wrap">
                    <table class="table stack-sm">
                        <thead>
                            <tr><th>Mensaje</th><th>Fecha</th><th>Nivel</th></tr>
                        </thead>
                        <tbody>
                            @foreach($recent as $e)
                                <tr>
                                    <td class="primary mono" data-label=""><span style="overflow-wrap:anywhere">{{ $e['message'] }}</span></td>
                                    <td class="nowrap" data-label="Fecha">{{ $e['at']->format('d/m/Y H:i') }}</td>
                                    <td data-label="Nivel"><span class="badge {{ $e['level'] === 'CRITICAL' ? 'bad' : 'warn' }}">{{ $e['level'] === 'CRITICAL' ? 'Crítico' : 'Error' }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>
@endsection
