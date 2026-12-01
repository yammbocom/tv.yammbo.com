@extends('admin.layout')

@section('title', 'Ingresos')

@section('header')
    <div class="p-head">
        <div>
            <p class="p-crumb">Dinero</p>
            <h1>Ingresos</h1>
            <p class="lead">Lo que cobra Stripe de verdad, si los cobros se activan solos y las ventas que se quedaron a medias.</p>
        </div>
        <div class="actions">
            <a class="btn btn-dark" href="{{ route('panel.revenue.index', ['fresh' => 1]) }}">Actualizar desde Stripe</a>
        </div>
    </div>
@endsection

@section('content')
    @php
        $money = fn (int $minor, string $cur) => \App\Support\PanelStripeData::money($minor, $cur);
        $ago = fn ($d) => $d ? $d->locale('es')->diffForHumans() : '—';
        $okStripe = $stripe['ok'];
        $collectedText = $okStripe
            ? (count($stripe['collected']) ? collect($stripe['collected'])->map(fn ($v, $c) => $money($v, $c))->implode(' · ') : '0,00 USD')
            : '—';
        $badgeTone = ['ok' => 'ok', 'warn' => 'warn', 'bad' => 'bad'];
        $badgeWord = ['ok' => 'Todo bien', 'warn' => 'Revisar', 'bad' => 'Atención'];
    @endphp

    @unless($okStripe)
        <div class="alert warn">
            <div><b>No se pudo consultar Stripe.</b> {{ $stripe['error'] }} Los cobros y checkouts de abajo no se muestran; no significa que no haya. Pulsa «Actualizar desde Stripe» para reintentar.</div>
        </div>
    @endunless

    <div class="grid g-4">
        <div class="card kpi">
            <span class="label">MRR estimado</span>
            <span class="fig">${{ number_format($mrr, 2, ',', '.') }}</span>
            <span class="sub">Suscripciones de Stripe activas (anual ÷ 12)@if($orphanStripeRows > 0) · <b>{{ $orphanStripeRows }}</b> {{ $orphanStripeRows === 1 ? 'fila "Stripe"' : 'filas "Stripe"' }} sin id de Stripe no cuentan @endif</span>
        </div>
        <div class="card kpi">
            <span class="label">Clientes de pago</span>
            <span class="fig">{{ number_format($payingCustomers, 0, ',', '.') }}</span>
            <span class="sub">Con una suscripción de Stripe activa</span>
        </div>
        <div class="card kpi">
            <span class="label">Cobrado, últimos 30 días</span>
            <span class="fig">{{ $collectedText }}</span>
            <span class="sub">Neto de reembolsos{{ $okStripe && ($stripe['charges_full'] ?? false) ? ' · mínimo (hay más de 100 cobros)' : '' }}</span>
        </div>
        <div class="card kpi">
            <span class="label">Checkouts sin terminar</span>
            <span class="fig">{{ $okStripe ? number_format($stripe['abandoned_count'], 0, ',', '.') : '—' }}</span>
            <span class="sub">Últimos 30 días{{ $okStripe && ($stripe['sessions_full'] ?? false) ? ' · mínimo' : '' }}</span>
        </div>
    </div>

    <section class="section">
        <header>
            <h2>Estado de cobros</h2>
            <span class="lead">Webhook de Stripe, últimos {{ $webhook['days'] }} días</span>
        </header>
        <div class="card card-pad stack">
            <div class="row">
                <span class="badge {{ $badgeTone[$webhook['tone']] }}">{{ $badgeWord[$webhook['tone']] }}</span>
                <b class="ink">{{ $webhook['text'] }}</b>
            </div>
            <dl class="dl">
                <dt>Modo de la clave</dt>
                <dd>
                    @if($webhook['mode'] === 'LIVE')<span class="badge ok plain">LIVE (cobros reales)</span>
                    @elseif($webhook['mode'] === 'TEST')<span class="badge warn plain">TEST (solo pruebas)</span>
                    @else<span class="badge bad plain">Sin clave</span>@endif
                </dd>
                <dt>Último evento aceptado (caché)</dt>
                <dd>
                    @if($webhook['last_at'])
                        {{ $ago($webhook['last_at']) }} <span class="muted">· {{ $webhook['last_at']->format('d/m/Y H:i') }} · <span class="mono">{{ $webhook['last_type'] }}</span></span>
                    @else
                        <span class="muted">Ninguno todavía</span>
                    @endif
                </dd>
                <dt>Secreto del webhook</dt>
                <dd>{{ $webhook['has_secret'] ? 'Configurado' : 'Falta' }}</dd>
                <dt>Activaciones automáticas</dt>
                <dd class="num">{{ $webhook['activated'] }}</dd>
                <dt>Entregas rechazadas</dt>
                <dd>
                    <span class="num">{{ $webhook['rejected'] }}</span>
                    @if($webhook['rejected'] > 0)
                        <span class="muted">· {{ $webhook['rejected_live'] }} de modo LIVE @if($webhook['last_rejected']) · última {{ $ago($webhook['last_rejected']) }}@endif</span>
                    @endif
                </dd>
                <dt>Pagos sin activar</dt>
                <dd>
                    <span class="num">{{ $webhook['errors'] }}</span>
                    @if($webhook['errors'] > 0)
                        <span class="muted">· fallo al activar o pago sin usuario/plan · último {{ $ago($webhook['last_error']) }}</span>
                    @endif
                </dd>
                @if($webhook['no_plan'] > 0)
                    <dt>Precios sin plan</dt>
                    <dd class="num">{{ $webhook['no_plan'] }}</dd>
                @endif
            </dl>
            <p class="muted">Un rechazo de modo LIVE significa que Stripe envió un evento real y la firma no coincidió; los de prueba no afectan a los cobros.</p>
        </div>
    </section>

    <section class="section">
        <header>
            <h2>Últimos cobros</h2>
            <span class="lead">@if($okStripe)Datos de Stripe {{ $ago($stripe['fetched_at']) }}@endif</span>
        </header>
        <div class="card">
            @if(! $okStripe)
                <div class="empty"><h3>Sin datos de Stripe</h3><p>No se pudo consultar; mira el aviso de arriba.</p></div>
            @elseif(count($stripe['charges']) === 0)
                <div class="empty"><h3>Aún no hay cobros</h3><p>Cuando un cliente pague, aparecerá aquí.</p></div>
            @else
                <div class="table-wrap">
                    <table class="table stack-sm">
                        <thead>
                            <tr><th>Fecha</th><th>Cliente</th><th class="right">Importe</th><th>Estado</th><th class="right">Reembolsado</th></tr>
                        </thead>
                        <tbody>
                            @foreach(array_slice($stripe['charges'], 0, 20) as $c)
                                <tr>
                                    <td class="primary nowrap" data-label="">{{ $c['at']->format('d/m/Y H:i') }}</td>
                                    <td data-label="Cliente">
                                        @if($c['user'])
                                            <a href="{{ route('panel.users.edit', $c['user']->id) }}">{{ $c['user']->email }}</a>
                                        @else
                                            <span class="muted">{{ $c['email'] !== '' ? $c['email'] : 'Sin email' }}</span>
                                        @endif
                                    </td>
                                    <td class="num right ink" data-label="Importe">{{ $money($c['amount'], $c['currency']) }}</td>
                                    <td data-label="Estado">
                                        @if($c['status'] === 'succeeded' && $c['refunded'] >= $c['amount'] && $c['amount'] > 0)<span class="badge">Reembolsado</span>
                                        @elseif($c['status'] === 'succeeded')<span class="badge ok">Cobrado</span>
                                        @elseif($c['status'] === 'failed')<span class="badge bad">Fallido</span>
                                        @else<span class="badge warn">Pendiente</span>@endif
                                    </td>
                                    <td class="num right" data-label="Reembolsado">{{ $c['refunded'] > 0 ? $money($c['refunded'], $c['currency']) : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>

    <section class="section">
        <header>
            <h2>Checkouts</h2>
            <span class="lead">Intentos de pago de los últimos 30 días, por nivel de precio del país</span>
        </header>
        @php
            $tierName = ['full' => 'Completo', 'medio' => 'Intermedio', 'bajo' => 'Bajo'];
            $attemptTotal = $attempts['open'] + $attempts['completed'] + $attempts['unfinished'];
        @endphp
        <div class="stack">
        <div class="grid g-3">
            <div class="card kpi">
                <span class="label">Abiertos</span>
                <span class="fig">{{ number_format($attempts['open'], 0, ',', '.') }}</span>
                <span class="sub">En curso: menos de 24 h</span>
            </div>
            <div class="card kpi">
                <span class="label">Completados</span>
                <span class="fig">{{ number_format($attempts['completed'], 0, ',', '.') }}</span>
                <span class="sub">Pagaron{{ $attemptTotal > 0 ? ' · '.number_format($attempts['completed'] / $attemptTotal * 100, 0).' % del total' : '' }}</span>
            </div>
            <div class="card kpi">
                <span class="label">Sin terminar</span>
                <span class="fig">{{ number_format($attempts['unfinished'], 0, ',', '.') }}</span>
                <span class="sub">Abiertos de más de 24 h, parados o agotados</span>
            </div>
        </div>
        <div class="grid g-4">
            <div class="card kpi">
                <span class="label">Correo 1 · +1 h</span>
                <span class="fig">{{ number_format($recovery['steps'][1], 0, ',', '.') }}</span>
                <span class="sub">Enviados, 30 días</span>
            </div>
            <div class="card kpi">
                <span class="label">Correo 2 · +24 h</span>
                <span class="fig">{{ number_format($recovery['steps'][2], 0, ',', '.') }}</span>
                <span class="sub">Enviados, 30 días</span>
            </div>
            <div class="card kpi">
                <span class="label">Correo 3 · 50 %</span>
                <span class="fig">{{ number_format($recovery['steps'][3], 0, ',', '.') }}</span>
                <span class="sub">Enviados, 30 días</span>
            </div>
            <div class="card kpi">
                <span class="label">Recuperados</span>
                <span class="fig">{{ number_format($recovery['recovered'], 0, ',', '.') }}</span>
                <span class="sub">Pagaron tras algún correo · {{ number_format($recovery['optOut'], 0, ',', '.') }} {{ $recovery['optOut'] === 1 ? 'baja' : 'bajas' }} de recordatorios</span>
            </div>
        </div>
        <div class="card">
            @if($attemptTotal === 0)
                <div class="empty"><h3>Aún no hay intentos</h3><p>Cada vez que alguien pulse «pagar» aparecerá aquí, con el nivel de precio de su país.</p></div>
            @else
                <div class="table-wrap">
                    <table class="table stack-sm">
                        <thead>
                            <tr><th>Nivel</th><th class="right">Abiertos</th><th class="right">Completados</th><th class="right">Sin terminar</th></tr>
                        </thead>
                        <tbody>
                            @foreach($attempts['tiers'] as $t => $row)
                                <tr>
                                    <td class="primary ink" data-label="">{{ $tierName[$t] }}</td>
                                    <td class="num right" data-label="Abiertos">{{ $row['open'] }}</td>
                                    <td class="num right" data-label="Completados">{{ $row['completed'] }}</td>
                                    <td class="num right" data-label="Sin terminar">{{ $row['unfinished'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
        </div>
    </section>

    <section class="section">
        <header>
            <h2>Checkouts sin terminar (30 días)</h2>
            <span class="lead">Gente que llegó a pagar y no lo hizo: escríbeles</span>
        </header>
        <div class="card">
            @if(! $okStripe)
                <div class="empty"><h3>Sin datos de Stripe</h3><p>No se pudo consultar; mira el aviso de arriba.</p></div>
            @elseif(count($stripe['abandoned']) === 0)
                <div class="empty"><h3>Ningún checkout abandonado</h3><p>En los últimos 30 días nadie dejó un pago a medias.</p></div>
            @else
                <div class="table-wrap">
                    <table class="table stack-sm">
                        <thead>
                            <tr><th>Fecha</th><th>Usuario</th><th>Plan</th><th>Estado</th></tr>
                        </thead>
                        <tbody>
                            @foreach(array_slice($stripe['abandoned'], 0, 50) as $s)
                                <tr>
                                    <td class="primary nowrap" data-label="">{{ $s['at']->format('d/m/Y H:i') }}</td>
                                    <td data-label="Usuario">
                                        @if($s['user'])
                                            <a href="{{ route('panel.users.edit', $s['user']->id) }}">{{ $s['user']->email }}</a>
                                        @else
                                            <span class="muted">{{ $s['email'] !== '' ? $s['email'] : 'Sin email' }}</span>
                                        @endif
                                    </td>
                                    <td data-label="Plan"><span>{{ $s['plan'] ?? '—' }}@if($s['cycle'] !== '') <span class="muted">· {{ \App\Support\PanelLabels::text('cycle', $s['cycle']) }}</span>@endif</span></td>
                                    <td data-label="Estado">
                                        @if($s['status'] === 'open')<span class="badge warn">Abierto</span>@else<span class="badge">Caducado</span>@endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>

    <section class="section">
        <header>
            <h2>Planes</h2>
            <span class="lead">Precios y suscriptores activos por origen</span>
        </header>
        <div class="card">
            @if($plans->isEmpty())
                <div class="empty"><h3>Sin planes</h3><p>Crea un plan para empezar a vender.</p></div>
            @else
                <div class="table-wrap">
                    <table class="table stack-sm">
                        <thead>
                            <tr>
                                <th>Plan</th><th class="right">Mensual</th><th class="right">Anual</th>
                                @foreach($vendors as $v)<th class="right">{{ \App\Support\PanelLabels::text('vendor', $v) }}</th>@endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($plans as $plan)
                                <tr>
                                    <td class="primary ink" data-label="">{{ $plan->name }} @unless($plan->active)<span class="badge">Inactivo</span>@endunless</td>
                                    <td class="num right" data-label="Mensual">{{ $plan->monthly_price !== null ? '$'.number_format((float) $plan->monthly_price, 2, ',', '.') : '—' }}</td>
                                    <td class="num right" data-label="Anual">{{ $plan->yearly_price !== null ? '$'.number_format((float) $plan->yearly_price, 2, ',', '.') : '—' }}</td>
                                    @foreach($vendors as $v)
                                        <td class="num right" data-label="{{ \App\Support\PanelLabels::text('vendor', $v) }}">{{ $matrix[$plan->id][$v] ?? 0 }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>
@endsection
