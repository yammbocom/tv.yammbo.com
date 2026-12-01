<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Intento de pago de un usuario (web, TV, APK o recuperación). Uno abierto por
 * usuario a la vez: se reutiliza mientras no se complete ni pasen 7 días.
 */
class CheckoutAttempt extends Model
{
    protected $fillable = [
        'user_id', 'plan_id', 'cycle', 'tier', 'country', 'source', 'stripe_session_id',
        'status', 'emails_sent', 'last_email_at', 'coupon_until', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'last_email_at' => 'datetime',
            'coupon_until' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function scopeOpen(Builder $q): Builder
    {
        return $q->where('status', 'open');
    }

    /** Da por completados todos los intentos abiertos del usuario (ya pagó). Devuelve cuántos. */
    public static function markCompletedForUser(int $userId): int
    {
        return static::where('user_id', $userId)->open()
            ->update(['status' => 'completed', 'completed_at' => now(), 'updated_at' => now()]);
    }
}
