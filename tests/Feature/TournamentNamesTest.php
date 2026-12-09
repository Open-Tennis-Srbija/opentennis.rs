<?php

use App\Collector\Support\TournamentNames as T;

// Names only; nothing here reads or writes the database.

test('pro tournaments are named series, location, year', function () {
    expect(T::tennisExplorer('UTR Pro Tennis Series 3', null, 'men', 2026))->toBe('UTR Pro 3 2026')
        ->and(T::tennisExplorer('Heraklion 13 ITF', 40000, 'women', 2026))->toBe('ITF W50 Heraklion 2026')
        ->and(T::tennisExplorer('Melilla ITF', 30000, 'women', 2026))->toBe('ITF W35 Melilla 2026')
        ->and(T::tennisExplorer('Monastir 46 ITF', 15000, 'men', 2025))->toBe('ITF M15 Monastir 2025')
        ->and(T::tennisExplorer('Plovdiv challenger', 100000, 'men', 2026))->toBe('ATP Challenger Plovdiv 2026')
        ->and(T::tennisExplorer('Angers', 115000, 'women', 2026))->toBe('WTA 125 Angers 2026')
        ->and(T::tennisExplorer('Belgrade', 700000, 'men', 2025))->toBe('ATP 250 Beograd 2025')
        ->and(T::tennisExplorer('Roland Garros', 25000000, 'men', 2025))->toBe('Roland Garros 2025')
        ->and(T::wta('ITF', 'WTT W35 - SYDNEY 2, AUSTRALIA', '', 'SYDNEY 2', 2026))->toBe('ITF W35 Sydney 2026')
        ->and(T::wta('WTA 500', 'Toray Pan Pacific Open Tennis - Tokyo, JPN', 'Tokyo', 'TOKYO', 2025))->toBe('WTA 500 Tokyo 2025');
});

test('domestic tournaments keep their series and get the town and year', function () {
    expect(T::canonical('tenisbg', 'OP Beograda U12 M – Stari Košutnjak TK, Haron TK 5.12.2026.', 'Beograd'))->toBe('OP Beograda U12 M 2026')
        ->and(T::canonical('teniseri', 'Teniseri.com 2025 - C3 - Milina Zimska', null, 2026))->toBe('Teniseri.com Milina Zimska C3 2025')
        ->and(T::canonical('tvs', 'GM Open - Gornji Milanovac 2026', 'Gornji Milanovac'))->toBe('GM Open Gornji Milanovac 2026')
        ->and(T::canonical('tvs', 'ITF MT200 Mi OPEN 2025 - Beograd', 'Beograd'))->toBe('ITF MT200 Beograd 2025')
        ->and(T::canonical('tvs', 'DAME Oktagon Open 2025 - Pančevo', 'Pančevo'))->toBe('Oktagon Open Dame Pančevo 2025')
        ->and(T::canonical('vurt', 'Op Šida 2026', 'Šid'))->toBe('OP Šida 2026')
        ->and(T::canonical('vurt', 'Memo Petar Mišić 2026', 'Novi Sad'))->toBe('Memorijal Petar Mišić Novi Sad 2026')
        ->and(T::canonical('tenniseurope', 'Djukic Open 2025', 'Beograd'))->toBe('Tennis Europe Djukic Open Beograd 2025');
});

test('renaming a renamed tournament changes nothing', function () {
    foreach ([['tenisbg', 'OP Beograda U12 M 2026', 'Beograd'], ['tvs', 'Oktagon Open Dame Pančevo 2025', 'Pančevo'],
        ['tvs', 'ITF MT200 Dame Pančevo 2026', 'Pančevo'], ['teniseri', 'Teniseri.com Milina Liga C2 2026', null],
        ['tenniseurope', 'Tennis Europe Djukic Open Beograd 2025', 'Beograd'], ['itfmasters', 'ITF MT200 Novi Beograd 2025', 'Beograd']] as [$source, $name, $town]) {
        expect(T::canonical($source, $name, $town))->toBe($name);
    }
});
