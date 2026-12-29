<?php

namespace App\Services;

use Illuminate\Http\Client\Pool;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Podcast data for yammbo.tv: listings from the local music.yammbo.com bridge, adapted for the
 * apps (Spanish dates, covers that do not expire, short texts) and with every episode checked, so
 * that nothing that cannot be played is ever listed.
 */
class PodcastService
{
    public const HOME_KEY = 'tv_podcasts_home_v4';

    private const TABLE = 'podcast_videos';
    private const SHOW_KEY = 'tv_podcasts_show_v8_';
    private const EMPTY_KEY = 'tv_podcasts_empty_';
    private const SEEN_KEY = 'tv_podcasts_seen_';
    private const COOLDOWN_KEY = 'tv_podcasts_cooldown';
    private const PICTURES_KEY = 'tv_podcasts_pictures';

    /** A playable video is asked about again after this many days; a blocked one may come back sooner. */
    private const RECHECK_OK_DAYS = 30;
    private const RECHECK_BLOCKED_DAYS = 5;

    private const CONCURRENCY = 8;

    /** A show that stops answering keeps its place in the home this long. */
    private const KEEP_DAYS = 7;

    // ------------------------------------------------------------------ shows

    /**
     * Full show with its playable episodes, or false when it does not exist or has none.
     * null = the bridge did not answer. `pending` counts the episodes without a current verdict.
     */
    public function show(string $id, int $checkNow = 16): array|false|null
    {
        $hit = Cache::get(self::SHOW_KEY . $id);
        if ($hit !== null) {
            return $hit;
        }
        $show = $this->fetchShow($id, $status, 15);
        if (empty($show['episodes'])) {
            // the bridge also says 404 when YouTube fails: a show that worked days ago still exists
            if (($show === null && $status !== 404) || Cache::has(self::SEEN_KEY . $id)) {
                return null;
            }
            Cache::put(self::SHOW_KEY . $id, false, 900);
            return false;
        }
        // several visits to the same new show: one checks, the others answer with what is known
        if (Cache::add('tv_podcasts_checking_' . $id, 1, 45)) {
            $this->checkForVisit(array_slice(array_column($show['episodes'], 'id'), 0, $checkNow), $checkNow, 6);
        }
        return $this->store($show);
    }

    /** Checks what `show` left pending and stores the final list. Runs after the response. */
    public function finish(string $id, int $limit = 400): void
    {
        $show = Cache::get(self::SHOW_KEY . $id);
        // one at a time in the whole site: each one keeps a PHP process busy for half a minute
        if (! $show || empty($show['pending']) || ! Cache::add('tv_podcasts_finishing', 1, 120)) {
            return;
        }
        try {
            // nothing learnt: let the copy expire, storing it again would keep it for ever
            if ($this->checkForVisit(array_column($show['episodes'], 'id'), $limit)) {
                $this->store($show);
            }
        } finally {
            Cache::forget('tv_podcasts_finishing');
        }
    }

    /**
     * Visits may not make this server ask YouTube more than a few thousand times an hour.
     * Returns how many episodes got a verdict.
     */
    private function checkForVisit(array $ids, int $limit, int $timeout = 12): int
    {
        if (Cache::has(self::COOLDOWN_KEY)) {
            return 0;
        }
        $key = 'tv_podcasts_checks_' . now()->format('YmdH');
        Cache::add($key, 0, 3700);
        $done = $this->check($ids, max(0, min($limit, 3000 - (int) Cache::get($key, 0))), $timeout);
        if ($done['asked']) {
            Cache::increment($key, $done['asked']);
        }
        return $done['checked'];
    }

    /** Drops the episodes known to be blocked and caches the result. */
    private function store(array $show): array|false
    {
        $known = $this->verdicts(array_column($show['episodes'], 'id'));
        $show['episodes'] = array_values(array_filter($show['episodes'], fn ($e) => $known[$e['id']] ?? true));
        $show['pending'] = count($this->unchecked(array_column($show['episodes'], 'id')));
        $show['count'] = count($show['episodes']);
        if (! $show['episodes']) {
            Cache::put(self::EMPTY_KEY . $show['id'], 1, 86400);
            Cache::put(self::SHOW_KEY . $show['id'], false, 3600);
            return false;
        }
        Cache::put(self::SHOW_KEY . $show['id'], $show, 3600);
        Cache::put(self::SEEN_KEY . $show['id'], 1, self::KEEP_DAYS * 86400);
        return $show;
    }

