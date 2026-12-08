<?php

namespace App\Http\Controllers;

use App\Models\Court;
use App\Models\League;
use App\Models\TennisMatch;
use App\Models\TournamentSeries;
use DateTime;
use Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Illuminate\Support\Str;


class LeaguesController extends Controller
{
    const PRICE_RULE = 'nullable|integer|min:0|max:1000000';
    const PRICE_MESSAGES = [
        'price.integer' => 'Unesite broj.',
        'price.min' => 'Cena ne može biti negativna.',
        'price.max' => 'Cena je prevelika.',
    ];

    // Saves the league and adds a history row when its price was set or changed
    private static function saveWithPriceHistory(League $league){
        $priceChanged = $league->exists ? $league->isDirty('price') : $league->price !== null;

        DB::transaction(function () use ($league, $priceChanged) {
            $league->save();

            if($priceChanged){
                $league->priceChanges()->create([
                    'price' => $league->price,
                    'user_id' => auth()->id(),
                ]);
            }
        });
    }

    public static function getLeagues(){
        return League::where('id', '>', 1)->orderByRaw('LOWER(name)')->get();
    }

    public static function returnLeague($league_uri){
        $league = League::where('uri', $league_uri)->first();

        return [
            'name' => $league->name,
            'id' => $league->id,
            'county' => $league->county,
            'uri' => $league->uri,
            'points' => $league->getPoints(),
            'date_start'=>$league->date_begin,
            'type' => $league->type,
            'date_end' => $league->date_end,
            'player_number' => $league->getPlayerCount(),
            'match_number' => $league->getMatchCount(),
            'link' => $league->link,
            'price' => $league->price,
            'rank' => $league->getRank(),
            'type'=> $league->type,
            'players' => $league->getPlayers(),
            'matches' => $league->getMatches(),
            'court' => Court::find($league->court_id),
            'series' => $league->tournamentSeries ? [
                'id' => $league->tournamentSeries->id,
                'name' => $league->tournamentSeries->name,
                'color' => $league->tournamentSeries->color
            ] : null,
        ];

    }

    public function updateLeague(Request $request){
        $data = $request->validate([
            'id' => 'required',
            'name' => 'required',
            'location' => 'required',
            'date_begin' => 'required',
            'date_end' => 'required',
            'type' => 'required|in:turnir,liga,Turnir,Liga',
            'uri' => 'max:50|regex:/^[a-zA-Z0-9-]+$/',
            'link' => '',
            'court' => '',
            'price' => self::PRICE_RULE,
        ], [
            'name.required' => 'Ime je obavezno.',
            'county.required' => 'Opština / država je obavezna.',
            'date_begin.required' => 'Datum početka je obavezan.',
            'date_end.required' => 'Datum završetka je obavezan.',
        ] + self::PRICE_MESSAGES);

        $league = League::find($data['id']);
        if($league){
            $league->name = $data['name'];
            $league->county = $data['location'];
            $date_begin = new DateTime($data['date_begin']);
            $league->date_begin = $date_begin->format('Y-m-d');
            $date_end = new DateTime($data['date_end']);
            $league->date_end = $date_end->format('Y-m-d');
            $league->link = $data['link'] ?? '';
            $league->price = $data['price'] ?? null;
            $league->type = $data['type'] == 'liga' || $data['type'] == 'Liga' ? 'league' : 'tournament';

            if($data['uri'] != $league->uri)
            {
                $league->uri = $data['uri'];
            }
            else{
                // Generate a new URI if not provided
                $uri = str_replace(' ', '-', strtolower($data['name']));
                $uri = str_replace('--', '-', $uri);
                $uri = Helper::formatName($uri);
                $league->uri = $uri;
            }

            if(!is_numeric($data['court']['id'])){
                $court = new Court();
                $court->name = $data['court']['name'];
                $court->link = '';
                $court->save();
                
                $league->court_id = $court->id;
            } else {
                $league->court_id = $data['court']['id'];
            }
            self::saveWithPriceHistory($league);
            $uri = '/'.$league->uri;
            return redirect($uri);
        }
    }

