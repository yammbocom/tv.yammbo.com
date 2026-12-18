@php
    use App\Models\Plan;
    use App\Models\Subscription;
    use Carbon\Carbon;

    $plans = Plan::where('active', true)
        ->where(function ($q) {
            $q->whereNotNull('monthly_price_id')->orWhereNotNull('yearly_price_id');
        })
        ->orderBy('sort_order')
        ->get();

    $authUser = auth()->user();

    // Precio del país del visitante (por IP; sin sesión también). Si no es el nivel
    // completo se muestra el precio regional y el de lista tachado.
    $pricingCountry = \App\Support\Pricing::countryFor($authUser, request());
    $pricingTier = \App\Support\Pricing::tierFor($pricingCountry);
    $pricingRegional = $pricingTier !== 'full';
    $pricingCountryName = \App\Support\Pricing::countryName($pricingCountry);
    $planPrices = \App\Support\Pricing::forView($plans, $pricingTier);
    $fmtPrice = fn ($v) => $v !== null ? number_format((float) $v, 2, '.', '') : '—';
    $activeSub = null;
    if ($authUser) {
        $now = Carbon::now();
        $activeSub = Subscription::where('billable_type', 'user')
            ->where('billable_id', $authUser->id)
            ->whereIn('status', ['active', 'trialing'])
            // El acceso inicial (promo) no es un plan contratado: quien llega aqui
            // tiene que ver el boton de pagar, no "Plan actual".
            ->where('vendor_slug', '!=', 'promo')
            ->where(function ($q) use ($now) {
                $q->whereNull('ends_at')->orWhere('ends_at', '>', $now);
            })
            ->orderByDesc('id')
            ->first();
    }
    $activePlanId = $activeSub?->plan_id;
    // Suscripcion de pago o manual vigente (la promo de registro no cuenta): en vez
    // de los formularios de pago se muestra un aviso con enlace a /mi-suscripcion.
    $paidSub = $authUser ? \App\Support\TvCheckout::paidSubscription($authUser) : null;
@endphp