    /** Listing as YouTube Music gives it, adapted; episodes that have not aired yet are left out. */
    private function fetchShow(string $id, ?int &$status = null, int $timeout = 25): ?array
    {
        // in Spanish: original titles (in English YouTube serves the channel's translations)
        $data = $this->bridge('show/' . $id, ['hl' => 'es'], $timeout, $status);
        if (empty($data['podcast'])) {
            return null;
        }
        $p = $data['podcast'];
        $episodes = [];
        foreach ($p['episodes'] ?? [] as $e) {
            $vid = (string) ($e['videoId'] ?? '');
            $date = (string) ($e['date'] ?? '');
            if (! preg_match('/^[A-Za-z0-9_-]{11}$/', $vid) || isset($episodes[$vid]) || $this->isScheduled($date)) {
                continue;
            }
            $episodes[$vid] = [
                'id'          => $vid,
                'title'       => $this->plain((string) ($e['title'] ?? '')),
                'date'        => $this->ago($date),
                'duration'    => $this->duration((string) ($e['duration'] ?? '')),
                'description' => $this->shortText((string) ($e['description'] ?? ''), 360),
                'thumb'       => "https://i.ytimg.com/vi/{$vid}/hqdefault.jpg",
                'published'   => $this->published($date),
                'views'       => $this->views($date),
            ];
        }
        $episodes = array_values($episodes);
        $curated = $this->curated()[$id] ?? null;
        $title = $curated['title'] ?? $this->plain((string) ($p['title'] ?? ''));
        $channel = $this->plain((string) preg_replace('/^p[oó]dcast\s*[•·]\s*/iu', '', (string) ($p['author'] ?? '')));

        return [
            'id'          => $id,
            'title'       => $title,
            'author'      => $this->author($title, $curated['author'] ?? '', $channel),
            // YouTube fills an empty description with "Pódcast • channel"
            'description' => $this->shortText(preg_replace('/^p[oó]dcast\s*[•·][^.]{0,80}$/iu', '', (string) ($p['description'] ?? '')), 600),
            'cover'       => $this->cover($id, $p['thumbnail'] ?? null, $episodes),
            'thumbnail'   => (string) ($p['thumbnail'] ?? ''),
            'episodes'    => $episodes,
        ];
    }

