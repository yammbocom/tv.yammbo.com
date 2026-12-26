<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Listo - Yammbo Tv</title>
    @if($purchase ?? null)
        @include('partials.meta-pixel', ['purchase' => $purchase])
    @endif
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
        .tv-note {
            background: var(--soft); border: 1px solid var(--line); border-radius:var(--radius);
            padding: 18px; color: var(--fg); font-size: 14px; line-height: 1.55;
        }
        .tv-note strong { color: #fff; }
        .cta {
            display: inline-block; margin-top: 18px; padding: 14px 26px; border-radius: 10px;
            background: var(--accent); color: #fff; text-decoration: none; font-weight: 700; font-size: 15px;
        }
        .brand { color: var(--accent-text); font-weight: 800; letter-spacing: -.02em; margin-top: 26px; font-size: 15px; }
    </style>
</head>
<body>
    <div class="box">
        <div class="check">&#10003;</div>
        @php($status = $status ?? null)
        @if($status === 'unpaid')
            <h1>Pago en proceso</h1>
            <p>Tu banco todavía está confirmando el pago. Activaremos tu suscripción en cuanto llegue; no hace falta pagar otra vez.</p>
        @elseif(in_array($status, ['orphan', 'error', 'invalid', 'busy'], true))
            <h1>Estamos confirmando tu pago</h1>
            <p>Si en unos minutos no ves tu suscripción activa, escríbenos a support@yammbo.com y lo resolvemos.</p>
        @else
            <h1>Suscripción activada</h1>
            <p>Gracias. Tu pago se completó correctamente.</p>
        @endif
        @if(($src ?? '') === 'web')
            {{-- Pago hecho desde la web: puede volver a la app web ya como Premium,
                 o instalar las apps. --}}
            <div class="tv-note">
                <strong>Ya puedes instalar Yammbo Tv.</strong><br>
                Entra con esta misma cuenta y tendrás tu suscripción activa.
            </div>
            <a class="cta" href="{{ url('/app/') }}">Volver a ver</a>
            <br>
            <a class="cta" href="/install">Instalar en móvil o TV</a>
        @else
            {{-- Pago desde el movil o desde el QR de la TV: la app consulta el
                 acceso cada pocos segundos, asi que se desbloquea sola. --}}
            <div class="tv-note">
                <strong>Vuelve a la aplicación.</strong><br>
                Se desbloqueará sola en unos segundos.<br>
                Si no ocurre, ciérrala y vuelve a abrirla.
            </div>
        @endif
        <div class="brand">YAMBO TV</div>
    </div>
</body>
</html>
