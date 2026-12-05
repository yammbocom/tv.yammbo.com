@extends('admin.layout')

@section('title', 'Audiencia')

@php
    use App\Support\AudiencePlatform as AP;
    use App\Support\PanelLabels;
    use App\Support\PanelStats;

    $tz = 'America/Managua';
    $dm = fn ($v) => $v ? \Carbon\Carbon::parse($v)->timezone($tz)->format('d/m/Y H:i') : '—';
    $dmy = fn ($v) => \Carbon\Carbon::parse($v)->format('d/m/Y');
    $n = fn ($v) => number_format((int) $v, 0, ',', '.');
    $hrs = fn ($secs) => number_format($secs / 3600, 1, ',', '.');
    $wait = 'Llegará cuando las apps actualizadas manden datos';
    $url = fn (array $q) => route('panel.audience.index', array_filter($q + ['range' => $range, 'platform' => $filter], fn ($v, $k) => ! ($k === 'range' && (int) $v === 30) && ! ($k === 'platform' && $v === 'all'), ARRAY_FILTER_USE_BOTH));

    // Comparación con el periodo anterior (solo si hay algo con qué comparar).
    $trend = function ($cur, $prev) {
        if ($prev <= 0) {
            return '';
        }
        $p = (int) round(($cur - $prev) / $prev * 100);
        if ($p === 0) {
            return '<span class="muted">igual que el periodo anterior</span>';
        }

        return '<span class="'.($p > 0 ? 'trend-up' : 'trend-down').'">'.($p > 0 ? '▲ +' : '▼ ').$p.'%</span> vs periodo anterior';
    };

    // Barras: ancho relativo al mayor, con mínimo visible.
    $pct = fn ($v, $max) => max(3, (int) round($v / max(1, $max) * 100));

    // Sparkline de usuarios activos por día (viewBox 300x56, como el Resumen).
    $series = array_column($d['series'], 'n');
    $spark = null;
    if (count($series) > 1 && max($series) > 0) {
        $max = max($series);
        $step = 300 / (count($series) - 1);
        $pts = [];
        foreach ($series as $k => $v) {
            $pts[] = round($k * $step, 1).' '.round(52 - ($v / $max) * 48, 1);
        }
        $line = 'M'.implode(' L', $pts);
        $spark = ['line' => $line, 'area' => $line.' L300 56 L0 56 Z', 'max' => $max];
    }

    // Horas del día: 24 columnas.
    $hours = $d['hours'];
    $hMax = max($hours);
    $hBars = '';
    foreach ($hours as $h => $v) {
        $ht = $v > 0 ? max(2, round($v / $hMax * 52)) : 0;
        $hBars .= '<rect x="'.($h * 10 + 1).'" y="'.(56 - $ht).'" width="8" height="'.$ht.'" rx="1.5"><title>'.$h.' h: '.$v.'</title></rect>';
    }
    $peakHour = $hMax > 0 ? array_search($hMax, $hours, true) : null;

    $dayMaxIdx = $spark ? array_search($spark['max'], $series, true) : null;

    $osLabel = function ($key) {
        [$os, $ver] = explode('|', (string) $key, 2) + [1 => ''];
        $name = $os === '-' ? 'Sin dato' : (['android' => 'Android', 'ios' => 'iOS', 'ipados' => 'iPadOS', 'windows' => 'Windows', 'macos' => 'macOS', 'linux' => 'Linux'][$os] ?? 'Otro');

        return [$name, $ver !== '' ? $ver : '—'];
    };
    $maxPlat = max(1, ...array_values($d['platforms'] ?: [1]));
    $maxCountry = max(1, ...array_values($d['countries'] ?: [1]));
    $maxKind = max(1, ...array_map(fn ($k) => (int) $k['secs'], $d['kinds'] ?: [['secs' => 1]]));
@endphp