    /** @return array<string, array{title:string,author:string,category:string}> by full id */
    public function curated(): array
    {
        static $out = null;
        if ($out === null) {
            $out = [];
            foreach (config('podcasts.categories', []) as $c) {
                foreach ($c['shows'] as [$id, $title, $author]) {
                    $out['MPSP' . $id] ??= ['title' => $title, 'author' => $author, 'category' => $c['key']];
                }
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ search

    /** null = the bridge did not answer. */
    public function search(string $q): ?array
    {
        $key = 'tv_podcasts_search_v4_' . md5(mb_strtolower($q));
        if (($hit = Cache::get($key)) !== null) {
            // some may have turned out to be empty since they were stored
            return array_values(array_filter($hit, fn ($it) => ! Cache::has(self::EMPTY_KEY . $it['id'])));
        }
        $data = $this->bridge('search', ['q' => $q, 'fast' => 1], 25);
        if ($data === null) {
            return null;
        }
        $items = [];
        foreach ($data['items'] ?? [] as $it) {
            $id = (string) ($it['browseId'] ?? '');
            if (! preg_match('/^MPSP[\w\-]{8,80}$/', $id) || Cache::has(self::EMPTY_KEY . $id)) {
                continue;
            }
            $curated = $this->curated()[$id] ?? null;
            $title = $curated['title'] ?? $this->plain((string) ($it['title'] ?? ''));
            $items[] = [
                'id'     => $id,
                'title'  => $title,
                'author' => $this->author($title, $curated['author'] ?? '', $this->plain((string) ($it['author'] ?? ''))),
                'cover'  => $this->localCover($id) ?? (string) ($it['thumbnail'] ?? ''),
            ];
        }
        // signed covers expire within hours: kept short so that they never do so in cache
        Cache::put($key, $items, ! $items ? 1800 : (! empty($data['expiring']) ? 2700 : 21600));
        return $items;
    }

    // ------------------------------------------------------------------ home

    /**
     * Builds the home from the curated list: checks new episodes (at most $limit), stores the
     * covers and leaves out any show without enough playable episodes. A show that does not
     * answer keeps the card it had: a bad moment of YouTube must not shrink the home.
     */
    public function buildHome(int $limit, ?callable $log = null): ?array
    {
        $log ??= fn (string $s) => null;
        $before = Cache::get(self::HOME_KEY)['cards'] ?? [];
        $shows = $cards = [];
        foreach (array_keys($this->curated()) as $id) {
            $show = $this->fetchShow($id);
            if (empty($show['episodes'])) {
                $kept = ($before[$id]['seen'] ?? 0) > time() - self::KEEP_DAYS * 86400;
                if ($kept) {
                    $cards[$id] = $before[$id];
                }
                $log(($kept ? 'se conserva ' : 'sin datos  ') . "{$id} " . $this->curated()[$id]['title']);
                continue;
            }
            $this->saveCover($id, $show['thumbnail'], $show['episodes'][0]['id'] ?? null);
            $show['cover'] = $this->localCover($id) ?? $show['cover'];
            $shows[$id] = $show;
        }

        // Newest episodes of every show first: they are the ones people open.
        $queue = [];
        foreach ($shows as $show) {
            foreach ($show['episodes'] as $n => $e) {
                $queue[$n][] = $e['id'];
            }
        }
        ksort($queue);
        $done = $this->check(array_merge([], ...$queue), $limit);
        $log("comprobados {$done['checked']} · no se reproducen {$done['blocked']} · sin respuesta {$done['unknown']}");

        $min = (int) config('podcasts.min_episodes', 4);
        foreach ($shows as $id => $show) {
            $stored = $this->store($show);
            if (! $stored || $stored['count'] < $min) {
                $log('fuera      ' . ($stored['count'] ?? 0) . " episodios  {$show['title']}");
                continue;
            }
            $cards[$id] = $this->card($stored) + ['seen' => time()];
        }
        if (count($cards) < 20) {
            return null;   // the bridge is failing: the previous home is better than a broken one
        }

        $home = $this->layout($cards);
        Cache::forever(self::HOME_KEY, $home + ['at' => time(), 'cards' => $cards]);
        return $home;
    }

    private function card(array $show): array
    {
        $last = $show['episodes'][0];
        foreach ($show['episodes'] as $e) {
            if (($e['published'] ?? 0) > ($last['published'] ?? 0)) {
                $last = $e;   // some playlists go from oldest to newest
            }
        }
        $views = array_slice(array_filter(array_column($show['episodes'], 'views')), 0, 12);
        sort($views);
        $age = $last['published'] ? max(0, (time() - $last['published']) / 86400) : 3650;

        return [
            'id'          => $show['id'],
            'title'       => $show['title'],
            'author'      => $show['author'],
            'cover'       => $show['cover'],
            'description' => $this->shortText($show['description'], 220),
            'count'       => $show['count'],
            'updated'     => $last['date'],
            'latest'      => array_diff_key($last, ['views' => 1, 'description' => 1]),
            // audience, halved for each half year without new episodes
            'score'       => ($views ? $views[intdiv(count($views), 2)] : 0) * 0.5 ** ($age / 180),
        ];
    }

    private function layout(array $cards): array
    {
        $byScore = fn ($a, $b) => $b['score'] <=> $a['score'];
        $public = fn (array $c) => array_diff_key($c, ['score' => 1, 'latest' => 1, 'seen' => 1]);
        $categories = $this->curated();

        $all = $cards;
        uasort($all, $byScore);
        $popular = $perCategory = [];
        foreach ($all as $id => $c) {
            $k = $categories[$id]['category'];
            if (count($popular) < 20 && ($perCategory[$k] = ($perCategory[$k] ?? 0) + 1) <= 3) {
                $popular[] = $c;
            }
        }

        $rows = [['key' => 'popular', 'title' => 'Populares', 'items' => array_map($public, $popular)]];
        foreach (config('podcasts.categories', []) as $cat) {
            $items = array_filter($all, fn ($c) => $categories[$c['id']]['category'] === $cat['key']);
            if (count($items) >= 3) {
                $rows[] = ['key' => $cat['key'], 'title' => $cat['title'], 'items' => array_values(array_map($public, $items))];
            }
        }

        // Newest episodes, one per show.
        $recent = [];
        foreach ($all as $c) {
            if (($c['latest']['published'] ?? 0) > time() - 8 * 86400 && count($recent) < 24) {
                $recent[$c['latest']['id']] ??= $c;   // the same video may be in two shows
            }
        }
        usort($recent, fn ($a, $b) => $b['latest']['published'] <=> $a['latest']['published']);

        // Featured: six of the popular ones, a different set each day.
        $featured = array_values(array_filter($popular, fn ($c) => mb_strlen($c['description']) > 40));
        $start = $featured ? (int) now()->format('z') * 6 % count($featured) : 0;
        $featured = array_slice(array_merge(array_slice($featured, $start), array_slice($featured, 0, $start)), 0, 6);

        return [
            'rows'     => $rows,
            'featured' => array_map(fn ($c) => $public($c) + ['latest' => $c['latest']], $featured),
            'episodes' => array_map(fn ($c) => $c['latest'] + [
                'show' => ['id' => $c['id'], 'title' => $c['title'], 'cover' => $c['cover']],
            ], $recent),
        ];
    }

    // ------------------------------------------------------------------ playable or not

    /** @return array<string,bool> verdicts we have for these videos */
    private function verdicts(array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_unique($ids), 500) as $part) {
            foreach (DB::table(self::TABLE)->whereIn('video_id', $part)->pluck('playable', 'video_id') as $id => $ok) {
                $out[$id] = (bool) $ok;
            }
        }
        return $out;
    }

    /** Videos without a current verdict, in the given order. */
    private function unchecked(array $ids): array
    {
        $fresh = [];
        foreach (array_chunk(array_unique($ids), 500) as $part) {
            $fresh += DB::table(self::TABLE)->whereIn('video_id', $part)
                ->where(fn ($q) => $q
                    ->where(fn ($w) => $w->where('playable', true)->where('checked_at', '>', now()->subDays(self::RECHECK_OK_DAYS)))
                    ->orWhere(fn ($w) => $w->where('playable', false)->where('checked_at', '>', now()->subDays(self::RECHECK_BLOCKED_DAYS))))
                ->pluck('video_id', 'video_id')->all();
        }
        return array_values(array_filter(array_unique($ids), fn ($id) => ! isset($fresh[$id])));
    }

    /** Asks YouTube about the videos without a current verdict, in the given order. */
    private function check(array $ids, int $limit = 1000, int $timeout = 12): array
    {
        $todo = array_slice($this->unchecked($ids), 0, $limit);

        $stats = ['checked' => 0, 'blocked' => 0, 'unknown' => 0, 'asked' => 0];
        foreach (array_chunk($todo, self::CONCURRENCY * 5) as $batch) {
            $got = array_filter($this->probe($batch, $timeout), fn ($v) => $v !== null);
            $stats['asked'] += count($batch);
            $stats['unknown'] += count($batch) - count($got);
            $blocked = count(array_filter($got, fn ($v) => $v !== ''));
            // Mostly failures: before hiding anything, make sure it is not us who are being refused.
            if ($blocked * 2 > count($got) && $blocked > 3 && ! $this->controlPlays()) {
                Log::warning('Podcast check: YouTube refuses videos known to play, nothing recorded');
                Cache::put(self::COOLDOWN_KEY, 1, 1800);
                break;
            }
            if (! $got) {
                if (count($batch) >= self::CONCURRENCY) {
                    Cache::put(self::COOLDOWN_KEY, 1, 600);   // YouTube is not answering
                }
                break;
            }
            $rows = [];
            foreach ($got as $id => $reason) {
                $rows[] = ['video_id' => $id, 'playable' => $reason === '', 'reason' => $reason ?: null, 'checked_at' => now()];
            }
            DB::table(self::TABLE)->upsert($rows, ['video_id'], ['playable', 'reason', 'checked_at']);
            $stats['checked'] += count($rows);
            $stats['blocked'] += $blocked;
        }
        return $stats;
    }

    private function controlPlays(): bool
    {
        $known = DB::table(self::TABLE)->where('playable', true)->orderByDesc('checked_at')->limit(5)->pluck('video_id')->all();
        return in_array('', $this->probe($known ?: ['dQw4w9WgXcQ']), true);
    }

    /**
     * Reads the embed page as the player on yammbo.tv would get it.
     *
     * @return array<string,?string> '' = plays, text = why it does not, null = no clear answer
     */
    private function probe(array $ids, int $timeout = 12): array
    {
        $out = [];
        foreach (array_chunk($ids, self::CONCURRENCY) as $part) {
            $res = Http::pool(fn (Pool $pool) => array_map(fn ($id) => $pool->as($id)
                ->timeout($timeout)
                ->withHeaders($this->embedHeaders())
                ->get("https://www.youtube.com/embed/{$id}?hl=es"), $part));
            foreach ($part as $id) {
                $r = $res[$id] ?? null;
                $out[$id] = $r instanceof \Illuminate\Http\Client\Response && $r->ok() ? $this->verdict($r->body()) : null;
            }
            if (! array_filter(array_intersect_key($out, array_flip($part)), fn ($v) => $v !== null)) {
                break;   // nobody answered: the rest would only make the visitor wait
            }
        }
        return $out;
    }

    private function embedHeaders(): array
    {
        return [
            'Referer'         => config('app.url') . '/',
            'User-Agent'      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
            'Accept-Language' => 'es-ES,es;q=0.9',
            'Cookie'          => 'SOCS=CAI',
        ];
    }

    private function verdict(string $html): ?string
    {
        if (! preg_match('/\\\\?"previewPlayabilityStatus\\\\?":\{\\\\?"status\\\\?":\\\\?"([A-Z_]+)/', $html, $m)) {
            return null;
        }
        if ($m[1] === 'OK') {
            return '';
        }
        preg_match('/previewPlayabilityStatus.{0,60}?\\\\?"reason\\\\?":\\\\?"([^"\\\\]+)/', $html, $r);
        $reason = $r[1] ?? '';
        if ($m[1] === 'LOGIN_REQUIRED' && ! preg_match('/edad|age/iu', $reason)) {
            return null;   // YouTube doubts this server, which says nothing about the video
        }
        return mb_substr(trim($m[1] . ' ' . $reason), 0, 120);
    }

    // ------------------------------------------------------------------ covers

    private function coverPath(string $id): string
    {
        return storage_path('app/public/podcasts/' . $id . '.webp');
    }

    private function localCover(string $id): ?string
    {
        $f = $this->coverPath($id);
        return is_file($f) ? config('app.url') . '/storage/podcasts/' . $id . '.webp?v=' . filemtime($f) : null;
    }

    /**
     * Keeps our own square cover (YouTube's links may come with a signature that expires): the
     * podcast's artwork; when it only has a frame of a video, the channel's picture; and when
     * another show of the same channel already uses it, the whole frame over a blurred copy.
     */
    private function saveCover(string $id, string $url, ?string $video): void
    {
        $file = $this->coverPath($id);
        if (is_file($file) && filemtime($file) > time() - 30 * 86400) {
            return;
        }
        $sources = [$url];
        if (preg_match('#/vi/([\w-]{11})/#', $url, $m)) {
            $sources = [$this->channelPicture($id, $video ?? $m[1]), "https://i.ytimg.com/vi/{$m[1]}/maxresdefault.jpg", $url];
        }
        if ($video) {
            $sources[] = "https://i.ytimg.com/vi/{$video}/hqdefault.jpg";
        }
        foreach (array_filter($sources) as $src) {
            try {
                $r = Http::timeout(15)->get($src);
                $img = $r->ok() ? @imagecreatefromstring($r->body()) : false;
            } catch (\Throwable) {
                $img = false;
            }
            if (! $img || imagesx($img) < 200) {
                continue;
            }
            File::ensureDirectoryExists(dirname($file));
            $tmp = $file . '.tmp';
            if (imagewebp($this->square($img), $tmp, 84)) {
                rename($tmp, $file);
                return;
            }
        }
    }

    /** The channel's picture, for the first show of each channel that asks for it. */
    private function channelPicture(string $id, string $video): ?string
    {
        try {
            $html = Http::timeout(12)->withHeaders($this->embedHeaders())->get("https://www.youtube.com/embed/{$video}?hl=es")->body();
        } catch (\Throwable) {
            return null;
        }
        if (! preg_match('#channelThumbnail.{0,40}?thumbnails.{0,20}?url\\\\*":\\\\*"(https://yt3\.[^"\\\\=]+)#', $html, $m)) {
            return null;
        }
        $owners = Cache::get(self::PICTURES_KEY, []);
        $owner = $owners[$m[1]] ??= $id;
        Cache::forever(self::PICTURES_KEY, $owners);
        return $owner === $id ? $m[1] . '=s480-c-k-c0x00ffffff-no-rj' : null;
    }

    private function square(\GdImage $img): \GdImage
    {
        [$w, $h] = [imagesx($img), imagesy($img)];
        $y = 0;
        if (abs($w / $h - 4 / 3) < 0.02) {   // 16:9 frame between black bars
            $y = intdiv($h - intdiv($w * 9, 16), 2);
            $h -= 2 * $y;
        }
        $size = 480;
        $out = imagecreatetruecolor($size, $size);
        $side = min($w, $h);
        $crop = [intdiv($w - $side, 2), $y + intdiv($h - $side, 2)];
        if ($w / $h < 1.2) {
            imagecopyresampled($out, $img, 0, 0, ...[...$crop, $size, $size, $side, $side]);
            return $out;
        }
        $tiny = imagecreatetruecolor(24, 24);
        imagecopyresampled($tiny, $img, 0, 0, ...[...$crop, 24, 24, $side, $side]);
        imagefilter($tiny, IMG_FILTER_GAUSSIAN_BLUR);
        imagefilter($tiny, IMG_FILTER_BRIGHTNESS, -45);
        foreach ([48, 96, 192, $size] as $step) {   // growing little by little hides the pixels
            $next = $step === $size ? $out : imagecreatetruecolor($step, $step);
            imagecopyresampled($next, $tiny, 0, 0, 0, 0, $step, $step, imagesx($tiny), imagesy($tiny));
            for ($i = 0; $i < 6; $i++) {
                imagefilter($next, IMG_FILTER_GAUSSIAN_BLUR);
            }
            $tiny = $next;
        }
        $height = (int) round($size * $h / $w);
        imagecopyresampled($out, $img, 0, intdiv($size - $height, 2), 0, $y, $size, $height, $w, $h);
        return $out;
    }

    /** Fixed cover: ours, the podcast's own unless its signature expires, or its first episode's. */
    private function cover(string $id, ?string $thumb, array $episodes): string
    {
        if ($local = $this->localCover($id)) {
            return $local;
        }
        $signed = $thumb && (str_contains($thumb, '/pl_c/') || str_contains($thumb, 'sqp='));
        return $thumb && ! $signed ? $thumb : ($episodes[0]['thumb'] ?? (string) $thumb);
    }

    // ------------------------------------------------------------------ texts

    private function author(string $title, string $given, string $channel): string
    {
        $name = $given !== '' ? $given : $channel;
        $flat = fn (string $s) => preg_replace('/[^a-z0-9]|podcast|oficial/', '', mb_strtolower(\Illuminate\Support\Str::ascii($s)));
        return $flat($name) === $flat($title) ? '' : $name;
    }

    /** "Programado para el 29 dic, 6:00": announced, nothing to play yet. */
    private function isScheduled(string $date): bool
    {
        return (bool) preg_match('/programad|se estrena|estreno|scheduled|premieres/iu', $date);
    }

    /** "1,2 M de visualizaciones • hace 5 d" -> 1200000. */
    private function views(string $s): int
    {
        if (! preg_match('/([\d.,]+)\s*(K|M|mil|MM)?\s*(?:de\s+)?visualizaci/iu', str_replace("\u{a0}", ' ', $s), $m)) {
            return 0;
        }
        $unit = mb_strtolower($m[2] ?? '');
        $n = $unit === '' ? (float) preg_replace('/\D/', '', $m[1]) : (float) str_replace(',', '.', str_replace('.', '', $m[1]));
        return (int) round($n * match ($unit) { 'k', 'mil' => 1e3, 'm', 'mm' => 1e6, default => 1 });
    }

    /** Publication time as a timestamp ("hace 5 d", "19 oct", "21 nov 2024"), or null. */
    private function published(string $s): ?int
    {
        $parts = preg_split('/\s*[•·]\s*/u', str_replace("\u{a0}", ' ', $s));
        $last = trim((string) end($parts));
        if (preg_match('/^hace\s+(\d+)\s*(\pL+)/iu', $last, $m)) {
            $u = mb_strtolower($m[2]);
            $secs = match (true) {
                str_starts_with($u, 'sem') => 604800,
                str_starts_with($u, 'mes') => 2592000,
                str_starts_with($u, 'mi')  => 60,
                str_starts_with($u, 'h')   => 3600,
                str_starts_with($u, 'd')   => 86400,
                str_starts_with($u, 'a')   => 31536000,
                default                    => 1,
            };
            return time() - (int) $m[1] * $secs;
        }
        $months = ['ene' => 1, 'feb' => 2, 'mar' => 3, 'abr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'ago' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dic' => 12];
        if (preg_match('/^(\d{1,2})\s+(?:de\s+)?(\pL{3})\pL*\.?(?:\s+(?:de\s+)?(\d{4}))?$/u', $last, $m) && isset($months[mb_strtolower($m[2])])) {
            $d = Carbon::create((int) ($m[3] ?? now()->year), $months[mb_strtolower($m[2])], (int) $m[1], 12);
            return (! isset($m[3]) && $d->isAfter(now()->addDay()) ? $d->subYear() : $d)->timestamp;
        }
        return null;
    }

    /** Without emojis or decorative symbols (the app does not show them). */
    private function plain(string $s): string
    {
        $s = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{3010}\x{3011}\x{FE0F}\x{200D}]/u', '', $s);
        return trim(preg_replace('/\s+/u', ' ', $s));
    }

