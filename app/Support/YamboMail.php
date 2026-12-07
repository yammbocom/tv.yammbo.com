<?php

namespace App\Support;

use App\Models\CheckoutAttempt;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Correos de Yammbo Tv con una plantilla comun (resources/views/emails/layout).
 *
 * Todos comparten cabecera, tipografia, boton y pie; cada tipo solo aporta
 * titulo, texto, accion y (opcional) una tabla de datos.
 *
 * Uso:
 *   YamboMail::verifyEmail($user, $url);
 *   YamboMail::resetPassword($user, $url);
 *   YamboMail::paymentFailed($user, $url, ['Plan' => 'Premium', ...]);
 *   YamboMail::upcomingInvoice($user, $url, [...]);
 *   YamboMail::welcome($user);
 *   YamboMail::receipt($user, [...]);
 *   YamboMail::checkoutRecovery($user, $attempt, 1, $resumeUrl, $unsubscribeUrl);
 */
class YamboMail
{
    private const RED    = '#E50914';

    /** Envia usando la plantilla base. Devuelve true si no lanzo excepcion. */
    public static function send(string $to, string $subject, array $data): bool
    {
        try {
            $html = view('emails.layout', $data + ['subject' => $subject])->render();
            Mail::html($html, function ($m) use ($to, $subject, $data) {
                $m->from(config('mail.from.address'), 'Yammbo Tv')->to($to)->subject($subject);
                // Solo los correos de recordatorio llevan baja: cabecera para el botón del cliente de correo.
                if (! empty($data['unsubscribeUrl'])) {
                    $m->getSymfonyMessage()->getHeaders()->addTextHeader('List-Unsubscribe', '<' . $data['unsubscribeUrl'] . '>');
                }
            });
            return true;
        } catch (\Throwable $e) {
            Log::error('YamboMail fallo (' . $subject . '): ' . $e->getMessage());
            return false;
        }
    }

    private static function hello(?User $user): string
    {
        $name = $user ? trim(explode(' ', trim((string) $user->name))[0]) : '';
        return $name !== '' ? ('Hola ' . e($name) . ',') : 'Hola,';
    }

    /**
     * Enlace YA AUTENTICADO (magic-link). Sin esto, el boton del correo acaba en
     * la pantalla de login o en /pricing en vez de donde dice el correo.
     */
    private static function signed(User $user, string $path, int $days = 14): string
    {
        try {
            \Tymon\JWTAuth\Facades\JWTAuth::factory()->setTTL($days * 24 * 60);
            $t = \Tymon\JWTAuth\Facades\JWTAuth::fromUser($user);
            return url($path) . (strpos($path, '?') === false ? '?' : '&') . 't=' . urlencode($t);
        } catch (\Throwable $e) {
            return url($path);
        }
    }

    /** Su cuenta / suscripcion, ya dentro. */
    private static function accountUrl(User $user): string
    {
        return self::signed($user, '/mi-suscripcion');
    }

    /** Pagina de planes para suscribirse o renovar, ya identificado. */
    public static function plansUrl(User $user): string
    {
        return self::signed($user, '/precios-tv');
    }

    // ---------------------------------------------------------------- cuentas

    public static function verifyEmail(User $user, string $url): bool
    {
        return self::send($user->email, 'Confirma tu correo - Yammbo Tv', [
            'accent'     => self::RED,
            'title'      => 'Confirma tu correo',
            'body'       => '<p style="margin:0 0 10px 0;">' . self::hello($user) . '</p>'
                          . '<p style="margin:0;">Solo falta un paso para empezar a ver Yammbo Tv. '
                          . 'Confirma que este correo es tuyo y podras iniciar sesion en tu televisor.</p>',
            'actionText' => 'Confirmar mi correo',
            'actionUrl'  => $url,
            'note'       => 'El enlace caduca en 48 horas. Si no creaste esta cuenta, ignora este mensaje.',
        ]);
    }

    public static function welcome(User $user): bool
    {
        return self::send($user->email, 'Bienvenido a Yammbo Tv', [
            'accent'     => self::RED,
            'title'      => 'Bienvenido a Yammbo Tv',
            'body'       => '<p style="margin:0 0 10px 0;">' . self::hello($user) . '</p>'
                          . '<p style="margin:0;">Tu cuenta ya esta lista. Abre la app en tu televisor y '
                          . 'vincula la sesion escaneando el codigo QR: no hace falta escribir contrasenas con el mando.</p>',
            'actionText' => 'Entrar a Yammbo Tv',
            'actionUrl'  => url('/app/'),
        ]);
    }

