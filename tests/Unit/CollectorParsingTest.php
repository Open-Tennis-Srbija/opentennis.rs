<?php

use App\Collector\Support\Names;
use App\Collector\Support\Score;
use App\Collector\Support\TssResults;

test('scores are converted to the winner\'s side', function () {
    // Veterans site writes from the first player's side; here the first player lost.
    $s = Score::fromSets(Score::parseSets('6-4 1-6 8-10'), false);
    expect($s)->toBe(['winnerIsA' => false, 'set' => '2:1', 'games' => '4:6,6:1,10:8']);

    // Pro set (one set to 8 or 9 games).
    expect(Score::fromSets([[9, 7]]))->toBe(['winnerIsA' => true, 'set' => '1:0', 'games' => '9:7']);

    // Tiebreak points in brackets are dropped; a bracketed match tiebreak becomes a set.
    expect(Score::parseSets('7-6(5) 4-6 (10-5)'))->toBe([[7, 6], [4, 6], [10, 5]]);
});

test('walkovers and retirements are not scored', function () {
    expect(Score::parseSets('0-0 wo'))->toBeNull()
        ->and(Score::parseSets('6-2 1-0 ret.'))->toBeNull()
        ->and(Score::isComplete([[6, 4], [3, 0]]))->toBeFalse()
        ->and(Score::isComplete([[6, 7], [7, 5], [10, 8]]))->toBeTrue();
});

test('names are split and compared the way the site stores them', function () {
    expect(Names::splitLastFirst('Rajković Slobodan'))->toBe(['Slobodan', 'Rajković'])
        ->and(Names::splitLastFirst('IGNJATOVIC Vladimir Laki'))->toBe(['Vladimir', 'Ignjatovic'])
        ->and(Names::splitLastFirst('DJOKOVIC Novak'))->toBe(['Novak', 'Djokovic'])
        ->and(Names::splitLastFirst('Jovanović Miloš M.'))->toBe(['Miloš', 'Jovanović M.'])
        ->and(Names::splitLastFirst('Pavlović P. Zoran'))->toBe(['Zoran', 'Pavlović P.'])
        ->and(Names::splitLastFirst('Nedeljković Aleksandar I'))->toBe(['Aleksandar', 'Nedeljković I'])
        ->and(Names::splitFirstLast('Juan Manuel Cerundolo'))->toBe(['Juan', 'Manuel Cerundolo'])
        ->and(Names::key('Novak Đoković'))->toBe(Names::key('NOVAK DJOKOVIC'))
        ->and(Names::eventName('16. Kikin Memorijal 2026'))->toBe('Kikin Memorijal 2026')
        ->and(Names::eventName('Xiii Memorijal Jovana Kukarasa 2025'))->toBe('Memorijal Jovana Kukarasa 2025')
        ->and(Names::eventName('XIII. Memorijal 2025'))->toBe('Memorijal 2025')
        ->and(Names::eventName('Ivanjica Open 2025'))->toBe('Ivanjica Open 2025')
        ->and(Names::eventName('1. Memorijal Miše Subakova 2026'))->toBe('Memorijal Miše Subakova 2026')
        ->and(Names::eventName('🎾 VETERANSKA MASTERS LIGA 🎾'))->toBe('VETERANSKA MASTERS LIGA')
        ->and(Names::eventName('Heraklion 11 ITF 2026'))->toBe('Heraklion 11 ITF 2026')
        ->and(Names::eventName('Dongfeng · Voyah Wuhan Open 2025 2025'))->toBe('Dongfeng · Voyah Wuhan Open 2025')
        ->and(Names::eventName('2025 AUX · NINGBO OPEN 2025'))->toBe('AUX · NINGBO OPEN 2025')
        ->and(Names::title('🎾 milan STOJIĆ'))->toBe('Milan Stojić');
});

test('federation result sheets are parsed', function () {
    $text = <<<'TXT'
VTS-10 OP Sente-ZELENI                                                                                    Kolo: 1
Datum               Grad, klub            Kategorija           Konkurencija            Vrhovni sudija
05.09.2026.         Senta 1903            III B                10s Zeleni              Eroš Bence
                        Meč                            Rezultat                              Pobednik
              Mihajlo Radovanović (SPA)
   1.                     vs                             6-1                         Mihajlo Radovanović (SPA)
                 Nikola Torbica (SPA)
                Mihajlo Dardić (VOJ)
   4.                    vs                              3-6                            Aleksej Petrov (TIS)
                Aleksej Petrov (TIS)
TXT;
    $rows = TssResults::parse($text);
    expect($rows)->toHaveCount(2);
    expect($rows[0])->toMatchArray(['title' => 'VTS-10 OP Sente-ZELENI', 'date' => '2026-09-05', 'club' => 'Senta 1903',
        'a' => ['Mihajlo Radovanović'], 'b' => ['Nikola Torbica'], 'winnerIsA' => true, 'score' => '6-1']);
    expect($rows[1])->toMatchArray(['a' => ['Mihajlo Dardić'], 'b' => ['Aleksej Petrov'], 'winnerIsA' => false, 'score' => '3-6']);
});

test('OCR scores with lost spaces are read only when there is one valid reading', function () {
    expect(Score::parseOcr('6:06:1'))->toBe([[6, 0], [6, 1]])
        ->and(Score::parseOcr('4:66:110:8'))->toBe([[4, 6], [6, 1], [10, 8]])
        ->and(Score::parseOcr('6:4 7:5'))->toBe([[6, 4], [7, 5]])
        ->and(Score::parseOcr('3:6 7:6 10:8'))->toBe([[3, 6], [7, 6], [10, 8]])
        ->and(Score::parseOcr(':36:3'))->toBeNull()
        ->and(Score::parseOcr('WO'))->toBeNull();
});
