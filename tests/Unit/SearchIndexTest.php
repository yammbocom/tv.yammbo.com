<?php

use App\Services\SearchIndex;

function searchFixtureIndex(): SearchIndex
{
    $index = new SearchIndex(sys_get_temp_dir() . '/search_' . bin2hex(random_bytes(6)) . '.sqlite');

    $index->upsertItem('movie', 238, [['El Padrino', 1.0], ['The Godfather', 0.9], ['Il padrino', 0.8]], [
        [3, 'Marlon Brando', 20.0, 0],
        [1158, 'Al Pacino', 40.0, 1],
    ], 20000, 90.0, 1972);
    $index->upsertItem('movie', 671, [
        ['Harry Potter y la piedra filosofal', 1.0],
        ["Harry Potter and the Philosopher's Stone", 0.9],
    ], [[10980, 'Daniel Radcliffe', 35.0, 0]], 25000, 80.0, 2001);
    $index->upsertItem('movie', 13, [['El Grinch', 1.0], ['How the Grinch Stole Christmas', 0.9]], [
        [206, 'Jim Carrey', 25.0, 0],
    ], 6000, 40.0, 2000);
    $index->upsertItem('movie', 557, [['El hombre araña', 1.0], ['Spider-Man', 0.9]], [
        [1, 'Tobey Maguire', 20.0, 0],
    ], 15000, 70.0, 2002);
    $index->upsertItem('movie', 954, [['Misión imposible', 1.0], ['Mission: Impossible', 0.9]], [
        [500, 'Tom Cruise', 60.0, 0],
    ], 9000, 50.0, 1996);
    // Serie con el mismo nombre que una película: no debe salir al buscar películas.
    $index->upsertItem('series', 1396, [['Breaking Bad', 1.0]], [[17419, 'Bryan Cranston', 30.0, 0]], 12000, 90.0, 2008);
    $index->rebuildVocab();

    return $index;
}

test('index is not ready until the vocabulary is built', function () {
    $path = sys_get_temp_dir() . '/search_' . bin2hex(random_bytes(6)) . '.sqlite';
    $index = new SearchIndex($path);
    expect($index->isReady())->toBeFalse();

    $index->upsertItem('movie', 1, [['Matrix', 1.0]], [], 10, 1.0, 1999);
    expect($index->isReady())->toBeFalse();

    $index->rebuildVocab();
    expect((new SearchIndex($path))->isReady())->toBeTrue();
});

test('norm strips accents, punctuation and case', function () {
    expect(SearchIndex::norm('Spider-Man: Lejos de Casa'))->toBe('spider man lejos de casa')
        ->and(SearchIndex::norm('  ÑANDÚ  '))->toBe('nandu')
        ->and(SearchIndex::norm('!!'))->toBe('');
});

test('titles in another language and compact spellings match', function (string $query, int $id) {
    expect(array_key_first(searchFixtureIndex()->search('movie', $query)))->toBe($id);
})->with([
    'english title' => ['the godfather', 238],
    'spanish title' => ['el padrino', 238],
    'compact' => ['spiderman', 557],
    'spaced' => ['spider man', 557],
    'accents ignored' => ['mision imposible', 954],
]);

test('actors find their titles', function () {
    expect(array_key_first(searchFixtureIndex()->search('movie', 'tom cruise')))->toBe(954);
});

test('typos are corrected', function (string $query, int $id) {
    expect(array_key_first(searchFixtureIndex()->search('movie', $query)))->toBe($id);
})->with([
    'missing letter' => ['harry poter', 671],
    'wrong letter' => ['el grich', 13],
    'name typo' => ['tom cruz', 954],
    'swapped letters' => ['godfater', 238],
]);

test('a sequel number does not break the search', function () {
    expect(array_keys(searchFixtureIndex()->search('movie', 'el padrino 2')))->toContain(238);
});

test('nonsense and one letter return nothing', function () {
    $index = searchFixtureIndex();

    expect($index->search('movie', 'xqzwv'))->toBe([])
        ->and($index->search('movie', 'a'))->toBe([]);
});

test('search is limited to the requested kind', function () {
    $index = searchFixtureIndex();

    expect($index->search('movie', 'breaking bad'))->toBe([])
        ->and(array_keys($index->search('series', 'breaking bad')))->toBe([1396]);
});

test('display name is the highest weighted one', function () {
    expect(searchFixtureIndex()->displayName('movie', 238))->toBe('El Padrino');
});

test('removeMissing drops titles that left the repo', function () {
    $index = searchFixtureIndex();

    expect($index->removeMissing('movie', [238, 671, 13, 557]))->toBe(1)
        ->and($index->search('movie', 'tom cruise'))->toBe([]);
});

test('a person spelled by ear is found even with closer names around', function () {
    $index = searchFixtureIndex();
    // Vecinas más cercanas a "cruz" que "cruise": con solo levenshtein se perdía Tom Cruise.
    $index->upsertItem('movie', 7001, [['Otra película', 1.0]], [
        [9001, 'Tom Crum', 1.0, 0],
        [9002, 'Penélope Cruz', 10.0, 1],
        [9003, 'Ana Kruz', 1.0, 2],
        [9004, 'Cruza Gómez', 1.0, 3],
    ], 10, 1.0, 2020);
    $index->rebuildVocab();

    expect(array_keys($index->search('movie', 'tom cruz')))->toContain(954);
});

test('a query is capped to 8 words and 100 characters', function () {
    expect(SearchIndex::limitQuery('a b c d e f g h i j'))->toBe('a b c d e f g h')
        ->and(mb_strlen(SearchIndex::limitQuery(str_repeat('x', 300))))->toBe(100);

    $long = 'el padrino ' . implode(' ', array_map(fn ($i) => 'zzq' . $i . 'wxv', range(1, 300)));
    $start = microtime(true);
    searchFixtureIndex()->search('movie', $long);
    expect(microtime(true) - $start)->toBeLessThan(2.0);
});

test('made-up words do not pull random titles', function () {
    expect(searchFixtureIndex()->search('movie', 'qwrtz plmkn vbxcz'))->toBe([]);
});

test('a real partial match ranks above a corrected one', function () {
    $index = searchFixtureIndex();
    $index->upsertItem('movie', 240, [['El Padrino II', 1.0]], [], 15000, 60.0, 1974);
    $index->upsertItem('movie', 13448, [['El Marine', 1.0]], [], 900, 10.0, 2006);
    $index->rebuildVocab();

    $ids = array_keys($index->search('movie', 'el padrino'));

    expect(array_slice($ids, 0, 2))->toBe([238, 240])
        ->and($ids)->not->toContain(13448);
});

test('a title query does not pull a stranger filmography by name prefix', function () {
    $index = searchFixtureIndex();
    $index->upsertItem('movie', 8001, [['Las olas', 1.0]], [[7001, 'Renée Elise Goldsberry', 2.0, 0]], 500, 5.0, 2019);
    $index->rebuildVocab();

    expect(array_keys($index->search('movie', 'el renacido')))->not->toContain(8001);
});