    /** Calls the local music.yammbo.com bridge (without leaving the server or going through Cloudflare). */
    private function bridge(string $path, array $query, int $timeout, ?int &$status = null): ?array
    {
        try {
            $res = Http::timeout($timeout)
                ->withoutVerifying()
                ->withOptions(['curl' => [CURLOPT_RESOLVE => ['music.yammbo.com:443:127.0.0.1']]])
                ->acceptJson()
                ->get('https://music.yammbo.com/internal/tv/podcasts/' . $path, $query);
            $status = $res->status();
            return $res->successful() ? $res->json() : null;
        } catch (\Throwable $e) {
            $status = 0;
            return null;
        }
    }

    /** "5.6K views • 1d ago" / "1 M de visualizaciones • hace 5 d" -> "Hace 1 día". */
    private function ago(string $s): string
    {
        $parts = preg_split('/\s*[•·]\s*/u', $s);
        $last = trim((string) end($parts));
        if (preg_match('/^hace\s+(\d+)\s*(s|seg|segundos?|min|minutos?|h|horas?|d|días?|sem|semanas?|mes|meses|a|años?)\.?$/iu', $last, $m)) {
            $n = (int) $m[1];
            $u = mb_strtolower($m[2]);
            [$one, $many] = match (true) {
                str_starts_with($u, 'sem') => ['semana', 'semanas'],
                str_starts_with($u, 's')   => ['segundo', 'segundos'],
                str_starts_with($u, 'min') => ['minuto', 'minutos'],
                str_starts_with($u, 'h')   => ['hora', 'horas'],
                str_starts_with($u, 'd')   => ['día', 'días'],
                str_starts_with($u, 'mes') => ['mes', 'meses'],
                default                    => ['año', 'años'],
            };
            return 'Hace ' . $n . ' ' . ($n === 1 ? $one : $many);
        }
        if (! preg_match('/(\d+)\s*(s|sec|second|m|min|minute|h|hr|hour|d|day|w|wk|week|mo|month|y|yr|year)s?\s+ago/i', $last, $m)) {
            if (preg_match('/views?|visualizaci/iu', $last)) {
                return '';
            }
            return $this->date($last);
        }
        $n = (int) $m[1];
        $u = strtolower($m[2]);
        [$one, $many] = match (true) {
            in_array($u, ['s', 'sec', 'second'])  => ['segundo', 'segundos'],
            in_array($u, ['m', 'min', 'minute'])  => ['minuto', 'minutos'],
            in_array($u, ['h', 'hr', 'hour'])     => ['hora', 'horas'],
            in_array($u, ['d', 'day'])            => ['día', 'días'],
            in_array($u, ['w', 'wk', 'week'])     => ['semana', 'semanas'],
            in_array($u, ['mo', 'month'])         => ['mes', 'meses'],
            default                               => ['año', 'años'],
        };
        return 'Hace ' . $n . ' ' . ($n === 1 ? $one : $many);
    }

