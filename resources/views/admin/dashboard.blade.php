@extends('admin.layout')

@section('title', 'Resumen')

@php
    $i = $insights;
    $first = trim(explode(' ', (string) auth()->user()?->name)[0] ?? '');
    $hoy = now()->locale('es')->translatedFormat('l j \d\e F \d\e Y');
    $age = \Illuminate\Support\Carbon::createFromTimestamp($i['generated_at'] ?? time())->locale('es')->diffForHumans();

    // Altas por día -> trazo del sparkline (viewBox 300x56, escala propia).
    $series = $i['signups'] ?? [];
    $spark = null;
    if (count($series) > 1 && max($series) > 0) {
        $max = max($series);
        $step = 300 / (count($series) - 1);
        $pts = [];
        foreach ($series as $k => $v) {
            $pts[] = round($k * $step, 1).' '.round(52 - ($v / $max) * 48, 1);
        }
        $line = 'M'.implode(' L', $pts);
        $spark = ['line' => $line, 'area' => $line.' L300 56 L0 56 Z', 'max' => $max];
    }

    $maxCountry = max(1, ...array_map(fn ($c) => $c['users'], $i['countries'] ?: [['users' => 1]]));
    $kind = ['series' => 'Serie', 'live' => 'En vivo'];
@endphp

@section('header')
    <div class="p-head">
        <div>
            <h1>Resumen</h1>
            <p class="lead">{{ ucfirst($hoy) }}. {{ $first !== '' ? 'Hola, '.$first.': así va' : 'Así va' }} Yammbo Tv.</p>
        </div>
        <div class="actions">
            @if(\Illuminate\Support\Facades\Route::has('panel.revenue.index'))
                <a class="btn" href="{{ route('panel.revenue.index') }}">Ingresos</a>
            @endif
            <a class="btn btn-dark" href="{{ route('panel.push.index') }}">Enviar push</a>
        </div>
    </div>
@endsection

