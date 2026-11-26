@extends('admin.layout')

@section('title', 'Dashboard')

@section('content')
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-8">
        <div class="rounded-lg border border-[#262626] bg-[#0a0a0a] p-5">
            <p class="text-xs font-medium text-[#a3a3a3] mb-2">Usuarios</p>
            <p class="text-3xl font-bold">{{ number_format($stats['users']) }}</p>
        </div>
        <div class="rounded-lg border border-[#262626] bg-[#0a0a0a] p-5">
            <p class="text-xs font-medium text-[#a3a3a3] mb-2">Suscripciones activas/trial</p>
            <p class="text-3xl font-bold">{{ number_format($stats['active_subscriptions']) }}</p>
        </div>
        <div class="rounded-lg border border-[#262626] bg-[#0a0a0a] p-5">
            <p class="text-xs font-medium text-[#a3a3a3] mb-2">Planes activos</p>
            <p class="text-3xl font-bold">{{ number_format($stats['active_plans']) }}</p>
        </div>
        <div class="rounded-lg border border-[#262626] bg-[#0a0a0a] p-5">
            <p class="text-xs font-medium text-[#a3a3a3] mb-2">Push enviados</p>
            <p class="text-3xl font-bold">{{ number_format($stats['push_sent']) }}</p>
        </div>
    </div>

    @php($i = $insights)
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-8">
        <div class="rounded-lg border border-[#262626] bg-[#0a0a0a] p-5">
            <p class="text-xs font-medium text-[#a3a3a3] mb-2">Usuarios activos</p>
            <p class="text-3xl font-bold">{{ number_format($i['active']['d7']) }} <span class="text-sm font-medium text-[#a3a3a3]">en 7 días</span></p>
            <p class="text-xs text-[#a3a3a3] mt-2">Hoy {{ number_format($i['active']['d1']) }} &middot; 30 días {{ number_format($i['active']['d30']) }}</p>
        </div>
        <div class="rounded-lg border border-[#262626] bg-[#0a0a0a] p-5">
            <p class="text-xs font-medium text-[#a3a3a3] mb-2">Aparatos en uso (7 días)</p>
            <p class="text-3xl font-bold">{{ number_format($i['devices7']['tv'] + $i['devices7']['movil']) }}</p>
            <p class="text-xs text-[#a3a3a3] mt-2">Televisores {{ number_format($i['devices7']['tv']) }} &middot; Teléfonos {{ number_format($i['devices7']['movil']) }}</p>
        </div>
        <div class="rounded-lg border border-[#262626] bg-[#0a0a0a] p-5">
            <p class="text-xs font-medium text-[#a3a3a3] mb-2">Pagando con tarjeta</p>
            <p class="text-3xl font-bold">{{ number_format($i['vendors']['stripe']) }} <span class="text-sm font-medium text-[#a3a3a3]">&asymp; ${{ number_format($i['mrr'], 2) }}/mes</span></p>
            <p class="text-xs text-[#a3a3a3] mt-2">Promoción {{ number_format($i['vendors']['promo']) }} &middot; A mano {{ number_format($i['vendors']['manual']) }} &middot; Prueba {{ number_format($i['vendors']['trial']) }}</p>
        </div>
        <div class="rounded-lg border border-[#262626] bg-[#0a0a0a] p-5">
            <p class="text-xs font-medium text-[#a3a3a3] mb-2">Altas en 30 días</p>
            <p class="text-3xl font-bold">{{ number_format($i['new30']) }}</p>
            <p class="text-xs text-[#a3a3a3] mt-2">{{ number_format($i['activated30']) }} llegaron a usar la app &middot; Expulsiones por límite (7 días): {{ number_format($i['kicks7']) }}</p>
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-8">
        <div class="rounded-lg border border-[#262626] bg-[#0a0a0a] overflow-hidden">
            <h2 class="px-5 py-3 border-b border-[#262626] text-sm font-semibold text-[#a3a3a3]">De dónde nos ven</h2>
            <table class="w-full text-sm">
                <thead><tr class="border-b border-[#262626] text-left text-xs text-[#a3a3a3]"><th class="px-5 py-2">País</th><th class="px-5 py-2 text-right">Usuarios</th><th class="px-5 py-2 text-right">Activos 7 días</th></tr></thead>
                <tbody>
                    @forelse($i['countries'] as $c)
                        <tr class="border-b border-[#262626] last:border-0">
                            <td class="px-5 py-2">{{ $c['name'] }}</td>
                            <td class="px-5 py-2 text-right">{{ number_format($c['users']) }}</td>
                            <td class="px-5 py-2 text-right text-[#a3a3a3]">{{ number_format($c['active7']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="px-5 py-3 text-[#a3a3a3]">Todavía sin datos: el país se guarda cuando cada aparato abre la app (desde el 26/11/2026).</td></tr>
                    @endforelse
                </tbody>
            </table>
            <p class="px-5 py-2 border-t border-[#262626] text-xs text-[#a3a3a3]">Aparatos con ubicación: {{ number_format($i['located']) }}. Se completa solo a medida que la gente abre la app.</p>
        </div>

        <div class="rounded-lg border border-[#262626] bg-[#0a0a0a] overflow-hidden">
            <h2 class="px-5 py-3 border-b border-[#262626] text-sm font-semibold text-[#a3a3a3]">Lo más visto (7 días)</h2>
            <table class="w-full text-sm">
                <thead><tr class="border-b border-[#262626] text-left text-xs text-[#a3a3a3]"><th class="px-5 py-2">Título</th><th class="px-5 py-2 text-right">Personas</th><th class="px-5 py-2 text-right">Tiempo</th></tr></thead>
                <tbody>
                    @forelse($i['top'] as $t)
                        <tr class="border-b border-[#262626] last:border-0">
                            <td class="px-5 py-2">{{ $t->title }} <span class="text-xs text-[#a3a3a3]">{{ $t->kind === 'series' ? 'Serie' : ($t->kind === 'live' ? 'En vivo' : 'Película') }}</span></td>
                            <td class="px-5 py-2 text-right">{{ number_format($t->viewers) }}</td>
                            <td class="px-5 py-2 text-right text-[#a3a3a3] whitespace-nowrap">{{ \App\Support\PanelStats::duration((int) $t->secs) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="px-5 py-3 text-[#a3a3a3]">Sin datos todavía: lo envía la app de TV desde la versión 4.99.20 build 64 al cerrar el reproductor.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if(count($i['shared']))
    <div class="rounded-lg border border-[#262626] bg-[#0a0a0a] overflow-hidden mb-8">
        <h2 class="px-5 py-3 border-b border-[#262626] text-sm font-semibold text-[#a3a3a3]">Cuentas que parecen compartidas (30 días)</h2>
        <table class="w-full text-sm">
            <thead><tr class="border-b border-[#262626] text-left text-xs text-[#a3a3a3]"><th class="px-5 py-2">Cuenta</th><th class="px-5 py-2 text-right">Expulsiones</th><th class="px-5 py-2">Países</th><th class="px-5 py-2"></th></tr></thead>
            <tbody>
                @foreach($i['shared'] as $s)
                    <tr class="border-b border-[#262626] last:border-0">
                        <td class="px-5 py-2"><p class="font-medium">{{ $s->user->name ?? '#'.$s->user_id }}</p><p class="text-xs text-[#a3a3a3]">{{ $s->user->email ?? '' }}</p></td>
                        <td class="px-5 py-2 text-right">{{ (int) $s->kicks }}</td>
                        <td class="px-5 py-2 text-[#a3a3a3]">{{ $s->where ?: '—' }}</td>
                        <td class="px-5 py-2 text-right"><a href="{{ route('panel.users.edit', $s->user_id) }}" class="text-[#FF4D55] hover:text-white text-xs font-semibold">Ver</a></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div class="rounded-lg border border-[#262626] bg-[#0a0a0a] overflow-hidden">
            <h2 class="px-5 py-3 border-b border-[#262626] text-sm font-semibold text-[#a3a3a3]">Usuarios recientes</h2>
            <table class="w-full text-sm">
                <tbody>
                    @forelse($recentUsers as $recentUser)
                        <tr class="border-b border-[#262626] last:border-0">
                            <td class="px-5 py-3">
                                <p class="font-medium">{{ $recentUser->name }}</p>
                                <p class="text-[#a3a3a3] text-xs">{{ $recentUser->email }}</p>
                            </td>
                            <td class="px-5 py-3 text-right text-[#a3a3a3] text-xs whitespace-nowrap">{{ $recentUser->created_at?->format('d/m/Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr><td class="px-5 py-3 text-[#a3a3a3]">Sin usuarios todavía.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="rounded-lg border border-[#262626] bg-[#0a0a0a] overflow-hidden">
            <h2 class="px-5 py-3 border-b border-[#262626] text-sm font-semibold text-[#a3a3a3]">Suscripciones recientes</h2>
            <table class="w-full text-sm">
                <tbody>
                    @forelse($recentSubscriptions as $recentSubscription)
                        <tr class="border-b border-[#262626] last:border-0">
                            <td class="px-5 py-3">
                                <p class="font-medium">{{ $recentSubscription->user->name ?? $recentSubscription->user->email ?? 'N/A' }}</p>
                                <p class="text-[#a3a3a3] text-xs">{{ $recentSubscription->plan->name ?? 'Sin plan' }} &middot; {{ $recentSubscription->status }}</p>
                            </td>
                            <td class="px-5 py-3 text-right text-[#a3a3a3] text-xs whitespace-nowrap">{{ $recentSubscription->created_at?->format('d/m/Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr><td class="px-5 py-3 text-[#a3a3a3]">Sin suscripciones todavía.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