    public static function resetPassword(User $user, string $url): bool
    {
        return self::send($user->email, 'Restablece tu contrasena - Yammbo Tv', [
            'accent'     => self::RED,
            'title'      => 'Restablece tu contrasena',
            'body'       => '<p style="margin:0 0 10px 0;">' . self::hello($user) . '</p>'
                          . '<p style="margin:0;">Recibimos una solicitud para cambiar la contrasena de tu cuenta. '
                          . 'Pulsa el boton para elegir una nueva.</p>',
            'actionText' => 'Cambiar contrasena',
            'actionUrl'  => $url,
            'note'       => 'Si no fuiste tu, puedes ignorar este correo: tu contrasena actual seguira funcionando.',
        ]);
    }

    // ------------------------------------------------------------------ pagos

    public static function paymentFailed(User $user, array $rows = []): bool
    {
        return self::send($user->email, 'No pudimos cobrar tu suscripcion - Yammbo Tv', [
            'accent'     => self::RED,
            'title'      => 'Hubo un problema con tu pago',
            'body'       => '<p style="margin:0 0 10px 0;">' . self::hello($user) . '</p>'
                          . '<p style="margin:0;">No pudimos cobrar la renovacion de tu suscripcion. '
                          . 'Suele ser por una tarjeta caducada o sin fondos. Actualiza tu metodo de pago '
                          . 'para no perder el acceso.</p>',
            'actionText' => 'Actualizar metodo de pago',
            'actionUrl'  => self::accountUrl($user),
            'rows'       => $rows,
            'note'       => 'Volveremos a intentarlo automaticamente. Si el pago no entra, la cuenta pasara a inactiva.',
        ]);
    }

    public static function subscriptionExpired(User $user, array $rows = []): bool
    {
        return self::send($user->email, 'Tu suscripcion ha vencido - Yammbo Tv', [
            'accent'     => self::RED,
            'title'      => 'Tu suscripcion ha vencido',
            'body'       => '<p style="margin:0 0 10px 0;">' . self::hello($user) . '</p>'
                          . '<p style="margin:0;">Tu acceso a Yammbo Tv esta pausado. Renueva cuando quieras '
                          . 'y sigue viendo peliculas, series, anime y TV en vivo desde donde lo dejaste.</p>',
            'actionText' => 'Renovar suscripcion',
            'actionUrl'  => self::plansUrl($user),
            'rows'       => $rows,
        ]);
    }

    public static function upcomingInvoice(User $user, array $rows = []): bool
    {
        return self::send($user->email, 'Tu proxima factura de Yammbo Tv', [
            'accent'     => self::RED,
            'title'      => 'Tu proxima renovacion',
            'body'       => '<p style="margin:0 0 10px 0;">' . self::hello($user) . '</p>'
                          . '<p style="margin:0;">Te avisamos de la proxima renovacion de tu suscripcion. '
                          . 'No tienes que hacer nada: el cobro es automatico.</p>',
            'actionText' => 'Ver o cambiar mi plan',
            'actionUrl'  => self::accountUrl($user),
            'rows'       => $rows,
            'note'       => 'Puedes cancelar cuando quieras; mantendras el acceso hasta el final del periodo pagado.',
        ]);
    }

    public static function receipt(User $user, array $rows = []): bool
    {
        return self::send($user->email, 'Pago recibido - Yammbo Tv', [
            'accent'     => self::RED,
            'title'      => 'Pago recibido',
            'body'       => '<p style="margin:0 0 10px 0;">' . self::hello($user) . '</p>'
                          . '<p style="margin:0;">Gracias. Confirmamos tu pago y tu suscripcion sigue activa.</p>',
            'actionText' => 'Ver mi suscripcion',
            'actionUrl'  => self::accountUrl($user),
            'rows'       => $rows,
        ]);
    }

    // ----------------------------------------------------- checkout abandonado

