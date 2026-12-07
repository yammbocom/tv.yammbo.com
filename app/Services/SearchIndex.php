<?php

namespace App\Services;

use PDO;

/**
 * Índice de búsqueda propio del addon CO-MX (SQLite + FTS5).
 *
 * Los .db del repo solo guardan un título por película/serie, así que "the
 * godfather", "harry poter" o "tom cruise" no encontraban nada. Aquí se indexan
 * para cada id del repo todos los nombres que TMDB conoce (es-MX, original,
 * traducciones, alternativos) y su reparto principal, y se busca con tolerancia
 * a faltas. Cualquier resultado es un id del repo: el índice se construye solo
 * desde ellos (yambo:search-index), nunca con títulos ajenos.
 *
 * No usa facades: se puede construir a mano con un fichero temporal en los tests.
 */
class SearchIndex
{
    /** Palabras que no distinguen un título (ni en español ni en inglés). */
    private const STOPWORDS = ['el', 'la', 'los', 'las', 'lo', 'un', 'una', 'de', 'del', 'y', 'e', 'en', 'a', 'al', 'the', 'of', 'and', 'an', 'to'];

    private const ROMAN = [1 => 'i', 2 => 'ii', 3 => 'iii', 4 => 'iv', 5 => 'v', 6 => 'vi', 7 => 'vii', 8 => 'viii', 9 => 'ix', 10 => 'x'];

    /** Filas máximas que se leen de FTS por consulta (una palabra corta casa con medio catálogo). */
    private const MAX_ROWS = 3000;

    private ?PDO $pdo = null;

    private bool $schemaReady = false;

    /** @var array<string, \PDOStatement> */
    private array $statements = [];

    /** @var array<string, list<array{0:string,1:int}>> */
    private array $neighborCache = [];

    public function __construct(private ?string $path = null)
    {
        $this->path = $path ?? storage_path('app/search/index.sqlite');
    }

    /**
     * "Spider-Man: Lejos de Casa" → "spider man lejos de casa". Sin tildes
     * (NFKD + quitar marcas), en minúsculas y solo letras/dígitos de cualquier
     * alfabeto, para que el cirílico o el japonés también se puedan buscar.
     */
    public static function norm(string $s): string
    {
        if (class_exists(\Normalizer::class)) {
            $d = \Normalizer::normalize($s, \Normalizer::FORM_KD);
            if ($d !== false) {
                $s = $d;
            }
        }
        $s = preg_replace('/\p{Mn}+/u', '', $s) ?? $s;
        $s = mb_strtolower($s, 'UTF-8');
        $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? '';

        return trim($s);
    }

    /**
     * Lo que se indexa: el nombre normalizado y, si tiene varias palabras, también
     * pegado ("spiderman" casa con "Spider-Man").
     */
    private static function textFor(string $norm): string
    {
        $compact = str_replace(' ', '', $norm);
        if (str_contains($norm, ' ') && strlen($compact) <= 60) {
            return $norm . ' ' . $compact;
        }

        return $norm;
    }

