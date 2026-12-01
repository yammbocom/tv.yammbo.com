<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Numbers for /panel. Devices (tv_devices) say who is really using the apps and from where:
 * last_seen_at moves on every app start, and country/city come from the connection
 * (Cloudflare + DB-IP). Watching comes from tv_plays (the apps report when the player closes).
 */
class PanelStats
{
    private const CACHE_KEY = 'panel_stats_v1';

    public static function countryName(?string $cc): string
    {
        if (! $cc) {
            return 'Sin dato';
        }
        $n = class_exists(\Locale::class) ? \Locale::getDisplayRegion('-'.$cc, 'es') : '';

        return $n ?: $cc;
    }

    /** plan_prices por "plan|tier|cycle" (18 filas). */
    public static function tierPrices(): \Illuminate\Support\Collection
    {
        return DB::table('plan_prices')->get()->keyBy(fn ($r) => $r->plan_id.'|'.$r->tier.'|'.$r->cycle);
    }

    /**
     * Lo que aporta una suscripción al mes (anual ÷ 12). Con nivel de precio (tier)
     * cuenta el importe real de plan_prices; sin él (histórica) el precio de lista.
     * Lo usan Resumen e Ingresos, para que el MRR coincida.
     */
    public static function monthlyValue(?string $cycle, int $planId, ?string $tier, $listMonthly, $listYearly, \Illuminate\Support\Collection $tierPrices): float
    {
        $year = in_array($cycle, ['yearly', 'year', 'annual'], true);
        $row = $tier ? $tierPrices->get($planId.'|'.$tier.'|'.($year ? 'year' : 'month')) : null;
        $amount = $row ? (float) $row->amount : (float) ($year ? $listYearly : $listMonthly);

        return $year ? $amount / 12 : $amount;
    }

    public static function duration(int $secs): string
    {
        if ($secs < 3600) {
            return max(1, (int) round($secs / 60)).' min';
        }

        return number_format($secs / 3600, $secs < 36000 ? 1 : 0, ',', '.').' h';
    }

    /**
     * Cached for two minutes (the whole array); $fresh skips it and refreshes it.
     * 'generated_at' (unix time) lets the view say how old the numbers are.
     */
    public static function overview(bool $fresh = false): array
    {
        if ($fresh) {
            Cache::forget(self::CACHE_KEY);
        }

        return Cache::remember(self::CACHE_KEY, 120, fn () => self::compute());
    }

