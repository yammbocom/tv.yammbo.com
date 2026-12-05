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

    {{-- Uso: instalaciones, últimos eventos y títulos (telemetría de las apps) --}}
    <section class="section">
        <header><h2>Uso</h2><span class="lead">Lo que mandan las apps actualizadas</span></header>
        <div class="stack">
            <div class="card">
                <header><h3>Instalaciones</h3></header>
                @if($usage['installs']->isNotEmpty())
                    <div class="table-wrap">
                        <table class="table rows-sm">
                            <thead><tr><th>Plataforma</th><th class="hide-sm">Modelo</th><th class="hide-sm">Sistema</th><th>App</th><th class="hide-sm">Desde</th><th class="hide-sm">Primera vez</th><th class="hide-sm">Última vez</th></tr></thead>
                            <tbody>
                                @foreach($usage['installs'] as $i)
                                    @php
                                        $model = trim($i->manufacturer.' '.$i->model) ?: ($i->browser ?: '—');
                                        $osName = trim((['android' => 'Android', 'ios' => 'iOS', 'ipados' => 'iPadOS', 'windows' => 'Windows', 'macos' => 'macOS', 'linux' => 'Linux', 'other' => 'Otro'][(string) $i->os] ?? '').' '.$i->os_version) ?: '—';
                                        $where = ($i->city ? $i->city.', ' : '').($i->country ? \App\Support\AudiencePlatform::flag($i->country).' '.\App\Support\PanelStats::countryName($i->country) : '—');
                                        $first = \Carbon\Carbon::parse($i->first_seen_at)->timezone($tz)->format('d/m/Y H:i');
                                        $last = \Carbon\Carbon::parse($i->last_seen_at)->timezone($tz)->format('d/m/Y H:i');
                                    @endphp
                                    <tr>
                                        <td class="primary ink" title="{{ \App\Support\AudiencePlatform::label($i->vis) }}">{{ \App\Support\AudiencePlatform::short($i->vis) }}<span class="sub-sm">{{ $model }} · {{ $osName }} · {{ $where }} · visto {{ $last }}</span></td>
                                        <td class="hide-sm">{{ $model }}</td>
                                        <td class="hide-sm">{{ $osName }}</td>
                                        <td class="nowrap">{{ $i->app_version ?: '—' }}@if($i->build) <span class="muted">({{ $i->build }})</span>@endif</td>
                                        <td class="hide-sm">{{ $where }}</td>
                                        <td class="nowrap hide-sm">{{ $first }}</td>
                                        <td class="nowrap hide-sm">{{ $last }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="body"><div class="empty tight"><h3>Sin instalaciones registradas</h3><p>Llegará cuando las apps actualizadas manden datos.</p></div></div>
                @endif
            </div>

            <div class="grid g-main">
                <div class="card">
                    <header><h3>Últimos 20 eventos</h3></header>
                    @if($usage['events']->isNotEmpty())
                        <div class="table-wrap">
                            <table class="table rows-sm">
                                <thead><tr><th>Fecha</th><th class="hide-sm">Plataforma</th><th class="hide-sm">Evento</th><th class="hide-sm">Detalle</th></tr></thead>
                                <tbody>
                                    @foreach($usage['events'] as $e)
                                        <tr>
                                            <td class="primary nowrap">{{ \Carbon\Carbon::parse($e->created_at)->timezone($tz)->format('d/m/Y H:i') }}<span class="sub-sm">{!! \App\Support\PanelLabels::badge('event', $e->type) !!} {{ \App\Support\AudiencePlatform::short($e->vis) }}@if($e->detail) · {{ $e->detail }}@endif</span></td>
                                            <td class="hide-sm" title="{{ \App\Support\AudiencePlatform::label($e->vis) }}">{!! \App\Support\PanelLabels::badge('platform', $e->vis) !!}</td>
                                            <td class="hide-sm">{!! \App\Support\PanelLabels::badge('event', $e->type) !!}</td>
                                            <td class="hide-sm">{{ $e->detail ?: '—' }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <div class="body"><div class="empty tight"><h3>Sin eventos</h3><p>Llegará cuando las apps actualizadas manden datos.</p></div></div>
                    @endif
                </div>

                <div class="card">
                    <header><h3>Top 10 títulos</h3></header>
                    @if($usage['titles']->isNotEmpty())
                        <div class="table-wrap">
                            <table class="table rows-sm">
                                <thead><tr><th>Título</th><th class="right">Horas</th><th class="right"><span class="hide-sm">Veces</span><span class="show-sm">Repr.</span></th></tr></thead>
                                <tbody>
                                    @foreach($usage['titles'] as $t)
                                        <tr>
                                            <td class="primary ink">{{ $t->title }} <span class="hide-sm">{!! \App\Support\PanelLabels::badge('kind', $t->kind) !!}</span><span class="sub-sm">{{ \App\Support\PanelLabels::text('kind', $t->kind) }}</span></td>
                                            <td class="num right">{{ number_format($t->secs / 3600, 1, ',', '.') }}</td>
                                            <td class="num right">{{ (int) $t->plays }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <div class="body"><div class="empty tight"><h3>Sin reproducciones</h3><p>Todavía no ha visto nada.</p></div></div>
                    @endif
                </div>
            </div>
        </div>
    </section>
@endsection