    public function updateTournament(Request $request){
        $data = $request->validate([
            'id' => 'required',
            'name' => 'required',
            'location' => 'required',
            'date_begin' => 'required',
            'date_end' => 'required',
            'type' => 'required|in:turnir,liga,Turnir,Liga',
            'uri' => 'max:50|regex:/^[a-zA-Z0-9-]+$/',
            'link' => '',
            'court' => '',
            'series' => '',
            'price' => self::PRICE_RULE,
        ], [
            'name.required' => 'Ime je obavezno.',
            'county.required' => 'Opština / država je obavezna.',
            'date_begin.required' => 'Datum početka je obavezan.',
            'date_end.required' => 'Datum završetka je obavezan.',
        ] + self::PRICE_MESSAGES);

        $league = League::find($data['id']);
        if($league){
            $league->name = $data['name'];
            $league->county = $data['location'];
            $date_begin = new DateTime($data['date_begin']);
            $league->date_begin = $date_begin->format('Y-m-d');
            $date_end = new DateTime($data['date_end']);
            $league->date_end = $date_end->format('Y-m-d');
            $league->link = $data['link'] ?? '';
            $league->price = $data['price'] ?? null;
            $league->type = $data['type'] == 'liga' || $data['type'] == 'Liga' ? 'league' : 'tournament';

            if($data['uri'] != $league->uri)
            {
                $league->uri = $data['uri'];
            }
            else{
                // Generate a new URI if not provided
                $uri = str_replace(' ', '-', strtolower($data['name']));
                $uri = str_replace('--', '-', $uri);
                $uri = Helper::formatName($uri);
                $league->uri = $uri;
            }

           if($data['series'] && !empty($data['series']['name']) && !is_numeric($data['series']['id'])){
                $series = new TournamentSeries();
                $series->name = $data['series']['name'];
                $series->uri = Str::slug($data['series']['name']);
                $series->county = $data['location'];
                $series->save();
                
                $league->tournament_series_id = $series->id;
            } else {
                if(isset($data['series']['id']) && is_numeric($data['series']['id']))
                    $league->tournament_series_id = $data['series']['id'];
                else
                    $league->tournament_series_id = null; // No series selected
            }

               if(!is_numeric($data['court']['id'])){
                $court = new Court();
                $court->name = $data['court']['name'];
                $court->link = '';
                $court->save();
                
                $league->court_id = $court->id;
            } else {
                $league->court_id = $data['court']['id'];
            }

            self::saveWithPriceHistory($league);
            $uri = '/'.$league->uri;
            return redirect($uri);
        }
    }

    public static function getLeagueForEdit($uri){
		return Inertia::render('Auth/admin/leagues/EditLeague', [
			'uri' => $uri,
            'courts' => CourtsController::getCourts(),
		]);
    }
       public static function getTournamentForEdit($uri){
		return Inertia::render('Auth/admin/leagues/EditTournament', [
			'uri' => $uri,
            'courts' => CourtsController::getCourts(),
            'series' => TournamentSeriesController::getAllSeries(),
		]);
    }

    public static function deleteLeague(Request $request){
        $league = League::find($request->input('id'));
        if(!$league){
            return response()->json(['error' => 'League not found'], 404);
        }

        // Delete the league's cache file
        $cacheFilePath = storage_path('app/public/leagues/'.$league->uri.'.json');
        if(file_exists($cacheFilePath)){
            unlink($cacheFilePath);
        }

        $matches = TennisMatch::where('league_id', $league->id)->get();

        if($matches->count() > 0){
            // Delete all matches associated with the league
            foreach($matches as $match){
                $match->league_id = 1;
                $match->save();
            }
        }

        $type = $league->type;
        // Delete the league
        $league->delete();


        if($type == 'tournament')
            return redirect('/turniri');
        else
            return redirect('/lige');
    }


    public static function returnForEdit($league_uri){
        $league = League::where('uri', $league_uri)->first();
        return [
            'id' => $league->id,
            'name' => $league->name,
            'county' => $league->county,
            'date_begin' => $league->date_begin,
            'uri' => $league->uri,
            'date_end' => $league->date_end,
            'type' => $league->type,
            'link' => $league->link,
            'price' => $league->price,
            'court' => Court::find($league->court_id),
        ];
    }