@section('content')
    <div class="grid g-4">
        <div class="card kpi">
            <span class="label">Usuarios</span>
            <span class="fig">{{ number_format($stats['users']) }}</span>
            <span class="sub"><b class="trend-up">+{{ number_format($i['new30']) }}</b> altas en 30 días</span>
        </div>
        <div class="card kpi">
            <span class="label">Activos en 7 días</span>
            <span class="fig">{{ number_format($i['active']['d7']) }}</span>
            <span class="sub">Hoy <b>{{ number_format($i['active']['d1']) }}</b> &middot; 30 días <b>{{ number_format($i['active']['d30']) }}</b></span>
        </div>
        <div class="card kpi">
            <span class="label">Pagando con tarjeta</span>
            <span class="fig">{{ number_format($i['vendors']['stripe']) }}</span>
            <span class="sub">&asymp; <b>${{ number_format($i['mrr'], 2) }}</b>/mes &middot; Promoción {{ number_format($i['vendors']['promo']) }} &middot; A mano {{ number_format($i['vendors']['manual']) }} &middot; Prueba {{ number_format($i['vendors']['trial']) }}</span>
        </div>
        <div class="card kpi">
            <span class="label">Aparatos en uso (7 días)</span>
            <span class="fig">{{ number_format($i['devices7']['tv'] + $i['devices7']['movil']) }}</span>
            <span class="sub">Televisores <b>{{ number_format($i['devices7']['tv']) }}</b> &middot; Teléfonos <b>{{ number_format($i['devices7']['movil']) }}</b></span>
        </div>
    </div>

    <div class="grid g-4" style="margin-top:16px">
        <div class="card kpi">
            <span class="label">Suscripciones activas/trial</span>
            <span class="fig">{{ number_format($stats['active_subscriptions']) }}</span>
            <span class="sub"><a href="{{ route('panel.subscriptions.index') }}">Ver suscripciones</a></span>
        </div>
        <div class="card kpi">
            <span class="label">Planes activos</span>
            <span class="fig">{{ number_format($stats['active_plans']) }}</span>
            <span class="sub"><a href="{{ route('panel.plans.index') }}">Ver planes</a></span>
        </div>
        <div class="card kpi">
            <span class="label">Push enviados</span>
            <span class="fig">{{ number_format($stats['push_sent']) }}</span>
            <span class="sub"><a href="{{ route('panel.push.index') }}">Enviar push</a></span>
        </div>
        <div class="card kpi">
            <span class="label">Expulsiones por límite (7 días)</span>
            <span class="fig">{{ number_format($i['kicks7']) }}</span>
            <span class="sub">Aparatos echados por pasar el límite</span>
        </div>
    </div>

    <div class="grid g-2" style="margin-top:16px">
        <div class="card">
            <header><h3>Altas por día</h3><span class="muted">últimos 30 días</span></header>
            <div class="body stack">
                @if($spark)
                    <svg class="spark" viewBox="0 0 300 56" preserveAspectRatio="none" role="img" aria-label="Altas por día en los últimos 30 días, máximo {{ $spark['max'] }} en un día">
                        <path class="area" d="{{ $spark['area'] }}"/>
                        <path class="line" d="{{ $spark['line'] }}"/>
                    </svg>
                @endif
                <dl class="dl">
                    <dt>Altas en 30 días</dt><dd>{{ number_format($i['new30']) }}</dd>
                    <dt>Llegaron a usar la app</dt><dd>{{ number_format($i['activated30']) }}@if($i['new30'] > 0) <span class="muted">({{ round($i['activated30'] / $i['new30'] * 100) }}%)</span>@endif</dd>
                    @if($spark)<dt>Mejor día</dt><dd>{{ number_format($spark['max']) }} altas</dd>@endif
                </dl>
            </div>
        </div>

        <div class="card">
            <header><h3>De dónde nos ven</h3><span class="muted">usuarios por país</span></header>
            <div class="body">
                @if(count($i['countries']))
                    <div class="bars">
                        @foreach($i['countries'] as $c)
                            <div class="bar">
                                <span class="truncate">{{ $c['name'] }}</span>
                                <div class="track"><div class="fill" style="width:{{ max(3, round($c['users'] / $maxCountry * 100)) }}%"></div></div>
                                <span class="num ink nowrap right" style="min-width:7.5rem">{{ number_format($c['users']) }} <span class="muted">&middot; {{ number_format($c['active7']) }} {{ $c['active7'] === 1 ? 'activo' : 'activos' }}</span></span>
                            </div>
                        @endforeach
                    </div>
                    <p class="muted" style="margin-top:14px;font-size:13px">Aparatos con ubicación: {{ number_format($i['located']) }}. Se completa solo a medida que la gente abre la app.</p>
                @else
                    <div class="empty">
                        <h3>Todavía sin datos</h3>
                        <p>El país se guarda cuando cada aparato abre la app (desde el 26/11/2026).</p>
                    </div>
                @endif
            </div>
        </div>
    </div>

    <section class="section">
        <header><h2>Lo más visto</h2><span class="lead">últimos 7 días</span></header>
        <div class="card">
            @if(count($i['top']))
                <div class="table-wrap">
                    <table class="table stack-sm">
                        <thead><tr><th>Título</th><th class="right">Personas</th><th class="right">Tiempo</th></tr></thead>
                        <tbody>
                            @foreach($i['top'] as $t)
                                <tr>
                                    <td class="primary ink">{{ $t->title }} <span class="badge plain">{{ $kind[$t->kind] ?? 'Película' }}</span></td>
                                    <td class="num right" data-label="Personas">{{ number_format($t->viewers) }}</td>
                                    <td class="num right nowrap" data-label="Tiempo">{{ \App\Support\PanelStats::duration((int) $t->secs) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="empty">
                    <h3>Sin datos todavía</h3>
                    <p>Lo envía la app de TV desde la versión 4.99.20 build 64 al cerrar el reproductor.</p>
                </div>
            @endif
        </div>
    </section>

    <section class="section">
        <header><h2>Cuentas que parecen compartidas</h2><span class="lead">últimos 30 días</span></header>
        <div class="card">
            @if(count($i['shared']))
                <div class="table-wrap">
                    <table class="table stack-sm">
                        <thead><tr><th>Cuenta</th><th class="right">Expulsiones</th><th>Países</th><th></th></tr></thead>
                        <tbody>
                            @foreach($i['shared'] as $s)
                                @php($sName = $s->user->name ?? '#'.$s->user_id)
                                <tr>
                                    <td class="primary">
                                        <div class="cell-user">
                                            <span class="avatar">{{ mb_strtoupper(mb_substr($sName, 0, 1)) ?: '?' }}</span>
                                            <span class="who"><b>{{ $sName }}</b><span>{{ $s->user->email ?? '' }}</span></span>
                                        </div>
                                    </td>
                                    <td class="num right" data-label="Expulsiones">
                                        @if((int) $s->kicks > 0)<span class="badge warn">{{ (int) $s->kicks }}</span>@else<span class="muted">0</span>@endif
                                    </td>
                                    <td data-label="Países">{{ $s->where ?: '—' }}</td>
                                    <td class="actions"><a class="btn btn-sm" href="{{ route('panel.users.edit', $s->user_id) }}">Ver</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="empty">
                    <h3>Ninguna cuenta sospechosa</h3>
                    <p>Sin cuentas con 3 o más expulsiones o uso desde varios países en los últimos 30 días.</p>
                </div>
            @endif
        </div>
    </section>

    <div class="grid g-2" style="margin-top:36px">
        <div class="card">
            <header><h3>Usuarios recientes</h3><a href="{{ route('panel.users.index') }}">Ver todos</a></header>
            @if($recentUsers->isNotEmpty())
                <div class="table-wrap">
                    <table class="table">
                        <tbody>
                            @foreach($recentUsers as $recentUser)
                                <tr>
                                    <td>
                                        <div class="cell-user">
                                            <span class="avatar">{{ mb_strtoupper(mb_substr((string) $recentUser->name, 0, 1)) ?: '?' }}</span>
                                            <span class="who"><b><a class="ink" href="{{ route('panel.users.edit', $recentUser->id) }}">{{ $recentUser->name }}</a></b><span>{{ $recentUser->email }}</span></span>
                                        </div>
                                    </td>
                                    <td class="num right muted" style="white-space:normal;min-width:6rem">{{ $recentUser->created_at?->format('d/m/Y H:i') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="empty"><h3>Sin usuarios todavía</h3><p>Aparecerán aquí cuando alguien se registre.</p></div>
            @endif
        </div>

        <div class="card">
            <header><h3>Suscripciones recientes</h3><a href="{{ route('panel.subscriptions.index') }}">Ver todas</a></header>
            @if($recentSubscriptions->isNotEmpty())
                <div class="table-wrap">
                    <table class="table">
                        <tbody>
                            @foreach($recentSubscriptions as $recentSubscription)
                                @php($rsName = $recentSubscription->user->name ?? $recentSubscription->user->email ?? 'N/A')
                                <tr>
                                    <td>
                                        <div class="cell-user">
                                            <span class="avatar">{{ mb_strtoupper(mb_substr((string) $rsName, 0, 1)) ?: '?' }}</span>
                                            <span class="who">
                                                <b>@if($recentSubscription->user)<a class="ink" href="{{ route('panel.users.edit', $recentSubscription->user->id) }}">{{ $rsName }}</a>@else{{ $rsName }}@endif</b>
                                                <span>{{ $recentSubscription->plan->name ?? 'Sin plan' }}</span>
                                            </span>
                                        </div>
                                    </td>
                                    <td class="right">
                                        {!! \App\Support\PanelLabels::badge('status', $recentSubscription->status) !!}
                                        <span class="muted num" style="display:block;font-size:12.5px;margin-top:4px">{{ $recentSubscription->created_at?->format('d/m/Y H:i') }}</span>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="empty"><h3>Sin suscripciones todavía</h3><p>Aparecerán aquí cuando alguien se suscriba.</p></div>
            @endif
        </div>
    </div>

    <p class="muted" style="margin-top:28px;font-size:13px">Estadísticas actualizadas {{ $age }}. <a href="{{ route('panel.dashboard', ['fresh' => 1]) }}">Actualizar ahora</a></p>
@endsection
