@extends('admin.layout')

@section('title', 'Usuarios')

@section('header')
    <div class="p-head">
        <div>
            <p class="p-crumb">Clientes</p>
            <h1>Usuarios</h1>
            <p class="lead">{{ number_format($users->total(), 0, ',', '.') }} {{ $users->total() === 1 ? 'usuario' : 'usuarios' }}{{ $search !== '' || $filter !== '' ? ' con los filtros actuales' : '' }}.</p>
        </div>
        <div class="actions">
            <a class="btn btn-dark" href="{{ route('panel.users.export', array_filter(['q' => $search, 'f' => $filter])) }}">Exportar CSV</a>
        </div>
    </div>
@endsection

@section('content')
    <form method="GET" action="{{ route('panel.users.index') }}" class="toolbar">
        <label class="search">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
            <span class="sr-only">Buscar por nombre o email</span>
            <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Buscar por nombre o email">
        </label>
        @if($filter !== '')
            <input type="hidden" name="f" value="{{ $filter }}">
        @endif
        <div class="chips">
            @foreach($filters as $key => $label)
                <a class="chip" href="{{ route('panel.users.index', array_filter(['q' => $search, 'f' => $key])) }}" @if($filter === (string) $key) aria-current="true" @endif>{{ $label }}</a>
            @endforeach
        </div>
    </form>

    <div class="card">
        @if($users->isEmpty())
            <div class="empty">
                <h3>Sin resultados</h3>
                <p>Ningún usuario coincide con los filtros.@if($search !== '' || $filter !== '') <a href="{{ route('panel.users.index') }}">Quitar filtros</a>@endif</p>
            </div>
        @else
        <div class="table-wrap">
            <table class="table stack-sm">
                <thead>
                    <tr>
                        <th>Usuario</th>
                        <th>Suscripción</th>
                        <th class="right">Aparatos</th>
                        <th>Última actividad</th>
                        <th>Alta</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($users as $user)
                        @php
                            $m = $meta[$user->id] ?? null;
                            $s = $subs[$user->id] ?? null;
                            $seen = $m && $m['last_seen'] ? \Carbon\Carbon::parse($m['last_seen'])->timezone('America/Managua') : null;
                            $display = trim((string) $user->name) !== '' ? $user->name : 'Sin nombre';
                        @endphp
                        <tr>
                            <td class="primary" data-label="Usuario">
                                <div class="cell-user">
                                    <span class="avatar">{{ mb_strtoupper(mb_substr(trim((string) $user->name) !== '' ? $user->name : $user->email, 0, 1)) }}</span>
                                    <span class="who">
                                        <b>{{ $display }}</b>
                                        <span>{{ $user->email }}</span>
                                    </span>
                                </div>
                            </td>
                            <td data-label="Suscripción">
                                @if($s)
                                    <span class="row">
                                        {!! \App\Support\PanelLabels::badge('vendor', $s->vendor_slug) !!}
                                        {!! \App\Support\PanelLabels::badge('status', $s->status) !!}
                                    </span>
                                @else
                                    <span class="muted">Sin suscripción</span>
                                @endif
                            </td>
                            <td class="num right" data-label="Aparatos">
                                @if($m && $m['devices'] > 0)
                                    <a href="{{ route('panel.devices.index', ['user' => $user->id]) }}">{{ $m['devices'] }}</a>
                                @else
                                    <span class="muted">0</span>
                                @endif
                            </td>
                            <td class="nowrap" data-label="Última actividad">
                                @if($seen)
                                    <span title="{{ $seen->format('d/m/Y H:i') }}">{{ $seen->locale('es')->diffForHumans() }}</span>
                                @else
                                    <span class="muted">Nunca</span>
                                @endif
                            </td>
                            <td class="nowrap muted" data-label="Alta">{{ $user->created_at?->timezone('America/Managua')->format('d/m/Y H:i') }}</td>
                            <td class="actions">
                                <a class="btn btn-sm" href="{{ route('panel.users.edit', $user) }}">Editar</a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $users->withQueryString()->links('admin.partials.pagination') }}
        @endif
    </div>
@endsection
