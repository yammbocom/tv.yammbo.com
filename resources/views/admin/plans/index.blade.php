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
                    <div class="row">
                        <a href="{{ route('panel.plans.edit', $plan) }}" class="btn btn-dark btn-sm">Editar</a>
                    </div>
                </div>
            @endforeach
        </div>
    @endif
@endsection
