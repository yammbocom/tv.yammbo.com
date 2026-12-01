<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Precio por nivel de país: una fila por plan, nivel (full|medio|bajo) y ciclo.
 * Cada fila apunta a un Price de Stripe (LIVE) ya creado; el servidor elige el
 * price según el país y nunca uno que venga del cliente.
 */
return new class extends Migration
{
    /** [plan_id, tier, cycle, amount, stripe_price_id] */
    private const ROWS = [
        [1, 'full', 'month', 7.99, 'price_1TPzXjGx6OUycIx7xBXshkxO'],
        [1, 'full', 'year', 79.98, 'price_1TPzXjGx6OUycIx7uU4YYify'],
        [2, 'full', 'month', 12.99, 'price_1TPzXkGx6OUycIx7ziVrOysj'],
        [2, 'full', 'year', 119.99, 'price_1TPzXkGx6OUycIx7rOrlSJnf'],
        [3, 'full', 'month', 19.98, 'price_1TPzXkGx6OUycIx7dWMvxDxb'],
        [3, 'full', 'year', 179.99, 'price_1TPzXlGx6OUycIx7UYOkLr49'],
        [1, 'medio', 'month', 4.99, 'price_1UhgacGx6OUycIx7ncisbg5j'],
        [1, 'medio', 'year', 49.90, 'price_1UhgadGx6OUycIx7ytMmTpAb'],
        [2, 'medio', 'month', 7.99, 'price_1UhgadGx6OUycIx7l8XdGX4K'],
        [2, 'medio', 'year', 79.90, 'price_1UhgadGx6OUycIx7GHv6ikcH'],
        [3, 'medio', 'month', 11.99, 'price_1UhgadGx6OUycIx7ygJoFRjT'],
        [3, 'medio', 'year', 119.90, 'price_1UhgaeGx6OUycIx7F8KYx68o'],
        [1, 'bajo', 'month', 2.99, 'price_1UhgaeGx6OUycIx7elF4ucQH'],
        [1, 'bajo', 'year', 29.90, 'price_1UhgaeGx6OUycIx7KMR7EdJ7'],
        [2, 'bajo', 'month', 4.99, 'price_1UhgafGx6OUycIx7xor00gWP'],
        [2, 'bajo', 'year', 49.90, 'price_1UhgafGx6OUycIx7qah13A55'],
        [3, 'bajo', 'month', 7.99, 'price_1UhgafGx6OUycIx7zM0VdpIf'],
        [3, 'bajo', 'year', 79.90, 'price_1UhgagGx6OUycIx7J1sNhoJ2'],
    ];

    public function up(): void
    {
        Schema::create('plan_prices', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('plan_id')->index();
            $t->string('tier', 10);
            $t->string('cycle', 5);
            $t->decimal('amount', 8, 2);
            $t->string('stripe_price_id', 191)->unique();
            $t->timestamps();
            $t->unique(['plan_id', 'tier', 'cycle']);
            $t->foreign('plan_id')->references('id')->on('plans')->cascadeOnDelete();
        });

        // Insert idempotente por price de Stripe.
        foreach (self::ROWS as [$planId, $tier, $cycle, $amount, $priceId]) {
            DB::table('plan_prices')->updateOrInsert(
                ['stripe_price_id' => $priceId],
                ['plan_id' => $planId, 'tier' => $tier, 'cycle' => $cycle, 'amount' => $amount, 'created_at' => now(), 'updated_at' => now()]
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_prices');
    }
};
