@extends('admin.layout')

@section('title', 'Editar usuario')

@section('content')
    <a href="{{ route('panel.users.index') }}" class="text-xs text-[#a3a3a3] hover:text-white">&larr; Volver a usuarios</a>

    <div class="mt-4 max-w-xl rounded-lg border border-[#262626] bg-[#0a0a0a] p-6">
        <form method="POST" action="{{ route('panel.users.update', $user) }}" class="space-y-5">
            @csrf
            @method('PUT')

            <div>
                <label for="name" class="block text-xs font-medium text-[#a3a3a3] mb-1.5">Nombre</label>
                <input type="text" id="name" name="name" value="{{ old('name', $user->name) }}" required
                       class="w-full rounded-md bg-[#0a0a0a] border border-[#404040] px-3 py-2 text-sm text-white focus:outline-none focus:border-[#E50914]">
            </div>

            <div>
                <label for="email" class="block text-xs font-medium text-[#a3a3a3] mb-1.5">Email</label>
                <input type="email" id="email" name="email" value="{{ old('email', $user->email) }}" required
                       class="w-full rounded-md bg-[#0a0a0a] border border-[#404040] px-3 py-2 text-sm text-white focus:outline-none focus:border-[#E50914]">
            </div>

            <div>
                <label for="role" class="block text-xs font-medium text-[#a3a3a3] mb-1.5">Rol</label>
                @php($currentRoleId = $user->roles->first()?->id)
                <select id="role" name="role" required
                        class="w-full rounded-md bg-[#0a0a0a] border border-[#404040] px-3 py-2 text-sm text-white focus:outline-none focus:border-[#E50914]">
                    @foreach($roles as $role)
                        <option value="{{ $role->id }}" @selected(old('role', $currentRoleId) == $role->id)>{{ $role->name }}</option>
                    @endforeach
                </select>
            </div>

            {{-- Acceso real de la app: vive en subscriptions, no en el rol --}}
            <div class="border-t border-[#262626] pt-4 mt-1">
                <p class="text-xs font-medium text-[#a3a3a3] mb-1">Acceso a la app</p>
                <p class="text-xs text-[#a3a3a3] mb-3">
                    El acceso lo da la suscripción, no el rol. Aquí activas o cancelas el plan a mano.
                </p>
                <div class="mb-3 rounded-md border {{ $hasAccess ? 'border-[#404040] bg-[#0a0a0a] text-white' : 'border-[#E50914] bg-[#0a0a0a] text-[#FF4D55]' }} px-3 py-2 text-sm">
                    @if($hasAccess && $sub)
                        <strong>Con acceso</strong> · {{ optional($sub->plan)->name ?? '—' }}
                        · {{ $sub->vendor_slug === 'stripe' ? 'pago con Stripe' : ($sub->vendor_slug === 'manual' ? 'acceso manual' : ($sub->vendor_slug ?: 'sin origen')) }}
                        · {{ $sub->ends_at ? 'hasta '.\Carbon\Carbon::parse($sub->ends_at)->format('d/m/Y') : 'sin fecha de fin' }}
                    @elseif($hasAccess)
                        <strong>Con acceso</strong> · prueba gratis
                    @else
                        <strong>Sin acceso</strong>
                        @if($sub) · última: {{ optional($sub->plan)->name ?? '—' }} · {{ $sub->status }}@if($sub->ends_at) · terminó {{ \Carbon\Carbon::parse($sub->ends_at)->format('d/m/Y') }}@endif @endif
                    @endif
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label for="access_plan" class="block text-xs font-medium text-[#a3a3a3] mb-1.5">Plan</label>
                        <select id="access_plan" name="access_plan"
                                class="w-full rounded-md bg-[#0a0a0a] border border-[#404040] px-3 py-2 text-sm text-white focus:outline-none focus:border-[#E50914]">
                            <option value="none">Sin cambios</option>
                            @foreach($plans as $plan)
                                <option value="{{ $plan->id }}">{{ $plan->name }}{{ optional($sub)->plan_id == $plan->id ? ' (actual)' : '' }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="access_status" class="block text-xs font-medium text-[#a3a3a3] mb-1.5">Estado</label>
                        <select id="access_status" name="access_status"
                                class="w-full rounded-md bg-[#0a0a0a] border border-[#404040] px-3 py-2 text-sm text-white focus:outline-none focus:border-[#E50914]">
                            <option value="active" @selected(optional($sub)->status !== 'cancelled')>Activa</option>
                            <option value="cancelled" @selected(optional($sub)->status === 'cancelled')>Cancelada</option>
                        </select>
                    </div>
                </div>
            </div>

            <div class="flex items-center justify-between pt-2">
                <button type="submit" class="rounded-md bg-[#E50914] hover:bg-[#B0070F] px-4 py-2 text-sm font-semibold text-white">Guardar cambios</button>
            </div>
        </form>

        {{-- Ni la cuenta propia ni el último admin: perderlos cierra /panel y /admin --}}
        @if($user->id !== auth()->id())
        <form method="POST" action="{{ route('panel.users.destroy', $user) }}"
              onsubmit="return confirm('¿Eliminar a {{ $user->email }}? Esta acción es un borrado suave, se puede restaurar en base de datos.');"
              class="mt-6 pt-6 border-t border-[#262626]">
            @csrf
            @method('DELETE')
            <button type="submit" class="rounded-md border border-[#E50914] px-4 py-2 text-sm font-semibold text-[#FF4D55] hover:bg-[#141414]">Eliminar usuario</button>
        </form>
        @endif
    </div>

    <div class="mt-6 max-w-4xl rounded-lg border border-[#262626] bg-[#0a0a0a] overflow-hidden">
        <h2 class="px-5 py-3 border-b border-[#262626] text-sm font-semibold text-[#a3a3a3]">Aparatos ({{ $devices->whereNull('revoked_at')->count() }} de {{ $limits['devices'] }} del plan {{ $limits['plan'] }})</h2>
        <div class="overflow-x-auto">
        <table class="w-full min-w-[720px] text-sm">
            <thead><tr class="border-b border-[#262626] text-left text-xs text-[#a3a3a3]"><th class="px-5 py-2">Aparato</th><th class="px-5 py-2">Última conexión</th><th class="px-5 py-2">Desde</th><th class="px-5 py-2">IP</th><th class="px-5 py-2">Estado</th></tr></thead>
            <tbody>
                @forelse($devices as $d)
                    <tr class="border-b border-[#262626] last:border-0">
                        <td class="px-5 py-2"><p class="font-medium">{{ $d->name ?: 'Sin nombre' }}</p><p class="text-xs text-[#a3a3a3]">{{ $d->platform === 'movil' ? 'Teléfono' : 'Televisor' }}</p></td>
                        <td class="px-5 py-2 text-[#a3a3a3] whitespace-nowrap">{{ $d->last_seen_at ? \Carbon\Carbon::parse($d->last_seen_at)->timezone('America/Managua')->format('d/m/Y H:i') : '—' }}</td>
                        <td class="px-5 py-2 text-[#a3a3a3]">{{ $d->place ?: '—' }}</td>
                        <td class="px-5 py-2 text-[#a3a3a3] font-mono text-xs">{{ $d->ip ?: '—' }}</td>
                        <td class="px-5 py-2 text-xs">
                            @if($d->revoked_at)
                                <span class="text-[#FF4D55]">Expulsado {{ \Carbon\Carbon::parse($d->revoked_at)->timezone('America/Managua')->format('d/m H:i') }}</span>
                                <span class="block text-[#a3a3a3]">por {{ $d->revoked_by ?: 'otro aparato' }}{{ $d->kicker_place ? ' ('.$d->kicker_place.')' : '' }}</span>
                            @else
                                <span class="text-white">Activo</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-5 py-3 text-[#a3a3a3]">Nunca ha abierto la app.</td></tr>
                @endforelse
            </tbody>
        </table>
        </div>
    </div>

    <div class="mt-6 max-w-4xl rounded-lg border border-[#262626] bg-[#0a0a0a] overflow-hidden">
        <h2 class="px-5 py-3 border-b border-[#262626] text-sm font-semibold text-[#a3a3a3]">Lo que más ve (90 días)</h2>
        <table class="w-full text-sm">
            <tbody>
                @forelse($topWatched as $t)
                    <tr class="border-b border-[#262626] last:border-0">
                        <td class="px-5 py-2">{{ $t->title }} <span class="text-xs text-[#a3a3a3]">{{ $t->kind === 'series' ? 'Serie' : ($t->kind === 'live' ? 'En vivo' : 'Película') }}</span></td>
                        <td class="px-5 py-2 text-right text-[#a3a3a3] whitespace-nowrap">{{ \App\Support\PanelStats::duration((int) $t->secs) }} &middot; {{ (int) $t->plays }} {{ (int) $t->plays === 1 ? 'vez' : 'veces' }}</td>
                    </tr>
                @empty
                    <tr><td class="px-5 py-3 text-[#a3a3a3]">Sin datos todavía (la app de TV lo envía desde la build 64).</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