    /**
     * Recordatorio de checkout abandonado. $step: 1 (+1 h), 2 (+24 h), 3 (+3 días, 50 % el primer mes).
     * Usa $a->coupon_until solo como dato; quien envía es quien lo guarda.
     */
    public static function checkoutRecovery(User $user, CheckoutAttempt $a, int $step, string $resumeUrl, string $unsubscribeUrl): bool
    {
        $plan = Plan::find($a->plan_id);
        $planName = $plan->name ?? 'Yammbo Tv';
        $tier = $a->tier ?: 'full';
        $country = $tier !== 'full' ? Pricing::countryName($a->country) : null;
        $cycleLabel = $a->cycle === 'year' ? 'Anual' : 'Mensual';
        $per = $a->cycle === 'year' ? 'año' : 'mes';
        $row = Pricing::priceFor((int) $a->plan_id, $tier, $a->cycle);
        $usd = fn ($v) => '$' . number_format((float) $v, 2, '.', '') . ' USD';
        $special = $country
            ? '<p style="margin:10px 0 0 0;">Tu precio especial para ' . e($country) . ' ya está aplicado.</p>'
            : '';
        $rows = ['Plan' => $planName, 'Precio' => $row ? $usd($row->amount) . ' / ' . $per : '-', 'Ciclo' => $cycleLabel];

        $data = [
            'accent'         => self::RED,
            'brand'          => 'YAMMBO TV',
            'actionText'     => 'Terminar mi suscripción',
            'actionUrl'      => $resumeUrl,
            'unsubscribeUrl' => $unsubscribeUrl,
        ];

        if ($step === 1) {
            $subject = 'Tu Yammbo Tv te espera';
            $data += [
                'title' => $subject,
                'body'  => '<p style="margin:0 0 10px 0;">' . self::hello($user) . '</p>'
                         . '<p style="margin:0;">Elegiste el plan ' . e($planName) . ' ('
                         . ($row ? e($usd($row->amount)) . ' / ' . $per : '') . ') y no llegaste a terminar el pago. '
                         . 'Tu suscripción te espera: retómala donde la dejaste.</p>' . $special,
                'rows'  => $rows,
                'note'  => 'Puedes cancelar cuando quieras.',
            ];
        } elseif ($step === 2) {
            $subject = '¿Te quedaste a medias?';
            $data += [
                'title' => $subject,
                'body'  => '<p style="margin:0 0 10px 0;">' . self::hello($user) . '</p>'
                         . '<p style="margin:0;">Tu suscripción a Yammbo Tv sigue sin completarse. '
                         . 'Cancela cuando quieras, sin compromiso. Si tuviste un problema con el pago, '
                         . 'escríbenos a <a href="mailto:support@yammbo.com" style="color:#FF4D55;text-decoration:none;">support@yammbo.com</a> '
                         . 'y lo resolvemos.</p>' . $special,
                'rows'  => $rows,
            ];
        } else {
            // La oferta es siempre sobre el plan MENSUAL de su nivel, aunque el intento fuera anual.
            $monthly = Pricing::priceFor((int) $a->plan_id, $tier, 'month');
            $full = $monthly ? (float) $monthly->amount : 0.0;
            $half = self::halfPrice($full);
            $subject = 'Tu primer mes a mitad de precio — 48 horas';
            $data += [
                'title' => 'Tu primer mes a mitad de precio',
                'body'  => '<p style="margin:0 0 10px 0;">' . self::hello($user) . '</p>'
                         . '<p style="margin:0 0 14px 0;">Para que termines tu suscripción, tienes el 50 % de descuento en tu primer mes. '
                         . 'La oferta dura 48 horas.</p>'
                         . '<p style="margin:0;"><span style="color:#737373;font-size:16px;text-decoration:line-through;">' . e($usd($full)) . '</span> '
                         . '<span style="color:#ffffff;font-size:30px;font-weight:800;">' . e($usd($half)) . '</span> '
                         . '<span style="color:#a3a3a3;">el primer mes</span></p>'
                         . '<p style="margin:10px 0 0 0;">Después, ' . e($usd($full)) . ' / mes. Cancela cuando quieras.</p>' . $special,
                'rows'  => ['Plan' => $planName, 'Ciclo' => 'Mensual', 'Primer mes' => $usd($half), 'Después' => $usd($full) . ' / mes'],
                'note'  => 'Si tuviste un problema con el pago, escríbenos a support@yammbo.com.',
            ];
        }

        return self::send($user->email, $subject, $data);
    }

    /** Mitad del precio en céntimos, redondeando a la baja como Stripe (2.99 -> 1.49). */
    public static function halfPrice(float $amount): float
    {
        return intdiv((int) round($amount * 100), 2) / 100;
    }
}
