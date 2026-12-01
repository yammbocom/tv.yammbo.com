@extends('admin.layout')

@section('title', 'Planes')

@section('header')
    <div class="p-head">
        <div>
            <p class="p-crumb">Dinero</p>
            <h1>Planes</h1>
            <p class="lead">Los planes que se venden en /pricing: precio, rol que reciben y estado.</p>
        </div>
    </div>
@endsection

@section('content')
    @if($plans->isEmpty())
        <div class="card"><div class="empty"><h3>Sin planes todavía</h3><p>Cuando existan planes aparecerán aquí para editarlos.</p></div></div>
    @else
        @php
            $tierPrices = \App\Support\PanelStats::tierPrices();
            $tierName = ['full' => 'Completo', 'medio' => 'Intermedio', 'bajo' => 'Bajo'];
            $money = fn ($row) => $row ? '$'.number_format((float) $row->amount, 2) : '—';
        @endphp
        <div class="grid g-3">
            @foreach($plans as $plan)
                <div class="card card-pad stack">
                    <div class="spread">
                        <h3>{{ $plan->name }}</h3>
                        @if($plan->active)<span class="badge ok">Activo</span>@else<span class="badge">Inactivo</span>@endif
                    </div>
                    <dl class="dl">
                        <dt>Mensual</dt><dd class="num">{{ $plan->monthly_price !== null ? '$'.number_format((float) $plan->monthly_price, 2).' USD / mes' : '—' }}</dd>
                        <dt>Anual</dt><dd class="num">{{ $plan->yearly_price !== null ? '$'.number_format((float) $plan->yearly_price, 2).' USD / año' : '—' }}</dd>
                        <dt>Rol</dt><dd>{{ $plan->role->name ?? '—' }}</dd>
                        <dt>Orden</dt><dd class="num">{{ $plan->sort_order }}</dd>
                    </dl>
                    <div class="stack" style="gap:4px">
                        <span class="muted">Price IDs de Stripe</span>
                        <span class="mono muted" style="overflow-wrap:anywhere">Mensual: {{ $plan->monthly_price_id ?: '—' }}</span>
                        <span class="mono muted" style="overflow-wrap:anywhere">Anual: {{ $plan->yearly_price_id ?: '—' }}</span>
                    </div>
                    <div class="stack" style="gap:4px">
                        <span class="muted">Precio por país (solo lectura)</span>
                        <dl class="dl">
                            @foreach($tierName as $tier => $label)
                                <dt>{{ $label }}</dt>
                                <dd class="num">{{ $money($tierPrices->get($plan->id.'|'.$tier.'|month')) }} / mes · {{ $money($tierPrices->get($plan->id.'|'.$tier.'|year')) }} / año</dd>
                            @endforeach
                        </dl>
                    </div>
                    <div class="row">
                        <a href="{{ route('panel.plans.edit', $plan) }}" class="btn btn-dark btn-sm">Editar</a>
                    </div>
                </div>
            @endforeach
        </div>

        <section class="section">
            <header>
                <h2>Países por nivel</h2>
                <span class="lead">El nivel sale del país de la conexión; el precio regional queda para siempre en la suscripción</span>
            </header>
            <div class="card card-pad">
                <dl class="dl">
                    <dt>Completo</dt><dd>Todo lo demás (incluye EE. UU., Canadá, Puerto Rico y Europa) y cuando no se conoce el país</dd>
                    <dt>Intermedio</dt><dd class="mono">{{ implode(' ', \App\Support\Pricing::MEDIO) }}</dd>
                    <dt>Bajo</dt><dd class="mono">{{ implode(' ', \App\Support\Pricing::BAJO) }}</dd>
                </dl>
            </div>
        </section>
    @endif
@endsection