    /** Hay índice y el último build terminó (si no, la búsqueda usa el método viejo). */
    public function isReady(): bool
    {
        if ($this->pdo === null && ! is_file((string) $this->path)) {
            return false;
        }
        try {
            $v = $this->pdo()->query("SELECT v FROM meta WHERE k = 'ready'")->fetchColumn();

            return $v === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    // --- escritura (la usa yambo:search-index) --------------------------

    /**
     * Sustituye todo lo que el índice sabe de un título.
     *
     * @param  list<array{0:string,1:float}>  $names  [nombre, peso]
     * @param  list<array{0:int,1:string,2:float,3:int}>  $cast  [personId, nombre, popularidad, orden]
     */
    public function upsertItem(string $kind, int $tmdbId, array $names, array $cast, int $votes, float $popularity, ?int $year, ?int $fetchedAt = null): void
    {
        $pdo = $this->writer();

        // Un nombre por forma normalizada, con el mayor peso (el de la fuente más fiable).
        $unique = [];
        foreach ($names as [$name, $weight]) {
            $norm = self::norm((string) $name);
            if ($norm === '') {
                continue;
            }
            if (! isset($unique[$norm]) || $unique[$norm][1] < $weight) {
                $unique[$norm] = [trim((string) $name), (float) $weight];
            }
        }

        $pdo->beginTransaction();
        try {
            $this->stmt('delNames', 'DELETE FROM names WHERE kind = ? AND tmdb_id = ?')->execute([$kind, $tmdbId]);
            $this->stmt('delCredits', 'DELETE FROM credits WHERE kind = ? AND tmdb_id = ?')->execute([$kind, $tmdbId]);

            $insName = $this->stmt('insName', 'INSERT INTO names(kind, tmdb_id, name, norm, text, weight) VALUES(?, ?, ?, ?, ?, ?)');
            foreach ($unique as $norm => [$name, $weight]) {
                $insName->execute([$kind, $tmdbId, $name, (string) $norm, self::textFor((string) $norm), $weight]);
            }

            // La popularidad de la persona solo sube: cada título trae la suya.
            $insPerson = $this->stmt('insPerson', 'INSERT INTO people(id, name, norm, text, popularity) VALUES(?, ?, ?, ?, ?)
                ON CONFLICT(id) DO UPDATE SET popularity = excluded.popularity WHERE excluded.popularity > people.popularity');
            $insCredit = $this->stmt('insCredit', 'INSERT INTO credits(person_id, kind, tmdb_id, ord) VALUES(?, ?, ?, ?)
                ON CONFLICT(person_id, kind, tmdb_id) DO UPDATE SET ord = MIN(credits.ord, excluded.ord)');
            foreach ($cast as [$personId, $name, $pop, $ord]) {
                $norm = self::norm((string) $name);
                if ($norm === '' || (int) $personId <= 0) {
                    continue;
                }
                $insPerson->execute([(int) $personId, trim((string) $name), $norm, self::textFor($norm), (float) $pop]);
                $insCredit->execute([(int) $personId, $kind, $tmdbId, (int) $ord]);
            }

            $this->stmt('upItem', 'INSERT INTO items(kind, tmdb_id, votes, popularity, year, fetched_at) VALUES(?, ?, ?, ?, ?, ?)
                ON CONFLICT(kind, tmdb_id) DO UPDATE SET votes = excluded.votes, popularity = excluded.popularity,
                    year = excluded.year, fetched_at = excluded.fetched_at')
                ->execute([$kind, $tmdbId, $votes, $popularity, $year, $fetchedAt ?? time()]);

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Quita del índice lo que ya no está en el repo (y las personas que se
     * quedan sin ningún título).
     *
     * @param  list<int|string>  $keepIds
     */
    public function removeMissing(string $kind, array $keepIds): int
    {
        $pdo = $this->writer();
        $keep = array_flip(array_map('intval', $keepIds));

        $stmt = $pdo->prepare('SELECT tmdb_id FROM items WHERE kind = ?');
        $stmt->execute([$kind]);
        $gone = array_values(array_filter(
            array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)),
            static fn (int $id): bool => ! isset($keep[$id])
        ));

        $pdo->beginTransaction();
        try {
            foreach ($gone as $id) {
                $this->stmt('rmItem', 'DELETE FROM items WHERE kind = ? AND tmdb_id = ?')->execute([$kind, $id]);
                $this->stmt('delNames', 'DELETE FROM names WHERE kind = ? AND tmdb_id = ?')->execute([$kind, $id]);
                $this->stmt('delCredits', 'DELETE FROM credits WHERE kind = ? AND tmdb_id = ?')->execute([$kind, $id]);
            }
            if ($gone !== []) {
                $pdo->exec('DELETE FROM people WHERE id NOT IN (SELECT DISTINCT person_id FROM credits)');
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        return count($gone);
    }

    /**
     * Vocabulario para corregir faltas: todas las palabras (de 3+ letras) de
     * nombres y personas con su frecuencia. Al terminar marca el índice como listo.
     */
    public function rebuildVocab(): void
    {
        $pdo = $this->writer();
        $pdo->beginTransaction();
        try {
            $pdo->exec('DELETE FROM vocab');
            $pdo->exec('INSERT INTO vocab(term, len, freq)
                SELECT term, length(term), SUM(doc) FROM (
                    SELECT term, doc FROM names_vocab UNION ALL SELECT term, doc FROM people_vocab
                ) WHERE length(term) >= 3 GROUP BY term');
            $pdo->exec("INSERT OR REPLACE INTO meta(k, v) VALUES('ready', '1')");
            $pdo->exec("INSERT OR REPLACE INTO meta(k, v) VALUES('built_at', '" . time() . "')");
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $this->neighborCache = [];
    }

    /** tmdb_id => fetched_at de lo ya indexado, para saber qué falta o caducó. @return array<int,int> */
    public function fetchedAt(string $kind): array
    {
        $stmt = $this->writer()->prepare('SELECT tmdb_id, fetched_at FROM items WHERE kind = ?');
        $stmt->execute([$kind]);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$id, $at]) {
            $out[(int) $id] = (int) $at;
        }

        return $out;
    }

    // --- lectura ---------------------------------------------------------

    /** Nombre principal de un título (el de mayor peso; a igualdad, el primero que se indexó). */
    public function displayName(string $kind, int $tmdbId): ?string
    {
        $stmt = $this->stmt('display', 'SELECT name FROM names WHERE kind = ? AND tmdb_id = ? ORDER BY weight DESC, id ASC LIMIT 1');
        $stmt->execute([$kind, $tmdbId]);
        $name = $stmt->fetchColumn();

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * Mejores ids del repo para la consulta.
     *
     * @return array<int, float> tmdbId => puntuación, de mayor a menor
     */
    public function search(string $kind, string $query, int $limit = 50): array
    {
        $q = self::limitQuery(self::norm($query));
        if (mb_strlen($q) < 2) {
            return [];
        }
        $tokens = array_values(array_unique(explode(' ', $q)));
        $found = [];
        $this->neighborCache = [];

        // 1) Pase estricto: todas las palabras (o sus formas) presentes.
        $this->merge($found, $this->strictPass($kind, $q, array_map(self::forms(...), $tokens), 1.0));

        // 2) Faltas: sustituir palabras por vecinas del vocabulario.
        if (count($found) < 8) {
            $this->fuzzyPass($kind, $tokens, $found, $found === []);
        }

        // 2b) Nombres de persona de oído ("tom cruz" → Tom Cruise): las vecinas
        // por distancia no llegan a "cruise" (hay "crum", "kruz"… más cerca), pero
        // el arranque de cada palabra sí, y entre las personas que casan manda la
        // más popular.
        if (count($found) < 8 && count($tokens) >= 2) {
            $this->merge($found, $this->peoplePrefixPass($kind, $tokens));
        }

        // 3) Relajado: sin stopwords y, como último recurso, cualquiera de las palabras.
        if (count($found) < 5) {
            $content = array_values(array_filter($tokens, static fn (string $t): bool => ! in_array($t, self::STOPWORDS, true)));
            if ($content !== [] && $content !== $tokens) {
                $this->merge($found, $this->strictPass($kind, implode(' ', $content), array_map(self::forms(...), $content), 0.8));
            }
        }
        if (count($found) < 5) {
            $this->merge($found, $this->anyWordPass($kind, $tokens));
        }

        arsort($found);

        return array_slice($found, 0, max(1, $limit), true);
    }

    /**
     * La consulta llega de una URL pública: cada palabra cuesta un recorrido del
     * vocabulario con levenshtein en PHP (300 palabras = 27 s). Un título o un
     * nombre caben de sobra en 8 palabras y 100 caracteres.
     */
    public static function limitQuery(string $norm): string
    {
        $words = array_slice(explode(' ', mb_substr($norm, 0, 100)), 0, 8);

        return trim(implode(' ', $words));
    }

    /**
     * Títulos de la persona cuyo nombre empieza por las 3 primeras letras de
     * cada palabra y, escrito entero, se parece a la consulta ("tom cruz" →
     * "tomcruise", 3 ediciones). Sin esa comprobación "el renacido" traía la
     * filmografía de "Renée Elise…": se ignoran stopwords y palabras de menos
     * de 3 letras, y la persona tiene que ser mínimamente conocida.
     *
     * @param  list<string>  $tokens
     * @return array<int,float>
     */
    private function peoplePrefixPass(string $kind, array $tokens): array
    {
        $content = array_values(array_filter(
            $tokens,
            static fn (string $t): bool => mb_strlen($t) >= 3 && ! in_array($t, self::STOPWORDS, true)
        ));
        if (count($content) < 2) {
            return [];
        }
        $groups = array_map(static fn (string $t): array => [mb_substr($t, 0, 3)], $content);
        $compactQ = implode('', $content);

        $people = $this->pdo()->prepare('SELECT p.id, p.norm FROM people_fts JOIN people p ON p.id = people_fts.rowid
            WHERE people_fts MATCH ? AND p.popularity > 1 ORDER BY p.popularity DESC LIMIT 5');
        $people->execute([self::matchExpr($groups)]);
        $personId = null;
        foreach ($people->fetchAll(PDO::FETCH_ASSOC) as $person) {
            $compact = str_replace(' ', '', (string) $person['norm']);
            if (levenshtein($compactQ, $compact) <= max(3, (int) floor(strlen($compactQ) * 0.35))) {
                $personId = (int) $person['id'];
                break;
            }
        }
        if ($personId === null) {
            return [];
        }

        $credits = $this->pdo()->prepare('SELECT c.tmdb_id, c.ord, i.votes FROM credits c
            LEFT JOIN items i ON i.kind = c.kind AND i.tmdb_id = c.tmdb_id
            WHERE c.person_id = ? AND c.kind = ?');
        $credits->execute([(int) $personId, $kind]);
        $out = [];
        foreach ($credits->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['tmdb_id']] = (1500 + self::popBonus($row['votes'] === null ? null : (int) $row['votes']) - min((int) $row['ord'], 30) * 10) * 0.75;
        }

        return $out;
    }

    /**
     * Formas con las que una palabra cuadra: ella, su singular (como
     * ComxService::tokenForms) y el número/romano equivalente ("2" ↔ "ii").
     *
     * @return list<string>
     */
    private static function forms(string $token): array
    {
        $forms = [$token];
        if (strlen($token) >= 4 && str_ends_with($token, 's')) {
            $forms[] = substr($token, 0, -1);
            if (strlen($token) >= 5 && str_ends_with($token, 'es')) {
                $forms[] = substr($token, 0, -2);
            }
        }
        if (ctype_digit($token) && isset(self::ROMAN[(int) $token]) && (string) (int) $token === $token) {
            $forms[] = self::ROMAN[(int) $token];
        } elseif (($n = array_search($token, self::ROMAN, true)) !== false) {
            $forms[] = (string) $n;
        }

        return $forms;
    }

    /** `("a"* OR "b"*) AND ("c"*)`: prefijo en cada forma, salvo las de un carácter. @param list<list<string>> $groups */
    private static function matchExpr(array $groups): string
    {
        return implode(' AND ', array_map(
            static fn (array $forms): string => '(' . implode(' OR ', array_map(
                static fn (string $f): string => '"' . str_replace('"', '""', $f) . '"' . (mb_strlen($f) > 1 ? '*' : ''),
                $forms
            )) . ')',
            $groups
        ));
    }

    private static function popBonus(?int $votes): float
    {
        return min(400.0, 80 * log10(1 + max(0, (int) $votes)));
    }

    /** @param array<int,float> $found @param array<int,float> $extra */
    private function merge(array &$found, array $extra): void
    {
        foreach ($extra as $id => $score) {
            if (! isset($found[$id]) || $found[$id] < $score) {
                $found[$id] = $score;
            }
        }
    }

    /**
     * Títulos que contienen todas las palabras y películas/series de las personas
     * cuyo nombre las contiene.
     *
     * @param  list<list<string>>  $groups
     * @return array<int,float>
     */
    private function strictPass(string $kind, string $q, array $groups, float $factor): array
    {
        $pdo = $this->pdo();
        $expr = self::matchExpr($groups);
        $compactQ = str_replace(' ', '', $q);
        $out = [];

        // `+n.kind` (y no `n.kind`): sin el `+` SQLite 3.37 recorre por el índice
        // names_item todas las filas del tipo y evalúa el MATCH una a una (1,2 s
        // por consulta con 33k nombres; 57 s una búsqueda entera). Con él filtra
        // primero por FTS y luego por tipo (16 ms).
        $stmt = $pdo->prepare('SELECT n.tmdb_id, n.norm, n.weight, i.votes
            FROM names_fts JOIN names n ON n.id = names_fts.rowid
            LEFT JOIN items i ON i.kind = n.kind AND i.tmdb_id = n.tmdb_id
            WHERE names_fts MATCH ? AND +n.kind = ? LIMIT ' . self::MAX_ROWS);
        $stmt->execute([$expr, $kind]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $norm = (string) $row['norm'];
            $compact = str_replace(' ', '', $norm);
            if ($norm === $q || $compact === $compactQ) {
                $rank = 4;
            } elseif (str_starts_with($norm, $q) || str_starts_with($compact, $compactQ)) {
                $rank = 3;
            } elseif (str_contains(' ' . $norm . ' ', ' ' . $q . ' ')) {
                $rank = 2;
            } else {
                $rank = 1;
            }
            $score = ($rank * 1000 * (float) $row['weight'] + self::popBonus($row['votes'] === null ? null : (int) $row['votes'])) * $factor;
            $id = (int) $row['tmdb_id'];
            if (! isset($out[$id]) || $out[$id] < $score) {
                $out[$id] = $score;
            }
        }

        // Personas: las 5 más populares que casan; sus títulos, por orden en el reparto.
        $people = $pdo->prepare('SELECT p.id, p.norm FROM people_fts JOIN people p ON p.id = people_fts.rowid
            WHERE people_fts MATCH ? ORDER BY p.popularity DESC LIMIT 5');
        $people->execute([$expr]);
        $credits = $pdo->prepare('SELECT c.tmdb_id, c.ord, i.votes FROM credits c
            LEFT JOIN items i ON i.kind = c.kind AND i.tmdb_id = c.tmdb_id
            WHERE c.person_id = ? AND c.kind = ?');
        foreach ($people->fetchAll(PDO::FETCH_ASSOC) as $person) {
            $base = (string) $person['norm'] === $q ? 3500 : 1500;
            $credits->execute([(int) $person['id'], $kind]);
            foreach ($credits->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $score = ($base + self::popBonus($row['votes'] === null ? null : (int) $row['votes']) - min((int) $row['ord'], 30) * 10) * $factor;
                $id = (int) $row['tmdb_id'];
                if (! isset($out[$id]) || $out[$id] < $score) {
                    $out[$id] = $score;
                }
            }
        }

        return $out;
    }

    /**
     * Prueba combinaciones de palabras corregidas ("harry poter" → "harry
     * potter") hasta juntar suficientes resultados.
     *
     * @param  list<string>  $tokens
     * @param  array<int,float>  $found
     */
    private function fuzzyPass(string $kind, array $tokens, array &$found, bool $correctKnown): void
    {
        $options = [];
        foreach ($tokens as $token) {
            $near = mb_strlen($token) >= 3 ? $this->neighbors($token) : [];
            // Si el pase estricto ya encontró algo, una palabra que existe se deja
            // tal cual: "el padrino" no debe traer "El Marine" por encima de
            // "El Padrino II".
            if (! $correctKnown && $near !== [] && $near[0][1] === 0) {
                $near = [[$token, 0]];
            }
            $options[] = $near !== [] ? $near : [[$token, 0]];
        }

        // Búsqueda en haz: las 30 combinaciones de menor distancia total en cada paso
        // (la suma solo crece, así que quedan las mejores sin recorrer el producto entero).
        $beam = [[[], 0]];
        foreach ($options as $choices) {
            $next = [];
            foreach ($beam as [$words, $dist]) {
                foreach ($choices as [$term, $d]) {
                    $next[] = [[...$words, $term], $dist + $d];
                }
            }
            usort($next, static fn (array $a, array $b): int => $a[1] <=> $b[1]);
            $beam = array_slice($next, 0, 30);
        }

        $tried = 0;
        foreach ($beam as [$words, $dist]) {
            if ($words === $tokens) {
                continue;
            }
            if (++$tried > 24) {
                break;
            }
            $this->merge($found, $this->strictPass(
                $kind,
                implode(' ', $words),
                array_map(self::forms(...), array_values(array_unique($words))),
                // Un título corregido exacto (4×0,7) queda por debajo de uno real que
                // empieza por la consulta (3×1).
                0.7
            ));
            if (count($found) >= 20) {
                break;
            }
        }
    }

    /**
     * Cualquiera de las palabras (de 3+ letras y que no sean stopwords), con sus
     * vecinas corregidas: puntúa por la fracción de palabras que cuadran.
     *
     * @param  list<string>  $tokens
     * @return array<int,float>
     */
    private function anyWordPass(string $kind, array $tokens): array
    {
        $groups = [];
        foreach ($tokens as $token) {
            if (mb_strlen($token) < 3 || in_array($token, self::STOPWORDS, true)) {
                continue;
            }
            // Solo palabras que existen (o a una letra de existir): con palabras
            // inventadas esto devolvía 50 títulos al azar y cada consulta basura
            // distinta costaba 50 fichas de TMDB.
            $near = $this->neighbors($token);
            if ($near === [] || $near[0][1] > 1) {
                continue;
            }
            $alts = self::forms($token);
            foreach ($near as [$term]) {
                $alts = [...$alts, ...self::forms($term)];
            }
            $groups[] = array_values(array_unique($alts));
        }
        if ($groups === []) {
            return [];
        }

        $stmt = $this->pdo()->prepare('SELECT n.tmdb_id, i.votes
            FROM names_fts JOIN names n ON n.id = names_fts.rowid
            LEFT JOIN items i ON i.kind = n.kind AND i.tmdb_id = n.tmdb_id
            WHERE names_fts MATCH ? AND +n.kind = ? LIMIT ' . self::MAX_ROWS);
        $hits = [];
        $votes = [];
        foreach ($groups as $g => $forms) {
            $stmt->execute([self::matchExpr([$forms]), $kind]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $id = (int) $row['tmdb_id'];
                $hits[$id][$g] = true;
                $votes[$id] = $row['votes'] === null ? null : (int) $row['votes'];
            }
        }

        $out = [];
        foreach ($hits as $id => $matched) {
            $out[$id] = count($matched) / count($groups) * 600 + self::popBonus($votes[$id]);
        }
        arsort($out);

        return array_slice($out, 0, 20, true);
    }

    /**
     * Palabras del vocabulario parecidas a $token, de más a menos cercana (y, a
     * igual distancia, de más a menos frecuente). Máximo 4.
     *
     * @return list<array{0:string,1:int}> [término, distancia]
     */
    private function neighbors(string $token): array
    {
        if (isset($this->neighborCache[$token])) {
            return $this->neighborCache[$token];
        }
        // Cada palabra corregida cuesta un recorrido del vocabulario: con 5 basta
        // para cualquier título con faltas, y una consulta basura no pasa de ahí.
        if (count($this->neighborCache) >= 5) {
            return [];
        }

        $len = mb_strlen($token);
        $max = $len <= 4 ? 1 : 2;
        // Solo términos que comparten la 1.ª o la 2.ª letra: una falta rara vez
        // cambia las dos, y así el levenshtein en PHP mira ~1/10 del vocabulario
        // (8 palabras inventadas costaban 2,5 s con un tercio del índice).
        $stmt = $this->pdo()->prepare('SELECT term, freq FROM vocab WHERE len BETWEEN ? AND ?
            AND (substr(term, 1, 1) = ? OR substr(term, 2, 1) = ?)');
        $stmt->execute([max(1, $len - 2), $len + 2, mb_substr($token, 0, 1), mb_substr($token, 1, 1)]);

        $cands = [];
        foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$term, $freq]) {
            $d = levenshtein($token, (string) $term);
            // "cruz" → "cruise" (3 ediciones) es la falta típica de oído: se admite
            // hasta 3 si comparten el arranque.
            $sharesStart = $len >= 4 && mb_substr((string) $term, 0, 3) === mb_substr($token, 0, 3);
            if ($d <= $max || ($sharesStart && $d <= 3)) {
                $cands[] = [(string) $term, $d, (int) $freq];
            }
        }
        usort($cands, static fn (array $a, array $b): int => [$a[1], $b[2]] <=> [$b[1], $a[2]]);

        return $this->neighborCache[$token] = array_map(
            static fn (array $c): array => [$c[0], $c[1]],
            array_slice($cands, 0, 4)
        );
    }

    // --- conexión y esquema ----------------------------------------------

    private function stmt(string $key, string $sql): \PDOStatement
    {
        return $this->statements[$key] ??= $this->pdo()->prepare($sql);
    }

    /** Conexión de lectura: no crea el fichero (isReady() ya comprobó que existe). */
    private function pdo(): PDO
    {
        if ($this->pdo === null) {
            $this->pdo = new PDO('sqlite:' . $this->path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $this->pdo->exec('PRAGMA busy_timeout = 3000');
        }

        return $this->pdo;
    }

    /** Conexión de escritura: crea carpeta, fichero y esquema si faltan. */
    private function writer(): PDO
    {
        if (! $this->schemaReady) {
            $dir = dirname((string) $this->path);
            if (! is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            $pdo = $this->pdo();
            $pdo->exec('PRAGMA journal_mode = WAL');
            // En WAL, NORMAL no hace fsync en cada commit: el build son miles de transacciones.
            $pdo->exec('PRAGMA synchronous = NORMAL');
            $this->ensureSchema($pdo);
            $this->schemaReady = true;
        }

        return $this->pdo();
    }

    private function ensureSchema(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS items(kind TEXT NOT NULL, tmdb_id INTEGER NOT NULL, votes INTEGER DEFAULT 0,
            popularity REAL DEFAULT 0, year INTEGER, fetched_at INTEGER DEFAULT 0, PRIMARY KEY(kind, tmdb_id))');
        $pdo->exec('CREATE TABLE IF NOT EXISTS names(id INTEGER PRIMARY KEY, kind TEXT NOT NULL, tmdb_id INTEGER NOT NULL,
            name TEXT NOT NULL, norm TEXT NOT NULL, text TEXT NOT NULL, weight REAL NOT NULL)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS names_item ON names(kind, tmdb_id)');
        $pdo->exec("CREATE VIRTUAL TABLE IF NOT EXISTS names_fts USING fts5(text, content='names', content_rowid='id', tokenize='unicode61 remove_diacritics 2')");
        $pdo->exec('CREATE TRIGGER IF NOT EXISTS names_ai AFTER INSERT ON names BEGIN
            INSERT INTO names_fts(rowid, text) VALUES (new.id, new.text); END');
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS names_ad AFTER DELETE ON names BEGIN
            INSERT INTO names_fts(names_fts, rowid, text) VALUES ('delete', old.id, old.text); END");
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS names_au AFTER UPDATE ON names BEGIN
            INSERT INTO names_fts(names_fts, rowid, text) VALUES ('delete', old.id, old.text);
            INSERT INTO names_fts(rowid, text) VALUES (new.id, new.text); END");

        $pdo->exec('CREATE TABLE IF NOT EXISTS people(id INTEGER PRIMARY KEY, name TEXT NOT NULL, norm TEXT NOT NULL,
            text TEXT NOT NULL, popularity REAL DEFAULT 0)');
        $pdo->exec("CREATE VIRTUAL TABLE IF NOT EXISTS people_fts USING fts5(text, content='people', content_rowid='id', tokenize='unicode61 remove_diacritics 2')");
        $pdo->exec('CREATE TRIGGER IF NOT EXISTS people_ai AFTER INSERT ON people BEGIN
            INSERT INTO people_fts(rowid, text) VALUES (new.id, new.text); END');
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS people_ad AFTER DELETE ON people BEGIN
            INSERT INTO people_fts(people_fts, rowid, text) VALUES ('delete', old.id, old.text); END");
        $pdo->exec("CREATE TRIGGER IF NOT EXISTS people_au AFTER UPDATE ON people BEGIN
            INSERT INTO people_fts(people_fts, rowid, text) VALUES ('delete', old.id, old.text);
            INSERT INTO people_fts(rowid, text) VALUES (new.id, new.text); END");

        $pdo->exec('CREATE TABLE IF NOT EXISTS credits(person_id INTEGER NOT NULL, kind TEXT NOT NULL, tmdb_id INTEGER NOT NULL,
            ord INTEGER NOT NULL, PRIMARY KEY(person_id, kind, tmdb_id))');
        $pdo->exec('CREATE INDEX IF NOT EXISTS credits_item ON credits(kind, tmdb_id)');

        $pdo->exec('CREATE TABLE IF NOT EXISTS vocab(term TEXT PRIMARY KEY, len INTEGER NOT NULL, freq INTEGER NOT NULL)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS vocab_len ON vocab(len)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS meta(k TEXT PRIMARY KEY, v TEXT)');

        // Tablas de solo lectura sobre el índice FTS: de ahí sale el vocabulario.
        $pdo->exec("CREATE VIRTUAL TABLE IF NOT EXISTS names_vocab USING fts5vocab(names_fts, 'row')");
        $pdo->exec("CREATE VIRTUAL TABLE IF NOT EXISTS people_vocab USING fts5vocab(people_fts, 'row')");
    }
}
