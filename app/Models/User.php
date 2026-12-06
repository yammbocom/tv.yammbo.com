<?php

namespace App\Models;

use Devdojo\Auth\Models\User as AuthUser;
use Exception;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Permission\Traits\HasRoles;
use Tymon\JWTAuth\Contracts\JWTSubject;

/**
 * Ya no extiende Wave\User: cuelga directamente de devdojo/auth, que es el
 * paquete que de verdad da el login y que sí se mantiene. De Wave se absorbió
 * solo lo que usa el código vivo — suscripciones, caché de estado y JWT — y se
 * dejaron fuera sus traits de perfil y de features de plan, que no consumía
 * nadie tras retirar las páginas de settings.
 *
 * El JWT del APK se firma con JWT_SECRET (tymon/jwt-auth), no con APP_KEY, así
 * que los tokens emitidos siguen siendo válidos mientras esta clase implemente
 * JWTSubject.
 */
class User extends AuthUser implements JWTSubject
{
    use HasFactory, HasRoles, Notifiable, SoftDeletes {
        HasRoles::syncRoles as protected spatieSyncRoles;
    }

    /**
     * syncRoles never drops "admin" as a side effect. Plan changes, manual grants,
     * promos, cancellations and Stripe webhooks all sync the user to the plan role;
     * on an admin that wiped the role and locked everyone out of /panel (6-dic-2026).
     * To take admin away on purpose, removeRole('admin') first (the panel does).
     */
    public function syncRoles(...$roles)
    {
        if ($this->exists && $this->hasRole('admin')) {
            $keepsAdmin = collect($roles)->flatten()->contains(function ($r) {
                if ($r instanceof \Spatie\Permission\Contracts\Role) {
                    return $r->name === 'admin';
                }
                if (is_int($r) || ctype_digit((string) $r)) {
                    return optional(\Spatie\Permission\Models\Role::find((int) $r))->name === 'admin';
                }

                return $r === 'admin';
            });
            if (! $keepsAdmin) {
                return $this;
            }
        }

        return $this->spatieSyncRoles(...$roles);
    }

