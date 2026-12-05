<!DOCTYPE html>
<html lang="es" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="robots" content="noindex,nofollow">
<title>@yield('title', 'Panel') — Yammbo Tv</title>
<link rel="icon" href="/images/yambo-icon.png" type="image/png">
<link rel="preload" href="/fonts/newsreader/newsreader-latin-display.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="/fonts/geist/geist-latin.woff2" as="font" type="font/woff2" crossorigin>
{{-- Tema antes de pintar, para que el modo oscuro no parpadee en claro. --}}
<script>
(function () {
    var t = 'light';
    try { t = localStorage.getItem('panel_theme') || 'light'; } catch (e) {}
    var dark = t === 'dark' || (t === 'auto' && window.matchMedia('(prefers-color-scheme: dark)').matches);
    document.documentElement.setAttribute('data-theme', dark ? 'dark' : 'light');
    document.documentElement.setAttribute('data-theme-pref', t);
})();
</script>
<link rel="stylesheet" href="/css/panel.css?v={{ filemtime(public_path('css/panel.css')) }}">
@stack('head')
</head>
<body>
@php
    // Una sola definición para la barra lateral (escritorio) y la barra
    // inferior + hoja «Más» (móvil). Las secciones nuevas solo aparecen cuando
    // su ruta existe, para que el layout no rompa mientras se construyen.
    $icons = [
        'home' => 'M3 10.5 12 3l9 7.5M5.5 9.5V20h13V9.5',
        'users' => 'M16 19v-1.5a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4V19M9.5 9.5a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM21 19v-1.5a4 4 0 0 0-3-3.87M16 3.63a4 4 0 0 1 0 7.75',
        'card' => 'M3 8.5h18M3 7a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7ZM6.5 15h4',
        'money' => 'M12 3v18M16.5 7.5c0-1.7-2-3-4.5-3s-4.5 1.3-4.5 3 2 2.6 4.5 3 4.5 1.3 4.5 3-2 3-4.5 3-4.5-1.3-4.5-3',
        'device' => 'M3 5h18v11H3V5ZM8 20h8M12 16v4',
        'tag' => 'M4 7h16M4 12h16M4 17h9',
        'bell' => 'M18 8a6 6 0 1 0-12 0c0 6-2 7-2 7h16s-2-1-2-7M13.7 20a1.9 1.9 0 0 1-3.4 0',
        'news' => 'M4 5h16v11H8l-4 4V5ZM8 9h8M8 12h5',
        'ad' => 'M3 6h18v12H3V6ZM10 9.5v5l4.5-2.5L10 9.5Z',
        'chart' => 'M5 20v-7M12 20V5M19 20v-10',
        'pulse' => 'M3 12h4l2.5-6 5 12 2.5-6h4',
        'more' => 'M5 12h.01M12 12h.01M19 12h.01',
    ];
    $navGroups = [
        null => [
            ['route' => 'panel.dashboard', 'pattern' => 'panel.dashboard', 'label' => 'Resumen', 'icon' => 'home'],
        ],
        'Clientes' => [
            ['route' => 'panel.users.index', 'pattern' => 'panel.users.*', 'label' => 'Usuarios', 'icon' => 'users'],
            ['route' => 'panel.subscriptions.index', 'pattern' => 'panel.subscriptions.*', 'label' => 'Suscripciones', 'icon' => 'card'],
            ['route' => 'panel.devices.index', 'pattern' => 'panel.devices.*', 'label' => 'Aparatos', 'icon' => 'device'],
            ['route' => 'panel.audience.index', 'pattern' => 'panel.audience.*', 'label' => 'Audiencia', 'icon' => 'chart'],
        ],
        'Dinero' => [
            ['route' => 'panel.revenue.index', 'pattern' => 'panel.revenue.*', 'label' => 'Ingresos', 'icon' => 'money'],
            ['route' => 'panel.plans.index', 'pattern' => 'panel.plans.*', 'label' => 'Planes', 'icon' => 'tag'],
        ],
        'App' => [
            ['route' => 'panel.tv-news.index', 'pattern' => 'panel.tv-news.*', 'label' => 'Novedades', 'icon' => 'news'],
            ['route' => 'panel.tv-ads.index', 'pattern' => 'panel.tv-ads.*', 'label' => 'Anuncios', 'icon' => 'ad'],
            ['route' => 'panel.push.index', 'pattern' => 'panel.push.*', 'label' => 'Push', 'icon' => 'bell'],
        ],
        'Sistema' => [
            ['route' => 'panel.health.index', 'pattern' => 'panel.health.*', 'label' => 'Salud', 'icon' => 'pulse'],
        ],
    ];
    foreach ($navGroups as $g => $links) {
        $navGroups[$g] = array_values(array_filter($links, fn ($l) => \Illuminate\Support\Facades\Route::has($l['route'])));
    }
    // Barra inferior del móvil: las 4 más usadas + «Más».
    $bottom = array_values(array_filter(
        array_merge(...array_values($navGroups)),
        fn ($l) => in_array($l['route'], ['panel.dashboard', 'panel.users.index', 'panel.revenue.index', 'panel.health.index'], true)
    ));
    $bottom = array_slice($bottom, 0, 4);
    $inBottom = collect($bottom)->contains(fn ($l) => request()->routeIs($l['pattern']));
    $svg = fn ($k) => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="'.$icons[$k].'"/></svg>';
    $user = auth()->user();
    $initial = mb_strtoupper(mb_substr($user->name ?: $user->email, 0, 1));