    /** The real work, without cache. */
    public static function compute(): array
    {
        $now = now();
        $d1 = $now->copy()->subDay();
        $d7 = $now->copy()->subDays(7);
        $d30 = $now->copy()->subDays(30);

        // One pass over tv_devices: active users, devices in use, kicks and located devices.
        $dev = DB::table('tv_devices')->selectRaw(
            'count(distinct case when revoked_at is null and last_seen_at >= ? then user_id end) a1,
             count(distinct case when revoked_at is null and last_seen_at >= ? then user_id end) a7,
             count(distinct case when revoked_at is null and last_seen_at >= ? then user_id end) a30,
             sum(revoked_at is null and last_seen_at >= ? and platform = ?) tv7,
             sum(revoked_at is null and last_seen_at >= ? and platform = ?) movil7,
             sum(revoked_at >= ?) kicks7,
             sum(country is not null) located',
            [$d1, $d7, $d30, $d7, 'tv', $d7, 'movil', $d7]
        )->first();

        // Live subscriptions by vendor; the card payers (stripe) also give the monthly revenue.
        $subs = DB::table('subscriptions')->where('billable_type', 'user')
            ->whereIn('status', ['active', 'trialing'])
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->get(['vendor_slug', 'vendor_subscription_id', 'plan_id', 'cycle', 'tier'])
            // Una fila "stripe" sin id de suscripción no la cobra nadie (la #4 del
            // admin): cuenta como acceso a mano, igual que en /panel/revenue.
            ->map(function ($s) {
                if ($s->vendor_slug === 'stripe' && empty($s->vendor_subscription_id)) {
                    $s->vendor_slug = 'manual';
                }

                return $s;
            });
        $byVendor = $subs->countBy('vendor_slug');
        $plans = DB::table('plans')->get(['id', 'monthly_price', 'yearly_price'])->keyBy('id');
        $tierPrices = self::tierPrices();
        $mrr = 0.0;
        foreach ($subs->where('vendor_slug', 'stripe') as $s) {
            $p = $plans[$s->plan_id] ?? null;
            if ($p) {
                $mrr += self::monthlyValue($s->cycle, (int) $s->plan_id, $s->tier, $p->monthly_price, $p->yearly_price, $tierPrices);
            }
        }

        // New users in 30 days and how many of them ever opened the app (one query).
        $new = DB::table('users')->where('created_at', '>=', $d30)
            ->selectRaw('count(*) n, sum(exists (select 1 from tv_devices d where d.user_id = users.id)) activated')->first();

        // Sign-ups per day (last 30 days, today included) for the sparkline.
        $perDay = DB::table('users')->where('created_at', '>=', $now->copy()->subDays(29)->startOfDay())
            ->selectRaw('date(created_at) day, count(*) c')->groupBy('day')->pluck('c', 'day');
        $signups = [];
        for ($i = 29; $i >= 0; $i--) {
            $day = $now->copy()->subDays($i)->toDateString();
            $signups[] = (int) ($perDay[$day] ?? 0);
        }

        // Country of each user = the device seen most recently (only devices that reported one).
        // One query; the newest device of each user is the first one met.
        $withCountry = DB::table('tv_devices')->whereNotNull('country')
            ->orderByDesc('last_seen_at')->orderByDesc('id')
            ->get(['user_id', 'country', 'last_seen_at']);
        $countries = [];
        $seen = [];
        $d7str = $d7->toDateTimeString();
        foreach ($withCountry as $row) {
            if (isset($seen[$row->user_id])) {
                continue;
            }
            $seen[$row->user_id] = true;
            $c = $row->country;
            $countries[$c] ??= ['code' => $c, 'name' => self::countryName($c), 'users' => 0, 'active7' => 0];
            $countries[$c]['users']++;
            if ($row->last_seen_at && $row->last_seen_at >= $d7str) {
                $countries[$c]['active7']++;
            }
        }
        // Ties by name so the cut at 12 is deterministic.
        usort($countries, fn ($a, $b) => [$b['active7'], $b['users'], $a['name']] <=> [$a['active7'], $a['users'], $b['name']]);

        // Accounts pushing devices out often, or used from several countries: probably shared.
        $shared = DB::table('tv_devices')
            ->where(fn ($q) => $q->where('revoked_at', '>=', $d30)->orWhere('last_seen_at', '>=', $d30))
            ->selectRaw('user_id, sum(revoked_at >= ?) kicks, count(distinct country) countries, count(*) devices', [$d30])
            ->groupBy('user_id')
            ->havingRaw('kicks >= 3 or countries >= 2')
            ->orderByDesc('kicks')->limit(8)->get();
        $names = DB::table('users')->whereIn('id', $shared->pluck('user_id'))->get(['id', 'name', 'email'])->keyBy('id');
        $countriesByUser = $withCountry->groupBy('user_id');
        foreach ($shared as $s) {
            $s->user = $names[$s->user_id] ?? null;
            $s->where = ($countriesByUser[$s->user_id] ?? collect())->pluck('country')->unique()->map(fn ($c) => self::countryName($c))->implode(', ');
        }

        $top = DB::table('tv_plays')->where('day', '>=', $d7->toDateString())
            ->selectRaw('content_id, max(title) title, max(kind) kind, sum(seconds) secs, sum(plays) plays, count(distinct user_id) viewers')
            ->groupBy('content_id')->orderByDesc('viewers')->orderByDesc('secs')->limit(10)->get();

        return [
            'generated_at' => $now->getTimestamp(),
            'active' => ['d1' => (int) $dev->a1, 'd7' => (int) $dev->a7, 'd30' => (int) $dev->a30],
            'devices7' => ['tv' => (int) $dev->tv7, 'movil' => (int) $dev->movil7],
            'vendors' => [
                'stripe' => (int) ($byVendor['stripe'] ?? 0),
                'promo' => (int) ($byVendor['promo'] ?? 0),
                'manual' => (int) ($byVendor['manual'] ?? 0),
                'trial' => (int) ($byVendor['trial'] ?? 0),
            ],
            'mrr' => $mrr,
            'new30' => (int) $new->n,
            'activated30' => (int) $new->activated,
            'signups' => $signups,
            'kicks7' => (int) $dev->kicks7,
            'located' => (int) $dev->located,
            'countries' => array_slice($countries, 0, 12),
            'shared' => $shared,
            'top' => $top,
        ];
    }

    /** Devices of one user, newest first, with place and who pushed them out. */
    public static function devicesOf(int $userId)
    {
        $rows = DB::table('tv_devices')->where('user_id', $userId)
            ->orderByRaw('revoked_at is not null')->orderByDesc('last_seen_at')->get();
        $byId = $rows->keyBy('id');
        foreach ($rows as $r) {
            $r->place = DeviceGuard::placeOf($r->city, $r->country);
            $k = $r->revoked_by_id ? ($byId[$r->revoked_by_id] ?? null) : null;
            $r->kicker_place = $k ? DeviceGuard::placeOf($k->city, $k->country) : null;
        }

        return $rows;
    }

    /** What one user watches most (last 90 days). */
    public static function topOf(int $userId, int $limit = 8)
    {
        return DB::table('tv_plays')->where('user_id', $userId)->where('day', '>=', now()->subDays(90)->toDateString())
            ->selectRaw('content_id, max(title) title, max(kind) kind, sum(seconds) secs, sum(plays) plays, max(last_at) last_at')
            ->groupBy('content_id')->orderByDesc('secs')->limit($limit)->get();
    }

    /** Country (latest device) and live device count for a page of users. */
    public static function usersMeta(array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $out = [];
        foreach (DB::table('tv_devices')->whereIn('user_id', $ids)->orderBy('last_seen_at')->get(['user_id', 'country', 'revoked_at', 'last_seen_at']) as $d) {
            $o = $out[$d->user_id] ??= ['country' => null, 'devices' => 0, 'last_seen' => null];
            if ($d->country) {
                $o['country'] = $d->country;     // ordered by last_seen_at: the last one wins
            }
            if (! $d->revoked_at) {
                $o['devices']++;
            }
            $o['last_seen'] = $d->last_seen_at;
            $out[$d->user_id] = $o;
        }

        return $out;
    }
}
