<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Intentos de pago: uno por usuario mientras siga abierto (se reutiliza al
 * volver a pulsar "pagar"). Sirve para medir checkouts sin terminar y para los
 * correos de recuperación.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('checkout_attempts', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->index();
            $t->unsignedInteger('plan_id');
            $t->string('cycle', 5);                      // month | year
            $t->string('tier', 10);                      // full | medio | bajo
            $t->char('country', 2)->nullable();
            $t->string('source', 10);                    // web | tv | apk | recovery
            $t->string('stripe_session_id', 191)->nullable()->index();
            $t->string('status', 12)->default('open')->index();   // open | completed | stopped | exhausted | skipped
            $t->unsignedTinyInteger('emails_sent')->default(0);
            $t->timestamp('last_email_at')->nullable();
            $t->timestamp('coupon_until')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checkout_attempts');
    }
};
