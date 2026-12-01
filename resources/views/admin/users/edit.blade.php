@extends('admin.layout')

@section('title', 'Editar usuario')

@section('header')
    <div class="p-head">
        <div>
            <p class="p-crumb"><a href="{{ route('panel.users.index') }}">Usuarios</a></p>
            <h1>{{ trim((string) $user->name) !== '' ? $user->name : 'Sin nombre' }}</h1>
            <p class="lead">{{ $user->email }}</p>
        </div>
        <div class="actions">
            <a class="btn" href="{{ route('panel.users.index') }}">Volver a usuarios</a>
        </div>
    </div>
@endsection

@section('content')
    @php
        $tz = 'America/Managua';
        $lastSeen = $devices->pluck('last_seen_at')->filter()->max();
        $liveDevices = $devices->whereNull('revoked_at')->count();
        $currentRoleId = $user->roles->first()?->id;
    @endphp

    @if($errors->any())
        <div class="alert bad" role="alert">
            <ul>
                @foreach($errors->all() as $e)
                    <li>{{ $e }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="grid g-main">
        <div class="stack">
            <div class="card card-pad">
                <form method="POST" action="{{ route('panel.users.update', $user) }}" class="form">
                    @csrf
                    @method('PUT')

                    <div class="form-grid">
                        <div class="field">
                            <label for="name">Nombre</label>
                            <input class="input" type="text" id="name" name="name" value="{{ old('name', $user->name) }}" required>
                        </div>
                        <div class="field">
                            <label for="email">Email</label>
                            <input class="input" type="email" id="email" name="email" value="{{ old('email', $user->email) }}" required>
                        </div>
                        <div class="field full">
                            <label for="role">Rol</label>
                            <select class="select" id="role" name="role" required>
                                @foreach($roles as $role)
                                    <option value="{{ $role->id }}" @selected(old('role', $currentRoleId) == $role->id)>{{ $role->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    {{-- Acceso real de la app: vive en subscriptions, no en el rol --}}
                    <div class="stack">
                        <div>
                            <p class="label">Acceso a la app</p>
                            <p class="muted">El acceso lo da la suscripción, no el rol. Aquí activas o cancelas el plan a mano.</p>
                        </div>
                        <div class="alert {{ $hasAccess ? 'ok' : 'bad' }}" style="margin-bottom:0">
                            @if($hasAccess && $sub)
                                <span><strong>Con acceso</strong> · {{ optional($sub->plan)->name ?? '—' }}
                                · {{ $sub->vendor_slug === 'stripe' ? 'pago con Stripe' : ($sub->vendor_slug === 'manual' ? 'acceso manual' : (\App\Support\PanelLabels::text('vendor', $sub->vendor_slug) !== '—' ? \App\Support\PanelLabels::text('vendor', $sub->vendor_slug) : 'sin origen')) }}
                                · {{ $sub->ends_at ? 'hasta '.\Carbon\Carbon::parse($sub->ends_at)->timezone($tz)->format('d/m/Y H:i') : 'sin fecha de fin' }}</span>
                            @elseif($hasAccess)
                                <span><strong>Con acceso</strong> · prueba gratis</span>
                            @else
                                <span><strong>Sin acceso</strong>
                                @if($sub) · última: {{ optional($sub->plan)->name ?? '—' }} · {{ \App\Support\PanelLabels::text('status', $sub->status) }}@if($sub->ends_at) · terminó {{ \Carbon\Carbon::parse($sub->ends_at)->timezone($tz)->format('d/m/Y H:i') }}@endif @endif</span>
                            @endif
                        </div>

                        <div class="form-grid">
                            <div class="field">
                                <label for="access_plan">Plan</label>
                                <select class="select" id="access_plan" name="access_plan">
                                    <option value="none">Sin cambios</option>
                                    @foreach($plans as $plan)
                                        <option value="{{ $plan->id }}">{{ $plan->name }}{{ optional($sub)->plan_id == $plan->id ? ' (actual)' : '' }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="field">
                                <label for="access_status">Estado</label>
                                <select class="select" id="access_status" name="access_status">
                                    <option value="active" @selected(optional($sub)->status !== 'cancelled')>Activa</option>
                                    <option value="cancelled" @selected(optional($sub)->status === 'cancelled')>Cancelada</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div class="form-actions">
                        <button type="submit" class="btn btn-primary">Guardar cambios</button>
                        <a class="btn btn-ghost" href="{{ route('panel.users.index') }}">Cancelar</a>
                    </div>
                </form>
            </div>

            <div class="card">
                <header><h3>Aparatos ({{ $liveDevices }} de {{ $limits['devices'] }} del plan {{ $limits['plan'] }})</h3>
                    <a class="btn btn-sm" href="{{ route('panel.devices.index', ['user' => $user->id]) }}">Gestionar</a></header>
                <div class="table-wrap">
                    <table class="table stack-sm">
                        <thead><tr><th>Aparato</th><th>Última conexión</th><th>Desde</th><th>Estado</th></tr></thead>
                        <tbody>
                            @forelse($devices as $d)
                                <tr>
                                    <td class="primary" data-label="Aparato">
                                        <span class="ink">{{ $d->name ?: 'Sin nombre' }}</span>
                                        {!! \App\Support\PanelLabels::badge('platform', $d->platform) !!}
                                    </td>
                                    <td class="nowrap" data-label="Última conexión">{{ $d->last_seen_at ? \Carbon\Carbon::parse($d->last_seen_at)->timezone($tz)->format('d/m/Y H:i') : '—' }}</td>
                                    <td data-label="Desde">{{ $d->place ?: '—' }}@if($d->ip)<br><span class="muted mono" style="overflow-wrap:anywhere">{{ $d->ip }}</span>@endif</td>
                                    <td data-label="Estado">
                                        @if($d->revoked_at)
                                            <span class="badge bad">Expulsado {{ \Carbon\Carbon::parse($d->revoked_at)->timezone($tz)->format('d/m H:i') }}</span>
                                            <span class="muted">por {{ $d->revoked_by ?: 'otro aparato' }}{{ $d->kicker_place ? ' ('.$d->kicker_place.')' : '' }}</span>
                                        @else
                                            <span class="badge ok">Activo</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="muted">Nunca ha abierto la app.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="card">
                <header><h3>Lo que más ve (90 días)</h3></header>
                <div class="table-wrap">
                    <table class="table stack-sm">
                        <tbody>
                            @forelse($topWatched as $t)
                                <tr>
                                    <td class="primary" data-label="Título"><span class="ink">{{ $t->title }}</span> <span class="muted">{{ $t->kind === 'series' ? 'Serie' : ($t->kind === 'live' ? 'En vivo' : 'Película') }}</span></td>
                                    <td class="right nowrap" data-label="Visto">{{ \App\Support\PanelStats::duration((int) $t->secs) }} &middot; {{ (int) $t->plays }} {{ (int) $t->plays === 1 ? 'vez' : 'veces' }}</td>
                                </tr>
                            @empty
                                <tr><td class="muted">Sin datos todavía (la app de TV lo envía desde la build 64).</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="stack">
            <div class="card">
                <header><h3>Ficha</h3></header>
                <div class="body">
                    <dl class="dl">
                        <dt>Alta</dt>
                        <dd>{{ $user->created_at?->timezone($tz)->format('d/m/Y H:i') ?? '—' }}</dd>
                        <dt>Último acceso</dt>
                        <dd>{{ $lastSeen ? \Carbon\Carbon::parse($lastSeen)->timezone($tz)->format('d/m/Y H:i') : 'Nunca' }}</dd>
                        <dt>Rol</dt>
                        <dd>{{ $user->roles->pluck('name')->implode(', ') ?: '—' }}</dd>
                        <dt>Suscripción</dt>
                        <dd>
                            @if($sub)
                                <span class="row">
                                    {!! \App\Support\PanelLabels::badge('vendor', $sub->vendor_slug) !!}
                                    {!! \App\Support\PanelLabels::badge('status', $sub->status) !!}
                                    {!! \App\Support\PanelLabels::badge('cycle', $sub->cycle) !!}
                                </span>
                            @else
                                <span class="muted">Sin suscripción</span>
                            @endif
                        </dd>
                        <dt>Aparatos</dt>
                        <dd><a href="{{ route('panel.devices.index', ['user' => $user->id]) }}">{{ $liveDevices }} {{ $liveDevices === 1 ? 'activo' : 'activos' }}</a></dd>
                    </dl>
                </div>
            </div>

            {{-- Ni la cuenta propia ni el último admin: perderlos cierra /panel y /admin --}}
            @if($user->id !== auth()->id())
                <div class="card">
                    <header><h3>Zona peligrosa</h3></header>
                    <div class="body stack">
                        <p class="muted">El borrado es suave: se puede restaurar desde la base de datos.</p>
                        <form method="POST" action="{{ route('panel.users.destroy', $user) }}"
                              data-confirm="Es un borrado suave: se puede restaurar en base de datos."
                              data-confirm-title="¿Eliminar a {{ $user->email }}?"
                              data-confirm-ok="Eliminar" data-confirm-danger>
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-danger">Eliminar usuario</button>
                        </form>
                    </div>
                </div>
            @endif
        </div>
    </div>
@endsection
