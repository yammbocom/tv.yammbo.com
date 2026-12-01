@extends('admin.layout')

@section('title', 'Suscripciones')

@section('header')
    <div class="p-head">
        <div>
            <p class="p-crumb">Clientes</p>
            <h1>Suscripciones</h1>
            <p class="lead">{{ number_format($subscriptions->total(), 0, ',', '.') }} {{ $subscriptions->total() === 1 ? 'suscripción' : 'suscripciones' }}{{ $search !== '' || $status !== '' || $vendor !== '' ? ' con los filtros actuales' : '' }}.</p>
        </div>
        <div class="actions">
            <a class="btn btn-dark" href="{{ route('panel.subscriptions.export', array_filter(['q' => $search, 'status' => $status, 'vendor' => $vendor])) }}">Exportar CSV</a>
        </div>
    </div>
@endsection

@section('content')
    @php
        $chips = ['active' => 'Activas', 'cancelled' => 'Canceladas', '' => 'Todas'];
    @endphp
    <form method="GET" action="{{ route('panel.subscriptions.index') }}" class="toolbar">
        <label class="search">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            <span class="sr-only">Buscar por usuario o id de Stripe</span>
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Email, nombre o id de Stripe">
        </label>
        @if($status !== '')
            <input type="hidden" name="status" value="{{ $status }}">
        @endif
        <label>
            <span class="sr-only">Origen</span>
            <select class="select" name="vendor" onchange="this.form.submit()">
                <option value="">Todos los orígenes</option>
                @foreach($vendors as $v)
                    <option value="{{ $v }}" @selected($vendor === $v)>{{ \App\Support\PanelLabels::text('vendor', $v) }}</option>
                @endforeach
            </select>
        </label>
        <div class="chips">
            @foreach($chips as $key => $label)
                <a class="chip" href="{{ route('panel.subscriptions.index', array_filter(['q' => $search, 'status' => $key, 'vendor' => $vendor])) }}" @if($status === (string) $key) aria-current="true" @endif>{{ $label }}</a>
            @endforeach
        </div>
    </form>

    <div class="card">
        @if($subscriptions->isEmpty())
            <div class="empty">
                <h3>Sin resultados</h3>
                <p>Ninguna suscripción coincide con los filtros.@if($search !== '' || $status !== '' || $vendor !== '') <a href="{{ route('panel.subscriptions.index') }}">Quitar filtros</a>@endif</p>
            </div>
        @else
        <div class="table-wrap">
            <table class="table stack-sm">
                <thead>
                    <tr>
                        <th>Usuario</th>
                        <th>Plan</th>
                        <th>Origen</th>
                        <th>Estado</th>
                        <th>Ciclo</th>
                        <th>Fin</th>
                        <th>Alta</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($subscriptions as $subscription)
                        @php($u = $subscription->user)
                        <tr>
                            <td class="primary" data-label="Usuario">
                                <div class="cell-user">
                                    <span class="avatar">{{ $u ? mb_strtoupper(mb_substr(trim((string) $u->name) !== '' ? $u->name : $u->email, 0, 1)) : '?' }}</span>
                                    <span class="who">
                                        <b>{{ $u ? (trim((string) $u->name) !== '' ? $u->name : 'Sin nombre') : 'Usuario eliminado' }}</b>
                                        <span>{{ $u->email ?? '#'.$subscription->id }}</span>
                                    </span>
                                </div>
                            </td>
                            <td data-label="Plan">{{ $subscription->plan->name ?? '—' }}</td>
                            <td data-label="Origen">{!! \App\Support\PanelLabels::badge('vendor', $subscription->vendor_slug) !!}</td>
                            <td data-label="Estado">{!! \App\Support\PanelLabels::badge('status', $subscription->status) !!}</td>
                            <td data-label="Ciclo">{!! \App\Support\PanelLabels::badge('cycle', $subscription->cycle) !!}</td>
                            {{-- trial_ends_at/ends_at llegan como string plano a propósito (ver Subscription::casts()); se parsean con Carbon aquí --}}
                            <td class="nowrap" data-label="Fin">
                                @if($subscription->ends_at)
                                    {{ \Carbon\Carbon::parse($subscription->ends_at)->timezone('America/Managua')->format('d/m/Y H:i') }}
                                @else
                                    <span class="muted">Sin fin</span>
                                @endif
                            </td>
                            <td class="nowrap muted" data-label="Alta">{{ $subscription->created_at?->timezone('America/Managua')->format('d/m/Y H:i') }}</td>
                            <td class="actions">
                                {{-- Sin usuario vivo no hay nada que cancelar: el controlador lo rechaza igual --}}
                                @if($subscription->status !== 'cancelled' && $u)
                                    <form method="POST" action="{{ route('panel.subscriptions.cancel', $subscription) }}"
                                          data-confirm="{{ $subscription->vendor_slug === 'stripe' ? 'Se cancela también en Stripe: no se renueva y el acceso sigue hasta el fin del período pagado.' : 'No tiene cobro en Stripe: el acceso se corta ya.' }}"
                                          data-confirm-title="¿Cancelar la suscripción #{{ $subscription->id }} de {{ $u->email }}?"
                                          data-confirm-ok="Cancelar suscripción" data-confirm-danger>
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-danger">Cancelar</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $subscriptions->withQueryString()->links('admin.partials.pagination') }}
        @endif
    </div>
@endsection