<section id="pricing">
    <div class="text-center max-w-3xl mx-auto mb-12">
        <h2 class="font-display text-[length:var(--text-xl)] font-semibold text-[color:var(--color-ink)] mb-4">
            {{ __('landing.pricing.heading') }}
        </h2>
        <p class="text-[length:var(--text-lg)] text-[color:var(--color-ink-mute)]">
            {{ __('landing.pricing.subheading') }}
        </p>
    </div>

    <div x-data="{ billing: 'monthly' }" class="max-w-6xl mx-auto">
        {{-- Billing toggle --}}
        <div class="flex justify-center mb-12">
            <div class="inline-flex p-1 rounded-full bg-surface border border-rule">
                <button
                    x-on:click="billing = 'monthly'"
                    x-bind:class="billing === 'monthly' ? 'bg-accent text-ink' : 'text-[color:var(--color-ink-mute)] hover:text-[color:var(--color-ink)]'"
                    class="px-6 py-2 rounded-full text-sm font-semibold transition-colors">
                    {{ __('landing.pricing.monthly') }}
                </button>
                <button
                    x-on:click="billing = 'yearly'"
                    x-bind:class="billing === 'yearly' ? 'bg-accent text-ink' : 'text-[color:var(--color-ink-mute)] hover:text-[color:var(--color-ink)]'"
                    class="px-6 py-2 rounded-full text-sm font-semibold transition-colors">
                    {{ __('landing.pricing.yearly') }}
                    <span class="ml-1 text-xs opacity-80">{{ __('landing.pricing.save') }}</span>
                </button>
            </div>
        </div>

        {{-- Plans grid --}}
        <div class="grid md:grid-cols-3 gap-6">
            @foreach($plans as $plan)
                @php
                    $isDefault = (int) ($plan->default ?? 0) === 1;
                    $isCurrent = $activePlanId === $plan->id;
                    $features = $plan->featureList();
                    $pv = $planPrices[$plan->id] ?? [];
                @endphp
                <div class="relative p-8 rounded-xl bg-surface border {{ $isDefault ? 'border-accent' : 'border-rule' }} flex flex-col">
                    @if($isDefault)
                        <div class="absolute -top-3 left-1/2 -translate-x-1/2 px-4 py-1 rounded-full bg-accent text-ink text-xs font-bold">
                            {{ __('landing.pricing.recommended') }}
                        </div>
                    @endif

                    @php
                        // La descripción traducida manda; si el plan no tiene
                        // entrada en lang/, cae a la de la tabla `plans`.
                        $planKey = 'landing.plans.'.\Illuminate\Support\Str::slug($plan->name);
                    @endphp
                    <h3 class="font-display text-2xl font-bold text-ink mb-2">{{ $plan->name }}</h3>
                    <p class="text-sm text-[color:var(--color-ink-mute)] mb-6 min-h-[40px]">{{ \Illuminate\Support\Facades\Lang::has($planKey) ? __($planKey) : $plan->description }}</p>

                    <div class="mb-6">
                        <div x-show="billing === 'monthly'" class="flex items-baseline">
                            <span class="font-display text-5xl font-bold text-ink">{{ $plan->currency }}{{ $fmtPrice($pv['m'] ?? $plan->monthly_price) }}</span>
                            <span class="text-[color:var(--color-ink-mute)] ml-2">{{ __('landing.pricing.per_month') }}</span>
                            @if($pricingRegional)<span class="ml-2 text-lg text-[color:var(--color-ink-dim)] line-through">{{ $plan->currency }}{{ $fmtPrice($pv['full_m'] ?? null) }}</span>@endif
                        </div>
                        <div x-show="billing === 'yearly'" x-cloak class="flex items-baseline">
                            <span class="font-display text-5xl font-bold text-ink">{{ $plan->currency }}{{ $fmtPrice($pv['y'] ?? $plan->yearly_price) }}</span>
                            <span class="text-[color:var(--color-ink-mute)] ml-2">{{ __('landing.pricing.per_year') }}</span>
                            @if($pricingRegional)<span class="ml-2 text-lg text-[color:var(--color-ink-dim)] line-through">{{ $plan->currency }}{{ $fmtPrice($pv['full_y'] ?? null) }}</span>@endif
                        </div>
                        @if($pricingRegional && $pricingCountryName)
                            <p class="mt-1 text-sm font-semibold text-accent">{{ __('landing.pricing.special_price', ['country' => $pricingCountryName]) }}</p>
                        @endif
                    </div>

                    <ul class="flex-1 space-y-3 mb-8 text-sm">
                        @foreach($features as $feat)
                            @php
                                $excluded = $feat['excluded'];
                                $label    = $feat['label'];
                            @endphp
                            <li class="flex items-start {{ $excluded ? 'text-[color:var(--color-ink-dim)]' : 'text-[color:var(--color-ink-mute)]' }}">
                                @if($excluded)
                                    <svg class="w-5 h-5 text-[color:var(--color-ink-dim)] mt-0.5 flex-shrink-0 mr-2" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                                    </svg>
                                @else
                                    <svg class="w-5 h-5 text-accent mt-0.5 flex-shrink-0 mr-2" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/>
                                    </svg>
                                @endif
                                {{ $label }}
                            </li>
                        @endforeach
                    </ul>

                    @if($isCurrent)
                        <div class="block text-center px-6 py-3 rounded-lg bg-[color:var(--color-paper-3)] border border-rule text-[color:var(--color-ink)] font-bold">
                            {{ __('landing.pricing.cta_current') }}
                        </div>
                    @elseif($paidSub)
                        <div class="block text-center px-6 py-3 rounded-lg bg-[color:var(--color-paper-3)] border border-rule text-[color:var(--color-ink)]">
                            <p class="font-bold">{{ __('landing.pricing.already_subscribed', ['plan' => $paidSub['plan']]) }}@if($paidSub['ends']) {{ __('landing.pricing.already_until', ['date' => $paidSub['ends']]) }}@endif</p>
                            <a href="{{ url('/mi-suscripcion') }}" class="mt-1 inline-block text-sm font-semibold text-accent underline">{{ __('landing.pricing.view_subscription') }}</a>
                        </div>
                    @elseif($authUser)
                        <form method="POST" action="{{ url('/pricing/checkout') }}">
                            @csrf
                            <input type="hidden" name="plan_id" value="{{ $plan->id }}">
                            <input type="hidden" name="billing_cycle" x-bind:value="billing">
                            <button type="submit"
                                class="w-full text-center px-6 py-3 rounded-lg {{ $isDefault ? 'btn-accent' : 'btn-ghost' }} text-ink font-bold transition-colors">
                                {{ __('landing.pricing.cta') }}
                            </button>
                        </form>
                    @else
                        <a href="{{ url('/auth/login') }}?redirect={{ urlencode('/pricing') }}"
                           class="block text-center px-6 py-3 rounded-lg {{ $isDefault ? 'btn-accent' : 'btn-ghost' }} font-bold">
                            {{ __('landing.pricing.cta_login') }}
                        </a>
                    @endif
                </div>
            @endforeach
        </div>
    </div>
</section>
