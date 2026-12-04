<?php

namespace App\Console\Commands;

use App\Models\CheckoutAttempt;
use App\Models\User;
use App\Support\TvCheckout;
use App\Support\YamboMail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\URL;
use Stripe\StripeClient;

/**
 * Correos de checkout abandonado: 3 por intento abierto, contados desde la
 * creación del intento (+1 h, +24 h, +3 días; el 3.º lleva el 50 % del primer
 * mes durante 48 h). Paran si el usuario paga, se da de baja o ya recibió
 * una secuencia en los últimos 60 días. Corre cada 15 minutos.
 */
class CheckoutRecovery extends Command
{
    protected $signature = 'yambo:checkout-recovery {--dry-run : Muestra qué haría, sin enviar ni escribir}';
    protected $description = 'Envía los correos de recuperación de checkouts abandonados';

    private const MAX_SENDS = 50;

    private bool $dry = false;

    public function handle(): int
    {
        $this->dry = (bool) $this->option('dry-run');
        $sends = 0;
        $seen = 0;

        foreach (CheckoutAttempt::open()->orderBy('id')->get() as $a) {
            $seen++;
            if ($sends >= self::MAX_SENDS) {
                $this->line("#{$a->id}: tope de ".self::MAX_SENDS.' envíos por pasada; queda para la siguiente');
                continue;
            }
            // Un intento roto no frena la pasada para los demás.
            try {
                if ($this->process($a)) {
                    $sends++;
                }
            } catch (\Throwable $e) {
                CheckoutAttempt::log()->error('checkout-recovery: fallo en un intento', ['attempt_id' => $a->id, 'error' => $e->getMessage()]);
                $this->line("#{$a->id}: error, se salta ({$e->getMessage()})");
            }
        }

        $this->info(($this->dry ? '[dry-run] ' : '')."Intentos abiertos: {$seen}; correos ".($this->dry ? 'que se enviarían' : 'enviados').": {$sends}");

        return self::SUCCESS;
    }

    /** Cambia el estado (nada en dry-run) y lo cuenta en pantalla. */
    private function close(CheckoutAttempt $a, string $status, string $why): void
    {
        $this->line("#{$a->id} user {$a->user_id}: {$status} ({$why})");
        if ($this->dry) {
            return;
        }
        $a->status = $status;
        if ($status === 'completed') {
            $a->completed_at = now();
        }
        $a->save();
        CheckoutAttempt::log()->info('checkout-recovery: intento cerrado', ['attempt_id' => $a->id, 'user_id' => $a->user_id, 'status' => $status, 'motivo' => $why]);
    }

    /** Procesa un intento. Devuelve true si envió (o enviaría, en dry-run) un correo. */
    private function process(CheckoutAttempt $a): bool
    {
        $user = User::find($a->user_id);   // SoftDeletes: los borrados no salen
        if (! $user || ! $user->email) {
            $this->close($a, 'stopped', 'usuario borrado o sin correo');
            return false;
        }
        if (TvCheckout::hasPaidSubscription($user)) {
            $this->close($a, 'completed', 'ya tiene suscripción de pago');
            return false;
        }
        if ($user->marketing_opt_out_at) {
            $this->close($a, 'stopped', 'se dio de baja de los recordatorios');
            return false;
        }

        $sent = (int) $a->emails_sent;
        if ($sent >= 3) {
            if (! $a->coupon_until || $a->coupon_until->isPast()) {
                $this->close($a, 'exhausted', 'oferta caducada');
            }
            return false;
        }
        // Nada de correos rancios si el cron estuvo parado.
        if ($a->created_at->lt(now()->subDays(10))) {
            $this->close($a, 'exhausted', 'intento de más de 10 días');
            return false;
        }

        $step = $this->dueStep($a);
        if ($step === null) {
            return false;
        }

        if ($step === 1) {
            $prev = CheckoutAttempt::where('user_id', $a->user_id)->where('id', '!=', $a->id)
                ->where('emails_sent', '>', 0)->where('last_email_at', '>=', now()->subDays(60))->exists();
            if ($prev) {
                $this->close($a, 'skipped', 'otra secuencia en los últimos 60 días');
                return false;
            }
        }

        // ¿Pagó en Stripe sin que el webhook lo marcara? Si Stripe no responde, hoy no se envía.
        if ($a->stripe_session_id) {
            try {
                $status = (new StripeClient(config('yammbo.stripe.secret_key')))
                    ->checkout->sessions->retrieve($a->stripe_session_id)->status;
            } catch (\Throwable $e) {
                CheckoutAttempt::log()->warning('checkout-recovery: Stripe no responde', ['attempt_id' => $a->id, 'error' => $e->getMessage()]);
                $this->line("#{$a->id} user {$a->user_id}: sin envío, Stripe no responde");
                return false;
            }
            if ($status === 'complete') {
                $this->close($a, 'completed', 'la sesión de Stripe está completada');
                return false;
            }
        }

        if ($this->dry) {
            $this->line("#{$a->id} user {$a->user_id}: enviaría el correo {$step}");
            return true;
        }

        $until = $step === 3 ? now()->addHours(48) : null;
        // El enlace del 3.º caduca con la oferta; los demás, a los 7 días.
        $resume = URL::temporarySignedRoute('checkout.resume', $until ?? now()->addDays(7), ['attempt' => $a->id]);
        $unsub = URL::signedRoute('marketing.unsubscribe', ['user' => $user->id]);
        // Se reserva el paso ANTES de enviar (UPDATE condicional): si el proceso muere
        // tras el envío no se repite el correo, y dos pasadas no mandan el mismo paso.
        $prev = ['emails_sent' => $a->emails_sent, 'last_email_at' => $a->last_email_at, 'coupon_until' => $a->coupon_until];
        $claimed = CheckoutAttempt::whereKey($a->id)->where('emails_sent', $prev['emails_sent'])
            ->update(['emails_sent' => $step, 'last_email_at' => now(), 'coupon_until' => $until ?? $prev['coupon_until']]);
        if (! $claimed) {
            $this->line("#{$a->id} user {$a->user_id}: otro proceso ya tomó el correo {$step}");
            return false;
        }
        $a->refresh();

        if (! YamboMail::checkoutRecovery($user, $a, $step, $resume, $unsub)) {
            CheckoutAttempt::whereKey($a->id)->update($prev);
            CheckoutAttempt::log()->warning('checkout-recovery: el envío falló', ['user_id' => $user->id, 'attempt_id' => $a->id, 'step' => $step]);
            $this->line("#{$a->id} user {$a->user_id}: el correo {$step} no se pudo enviar");
            return false;
        }
        CheckoutAttempt::log()->info('checkout-recovery: correo enviado', ['user_id' => $user->id, 'attempt_id' => $a->id, 'step' => $step]);
        $this->line("#{$a->id} user {$a->user_id}: correo {$step} enviado");

        return true;
    }

    /** Paso que toca ahora (1-3) o null. */
    private function dueStep(CheckoutAttempt $a): ?int
    {
        $last = $a->last_email_at;

        return match ((int) $a->emails_sent) {
            0 => $a->created_at->lte(now()->subHour()) ? 1 : null,
            1 => $a->created_at->lte(now()->subHours(24)) && $last && $last->lte(now()->subHours(12)) ? 2 : null,
            2 => $a->created_at->lte(now()->subDays(3)) && $last && $last->lte(now()->subHours(24)) ? 3 : null,
            default => null,
        };
    }
}
