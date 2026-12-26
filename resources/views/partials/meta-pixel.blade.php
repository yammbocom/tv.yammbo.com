{{--
  Aviso de cookies y píxel de Meta. Va dentro de <head>, por eso la caja la crea
  el script. Quién puede llevarlo lo decide App\Support\MetaPixel.

  Hasta que el visitante acepta, fbq() solo guarda en memoria: ni script ni cookie
  ni petición a Meta. La decisión vive en ym_consent (granted|denied, 180 días),
  igual que en music. Un enlace a "#cookie-settings" vuelve a abrir el aviso.

  $purchase (opcional): ['id' => …, 'value' => …, 'currency' => …].
--}}
@if(\App\Support\MetaPixel::allowed(request(), isset($purchase)))
@php
    $mpEs = str_starts_with(app()->getLocale(), 'es');
    $mpSignup = \App\Support\MetaPixel::pullSignup();
    $mpText = $mpEs ? [
        'title' => 'Cookies de medición',
        'text' => 'Usamos el píxel de Meta (Facebook e Instagram) para medir visitas y anuncios, solo si lo aceptas. Las cookies necesarias para iniciar sesión funcionan siempre.',
        'link' => 'Política de privacidad', 'no' => 'Rechazar', 'yes' => 'Aceptar',
    ] : [
        'title' => 'Measurement cookies',
        'text' => 'We use the Meta pixel (Facebook and Instagram) to measure visits and ads, only if you accept. The cookies needed to sign in always work.',
        'link' => 'Privacy policy', 'no' => 'Reject', 'yes' => 'Accept',
    ];
@endphp
<style>
  #ym-consent{position:fixed;left:16px;right:16px;bottom:16px;z-index:2147483000;max-width:560px;margin:0 auto;box-sizing:border-box;text-align:left;
    background:#0a0a0a;color:#fff;border:1px solid #404040;border-radius:12px;padding:16px;font:14px/1.5 Geist,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
  #ym-consent[hidden]{display:none}
  #ym-consent .ym-c-title{margin:0 0 4px;font-size:15px;font-weight:700;color:#fff}
  #ym-consent p{margin:0;color:#cfcfcf;font-size:14px;line-height:1.5}
  #ym-consent a{color:#fff;text-decoration:underline}
  #ym-consent .ym-c-btns{display:flex;gap:10px;margin-top:12px}
  #ym-consent button{flex:1;min-height:44px;margin:0;padding:0 12px;border-radius:8px;font:600 14px/1 inherit;font-family:inherit;cursor:pointer;border:1px solid #fff}
  #ym-consent .ym-c-no{background:transparent;color:#fff}
  #ym-consent .ym-c-yes{background:#fff;color:#000}
  #ym-consent button:focus-visible{outline:2px solid #fff;outline-offset:3px}
  /* el botón del chat ocupa la esquina en las páginas públicas */
  @media (max-width:600px){html.ym-has-chat #ym-consent{bottom:88px}}
</style>
<script>
(function () {
  var T = @js($mpText);

  @isset($purchase)
  // El id de sesión de Stripe no sale de aquí: Meta recibe la URL completa.
  history.replaceState(null, '', location.pathname + '?src=web');
  @endisset

  !function(f){if(f.fbq)return;var n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};
  if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[]}(window);
  // Sin eventos automáticos: ni clics ni contenido de la página, solo lo de abajo.
  fbq('set', 'autoConfig', false, @js(\App\Support\MetaPixel::id()));
  fbq('init', @js(\App\Support\MetaPixel::id()));
  fbq('track', 'PageView', {service: 'tv'});
  @if($mpSignup)
  fbq('track', 'CompleteRegistration', {service: 'tv'}, {eventID: @js($mpSignup)});
  @endif

  function read() {
    var m = document.cookie.match(/(?:^|;\s*)ym_consent=(granted|denied)/);
    return m ? m[1] : null;
  }

  function write(value) {
    document.cookie = 'ym_consent=' + value + '; Max-Age=15552000; Path=/; SameSite=Lax; Secure';
  }

  function clearPixelCookies() {
    ['_fbp', '_fbc'].forEach(function (name) {
      ['', '; Domain=' + location.hostname, '; Domain=.' + location.hostname].forEach(function (d) {
        document.cookie = name + '=; Max-Age=0; Path=/' + d;
      });
    });
  }

  @isset($purchase)
  // Recargar la página no puede contar la compra dos veces.
  function trackPurchase() {
    var p = @js($purchase), key = 'ym_purchase_tracked:' + p.id;
    try {
      if (localStorage.getItem(key)) return;
      localStorage.setItem(key, '1');
    } catch (e) {}
    fbq('track', 'Purchase', {service: 'tv', value: p.value, currency: p.currency}, {eventID: p.id});
  }
  @endisset

  // Meta lee la página anterior y la URL enteras, y ahí puede ir el título que
  // alguien estaba viendo (/app/?ver=…, #/search?…) o un token. De la anterior solo
  // le queda el dominio; de la URL se quita el fragmento que no sea un ancla.
  function hideTrail() {
    var origin = '';
    try { origin = new URL(document.referrer).origin + '/'; } catch (e) {}
    Object.defineProperty(document, 'referrer', {configurable: true, get: function () { return origin; }});
    if (/[^\w#-]/.test(location.hash)) history.replaceState(history.state, '', location.pathname + location.search);
  }

  var loaded = false;
  function load() {
    if (loaded) return;
    hideTrail();
    loaded = true;
    @isset($purchase)
    trackPurchase();
    @endisset
    var s = document.createElement('script');
    s.async = true;
    s.src = 'https://connect.facebook.net/en_US/fbevents.js';
    document.head.appendChild(s);
  }

  var box;
  function show() {
    if (!box) {
      box = document.createElement('div');
      box.id = 'ym-consent';
      box.setAttribute('role', 'dialog');
      box.setAttribute('aria-labelledby', 'ym-c-title');
      box.innerHTML = '<p class="ym-c-title" id="ym-c-title"></p><p><span></span> <a href="/privacy#cookies"></a></p>'
        + '<div class="ym-c-btns"><button type="button" class="ym-c-no"></button><button type="button" class="ym-c-yes"></button></div>';
      box.querySelector('.ym-c-title').textContent = T.title;
      box.querySelector('span').textContent = T.text;
      box.querySelector('a').textContent = T.link;
      box.querySelector('.ym-c-no').textContent = T.no;
      box.querySelector('.ym-c-yes').textContent = T.yes;
      box.querySelector('.ym-c-yes').addEventListener('click', function () {
        write('granted');
        box.hidden = true;
        load();
      });
      box.querySelector('.ym-c-no').addEventListener('click', function () {
        write('denied');
        clearPixelCookies();
        box.hidden = true;
        // Un script ya cargado no se puede descargar: recargar empieza limpio.
        if (loaded) location.reload();
      });
      if (document.querySelector('script[src*="chat.yammbo.com"]')) document.documentElement.classList.add('ym-has-chat');
      document.body.appendChild(box);
    }
    box.hidden = false;
  }

  document.addEventListener('click', function (e) {
    var a = e.target && e.target.closest ? e.target.closest('a[href$="#cookie-settings"]') : null;
    if (!a) return;
    e.preventDefault();
    show();
  }, true);

  if (read() === 'granted') load();
  else if (!read()) document.addEventListener('DOMContentLoaded', show);
})();
</script>
@endif
