<?php

return [

    // Master switch for the scheduled run.
    'enabled' => env('COLLECTOR_ENABLED', true),

    // Who gets the summary email. Production sends to `to`, every other
    // environment sends to `dev_to` (or only writes to the log if empty).
    'notify' => [
        'to' => array_values(array_filter(array_map('trim', explode(',', (string) env('COLLECTOR_NOTIFY_EMAILS', 'volonteri@opentennis.rs'))))),
        'dev_to' => env('DEV_NOTIFICATION_EMAIL'),
    ],

    'http' => [
        'user_agent' => env('COLLECTOR_USER_AGENT', 'Mozilla/5.0 (compatible; OpenTennisSrbija-collector/1.0; +https://opentennis.rs)'),
        'timeout' => 25,
        'delay_ms' => 1200, // pause between requests to the same site
        // Slower pace for sites with a low rate limit (ATP answers 429 at about one request a second).
        'host_delay_ms' => [
            'www.atptour.com' => 6000,
        ],
    ],

    // How far back a normal daily run looks.
    'lookback_days' => (int) env('COLLECTOR_LOOKBACK_DAYS', 14),

    // Keys for the paid APIs. Sources whose key is missing are reported as
    // "not configured" in the email.
    'keys' => [
        'api_tennis' => env('API_TENNIS_KEY'),        // api-tennis.com
        'tennis_api' => env('TENNIS_API_KEY'),        // tennis-api.com
    ],

    // teniseri.com doesn't say where its leagues are played. Map a word from the season name to the
    // opština, e.g. 'Milina' => 'Smederevska Palanka'. Seasons without a match get no opština.
    'teniseri_locations' => [
        // 'Milina' => '',
        // 'Ribnica' => '',
        // 'Topspin' => '',
    ],

    // One entry per website. A class name, or [class, constructor arguments].
    // Remove a line to switch a site off.
    'sources' => [
        App\Collector\Sources\TennisApiSource::class,                       // docs.tennis-api.com (needs TENNIS_API_KEY)
        App\Collector\Sources\ApiTennisSource::class,                       // api-tennis.com (needs API_TENNIS_KEY)
        [App\Collector\Sources\UnavailableSource::class, ['worldtennis', 'ITF World Tennis Masters Tour kalendar',
            'https://www.world.tennis/en/tournament-calendar/world-tennis-masters-tour-calendar/',
            'Sajt ne dozvoljava automatsko čitanje.', 'blocked',
            'https://www.world.tennis/en/tournament-calendar/world-tennis-masters-tour-calendar/?categories=All']],
        [App\Collector\Sources\UnavailableSource::class, ['tenniseurope', 'Tennis Europe', 'https://www.tenniseurope.org/',
            'Rezultati su na stranicama koje pre prikaza traže saglasnost za kolačiće. Automatsko čitanje još nije uključeno.', 'not_configured']],
        App\Collector\Sources\CourtNomadSource::class,                      // courtnomad.com/en/tournaments
        [App\Collector\Sources\UnavailableSource::class, ['te_tournamentsoftware', 'Tennis Europe – Tournament Software',
            'https://te.tournamentsoftware.com/', 'Sajt pre prikaza rezultata traži saglasnost za kolačiće. Automatsko čitanje još nije uključeno.', 'not_configured']],
        [App\Collector\Sources\FederationNewsSource::class, ['tsv', 'Teniski savez Vojvodine – izveštaji sa turnira',
            'https://tsv.org.rs/category/vesti/izvestaji-sa-turnira/', 'https://tsv\.org\.rs/[a-z0-9-]*(?:izvestaj|rezultat)[a-z0-9-]*/']],
        [App\Collector\Sources\FederationNewsSource::class, ['tsis', 'Teniski savez Istočne Srbije',
            'https://www.tenis.co.rs/', 'https://www\.tenis\.co\.rs/vest/[a-z0-9-]+']],
        [App\Collector\Sources\FederationNewsSource::class, ['tenissrbija', 'Tenis Srbija – rezultati',
            'https://tenissrbija.com/category/rezultati/', 'https://tenissrbija\.com/(?!category|tag|page|author|kalendari|kontakt|o-nama)[a-z0-9-]+/']],
        App\Collector\Sources\TennisVeteransSource::class,                  // teniskiveteranisrbije.com/kalendar
        App\Collector\Sources\TssCalendarSource::class,                     // teniskisavez.com/kalendari-takmicenja
        App\Collector\Sources\TenisBeogradSource::class,                    // tenisbg.org.rs
        App\Collector\Sources\TeniseriSource::class,                        // teniseri.com
        App\Collector\Sources\VurtSource::class,                            // vurt-veterani.com
        [App\Collector\Sources\UnavailableSource::class, ['flashscore', 'Flashscore', 'https://www.flashscore.com/tennis/',
            'Rezultati na ovom sajtu ne mogu da se čitaju automatski. Iste mečeve donose TennisLive i Tennis Explorer.', 'not_configured']],
        [App\Collector\Sources\UnavailableSource::class, ['sofascore', 'Sofascore', 'https://www.sofascore.com/tennis',
            'Sajt ne dozvoljava automatsko čitanje.', 'blocked',
            'https://api.sofascore.com/api/v1/sport/tennis/categories']],
        [App\Collector\Sources\UnavailableSource::class, ['tennis24', 'Tennis24', 'https://www.tennis24.com/',
            'Rezultati na ovom sajtu ne mogu da se čitaju automatski. Iste mečeve donose TennisLive i Tennis Explorer.', 'not_configured']],
        App\Collector\Sources\TennisExplorerSource::class,                  // tennisexplorer.com
        App\Collector\Sources\TennisLiveSource::class,                      // tennislive.net
        [App\Collector\Sources\UnavailableSource::class, ['itfmasters', 'ITF Masters – Tournament Software',
            'https://itfmasters.tournamentsoftware.com/', 'Sajt pre prikaza rezultata traži saglasnost za kolačiće. Automatsko čitanje još nije uključeno.', 'not_configured']],
        [App\Collector\Sources\UnavailableSource::class, ['courthub', 'CourtHub turniri', 'https://courthub.rs/tournaments',
            'Turniri se vide samo u aplikaciji sajta. Automatsko čitanje još nije uključeno.', 'not_configured']],
        App\Collector\Sources\AtpSource::class,                             // atptour.com
        App\Collector\Sources\WtaSource::class,                             // wtatennis.com
    ],
];