    public static function returnTournamentForEdit($tournament_uri){
        $tournament = League::where('uri', $tournament_uri)->first();
        return [
            'id' => $tournament->id,
            'name' => $tournament->name,
            'county' => $tournament->county,
            'date_begin' => $tournament->date_begin,
            'uri' => $tournament->uri,
            'date_end' => $tournament->date_end,
            'type' => $tournament->type,
            'link' => $tournament->link,
            'price' => $tournament->price,
            'court' => Court::find($tournament->court_id),
            'series' => $tournament->tournamentSeries ? [
                'id' => $tournament->tournamentSeries->id,
                'name' => $tournament->tournamentSeries->name
            ] : null
        ];
    }

    public static function returnCachedLeague($uri){
    if(file_exists(storage_path('app/public/leagues/'.$uri.'.json'))){
                $cache = json_decode(file_get_contents(storage_path('app/public/leagues/'.$uri.'.json')), true);
            return $cache;
            }
    else return redirect('/');
    }

    // public static function getLeaguesForList(){
    //     $today = date('Y-m-d');
    //     $leagues = League::where('id', '>', 1)
    //         // Inactive at the bottom
    //         ->orderByRaw("date_end < ? ASC", [$today])
    //         // For active leagues, sort by duration (longest first)
    //         ->orderByRaw("CASE WHEN date_end >= ? THEN DATEDIFF(date_end, date_begin) END DESC", [$today])
    //         // For inactive leagues, you can sort by date_end descending (most recently ended first)
    //         ->orderByRaw("CASE WHEN date_end < ? THEN date_end END DESC", [$today])
    //         ->get();

    //     $response = [];

    //     foreach($leagues as $league){
    //         array_push($response,[
    //             'name'=> $league->name,
    //             'uri'=> $league->uri,
    //             'date_start' => $league->date_begin,
    //             'date_end' => $league->date_end,
    //             'match_number' => $league->getMatchCount(),
    //             'county' => $league->county,
    //             'player_number' => $league->getPlayerCount(),
    //             'points' => $league->getPoints(),
    //             'link' => $league->link
    //         ]);
    //     }