    /** "Sep 18" -> "18 sep."; "Sep 18, 2024" -> "18 sep. 2024". Anything else is left as is. */
    private function date(string $s): string
    {
        $months = ['jan' => 'ene.', 'feb' => 'feb.', 'mar' => 'mar.', 'apr' => 'abr.', 'may' => 'may.', 'jun' => 'jun.',
            'jul' => 'jul.', 'aug' => 'ago.', 'sep' => 'sep.', 'oct' => 'oct.', 'nov' => 'nov.', 'dec' => 'dic.'];
        // Spanish already comes as "14 sept" or "1 jul 2024": only the abbreviation is unified
        if (preg_match('/^(\d{1,2})\s+(?:de\s+)?(\pL{3})\pL*\.?(?:\s+(?:de\s+)?(\d{4}))?$/u', trim($s), $m)) {
            $es = ['ene' => 'ene.', 'feb' => 'feb.', 'mar' => 'mar.', 'abr' => 'abr.', 'may' => 'may.', 'jun' => 'jun.',
                'jul' => 'jul.', 'ago' => 'ago.', 'sep' => 'sep.', 'oct' => 'oct.', 'nov' => 'nov.', 'dic' => 'dic.'];
            $mon = $es[mb_strtolower($m[2])] ?? null;
            if ($mon !== null) {
                return trim((int) $m[1] . ' ' . $mon . ' ' . ($m[3] ?? ''));
            }
        }
        if (preg_match('/^([A-Za-z]{3})[a-z]*\.?\s+(\d{1,2})(?:,\s*(\d{4}))?$/', trim($s), $m)) {
            $mon = $months[strtolower($m[1])] ?? null;
            if ($mon !== null) {
                return trim((int) $m[2] . ' ' . $mon . ' ' . ($m[3] ?? ''));
            }
        }
        return $s;
    }