    public $guard_name = 'web';

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'username',
        'avatar',
        'password',
        'role_id',
        'verification_code',
        'verified',
        'trial_ends_at',
    ];

    /**
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            // OJO: `trial_ends_at` va SIN cast a datetime a propósito. Wave lo
            // casteaba, pero el casts() de esta clase lo anulaba, así que en
            // producción siempre fue string. Castearlo ahora cambiaría el JSON
            // de /api/app-tv/{login,register,status} de "2026-05-04 19:54:28"
            // a "2026-05-04T19:54:28.000000Z", y eso lo parsea un APK ya
            // publicado. Quien lo lee usa Carbon::parse(), que traga ambos.
            'notification_preferences' => 'array',
            'social_links' => 'array',
            'privacy_settings' => 'array',
            'deletion_scheduled_at' => 'datetime',
        ];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class, 'billable_id')->where('billable_type', 'user');
    }

    public function activityLogs(): HasMany
    {
        return $this->hasMany(ActivityLog::class);
    }

    /**
     * Trial vivo solo si no hay ya una suscripción de pago.
     */
    public function onTrial(): bool
    {
        if (is_null($this->trial_ends_at)) {
            return false;
        }

        return ! $this->subscriber();
    }

    public function subscriber(): bool
    {
        if (app()->bound('cache')) {
            try {
                return Cache::remember("user_subscriber_{$this->id}", 300, function () {
                    return $this->subscriptions()->where('status', 'active')->exists();
                });
            } catch (Exception $e) {
                // Si la caché falla, se responde con la query directa.
            }
        }

        return $this->subscriptions()->where('status', 'active')->exists();
    }

    public function isAdmin(): bool
    {
        if (app()->bound('cache')) {
            try {
                return Cache::remember("user_admin_{$this->id}", 600, function () {
                    return $this->hasRole('admin');
                });
            } catch (Exception $e) {
                // Idem.
            }
        }

        return $this->hasRole('admin');
    }

    /**
     * Deja al usuario con el único rol del plan indicado.
     */
    public function switchPlans(Plan $plan): void
    {
        $this->syncRoles([]);
        $this->assignRole($plan->role->name);
    }

    public function clearUserCache(): void
    {
        if (! app()->bound('cache')) {
            return;
        }

        try {
            Cache::forget("user_subscriber_{$this->id}");
            Cache::forget("user_admin_{$this->id}");

            foreach (Plan::pluck('name') as $planName) {
                Cache::forget("user_plan_{$this->id}_{$planName}");
            }
        } catch (Exception $e) {
            // Vaciar la caché nunca debe tumbar la petición.
        }
    }

    public function avatar(): string
    {
        return Storage::url($this->avatar);
    }

    public function getJWTIdentifier(): mixed
    {
        return $this->getKey();
    }

    /**
     * @return array<string, mixed>
     */
    public function getJWTCustomClaims(): array
    {
        return [];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function ($user) {
            // Red de seguridad para el registro web (devdojo/auth, en vendor): correo mal
            // escrito, desechable o de un dominio sin correo. Livewire lo pinta bajo el campo.
            if ($msg = \App\Support\EmailDomain::problem($user->email)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['email' => $msg]);
            }
            // El registro web (devdojo/auth) solo valida `required`: sin tope, un
            // nombre de mas de 191 caracteres reventaba el INSERT con un 500.
            if (is_string($user->name)) {
                $user->name = mb_substr(trim($user->name), 0, 120);
            }
            if (empty($user->username)) {
                // Str::slug translitera y puede alargar el nombre (щ → shch):
                // tope para que username + sufijo quepa en varchar(191).
                $base = mb_substr(Str::slug($user->name, ''), 0, 100);
                $username = $base;
                $i = 1;
                while (self::where('username', $username)->exists()) {
                    $username = $base.$i;
                    $i++;
                }
                $user->username = $username;
            }
        });

        static::created(function ($user) {
            $user->syncRoles([]);

            // Promo de alta: Premium gratis por N dias (toggle en config/yammbo.php).
            // Va en su propia fila de subscriptions; trial_ends_at no se toca para
            // que cancelar la promo corte el acceso de verdad.
            $promoUntil = null;
            try {
                $promoUntil = \App\Support\SignupPromo::grant($user);
            } catch (\Throwable $e) {
                \Log::error('alta usuario, promo: '.$e->getMessage());
            }

            // Cuenta nueva (cualquier plataforma): pedir confirmacion de correo.
            // Solo ese correo: la bienvenida ("Tu cuenta ya esta lista", con boton
            // a /mi-suscripcion) llegaba a la vez, la gente pulsaba ese y nunca
            // confirmaba (31 de 60 altas sin verificar en 30 dias). La bienvenida
            // sale ahora al confirmar (EmailVerificationController::verify).
            try {
                if (empty($user->email_verified_at) && ! empty($user->email)) {
                    \App\Http\Controllers\AppTv\EmailVerificationController::sendLink($user);
                }
            } catch (\Throwable $e) {
                \Log::error('alta usuario, correos: '.$e->getMessage());
            }

            // Si la promo se concedio, ya dejo asignado el rol del plan Premium.
            if (! $promoUntil) {
                $defaultRole = config('yammbo.default_user_role', 'registered');
                if (\Spatie\Permission\Models\Role::where('name', $defaultRole)->where('guard_name', 'web')->exists()) {
                    $user->assignRole($defaultRole);
                }
            }
        });
    }

    /** Correo de restablecer contrasena con la plantilla de Yambo TV. */
    public function sendPasswordResetNotification($token)
    {
        try {
            $url = url('/auth/reset-password/'.$token.'?email='.urlencode($this->email));
            \App\Support\YamboMail::resetPassword($this, $url);
        } catch (\Throwable $e) {
            parent::sendPasswordResetNotification($token);
        }
    }
}