@endphp

<div class="p-shell">
    <aside class="p-side" aria-label="Secciones del panel">
        <a href="{{ route('panel.dashboard') }}" class="p-brand">
            <img src="/images/yambo-icon.png" alt="">
            <span><b>Yammbo Tv</b><small>Panel de control</small></span>
        </a>
        @foreach($navGroups as $group => $links)
            @continue(empty($links))
            <div class="p-navgroup">
                @if($group)<span>{{ $group }}</span>@endif
                @foreach($links as $l)
                    <a href="{{ route($l['route']) }}" class="p-navlink" @if(request()->routeIs($l['pattern'])) aria-current="page" @endif>
                        {!! $svg($l['icon']) !!}{{ $l['label'] }}
                    </a>
                @endforeach
            </div>
        @endforeach
        <div class="p-sidefoot">
            <div class="row">
                <div class="cell-user"><span class="avatar">{{ $initial }}</span><span class="who"><b class="truncate">{{ $user->name ?: 'Admin' }}</b><span>{{ $user->email }}</span></span></div>
            </div>
            <div class="row">
                @include('admin.partials.theme-toggle')
                <a href="/auth/logout" class="muted">Cerrar sesión</a>
            </div>
            <a href="/app/" class="muted">Abrir Yammbo Tv ↗</a>
        </div>
    </aside>

    <div class="p-main">
        <header class="p-top">
            <a href="{{ route('panel.dashboard') }}" class="p-brand"><img src="/images/yambo-icon.png" alt=""><b>Yammbo Tv</b></a>
            @include('admin.partials.theme-toggle')
        </header>

        <main class="p-content">
            @if(session('success'))
                <div class="alert ok" role="status">{{ session('success') }}</div>
            @endif
            @if(session('error'))
                <div class="alert bad" role="alert">{{ session('error') }}</div>
            @endif
            @if($errors->any())
                <div class="alert bad" role="alert"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
            @endif

            @hasSection('header')
                @yield('header')
            @else
                <div class="p-head"><div><h1>@yield('title', 'Panel')</h1></div></div>
            @endif

            @yield('content')
        </main>
    </div>
</div>

