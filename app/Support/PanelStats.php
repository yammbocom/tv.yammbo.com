<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Numbers for /panel. Devices (tv_devices) say who is really using the apps and from where:
 * last_seen_at moves on every app start, and country/city come from the connection
 * (Cloudflare + DB-IP). Watching comes from tv_plays (the apps report when the player closes).
 */
class PanelStats
{
    public static function countryName(?string $cc): string
    {
        if (! $cc) {
            return 'Sin dato';
        }
        $n = class_exists(\Locale::class) ? \Locale::getDisplayRegion('-'.$cc, 'es') : '';

        return $n ?: $cc;
    }

    public static function duration(int $secs): string
    {
        if ($secs < 3600) {
            return max(1, (int) round($secs / 60)).' min';
        }

        return number_format($secs / 3600, $secs < 36000 ? 1 : 0, ',', '.').' h';
    }

    /** Active users (any device seen) in the last N days. */
    private static function activeUsers(int $days): int
    {
        return (int) DB::table('tv_devices')->whereNull('revoked_at')
            ->where('last_seen_at', '>=', now()->subDays($days))->distinct()->count('user_id');
    }

    public static function overview(): array
    {
        $now = now();
        $subs = DB::table('subscriptions')->where('billable_type', 'user')
            ->whereIn('status', ['active', 'trialing'])
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now));

        $byVendor = (clone $subs)->selectRaw('vendor_slug, count(*) c')->groupBy('vendor_slug')->pluck('c', 'vendor_slug');
        $plans = DB::table('plans')->get(['id', 'monthly_price', 'yearly_price'])->keyBy('id');
        $mrr = 0.0;
        foreach ((clone $subs)->where('vendor_slug', 'stripe')->get(['plan_id', 'cycle']) as $s) {
            $p = $plans[$s->plan_id] ?? null;
            if ($p) {
                $mrr += in_array($s->cycle, ['yearly', 'year', 'annual'], true) ? $p->yearly_price / 12 : $p->monthly_price;
            }
        }

        $devices7 = DB::table('tv_devices')->whereNull('revoked_at')->where('last_seen_at', '>=', $now->copy()->subDays(7))
            ->selectRaw('platform, count(*) c')->groupBy('platform')->pluck('c', 'platform');

        $newUsers30 = DB::table('users')->where('created_at', '>=', $now->copy()->subDays(30))->pluck('id');
        $activated30 = $newUsers30->isEmpty() ? 0 : DB::table('tv_devices')->whereIn('user_id', $newUsers30)->distinct()->count('user_id');

        // Country of each user = the device seen most recently (only devices that reported one).
        $latest = DB::table('tv_devices as d')
            ->whereNotNull('d.country')
            ->whereRaw('d.id = (select d2.id from tv_devices d2 where d2.user_id = d.user_id and d2.country is not null order by d2.last_seen_at desc, d2.id desc limit 1)')
            ->get(['d.user_id', 'd.country', 'd.last_seen_at']);
        $countries = [];
        foreach ($latest as $row) {
            $c = $row->country;
            $countries[$c] ??= ['code' => $c, 'name' => self::countryName($c), 'users' => 0, 'active7' => 0];
            $countries[$c]['users']++;
            if ($row->last_seen_at && $row->last_seen_at >= $now->copy()->subDays(7)->toDateTimeString()) {
                $countries[$c]['active7']++;
            }
        }
        usort($countries, fn ($a, $b) => [$b['active7'], $b['users']] <=> [$a['active7'], $a['users']]);

        // Accounts pushing devices out often, or used from several countries: probably shared.
        $shared = DB::table('tv_devices')
            ->where(fn ($q) => $q->where('revoked_at', '>=', $now->copy()->subDays(30))
                ->orWhere('last_seen_at', '>=', $now->copy()->subDays(30)))
            ->selectRaw('user_id, sum(revoked_at >= ?) kicks, count(distinct country) countries, count(*) devices', [$now->copy()->subDays(30)])
            ->groupBy('user_id')
            ->havingRaw('kicks >= 3 or countries >= 2')
            ->orderByDesc('kicks')->limit(8)->get();
        $names = DB::table('users')->whereIn('id', $shared->pluck('user_id'))->get(['id', 'name', 'email'])->keyBy('id');
        foreach ($shared as $s) {
            $s->user = $names[$s->user_id] ?? null;
            $s->where = DB::table('tv_devices')->where('user_id', $s->user_id)->whereNotNull('country')
                ->distinct()->pluck('country')->map(fn ($c) => self::countryName($c))->implode(', ');
        }

        $top = DB::table('tv_plays')->where('day', '>=', $now->copy()->subDays(7)->toDateString())
            ->selectRaw('content_id, max(title) title, max(kind) kind, sum(seconds) secs, sum(plays) plays, count(distinct user_id) viewers')
            ->groupBy('content_id')->orderByDesc('viewers')->orderByDesc('secs')->limit(10)->get();

        return [
            'active' => ['d1' => self::activeUsers(1), 'd7' => self::activeUsers(7), 'd30' => self::activeUsers(30)],
            'devices7' => ['tv' => (int) ($devices7['tv'] ?? 0), 'movil' => (int) ($devices7['movil'] ?? 0)],
            'vendors' => [
                'stripe' => (int) ($byVendor['stripe'] ?? 0),
                'promo' => (int) ($byVendor['promo'] ?? 0),
                'manual' => (int) ($byVendor['manual'] ?? 0),
                'trial' => (int) ($byVendor['trial'] ?? 0),
            ],
            'mrr' => $mrr,
            'new30' => $newUsers30->count(),
            'activated30' => $activated30,
            'kicks7' => DB::table('tv_devices')->where('revoked_at', '>=', $now->copy()->subDays(7))->count(),
            'located' => DB::table('tv_devices')->whereNotNull('country')->count(),
            'countries' => array_slice($countries, 0, 12),
            'shared' => $shared,
            'top' => $top,
            'plays_since' => DB::table('tv_plays')->min('day'),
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
