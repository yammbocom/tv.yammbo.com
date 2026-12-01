<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Precio de un plan por nivel de país (full|medio|bajo) y ciclo (month|year).
 * Cada fila es un Price de Stripe ya creado; ver App\Support\Pricing.
 */
class PlanPrice extends Model
{
    protected $fillable = ['plan_id', 'tier', 'cycle', 'amount', 'stripe_price_id'];

    protected function casts(): array
    {
        return ['amount' => 'float'];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