<nav class="p-bottom" aria-label="Secciones del panel">
    @foreach($bottom as $l)
        <a href="{{ route($l['route']) }}" @if(request()->routeIs($l['pattern'])) aria-current="page" @endif>{!! $svg($l['icon']) !!}<span>{{ $l['label'] }}</span></a>
    @endforeach
    <button type="button" data-open-sheet @if(! $inBottom) aria-current="page" @endif>{!! $svg('more') !!}<span>Más</span></button>
</nav>

<dialog class="p-sheet" id="p-sheet" aria-label="Todas las secciones">
    <div class="grab"></div>
    @foreach($navGroups as $group => $links)
        @continue(empty($links))
        <div class="p-navgroup">
            @if($group)<span>{{ $group }}</span>@endif
            @foreach($links as $l)
                <a href="{{ route($l['route']) }}" class="p-navlink" @if(request()->routeIs($l['pattern'])) aria-current="page" @endif>{!! $svg($l['icon']) !!}{{ $l['label'] }}</a>
            @endforeach
        </div>
    @endforeach
    <div class="p-sidefoot">
        <span class="muted truncate">{{ $user->email }}</span>
        <div class="row"><a href="/app/" class="muted">Abrir Yammbo Tv ↗</a><a href="/auth/logout" class="muted">Cerrar sesión</a></div>
    </div>
</dialog>

{{-- Confirmación propia: cualquier <form data-confirm="..."> la pide antes de
     enviarse (sustituye a onsubmit="return confirm()"). --}}
<dialog class="p-dialog" id="p-confirm">
    <h3 data-title>¿Seguro?</h3>
    <p data-text></p>
    <div class="form-actions">
        <button type="button" class="btn" data-cancel>Cancelar</button>
        <button type="button" class="btn btn-primary" data-ok>Confirmar</button>
    </div>
</dialog>

<script>
(function () {
    var root = document.documentElement;
    function applyTheme(t) {
        try { localStorage.setItem('panel_theme', t); } catch (e) {}
        var dark = t === 'dark' || (t === 'auto' && window.matchMedia('(prefers-color-scheme: dark)').matches);
        root.setAttribute('data-theme', dark ? 'dark' : 'light');
        root.setAttribute('data-theme-pref', t);
        document.querySelectorAll('[data-set-theme]').forEach(function (b) {
            b.setAttribute('aria-pressed', b.getAttribute('data-set-theme') === t ? 'true' : 'false');
        });
    }
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-set-theme]');
        if (b) applyTheme(b.getAttribute('data-set-theme'));
    });
    applyTheme(root.getAttribute('data-theme-pref') || 'light');

    var sheet = document.getElementById('p-sheet');
    document.querySelectorAll('[data-open-sheet]').forEach(function (b) {
        b.addEventListener('click', function () { sheet.showModal(); });
    });
    sheet.addEventListener('click', function (e) { if (e.target === sheet) sheet.close(); });

    var dlg = document.getElementById('p-confirm'), pending = null;
    document.addEventListener('submit', function (e) {
        var f = e.target;
        if (!f.hasAttribute('data-confirm') || f.dataset.confirmed === '1') return;
        e.preventDefault();
        pending = f;
        dlg.querySelector('[data-title]').textContent = f.getAttribute('data-confirm-title') || '¿Seguro?';
        dlg.querySelector('[data-text]').textContent = f.getAttribute('data-confirm');
        var ok = dlg.querySelector('[data-ok]');
        ok.textContent = f.getAttribute('data-confirm-ok') || 'Confirmar';
        ok.className = 'btn ' + (f.hasAttribute('data-confirm-danger') ? 'btn-primary' : 'btn-dark');
        dlg.showModal();
    }, true);
    dlg.querySelector('[data-cancel]').addEventListener('click', function () { pending = null; dlg.close(); });
    dlg.querySelector('[data-ok]').addEventListener('click', function () {
        if (!pending) return;
        pending.dataset.confirmed = '1';
        dlg.close();
        if (pending.requestSubmit) pending.requestSubmit(); else pending.submit();
    });
})();
</script>
@stack('scripts')
</body>
</html>
