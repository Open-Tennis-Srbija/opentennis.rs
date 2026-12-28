<!DOCTYPE html>
<html lang="sr">
  <head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0" />
    {{-- Google Search needs a >=48px icon and picks the opaque PNG; browser tabs
         (16/32px) pick the transparent .ico by size. --}}
    <link rel="icon" type="image/png" sizes="48x48" href="{{ asset('/favicon-48x48.png') }}">
    <link rel="icon" type="image/x-icon" sizes="16x16 32x32" href="{{ asset('/favicon.ico') }}">
    
    <title inertia>{{ $page['props']['seo']['title'] ?? config('seo.defaults.title') }}</title>

    <!-- SEO Meta Tags -->
    <meta name="description" content="{{ $page['props']['seo']['description'] ?? config('seo.defaults.description') }}" />
    <meta name="keywords" content="{{ $page['props']['seo']['keywords'] ?? config('seo.defaults.keywords') }}" />
    <meta name="author" content="{{ config('seo.defaults.author') }}" />
    <meta name="robots" content="{{ $page['props']['seo']['robots'] ?? 'index,follow' }}" />
    <meta name="language" content="Serbian" />
    
    <!-- Language Tags -->
    <meta http-equiv="content-language" content="sr">
    <link rel="alternate" hreflang="sr" href="{{ \App\Helpers\SEOHelper::canonicalUrl() }}" />
    <link rel="alternate" hreflang="x-default" href="{{ \App\Helpers\SEOHelper::canonicalUrl() }}" />
    
    <!-- Canonical Tag -->
    <link rel="canonical" href="{{ $page['props']['seo']['canonical'] ?? \App\Helpers\SEOHelper::canonicalUrl() }}" />
    
    
      <!-- Dynamic Twitter Card Meta Tags -->
      <meta name="twitter:card" content="summary_large_image"/>
      <meta name="twitter:title" content="{{ $page['props']['seo']['title'] ?? config('seo.defaults.title') }}"/>
      <meta name="twitter:description" content="{{ $page['props']['seo']['description'] ?? config('seo.defaults.description') }}"/>
      <!-- Default/dynamic twitter image (ots-social-media-share.png) -->
      <meta name="twitter:image" content="{{ $page['props']['seo']['og_image'] ?? asset('/ots-social-media-share.png') }}"/>
      <meta name="twitter:image:alt" content="open tennis srbija"/>
      <meta name="twitter:site" content="@opentennis"/>
      
      <!-- Dynamic Open Graph data -->
      <meta property="og:type" content="website"/>
      <meta property="og:locale" content="{{ config('seo.defaults.locale') }}"/>
      <meta property="og:url" content="{{ $page['props']['seo']['canonical'] ?? \App\Helpers\SEOHelper::canonicalUrl() }}"/>
      <meta property="og:title" content="{{ $page['props']['seo']['title'] ?? config('seo.defaults.title') }}"/>
      <!-- Default/dynamic og:image (ots-social-media-share.png) -->
      <meta property="og:image" content="{{ $page['props']['seo']['og_image'] ?? asset('/ots-social-media-share.png') }}"/>
      <meta property="og:description" content="{{ $page['props']['seo']['description'] ?? config('seo.defaults.description') }}"/>
      <meta property="og:image:width" content="900"/>
      <meta property="og:image:height" content="450"/>
      <meta property="og:site_name" content="Open Tennis Srbija"/>
    
    <!-- Structured Data JSON-LD -->
    @if(isset($page['props']['seo']['schema']))
      @foreach($page['props']['seo']['schema'] as $schema)
        <script type="application/ld+json">{!! json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
      @endforeach
    @else
      <!-- Default Organization Schema -->
      <script type="application/ld+json">
      {
        "@@context": "https://schema.org",
        "@@type": "SportsOrganization", 
        "name": "Open Tennis Srbija",
        "alternateName": "Srpska Tenis Liga",
        "url": "{{ url('/') }}",
        "logo": "{{ asset('/ots-logo.png') }}",
        "sport": "Tennis",
        "areaServed": {
          "@@type": "Country",
          "name": "Serbia"
        },
        "contactPoint": {
          "@@type": "ContactPoint",
          "contactType": "customer service",
          "areaServed": "RS",
          "availableLanguage": "Serbian"
        }
      }
      </script>
    @endif
    
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/nprogress/0.2.0/nprogress.min.css" />
    {{-- Header and button fonts (menu, logo text, DODAJ MEČ, promo popup): start downloading
         them now instead of after the app CSS asks for them. --}}
    @php $buttonFontUrl = \Illuminate\Support\Facades\Vite::asset('resources/fonts/HelveticaNeueLTProBdEx.woff'); @endphp
    <link rel="preload" href="{{ $buttonFontUrl }}" as="font" type="font/woff" crossorigin>
    <link rel="preload" href="{{ \Illuminate\Support\Facades\Vite::asset('resources/fonts/helvetica-neue-55/Helvetica-Neue-LT-Pro-53-Extended.otf') }}" as="font" type="font/otf" crossorigin>
    <!-- Google tag (gtag.js) -->
    @php $gaId = env('GOOGLE_ANALYTICS_ID'); @endphp
    @if($gaId)
    <script async src="https://www.googletagmanager.com/gtag/js?id={{ $gaId }}"></script>
    <script>
      window.dataLayer = window.dataLayer || [];
      function gtag(){dataLayer.push(arguments);}
      gtag('js', new Date());
    
      gtag('config', '{{ $gaId }}');
    </script>
    @endif
    {{-- Rendered by Blade, outside the Vue SSR bundle, so it is SSR-safe. --}}
    @php $first1000Key = config('services.first1000.embed_key'); @endphp
    @if($first1000Key)
    <script src="{{ config('services.first1000.embed_src') }}" data-key="{{ $first1000Key }}" 
    data-offset-top="50" 
    data-offset-top-mobile="50" 
    data-mobile-breakpoint="800" 
    data-z-index="100" 
    data-placeholder="Pitaj OTS AI" 
    data-placeholder-mobile="Pitaj OTS AI" 
    data-offset-bottom-mobile="0"
    data-button-style="arrow"
    data-lang="sr"
    async></script>
    @endif
    @inertiaHead
  </head>
  <body>
    @vite('resources/js/app.js')
    @inertia
    @routes

    {{-- Turned off, kept for the next promo: put in the new text and set this to true. --}}
    @php $promoPopupEnabled = false; @endphp
    @if($promoPopupEnabled)
    {{-- Donation promo popup: once per visit. The visit lasts while at least one tab of
         the site is open; closing them all and coming back shows it again (see the script
         below). Lives outside #app, so Inertia page changes never touch it. --}}
    <div id="promo-popup" role="dialog" aria-modal="true" aria-labelledby="promo-popup-text" data-nosnippet hidden>
      <div class="promo-popup__body" id="promo-popup-text">
        <p>Poštovani teniseri,</p>
        <p>usled katastrofe u Bariču stradao je i <a href="/tereni/umka" target="_blank" rel="noopener">TK Umka</a>.</p>
        <p>Molimo vas za donaciju u skladu sa mogućnostima.</p>
        <p>Hvala.</p>
        <p class="promo-popup__account">160-5100101563564-72</p>
        <p>Aleksej Radović, Lipik 2, Umka</p>
      </div>
      <button type="button" class="promo-popup__close" data-promo-close>Zatvori</button>
    </div>
    <style>
      /* Same face as _fonts.scss, declared here so the popup doesn't wait for the app CSS. */
      @font-face {
        font-family: "Helvetica Neue";
        src: url('{{ $buttonFontUrl }}') format('woff');
      }
      /* Fills the screen below the 50px header bar. z-index 99 keeps it under the AI widget
         (data-z-index 100 above) and the header and its menus (101-102, _header.scss), so
         they all stay visible and usable; the logo hanging below the bar overlaps the top
         padding. The bottom padding lifts Zatvori above the AI: its input bar is 90px tall,
         centred at the bottom above 800px wide (data-mobile-breakpoint); below that it is a
         72px round button in the bottom right corner. */
      #promo-popup {
        position: fixed; top: 50px; right: 0; bottom: 0; left: 0; z-index: 99;
        display: flex; flex-direction: column; align-items: center; overflow-y: auto;
        box-sizing: border-box; padding: 50px 24px 114px;
        background: #fff;
        text-align: center; color: #222;
      }
      #promo-popup[hidden] { display: none; }
      /* Text and button centred as one block by the auto margins (body's top, button's
         bottom), which drop to 0 when it doesn't fit, so a short screen scrolls instead of
         cutting off the top. */
      .promo-popup__body {
        margin-top: auto; display: flex; flex-direction: column;
        max-width: 640px; font-size: 1.25rem; line-height: 1.5;
        gap: 1.5em; /* one empty line between every block, whatever its own font size */
      }
      .promo-popup__body p { margin: 0; }
      .promo-popup__body a { color: #ec008c; text-decoration: none; }
      .promo-popup__account { font-weight: 700; font-size: 1.4rem; letter-spacing: .03em; }
      /* Size and type of the home page "DODAJ MEČ" .hero-button (_home.scss), colours of the
         gray tournaments .view-btn (_tournaments.scss). 60px above it: twice the gap between
         the text blocks. */
      .promo-popup__close {
        width: 500px; max-width: 100%; height: 50px; padding: 0; margin: 60px 0 auto; flex-shrink: 0;
        border: 0; border-radius: 0; cursor: pointer;
        background-color: #f0f0f0; color: #666;
        font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif;
        font-size: 19px; font-weight: bold; text-transform: uppercase; letter-spacing: 1px;
        transition: background-color 0.2s, color 0.2s;
      }
      .promo-popup__close:hover { background-color: #00aeef; color: #fff; }
      @media only screen and (max-width: 800px) {
        #promo-popup { padding-bottom: 88px; }
      }
      @media only screen and (max-width: 768px) {
        .promo-popup__body { font-size: 1rem; }
        .promo-popup__account { font-size: 1.15rem; }
        .promo-popup__close { padding-top: 3px; font-size: 16px; margin-top: 48px; } /* 2x the 24px gap */
      }
      /* This font reports its height differently on Linux and Windows, so the text sits off
         centre on some systems. Trimming the line to the capitals (the label is uppercase)
         centres the letters themselves; browsers without text-box keep the old behaviour. */
      @supports (text-box: trim-both cap alphabetic) {
        .promo-popup__close { text-box: trim-both cap alphabetic; padding-top: 0; }
      }
    </style>
    <script>
      (function () {
        var popup = document.getElementById('promo-popup');
        if (!popup) return;

        // A visit lasts while at least one tab of the site is open. Each tab keeps a
        // heartbeat in localStorage (shared by all tabs) and removes it when it closes; a
        // page that finds no other live tab starts a new visit, which shows the popup again.
        // Reloads and full page loads in the same tab carry on the visit: the tab notes in
        // sessionStorage (its own) when it left, and a page loaded within seconds of that is
        // the same tab moving on. A tab that crashed without removing its heartbeat stops
        // counting once the heartbeat is 2 minutes old (background tabs beat about once a
        // minute at worst). Without localStorage (blocked, private modes) it shows every page.
        var TABS = 'promo_popup_tabs', SEEN = 'promo_popup_seen', LEFT = 'promo_popup_left';
        var STALE = 120000, BEAT = 5000, CARRY_ON = 10000;
        var tabId = Date.now().toString(36) + Math.random().toString(36).slice(2);
        var seen = false;
        try {
          var readTabs = function () {
            try { return JSON.parse(localStorage.getItem(TABS)) || {}; } catch (e) { return {}; }
          };
          var beat = function (remove) {
            var tabs = readTabs(), now = Date.now();
            for (var id in tabs) if (now - tabs[id] > STALE) delete tabs[id];
            if (remove) delete tabs[tabId]; else tabs[tabId] = now;
            localStorage.setItem(TABS, JSON.stringify(tabs));
          };
          var left = +sessionStorage.getItem(LEFT) || 0;
          sessionStorage.removeItem(LEFT);
          var tabs = readTabs(), now = Date.now(), live = now - left < CARRY_ON;
          for (var id in tabs) if (now - tabs[id] <= STALE) live = true;
          if (!live) localStorage.removeItem(SEEN);
          seen = localStorage.getItem(SEEN) === '1';
          beat();
          setInterval(beat, BEAT);
          window.addEventListener('pagehide', function () {
            beat(true);
            sessionStorage.setItem(LEFT, String(Date.now()));
          });
          // Back/forward cache: the page comes back without loading again
          window.addEventListener('pageshow', function (e) {
            if (e.persisted) { sessionStorage.removeItem(LEFT); beat(); }
          });
          // Closed in another tab: close it here too
          window.addEventListener('storage', function (e) {
            if (e.key === SEEN && e.newValue === '1' && !popup.hidden) close(true);
          });
        } catch (e) {}
        if (seen) return;

        var shown = false;
        function close(fromOtherTab) {
          if (fromOtherTab !== true) {
            try { localStorage.setItem(SEEN, '1'); } catch (e) {}
          }
          popup.hidden = true;
          document.documentElement.style.overflow = '';
          document.removeEventListener('keydown', onKey);
        }
        function onKey(e) { if (e.key === 'Escape') close(); }
        popup.querySelectorAll('[data-promo-close]').forEach(function (b) { b.addEventListener('click', close); });
        function show() {
          if (shown) return; // font and timeout both call this; never reopen after close
          shown = true;
          try { if (localStorage.getItem(SEEN) === '1') return; } catch (e) {} // closed in another tab meanwhile
          document.addEventListener('keydown', onKey);
          document.documentElement.style.overflow = 'hidden';
          popup.hidden = false;
        }
        // Show it only once the page around it is finished: the header drawn by the Vue app
        // with its CSS applied (the bar turns sticky), then the fonts the header and the
        // button use loaded. Otherwise the popup appears first and the header and fonts pop
        // in after it. Never wait more than 8 s (a cold dev load can take a while).
        setTimeout(show, 8000);
        (function waitForHeader() {
          if (shown) return;
          var bar = document.querySelector('.header-wrapper .links-wrapper');
          if (!bar || getComputedStyle(bar).position !== 'sticky') {
            requestAnimationFrame(waitForHeader);
            return;
          }
          if (!document.fonts || !document.fonts.load) return show();
          // Ask for each font the header uses by name: on an empty cache they haven't started
          // downloading yet, so document.fonts.ready alone would say "done" too early.
          var fonts = { 'bold 19px "Helvetica Neue"': true };
          [bar].concat([].slice.call(document.querySelectorAll('.header-wrapper *'))).forEach(function (el) {
            var cs = getComputedStyle(el);
            fonts[cs.fontStyle + ' ' + cs.fontWeight + ' 16px ' + cs.fontFamily] = true;
          });
          Promise.all(Object.keys(fonts).map(function (f) { return document.fonts.load(f); }))
            .then(function () { return document.fonts.ready; })
            .then(function () { requestAnimationFrame(show); }, show);
        })();
      })();
    </script>
    @endif
</body>
</html>