    //     return $response;
    // }
public static function getLeaguesForList(){
    $today = date('Y-m-d');
    $leagues = League::where('id', '>', 1)->where('type','league')->get();

    $response = [];

    foreach($leagues as $league){
        array_push($response,[
            'name'=> $league->name,
            'uri'=> $league->uri,
            'type'=> $league->type,
            'date_start' => $league->date_begin,
            'date_end' => $league->date_end,
            'match_number' => $league->getMatchCount(),
            'county' => $league->county,
            'player_number' => $league->getPlayerCount(),
            'points' => $league->getPoints(),
            'link' => $league->link
        ]);
    }

    // Sort by points only (highest first)
    usort($response, function($a, $b) {
        return $b['points'] <=> $a['points'];
    });

    return $response;
}
    /**
     * Leagues list one page at a time, sorted in the database
     */
    public function getLeaguesApi(Request $request)
    {
        $perPage = min((int) $request->get('per_page', 100), 500);
        $sortBy = $request->get('sort_by', 'match_number');
        $sortDir = $request->get('sort_dir', 'desc') === 'asc' ? 'asc' : 'desc';

        $columns = [
            'match_number' => 'matches_count',
            'name' => 'name',
            'date_start' => 'date_begin',
            'player_number' => 'player_number',
            'county' => 'county',
            'price' => 'price',
        ];
        if (!isset($columns[$sortBy])) {
            $sortBy = 'match_number';
        }

        $playerNumber = DB::table('match_players')
            ->join('tennis_matches', 'match_players.tennis_match_id', '=', 'tennis_matches.id')
            ->whereColumn('tennis_matches.league_id', 'leagues.id')
            ->selectRaw('count(distinct match_players.player_id)');

        $query = League::where('id', '>', 1)
            ->where('type', 'league')
            ->select('id', 'name', 'uri', 'type', 'county', 'link', 'price', 'date_begin', 'date_end')
            ->withCount('matches')
            ->selectSub($playerNumber, 'player_number');

        // Leagues without a price stay at the bottom both ways
        if ($sortBy === 'price') $query->orderByRaw('price is null');
        $query->orderBy($columns[$sortBy], $sortDir);

        // Same tie-breakers the list used when it sorted in the browser
        if ($sortBy !== 'match_number') $query->orderByDesc('matches_count');
        if ($sortBy !== 'player_number') $query->orderByDesc('player_number');
        if ($sortBy !== 'name') $query->orderBy('name');
        $query->orderBy('id');

        return $query->paginate($perPage)->through(function ($league) {
            return [
                'name' => $league->name,
                'uri' => $league->uri,
                'type' => $league->type,
                'date_start' => $league->date_begin,
                'date_end' => $league->date_end,
                'match_number' => $league->matches_count,
                'county' => $league->county,
                'player_number' => $league->player_number,
                'link' => $league->link,
                'price' => $league->price,
            ];
        });
    }

public static function getTournamentsForList(){
    $today = date('Y-m-d');
    $leagues = League::where('id', '>', 1)->where('type','tournament')->get();

    $response = [];

    foreach($leagues as $league){
        array_push($response,[
            'name'=> $league->name,
            'uri'=> $league->uri,
            'date_start' => $league->date_begin,
            'date_end' => $league->date_end,
            'match_number' => $league->getMatchCount(),
            'county' => $league->county,
            'player_number' => $league->getPlayerCount(),
            'points' => $league->getPoints(),
            'link' => $league->link,
            'price' => $league->price,
            'series' => $league->tournamentSeries ? [
                'id' => $league->tournamentSeries->id,
                'name' => $league->tournamentSeries->name,
                'color' => $league->tournamentSeries->color
            ] : null,
            'color' => $league->tournamentSeries ? $league->tournamentSeries->color : '#ebebeb',
        ]);
    }

    // Sort by points only (highest first)
    usort($response, function($a, $b) {
        return $b['points'] <=> $a['points'];
    });

    return $response;
}
    public static function update_league_list_cache($league_uri,$match_number,$new_players,$gains){
        $cache = json_decode(file_get_contents(storage_path('app/public/leagues.json')),true);

        foreach($cache as $league){
            if($league['uri'] == $league_uri){
                $league['points'] += $gains;
                $league['match_number'] += 1;
                $league['player_number'] += $new_players;
            }
        }

        Storage::disk('public')->put('leagues.json', json_encode($cache));
    }

    public static function update_league_cache_from_match($league_uri,$match,$match_number,$gains,$winner_data, $loser_data){
        if(!file_exists(storage_path('app/public/leagues/'.$league_uri.'.json'))){
            $league = League::where('uri',$league_uri)->first();
            $cache = LeaguesController::returnLeague($league);
            Storage::disk('public')->put('/leagues/'.$league_uri.'.json',json_encode($cache));
        }
        else{
            $cache = json_decode(file_get_contents(storage_path('app/public/leagues/'.$league_uri.'.json')), true);
        }

        
        $cache['points'] += $gains;
        $cache['match_number']+= 1;


        array_push($cache['matches'],[
            'id' => $match->id,
            'winner_points' => $winner_data['gains'],
            'loser_points' => $loser_data['gains'],
            'winner_uri' => $winner_data['uri'],
            'loser_uri' => $loser_data['uri'],
            'winner' => $winner_data['name'],
            'loser' => $loser_data['name'],
            'set_score' => $match->set_score,
            'number' => $match_number,
            'game_score' => $match->game_score,
            'date' => $match->match_date,
            'location' => $match->match_location,
            'court' => $match->getCourt(),
            'league' => $match->getLeague(),
        ]);


        usort($cache['matches'], function($a, $b) {
                return $b['number'] <=> $a['number'];
            });

        $players_exist = [
            'loser'=> false,
            'winner' => false
        ];

        foreach($cache['players'] as $player){
            if($player['uri'] == $winner_data['uri']) $players_exist['winner'] = true;
            if($player['uri'] == $loser_data['uri']) $players_exist['loser'] = true;
        }

        if(!$players_exist['winner']){
            $cache['player_number'] +=1;

            array_push($cache['players'],[
                'name' => $winner_data['name'],
                'uri' => $winner_data['uri']
            ]);
        }

        if(!$players_exist['loser']){
            $cache['player_number'] +=1;

            array_push($cache['players'],[
                'name' => $loser_data['name'],
                'uri' => $loser_data['uri']
            ]);

        }
        usort($cache['players'], function($a, $b) {
            return strcmp($a['name'], $b['name']);
        });

        
        Storage::disk('public')->put('/leagues/'.$league_uri.'.json', json_encode($cache));

    }


