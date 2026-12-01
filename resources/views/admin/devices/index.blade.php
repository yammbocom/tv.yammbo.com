@extends('admin.layout')

@section('title', 'Aparatos')

@section('header')
    <div class="p-head">
        <div>
            <p class="p-crumb">Clientes</p>
            <h1>Aparatos</h1>
            <p class="lead">Televisores y teléfonos vinculados a una cuenta. Cerrar sesión expulsa el aparato; el cliente puede volver a vincularlo.</p>
        </div>
    </div>
@endsection

@section('content')
    @php
        // Los chips conservan el resto de filtros (búsqueda, plataforma, estado, usuario)
        $link = fn (array $over) => route('panel.devices.index', array_filter(array_merge([
            'q' => $search, 'p' => $platform, 's' => $state, 'user' => $filterUser?->id,
        ], $over)));
    @endphp

    <div class="grid g-4">
        <div class="card kpi">
            <span class="label">En uso (7 días)</span>
            <span class="fig">{{ number_format((int) $kpi->used7, 0, ',', '.') }}</span>
            <span class="sub">aparatos activos con uso reciente</span>
        </div>
        <div class="card kpi">
            <span class="label">Televisores</span>
            <span class="fig">{{ number_format((int) $kpi->tv, 0, ',', '.') }}</span>
            <span class="sub">vinculados y no expulsados</span>
        </div>
        <div class="card kpi">
            <span class="label">Móviles</span>
            <span class="fig">{{ number_format((int) $kpi->movil, 0, ',', '.') }}</span>
            <span class="sub">vinculados y no expulsados</span>
        </div>
        <div class="card kpi">
            <span class="label">Cerrados (30 días)</span>
            <span class="fig">{{ number_format((int) $kpi->revoked30, 0, ',', '.') }}</span>
            <span class="sub">sesiones expulsadas</span>
        </div>
    </div>

    <section class="section">
        <form method="GET" action="{{ route('panel.devices.index') }}" class="toolbar">
            <label class="search">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
                <span class="sr-only">Buscar por email, aparato o país</span>
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Email, aparato o país">
            </label>
            @foreach(['p' => $platform, 's' => $state, 'user' => $filterUser?->id] as $k => $v)
                @if($v)
                    <input type="hidden" name="{{ $k }}" value="{{ $v }}">
                @endif
            @endforeach
            <div class="chips">
                @foreach(['' => 'Todos', 'tv' => 'TV', 'movil' => 'Móvil'] as $key => $label)
                    <a class="chip" href="{{ $link(['p' => $key]) }}" @if($platform === (string) $key) aria-current="true" @endif>{{ $label }}</a>
                @endforeach
            </div>
            <div class="chips">
                @foreach(['' => 'Todos', 'activos' => 'Activos', 'revocados' => 'Revocados'] as $key => $label)
                    <a class="chip" href="{{ $link(['s' => $key]) }}" @if($state === (string) $key) aria-current="true" @endif>{{ $label }}</a>
                @endforeach
            </div>
            @if($filterUser)
                <div class="chips">
                    <a class="chip" href="{{ $link(['user' => null]) }}" aria-current="true" title="Quitar el filtro de usuario">{{ $filterUser->email }} ×</a>
                </div>
            @endif
        </form>

        <div class="card">
            @if($devices->isEmpty())
                <div class="empty">
                    <h3>Sin aparatos</h3>
                    <p>Ningún aparato coincide con los filtros.</p>
                </div>
            @else
            <div class="table-wrap">
                <table class="table stack-sm">
                    <thead>
                        <tr>
                            <th>Usuario</th>
                            <th>Aparato</th>
                            <th>Ubicación</th>
                            <th>Último uso</th>
                            <th>Estado</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($devices as $d)
                            @php
                                $seen = $d->last_seen_at ? \Carbon\Carbon::parse($d->last_seen_at)->timezone('America/Managua') : null;
                                $revoked = $d->revoked_at ? \Carbon\Carbon::parse($d->revoked_at)->timezone('America/Managua') : null;
                                $place = \App\Support\DeviceGuard::placeOf($d->city, $d->country);
                                $label = $d->name ?: ($d->platform === 'movil' ? 'Teléfono sin nombre' : 'Televisor sin nombre');
                            @endphp
                            <tr>
                                <td class="primary" data-label="Usuario">
                                    <div class="cell-user">
                                        <span class="avatar">{{ mb_strtoupper(mb_substr(trim((string) $d->user_name) !== '' ? $d->user_name : (string) $d->user_email, 0, 1)) ?: '?' }}</span>
                                        <span class="who">
                                            <b>{{ trim((string) $d->user_name) !== '' ? $d->user_name : 'Sin nombre' }}</b>
                                            <span>{{ $d->user_deleted_at ? 'Usuario eliminado' : ($d->user_email ?? 'Usuario eliminado') }}</span>
                                        </span>
                                    </div>
                                </td>
                                <td data-label="Aparato">
                                    <span class="row">
                                        <span class="ink">{{ $label }}</span>
                                        {!! \App\Support\PanelLabels::badge('platform', $d->platform) !!}
                                    </span>
                                </td>
                                <td data-label="Ubicación">{{ $place ?: '—' }}</td>
                                <td class="nowrap" data-label="Último uso">
                                    @if($seen)
                                        <span title="{{ $seen->format('d/m/Y H:i') }}">{{ $seen->locale('es')->diffForHumans() }}</span>
                                    @else
                                        <span class="muted">Nunca</span>
                                    @endif
                                </td>
                                <td data-label="Estado">
                                    @if($revoked)
                                        <span class="badge bad" title="{{ $revoked->format('d/m/Y H:i') }}">Cerrado</span>
                                        <span class="muted">por {{ $d->revoked_by ?: 'otro aparato' }}</span>
                                    @else
                                        <span class="badge ok">Activo</span>
                                    @endif
                                </td>
                                <td class="actions">
                                    @unless($revoked)
                                        <form method="POST" action="{{ route('panel.devices.revoke', $d->id) }}"
                                              data-confirm="El aparato perderá el acceso la próxima vez que abra la app. El cliente podrá volver a vincularlo."
                                              data-confirm-title="¿Cerrar la sesión en «{{ $label }}»?"
                                              data-confirm-ok="Cerrar sesión" data-confirm-danger>
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-danger">Cerrar sesión</button>
                                        </form>
                                    @endunless
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $devices->withQueryString()->links('admin.partials.pagination') }}
            @endif
        </div>
    </section>
@endsection