    /** "1 hr 9 min" -> "1 h 9 min"; "45 min" as is; "1:02:03" -> "1 h 2 min". */
    private function duration(string $s): string
    {
        $s = trim(preg_replace('/^[\s•·]+|[\s•·]+$/u', '', $s));
        if (preg_match('/^(?:(\d+):)?(\d{1,2}):(\d{2})$/', $s, $m)) {
            $h = (int) $m[1];
            $min = (int) $m[2];
            return $h ? "{$h} h {$min} min" : "{$min} min";
        }
        $s = preg_replace(['/\bhrs?\b/i', '/\bhours?\b/i', '/\bmins?\b/i', '/\bminutes?\b/i', '/\bsecs?\b/i', '/\bseconds?\b/i', '/\bleft\b/i'],
            ['h', 'h', 'min', 'min', 's', 's', ''], $s);
        return trim($s);
    }

    /** Description without links, mentions or hashtags, cut at a sentence. */
    private function shortText(string $s, int $max): string
    {
        $s = preg_replace('~https?://\S+~u', '', $s);
        // lists of hashtags go; one inside a sentence stays as a word
        $s = preg_replace('/(?:(?:^|\s)[@#][\w\-]+){2,}|(?:^|\s)[@#][\w\-]+\s*$/u', ' ', $s);
        $s = preg_replace('/(^|[\s(])[@#](?=\w)/u', '$1', $s);
        $s = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE0F}\x{200D}]/u', '', $s);
        $s = trim(preg_replace('/\s+/u', ' ', $s));
        if (mb_strlen($s) <= $max) {
            return $s;
        }
        $cut = mb_substr($s, 0, $max);
        $dot = max(mb_strrpos($cut, '. ') ?: 0, mb_strrpos($cut, '! ') ?: 0, mb_strrpos($cut, '? ') ?: 0);
        return $dot > $max * 0.5 ? mb_substr($cut, 0, $dot + 1) : rtrim($cut) . '…';
    }
}