    public static function store(Request $request){
        $data = $request->validate([
            'name' => 'required',
            'location' => 'required',
            'date_begin' => 'required',
            'date_end' => 'required',
            'type' => 'required|in:Turnir,Liga,turnir,liga',
            'link' => '',
            'court' => '',
            'series' => '',
            'price' => self::PRICE_RULE,
        ], [
            'name.required' => 'Ime je obavezno.',
            'county.required' => 'Opština / država je obavezna.',
            'date_begin.required' => 'Datum početka je obavezan.',
            'date_end.required' => 'Datum završetka je obavezan.',
        ] + self::PRICE_MESSAGES);

        $league = new League();
        $league->name = $data['name'];
        $league->county = $data['location'];
        $date_begin = new DateTime($data['date_begin']);
        $league->date_begin = $date_begin->format('Y-m-d');
        $date_end = new DateTime($data['date_end']);
        $league->date_end = $date_end->format('Y-m-d');
        $league->link = $data['link'] ?? '';
        $league->price = $data['price'] ?? null;
        $league->type = $data['type'] == 'liga' || $data['type'] == 'Liga' ? 'league' : 'tournament';

        $league->uri = Str::slug($data['name'], '-');

        if($data['court'] && !is_numeric($data['court']['id']) && !empty($data['court']['name'])){
            $court = new Court();
            $court->name = $data['court']['name'];
            $court->link = '';
            $court->uri = Str::slug($data['court']['name']);
            $court->county = $data['location'];
            $court->save();
            
            $league->court_id = $court->id;
        } else {
            if(isset($data['court']['id']) && is_numeric($data['court']['id']))
                $league->court_id = $data['court']['id'];
            else
                $league->court_id = 1; // No court selected
        }

        if($data['series'] && !empty($data['series']['name']) && !is_numeric($data['series']['id'])){
            $series = new TournamentSeries();
            $series->name = $data['series']['name'];
            $series->uri = Str::slug($data['series']['name']);
            $series->county = $data['location'];
            $series->save();
            
            $league->tournament_series_id = $series->id;
        } else {
            if(isset($data['series']['id']) && is_numeric($data['series']['id']))
                $league->tournament_series_id = $data['series']['id'];
            else
                $league->tournament_series_id = null; // No series selected
        }

        self::saveWithPriceHistory($league);

        return redirect('/'. $league->uri);
    }

    public function getLeagueMatchesApi(Request $request, $id)
    {
        $page = $request->get('page', 1);
        $perPage = $request->get('per_page', 100);
        $sortBy = $request->get('sort_by', 'number');
        $sortDir = $request->get('sort_dir', 'desc');
        $offset = ($page - 1) * $perPage;

        $allowedSorts = ['number', 'date', 'set_score', 'county', 'winner', 'loser', 'league', 'court'];
        if (!in_array($sortBy, $allowedSorts)) {
            $sortBy = 'number';
        }
        $sortDir = $sortDir === 'asc' ? 'asc' : 'desc';

        // Get matches for the specific league using offset and limit
        $league = League::findOrFail($id);
        $matches = $league->getMatches($sortBy, $sortDir);
        
        // Manually paginate the matches since getMatches() returns an array
        $total = count($matches);
        $paginatedMatches = array_slice($matches, $offset, $perPage);
        
        return response()->json([
            'data' => $paginatedMatches,
            'current_page' => (int) $page,
            'per_page' => (int) $perPage,
            'total' => $total,
            'last_page' => ceil($total / $perPage),
            'from' => $offset + 1,
            'to' => min($offset + $perPage, $total),
        ]);
    }

}
