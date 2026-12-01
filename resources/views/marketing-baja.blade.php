<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Recordatorios - Yammbo Tv</title>
    <link rel="preload" href="/fonts/geist/geist-latin.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="/css/noir.css?v={{ filemtime(public_path('css/noir.css')) }}">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            background: var(--bg); color: #fff; min-height: 100vh;
            font-family:var(--font);
            display: flex; align-items: center; justify-content: center; padding: 28px 20px;
            text-align: center;
        }
        .box { max-width: 420px; }
        .check {
            width: 82px; height: 82px; border-radius: 50%; background: var(--soft); border: 1px solid var(--line-strong);
            color: var(--fg); font-size: 42px; line-height: 82px; margin: 0 auto 22px;
        }
        h1 { font-size: 24px; font-weight: 800; margin-bottom: 10px; }
        p { color: var(--muted); font-size: 15px; line-height: 1.5; margin-bottom: 22px; }
        .cta {
            display: inline-block; margin-top: 6px; padding: 14px 26px; border-radius: 10px; border: 0; cursor: pointer;
            background: var(--accent); color: #fff; text-decoration: none; font-weight: 700; font-size: 15px; font-family: inherit;
        }
        .brand { color: var(--accent-text); font-weight: 800; letter-spacing: -.02em; margin-top: 26px; font-size: 15px; }
    </style>
</head>
<body>
    <div class="box">
        @if($done)
            <div class="check">&#10003;</div>
            <h1>Listo, no te enviaremos más recordatorios</h1>
            <p>Seguirás recibiendo los avisos de tu cuenta y de tus pagos.</p>
        @else
            <h1>Dejar de recibir recordatorios</h1>
            <p>Si pulsas el botón, no te enviaremos más correos sobre suscripciones sin terminar.</p>
            <form method="post" action="{{ request()->fullUrl() }}">
                @csrf
                <button class="cta" type="submit">Dejar de recibir recordatorios</button>
            </form>
        @endif
        <div class="brand">YAMMBO TV</div>
    </div>
</body>
</html>
