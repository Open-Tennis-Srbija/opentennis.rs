@php
    $statusLabel = [
        'blocked' => 'Sajt ne dozvoljava automatsko čitanje.',
        'error' => 'Došlo je do greške pri čitanju sajta.',
        'not_configured' => 'Automatsko čitanje još nije uključeno.',
    ];
    $maxListed = 10; // matches and new players listed per site; the rest are counted
@endphp
<h2>Automatski prikupljeni podaci</h2>
<p>
    Dodato: <b>{{ $totals['matches'] }}</b> mečeva, <b>{{ $totals['events'] }}</b> turnira/liga,
    <b>{{ $totals['courts'] }}</b> terena, <b>{{ $totals['players'] }}</b> novih igrača.<br>
    Preskočeno kao duplikat: {{ $totals['duplicates'] }}.
    Preskočeno jer je meč igran van Srbije i nijedan igrač nije iz Srbije: {{ $totals['not_serbian'] }}.
</p>

<h3>Šta je dodato i odakle</h3>
@forelse($groups['added'] as $s)
    <h4 style="margin-bottom:4px"><a href="{{ $s['url'] }}">{{ $s['label'] }}</a></h4>
    <p style="margin-top:0;color:#555">
        {{ count($s['matches']) }} mečeva, {{ count($s['events']) }} turnira/liga, {{ count($s['courts']) }} terena,
        {{ count($s['players']) }} igrača · duplikata: {{ $s['duplicates'] }} · van Srbije bez igrača iz Srbije: {{ $s['not_serbian'] }}
    </p>

    @if($s['events'])
        <p><b>Novi turniri i lige:</b></p>
        <ul>
            @foreach($s['events'] as $e)
                <li>
                    @if($e['url'])<a href="{{ $e['url'] }}">{{ $e['name'] }}</a>@else{{ $e['name'] }}@endif
                    ({{ $e['type'] === 'league' ? 'liga' : 'turnir' }}, {{ \App\Mail\CollectorReport::date($e['date']) }}@if($e['county']), {{ $e['county'] }}@endif)
                    @if($e['source_url']) – <a href="{{ $e['source_url'] }}">izvor</a>@endif
                </li>
            @endforeach
        </ul>
    @endif

    @if($s['matches'])
        <p><b>Novi mečevi:</b></p>
        <ul>
            @foreach(array_slice($s['matches'], 0, $maxListed) as $m)
                <li>
                    {{ \App\Mail\CollectorReport::date($m['date']) }} · {{ $m['event'] }} ·
                    @if($m['url'])<a href="{{ $m['url'] }}">{{ $m['text'] }}</a>@else{{ $m['text'] }}@endif
                    @if($m['source_url']) – <a href="{{ $m['source_url'] }}">izvor</a>@endif
                </li>
            @endforeach
            @if(count($s['matches']) > $maxListed)
                <li>… i još {{ count($s['matches']) - $maxListed }} mečeva.</li>
            @endif
        </ul>
    @endif

    @if($s['courts'])
        <p><b>Novi tereni:</b>
            @foreach($s['courts'] as $c)<a href="{{ $c['url'] }}">{{ $c['name'] }}</a>@if(!$loop->last), @endif @endforeach
        </p>
    @endif

    @if($s['players'])
        <p><b>Novi igrači</b> (proverite da već ne postoje pod drugim imenom):</p>
        <ul>
            @foreach(array_slice($s['players'], 0, $maxListed) as $p)
                <li><a href="{{ $p['url'] }}">{{ $p['name'] }}</a></li>
            @endforeach
            @if(count($s['players']) > $maxListed)
                <li>… i još {{ count($s['players']) - $maxListed }} igrača.</li>
            @endif
        </ul>
    @endif

    @if($s['notes'])
        <p style="color:#555"><small>{{ implode(' ', $s['notes']) }}</small></p>
    @endif

    @if($s['errors'])
        <p style="color:#a00">{{ count($s['errors']) }} stavki sa ovog sajta nije bilo moguće upisati. Detalji su u logu servera.</p>
    @endif
@empty
    <p>Ništa.</p>
@endforelse

@if(! empty($categories))
    <h3>Automatski određene kategorije</h3>
    <p style="margin-top:0;color:#555">
        10 – igrač je na ATP ili WTA listi · 9 – igrao je seniorski ITF ili profesionalni turnir · 8 – igrao je juniorski ITF turnir.
        Kategorija se samo povećava, nikad ne smanjuje.
    </p>
    <ul>
        @foreach(array_slice($categories, 0, $maxListed) as $c)
            <li><a href="{{ url('/' . $c['uri']) }}">{{ $c['name'] }}</a>: {{ $c['old'] }} → <b>{{ $c['new'] }}</b></li>
        @endforeach
        @if(count($categories) > $maxListed)
            <li>… i još {{ count($categories) - $maxListed }} igrača.</li>
        @endif
    </ul>
@endif

<h3>Sajtovi bez novih rezultata</h3>
@if($groups['nothing'])
    <ul>
        @foreach($groups['nothing'] as $s)
            <li>
                <a href="{{ $s['url'] }}">{{ $s['label'] }}</a> –
                @if($s['found'] === 0 && $s['not_serbian'] === 0)
                    nema rezultata
                @elseif($s['found'] === 0)
                    nema mečeva u Srbiji ni sa igračima iz Srbije (pregledano i preskočeno: {{ $s['not_serbian'] }})
                @else
                    nađeno {{ $s['found'] }}, sve već postoji (duplikata: {{ $s['duplicates'] }}, van Srbije bez igrača iz Srbije: {{ $s['not_serbian'] }})
                @endif
                @if($s['notes']) <br><small>{{ implode(' ', $s['notes']) }}</small>@endif
            </li>
        @endforeach
    </ul>
@else
    <p>Nema.</p>
@endif

@if($groups['failed'])
    <h3>Sajtovi koji nisu mogli da se pročitaju</h3>
    <ul>
        @foreach($groups['failed'] as $s)
            <li><a href="{{ $s['url'] }}">{{ $s['label'] }}</a> – {{ $s['message'] ?: ($statusLabel[$s['status']] ?? '') }}</li>
        @endforeach
    </ul>
@endif

<p style="color:#777;font-size:12px">
    Pokretanje #{{ $runId }}. Mečevi se dodaju samo ako je bar jedan igrač iz Srbije.
    Duplikat = isti igrači, isti rezultat i isti datum (±1 dan, jer sajtovi u različitim vremenskim zonama
    ponekad beleže susedni dan), u istom turniru ili pod drugim nazivom istog turnira. Postojeći turniri,
    tereni i igrači se ne prave ponovo.<br>
    Ako je nešto pogrešno dodato, administrator može da poništi ceo ovaj unos (pokretanje br. {{ $runId }}).
</p>