@section('header')
    <div class="p-head">
        <div>
            <p class="p-crumb">Clientes</p>
            <h1>Audiencia</h1>
            <p class="lead">Quién usa Yammbo Tv, desde dónde, con qué aparato y qué ve · del {{ $dmy($d['from']) }} al {{ $dmy($d['to']) }}.</p>
        </div>
    </div>
@endsection

@section('content')
    <div class="toolbar">
        <div class="chips" aria-label="Periodo">
            @foreach($ranges as $r)
                <a class="chip" href="{{ $url(['range' => $r]) }}" @if($r === $range) aria-current="true" @endif>{{ $r }} días</a>
            @endforeach
        </div>
        <div class="chips" aria-label="Plataforma">
            @foreach($filters as $key => $label)
                <a class="chip" href="{{ $url(['platform' => $key]) }}" @if($key === $filter) aria-current="true" @endif>{{ $label }}</a>
            @endforeach
        </div>
    </div>

    {{-- 1. KPIs --}}
    <div class="grid g-4">
        <div class="card kpi">
            <span class="label">Usuarios activos</span>
            <span class="fig">{{ $n($d['active']) }}</span>
            <span class="sub"><b>{{ $n($d['viewers']) }}</b> con reproducciones o eventos @if($t = $trend($d['viewers'], $d['viewers_prev'])) · {!! $t !!} @endif</span>
        </div>
        <div class="card kpi">
            <span class="label">Horas vistas</span>
            <span class="fig">{{ $hrs($d['secs']) }}</span>
            <span class="sub">@if($t = $trend($d['secs'], $d['psecs'])) {!! $t !!} @else Últimos {{ $range }} días @endif</span>
        </div>
        <div class="card kpi">
            <span class="label">Reproducciones</span>
            <span class="fig">{{ $n($d['plays']) }}</span>
            <span class="sub">@if($t = $trend($d['plays'], $d['pplays'])) {!! $t !!} @else Últimos {{ $range }} días @endif</span>
        </div>
        <div class="card kpi">
            <span class="label">Sesiones</span>
            <span class="fig">{{ $d['sessions'] > 0 ? $n($d['sessions']) : '—' }}</span>
            <span class="sub">@if($d['sessions'] > 0) @if($t = $trend($d['sessions'], $d['psessions'])) {!! $t !!} @else Aperturas de la app @endif @else sin datos aún @endif</span>
        </div>
    </div>

    {{-- 2. Actividad --}}
    <section class="section">
        <header><h2>Actividad</h2><span class="lead">Reproducciones y eventos de las apps</span></header>
        <div class="grid g-2">
            <div class="card">
                <header><h3>Activos por día</h3><span class="muted">{{ $range }} días</span></header>
                <div class="body stack">
                    @if($spark)
                        <svg class="spark" viewBox="0 0 300 56" preserveAspectRatio="none" role="img" aria-label="Usuarios activos por día, máximo {{ $spark['max'] }} el {{ $dmy($d['series'][$dayMaxIdx]['day']) }}">
                            <path class="area" d="{{ $spark['area'] }}"/>
                            <path class="line" d="{{ $spark['line'] }}"/>
                        </svg>
                        <p class="muted">Mejor día: <b class="ink">{{ $n($spark['max']) }} {{ $spark['max'] === 1 ? 'usuario' : 'usuarios' }}</b> · {{ $dmy($d['series'][$dayMaxIdx]['day']) }} · Hoy: <b class="ink">{{ $n(end($series)) }}</b></p>
                    @else
                        <div class="empty tight"><h3>Sin actividad registrada</h3><p>{{ $wait }}.</p></div>
                    @endif
                </div>
            </div>
            <div class="card">
                <header><h3>Horas del día</h3><span class="muted">hora de Managua</span></header>
                <div class="body stack">
                    @if($hMax > 0)
                        <svg class="spark" viewBox="0 0 240 56" preserveAspectRatio="none" role="img" aria-label="Reproducciones por hora del día, la hora punta son las {{ $peakHour }} h">
                            <g class="hours">{!! $hBars !!}</g>
                        </svg>
                        <div class="spread muted"><span>0 h</span><span>6 h</span><span>12 h</span><span>18 h</span><span>23 h</span></div>
                        <p class="muted">Hora punta: <b class="ink">{{ $peakHour }}:00</b> · {{ $n($hMax) }} {{ $hMax === 1 ? 'reproducción' : 'reproducciones' }}</p>
                    @else
                        <div class="empty tight"><h3>Sin reproducciones</h3><p>{{ $wait }}.</p></div>
                    @endif
                </div>
            </div>
        </div>
    </section>

    {{-- 3. Plataformas --}}
    <section class="section">
        <header><h2>Plataformas</h2><span class="lead">Usuarios distintos del periodo</span></header>
        <div class="grid g-2">
            <div class="card">
                <header><h3>Por plataforma</h3></header>
                <div class="body">
                    @if($d['platforms'])
                        <div class="bars bar-wide">
                            @foreach($d['platforms'] as $key => $users)
                                <div class="bar">
                                    <span class="truncate" title="{{ AP::label($key) }}">{{ AP::short($key) }}</span>
                                    <div class="track"><div class="fill" style="width:{{ $pct($users, $maxPlat) }}%"></div></div>
                                    <span class="num ink nowrap right">{{ $n($users) }}</span>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <div class="empty tight"><h3>Sin usuarios en el periodo</h3><p>{{ $wait }}.</p></div>
                    @endif
                </div>
            </div>
            <div class="card">
                <header><h3>Sistema operativo y versión</h3></header>
                @if($d['os'])
                    <div class="table-wrap">
                        <table class="table rows-sm">
                            <thead><tr><th>Sistema</th><th class="hide-sm">Versión</th><th class="right">Usuarios</th></tr></thead>
                            <tbody>
                                @foreach($d['os'] as $key => $users)
                                    @php [$osName, $osVer] = $osLabel($key); @endphp
                                    <tr>
                                        <td class="primary ink">{{ $osName }}@if($osVer !== '—') <span class="muted show-sm">{{ $osVer }}</span>@endif</td>
                                        <td class="hide-sm">{{ $osVer }}</td>
                                        <td class="num right">{{ $n($users) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="body"><div class="empty tight"><h3>Sin datos del sistema</h3><p>{{ $wait }}.</p></div></div>
                @endif
            </div>
        </div>
    </section>

    {{-- 4. Dónde --}}
    <section class="section">
        <header><h2>Dónde</h2><span class="lead">Países y ciudades de los usuarios del periodo</span></header>
        <div class="grid g-2">
            <div class="card">
                <header><h3>Países</h3><span class="muted">top 15</span></header>
                <div class="body">
                    @if($d['countries'])
                        <div class="bars bar-wide">
                            @foreach($d['countries'] as $cc => $users)
                                <div class="bar">
                                    <span class="truncate">{{ AP::flag((string) $cc) }} {{ PanelStats::countryName((string) $cc) }}</span>
                                    <div class="track"><div class="fill" style="width:{{ $pct($users, $maxCountry) }}%"></div></div>
                                    <span class="num ink nowrap right">{{ $n($users) }} <span class="muted">&middot; {{ round($users / max(1, $d['country_users']) * 100) }}%</span></span>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <div class="empty tight"><h3>Sin ubicación</h3><p>{{ $wait }}.</p></div>
                    @endif
                </div>
            </div>
            <div class="card">
                <header><h3>Ciudades</h3><span class="muted">top 15</span></header>
                @if($d['cities'])
                    <div class="table-wrap">
                        <table class="table rows-sm">
                            <thead><tr><th>Ciudad</th><th class="hide-sm">País</th><th class="right">Usuarios</th></tr></thead>
                            <tbody>
                                @foreach($d['cities'] as $key => $users)
                                    @php [$city, $cc] = explode('|', (string) $key, 2) + [1 => '']; @endphp
                                    <tr>
                                        <td class="primary ink">{{ $city }} <span class="muted show-sm">· {{ $cc !== '' ? PanelStats::countryName($cc) : '—' }}</span></td>
                                        <td class="hide-sm">{{ AP::flag($cc) }} {{ $cc !== '' ? PanelStats::countryName($cc) : '—' }}</td>
                                        <td class="num right">{{ $n($users) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="body"><div class="empty tight"><h3>Sin ciudades</h3><p>{{ $wait }}.</p></div></div>
                @endif
            </div>
        </div>
    </section>

    {{-- 5. Aparatos --}}
    <section class="section">
        <header><h2>Aparatos</h2><span class="lead">Modelos y versiones de la app</span></header>
        <div class="grid g-2">
            <div class="card">
                <header><h3>Modelos</h3><span class="muted">top 15</span></header>
                @if($d['models'])
                    <div class="table-wrap">
                        <table class="table rows-sm">
                            <thead><tr><th>Modelo</th><th class="right">Usuarios</th></tr></thead>
                            <tbody>
                                @foreach($d['models'] as $name => $users)
                                    <tr>
                                        <td class="primary ink">{{ $name }}</td>
                                        <td class="num right">{{ $n($users) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="body"><div class="empty tight"><h3>Sin modelos</h3><p>{{ $wait }}.</p></div></div>
                @endif
            </div>
            <div class="card">
                <header><h3>Versiones de la app</h3></header>
                @if($d['versions'] || $d['old'])
                    <div class="table-wrap">
                        <table class="table rows-sm">
                            <thead><tr><th>Plataforma</th><th>Versión</th><th class="right">Inst. / usuarios</th><th class="hide-sm">Última vez</th></tr></thead>
                            <tbody>
                                @foreach($d['versions'] as $v)
                                    <tr>
                                        <td class="primary" title="{{ AP::label($v['vis']) }}">{{ AP::short($v['vis']) }}<span class="sub-sm">{{ $v['last'] ? \Carbon\Carbon::parse($v['last'])->timezone($tz)->format('d/m H:i') : '—' }}</span></td>
                                        <td class="ink">{{ $v['version'] ?: '—' }}@if($v['build']) <span class="muted">({{ $v['build'] }})</span>@endif</td>
                                        <td class="num right">{{ $n($v['n']) }}</td>
                                        <td class="nowrap hide-sm">{{ $dm($v['last']) }}</td>
                                    </tr>
                                @endforeach
                                @foreach($d['old'] as $v)
                                    <tr>
                                        <td class="primary" title="{{ AP::label($v['vis']) }}">{{ AP::short($v['vis']) }}<span class="sub-sm">{{ $v['last'] ? \Carbon\Carbon::parse($v['last'])->timezone($tz)->format('d/m H:i') : '—' }}</span></td>
                                        <td class="ink nowrap">Versión antigua<span class="muted hide-sm"> (sin datos)</span></td>
                                        <td class="num right">{{ $n($v['n']) }}</td>
                                        <td class="nowrap hide-sm">{{ $dm($v['last']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="body"><div class="empty tight"><h3>Sin versiones</h3><p>{{ $wait }}.</p></div></div>
                @endif
            </div>
        </div>
    </section>

    {{-- 6. Qué ven --}}
    <section class="section">
        <header><h2>Qué ven</h2><span class="lead">Según las reproducciones registradas en el periodo</span></header>
        <div class="grid g-main">
            <div class="card">
                <header><h3>Títulos más vistos</h3><span class="muted">top 20 por horas</span></header>
                @if($d['titles'])
                    <div class="table-wrap">
                        <table class="table rows-sm">
                            <thead><tr><th>Título</th><th class="hide-sm">Tipo</th><th class="right">Horas</th><th class="right"><span class="hide-sm">Reproducciones</span><span class="show-sm">Repr.</span></th><th class="right hide-sm">Usuarios</th><th class="hide-sm">Plataformas</th></tr></thead>
                            <tbody>
                                @foreach($d['titles'] as $t)
                                    @php $plats = array_filter(explode(',', (string) $t['plats'])); @endphp
                                    <tr>
                                        <td class="primary ink">{{ $t['title'] ?: $t['content_id'] }}<span class="sub-sm">{{ PanelLabels::text('kind', $t['kind']) }} · {{ implode(', ', array_map(fn ($p) => PanelLabels::text('platform', $p), $plats)) }} · {{ $n($t['users']) }} {{ (int) $t['users'] === 1 ? 'usuario' : 'usuarios' }}</span></td>
                                        <td class="hide-sm">{!! PanelLabels::badge('kind', $t['kind']) !!}</td>
                                        <td class="num right">{{ $hrs($t['secs']) }}</td>
                                        <td class="num right">{{ $n($t['plays']) }}</td>
                                        <td class="num right hide-sm">{{ $n($t['users']) }}</td>
                                        <td class="hide-sm"><span class="row">@foreach($plats as $pl){!! PanelLabels::badge('platform', $pl) !!}@endforeach</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="body"><div class="empty tight"><h3>Sin reproducciones en el periodo</h3><p>Aparecerán aquí en cuanto alguien vea algo.</p></div></div>
                @endif
            </div>
            <div class="card">
                <header><h3>Por tipo</h3><span class="muted">horas vistas</span></header>
                <div class="body">
                    @if($d['kinds'])
                        <div class="bars">
                            @foreach($d['kinds'] as $k)
                                <div class="bar">
                                    <span class="truncate">{{ PanelLabels::text('kind', $k['kind']) }}</span>
                                    <div class="track"><div class="fill" style="width:{{ $pct($k['secs'], $maxKind) }}%"></div></div>
                                    <span class="num ink nowrap right">{{ $hrs($k['secs']) }} h</span>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <div class="empty tight"><h3>Sin datos</h3><p>Aparecerán aquí en cuanto alguien vea algo.</p></div>
                    @endif
                </div>
            </div>
        </div>
    </section>

    {{-- 7. Búsquedas --}}
    <section class="section">
        <header><h2>Búsquedas</h2><span class="lead">Lo que la gente busca; sin resultados = contenido que falta</span></header>
        <div class="card">
            @if($d['searches'])
                <div class="table-wrap">
                    <table class="table rows-sm">
                        <thead><tr><th>Término</th><th class="right">Veces</th><th class="right"><span class="hide-sm">Resultados (media)</span><span class="show-sm">Result.</span></th><th class="hide-sm">Aviso</th></tr></thead>
                        <tbody>
                            @foreach($d['searches'] as $s)
                                @php $warn = (int) $s['zero'] > 0; @endphp
                                <tr>
                                    <td class="primary ink">{{ $s['q'] }}@if($warn)<span class="sub-sm"><span class="badge warn">0 resultados</span></span>@endif</td>
                                    <td class="num right">{{ $n($s['n']) }}</td>
                                    <td class="num right">{{ $s['avg_r'] !== null ? number_format((float) $s['avg_r'], 1, ',', '.') : '—' }}</td>
                                    <td class="hide-sm">@if($warn)<span class="badge warn">0 resultados</span>@if((int) $s['zero'] < (int) $s['n']) <span class="muted">({{ (int) $s['zero'] }} de {{ (int) $s['n'] }})</span>@endif @else <span class="muted">—</span> @endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="body"><div class="empty tight"><h3>Sin búsquedas registradas</h3><p>{{ $wait }}.</p></div></div>
            @endif
        </div>
    </section>

    {{-- 8. Anuncios y errores --}}
    <section class="section">
        <header><h2>Anuncios y errores</h2><span class="lead">Eventos del periodo; el histórico sale de los contadores del anuncio</span></header>
        <div class="grid g-2">
            <div class="card">
                <header><h3>Anuncios</h3></header>
                @if($d['ads'])
                    <div class="table-wrap">
                        <table class="table rows-sm">
                            <thead><tr><th>Anuncio</th><th class="right"><span class="hide-sm">Impresiones</span><span class="show-sm">Impr.</span></th><th class="right"><span class="hide-sm">Completados</span><span class="show-sm">Compl.</span></th><th class="right"><span class="hide-sm">Saltados</span><span class="show-sm">Salt.</span></th><th class="right hide-sm">Histórico</th></tr></thead>
                            <tbody>
                                @foreach($d['ads'] as $a)
                                    <tr>
                                        <td class="primary ink">{{ $a['name'] }}<span class="sub-sm">Histórico: {{ $n($a['all_imp']) }} impresiones</span></td>
                                        <td class="num right">{{ $n($a['imp']) }}</td>
                                        <td class="num right">{{ $n($a['comp']) }}</td>
                                        <td class="num right">{{ $n($a['skp']) }}</td>
                                        <td class="num right hide-sm">{{ $n($a['all_imp']) }} <span class="muted">imp.</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="body"><div class="empty tight"><h3>Sin anuncios</h3><p>{{ $wait }}.</p></div></div>
                @endif
            </div>
            <div class="card">
                <header><h3>Errores</h3><span class="muted">top 10 códigos</span></header>
                @if($d['errors'])
                    <div class="table-wrap">
                        <table class="table rows-sm">
                            <thead><tr><th>Código</th><th class="right">Veces</th><th class="hide-sm">Última vez</th></tr></thead>
                            <tbody>
                                @foreach($d['errors'] as $e)
                                    <tr>
                                        <td class="primary ink mono">{{ $e['code'] }}<span class="sub-sm">Última vez {{ $dm($e['last']) }}</span></td>
                                        <td class="num right">{{ $n($e['n']) }}</td>
                                        <td class="nowrap hide-sm">{{ $dm($e['last']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="body"><div class="empty tight"><h3>Sin errores registrados</h3><p>{{ $wait }}.</p></div></div>
                @endif
            </div>
        </div>
    </section>

    {{-- 9. Idiomas y pantallas --}}
    <section class="section">
        <header><h2>Idiomas y pantallas</h2><span class="lead">Usuarios distintos</span></header>
        <div class="grid g-2">
            <div class="card">
                <header><h3>Idioma del aparato</h3><span class="muted">top 10</span></header>
                @if($d['locales'])
                    <div class="table-wrap"><table class="table rows-sm"><thead><tr><th>Idioma</th><th class="right">Usuarios</th></tr></thead><tbody>@foreach($d['locales'] as $k => $users)<tr><td class="primary mono">{{ $k }}</td><td class="num right">{{ $n($users) }}</td></tr>@endforeach</tbody></table></div>
                @else
                    <div class="body"><div class="empty tight"><h3>Sin datos</h3><p>{{ $wait }}.</p></div></div>
                @endif
            </div>
            <div class="card">
                <header><h3>Tamaño de pantalla</h3><span class="muted">top 10</span></header>
                @if($d['screens'])
                    <div class="table-wrap"><table class="table rows-sm"><thead><tr><th>Pantalla</th><th class="right">Usuarios</th></tr></thead><tbody>@foreach($d['screens'] as $k => $users)<tr><td class="primary mono">{{ $k }}</td><td class="num right">{{ $n($users) }}</td></tr>@endforeach</tbody></table></div>
                @else
                    <div class="body"><div class="empty tight"><h3>Sin datos</h3><p>{{ $wait }}.</p></div></div>
                @endif
            </div>
        </div>
    </section>

    <p class="muted">PWA iPhone = {{ AP::label('pwa_ios') }} · PWA Android = {{ AP::label('pwa_android') }} · TV = {{ AP::label('tv') }} · Móvil = {{ AP::label('movil') }}. Datos en caché 5 min · respuesta en {{ $d['ms'] }} ms. Respaldo: mientras las apps publicadas no manden telemetría, usuarios, países y ciudades salen también de los aparatos vinculados (Aparatos).</p>
@endsection
