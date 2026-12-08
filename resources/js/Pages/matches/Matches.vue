<script setup>
import { computed, onMounted, onBeforeMount, onBeforeUnmount, ref, watch } from "vue";
import EditIcon from "@components/EditIcon.vue";
import Dropdown from '@components/Dropdown.vue';
import axios from "axios";
import bus from "vue3-eventbus";
import { usePage } from "@inertiajs/vue3";
import utils from "../../utils";

const props = defineProps({
    loadMatches: Boolean || true,
    showMessage: Object,
    propMatches: Array,
    court_id: [String, Number], // Add court_id prop
    league_id: [String, Number], // Add league_id prop
    player_id: [String, Number], // Add player_id prop
});
const categoryColorsAll = {
    1: '#8dc73f',
    2: '#38b64b',
    3: '#00a99c',
    4: '#01aef0',
    5: '#0072bb',
    6: '#92278f',
    7: '#eb008b',
    8: '#ee1d23',
    9: '#f36621',
    10: '#f7941d',
    '?': '#a1a1a1',
}
const matches = ref(props.propMatches || []);
const currentPage = ref(1);
const isLoading = ref(false);
const hasMoreData = ref(true);
const totalMatches = ref(0);
const isInitialLoading = ref(true); // Add initial loading state
const sortKey = ref('number');
const sortDir = ref('desc');

const toggleSort = (key) => {
    if (sortKey.value === key) {
        sortDir.value = sortDir.value === 'desc' ? 'asc' : 'desc';
    } else {
        sortKey.value = key;
        sortDir.value = 'desc';
    }
};

const sortOptions = [
    { id: 'number_desc', name: 'broj ▼', key: 'number', dir: 'desc' },
    { id: 'number_asc', name: 'broj ▲', key: 'number', dir: 'asc' },
    { id: 'winner_asc', name: 'pobednik A-Ž', key: 'winner', dir: 'asc' },
    { id: 'winner_desc', name: 'pobednik Ž-A', key: 'winner', dir: 'desc' },
    { id: 'loser_asc', name: 'gubitnik A-Ž', key: 'loser', dir: 'asc' },
    { id: 'loser_desc', name: 'gubitnik Ž-A', key: 'loser', dir: 'desc' },
    { id: 'set_score_desc', name: 'rezultat ▼', key: 'set_score', dir: 'desc' },
    { id: 'set_score_asc', name: 'rezultat ▲', key: 'set_score', dir: 'asc' },
    { id: 'league_asc', name: 'liga A-Ž', key: 'league', dir: 'asc' },
    { id: 'league_desc', name: 'liga Ž-A', key: 'league', dir: 'desc' },
    { id: 'court_asc', name: 'teren A-Ž', key: 'court', dir: 'asc' },
    { id: 'court_desc', name: 'teren Ž-A', key: 'court', dir: 'desc' },
    { id: 'date_desc', name: 'datum ▼', key: 'date', dir: 'desc' },
    { id: 'date_asc', name: 'datum ▲', key: 'date', dir: 'asc' },
];

const selectedSort = ref({ ...sortOptions[0] });

watch(selectedSort, (val) => {
    const option = sortOptions.find(o => o.id === val.id);
    if (option) {
        sortKey.value = option.key;
        sortDir.value = option.dir;
    }
}, { deep: true });

watch([sortKey, sortDir], () => {
    if (!props.loadMatches) return;
    matches.value = [];
    currentPage.value = 1;
    hasMoreData.value = true;
    loadInitialMatches();
});

// `window` doesn't exist during SSR; usePage().url is populated from the
// request on both server and client, so it's safe there too.
const isHome = computed(() => page.url === '/mecevi');
// Computed property to determine loading context
const isCourtSpecific = computed(() => !!props.court_id);
const isLeagueSpecific = computed(() => !!props.league_id);
const isPlayerSpecific = computed(() => !!props.player_id);

onMounted(() => {
    if (!props.loadMatches) {
        if (props.propMatches) {
            console.log("using prop matches", props.propMatches);
            matches.value = props.propMatches;
            // For prop matches, disable infinite scroll
            hasMoreData.value = false;
        }
        isInitialLoading.value = false; // Set initial loading to false when using props
        return;
    }
    console.log("loading matches");
    
    // Load first page of matches
    loadInitialMatches();
    
    bus.on('scroll', handleScroll);
});

onBeforeUnmount(() => {
    bus.off('scroll', handleScroll);
});

const loadInitialMatches = async () => {
    try {
        isInitialLoading.value = true; // Set initial loading to true
        
        // Determine API endpoint based on court_id, league_id, or player_id props
        let apiUrl;
        if (props.court_id) {
            apiUrl = `/api/court/${props.court_id}/matches?page=1&per_page=100&sort_by=${sortKey.value}&sort_dir=${sortDir.value}`;
        } else if (props.league_id) {
            apiUrl = `/api/league/${props.league_id}/matches?page=1&per_page=100&sort_by=${sortKey.value}&sort_dir=${sortDir.value}`;
        } else if (props.player_id) {
            apiUrl = `/api/player/${props.player_id}/matches?page=1&per_page=100&sort_by=${sortKey.value}&sort_dir=${sortDir.value}`;
        } else {
            apiUrl = `/api/matches?page=1&per_page=100&sort_by=${sortKey.value}&sort_dir=${sortDir.value}`;
        }
            
        const response = await axios.get(apiUrl);
        matches.value = response.data.data;
        currentPage.value = 1;
        totalMatches.value = response.data.total;
        hasMoreData.value = currentPage.value < response.data.last_page;
        
        console.log("matches", matches.value);
        console.log("total matches", totalMatches.value);
        console.log("context:", isCourtSpecific.value ? `court ${props.court_id}` : isLeagueSpecific.value ? `league ${props.league_id}` : isPlayerSpecific.value ? `player ${props.player_id}` : 'all matches');
        bus.emit("loading", false);
    } catch (error) {getDateDay
        console.error('Error loading initial matches:', error);
        bus.emit("loading", false);
    } finally {
        isInitialLoading.value = false; // Set initial loading to false when done
    }
};

const scrollPos = ref(0);

const handleScroll = (top) => {
  scrollPos.value = top;
  
  // Check if we're near the bottom and need to load more
  if (props.loadMatches && !isLoading.value && hasMoreData.value) {
    // Load more when we're 500px from the bottom
    if (utils.isNearBottom(scrollPos.value)) {
      loadMoreMatches();
    }
  }
}

const loadMoreMatches = async () => {
  if (isLoading.value || !hasMoreData.value) return;
  
  isLoading.value = true;
  
  try {
    // Determine API endpoint based on court_id, league_id, or player_id props
    let apiUrl;
    if (props.court_id) {
        apiUrl = `/api/court/${props.court_id}/matches?page=${currentPage.value + 1}&per_page=100&sort_by=${sortKey.value}&sort_dir=${sortDir.value}`;
    } else if (props.league_id) {
        apiUrl = `/api/league/${props.league_id}/matches?page=${currentPage.value + 1}&per_page=100&sort_by=${sortKey.value}&sort_dir=${sortDir.value}`;
    } else if (props.player_id) {
        apiUrl = `/api/player/${props.player_id}/matches?page=${currentPage.value + 1}&per_page=100&sort_by=${sortKey.value}&sort_dir=${sortDir.value}`;
    } else {
        apiUrl = `/api/matches?page=${currentPage.value + 1}&per_page=100&sort_by=${sortKey.value}&sort_dir=${sortDir.value}`;
    }
        
    const response = await axios.get(apiUrl);
    const newMatches = response.data.data;
    
    if (newMatches.length > 0) {
      matches.value = [...matches.value, ...newMatches];
      currentPage.value++;
      totalMatches.value = response.data.total;
      
      // Check if we have more data
      hasMoreData.value = currentPage.value < response.data.last_page;
    } else {
      hasMoreData.value = false;
    }
  } catch (error) {
    console.error('Error loading more matches:', error);
  } finally {
    isLoading.value = false;
  }
}

const topOffset = computed(() => {
    if (scrollPos.value >= 70) {
        return 160;
    } else {
        return scrollPos.value * 2;
    }
});
const formatedMatchesDesktop = computed(() => {
    let formated = matches.value.map((match, index) => {
        return {
            ...match,
            day: getDateDay(match.date),
            month: getDateMonth(match.date),
            date: new Date(match.date).getDate(),
            year: new Date(match.date).getFullYear() === new Date().getFullYear() ? null : new Date(match.date).getFullYear(),
        };
    });
    return formated;
});
const formatedMatchesMobile = computed(() => {
    let formated = matches.value.map((match, index) => {
        return {
            ...match,
            winner1_first_name: match.winner1_name.split(" ")[0],
            winner1_last_name: match.winner1_name.split(" ")[1],
            winner2_first_name: match.winner2_name ? match.winner2_name.split(" ")[0] : null,
            winner2_last_name: match.winner2_name ? match.winner2_name.split(" ")[1] : null,
            loser1_first_name: match.loser1_name.split(" ")[0],
            loser1_last_name: match.loser1_name.split(" ")[1],
            loser2_first_name: match.loser2_name ? match.loser2_name.split(" ")[0] : null,
            loser2_last_name: match.loser2_name ? match.loser2_name.split(" ")[1] : null,
            day: getDateDay(match.date),
            month: getDateMonth(match.date),
            year: new Date(match.date).getFullYear(),
            date: new Date(match.date).getDate(),
        };
    });
    return formated;
});

// Long matches (4+ sets) are split over two lines so the score doesn't overflow
function gameScoreLines(score) {
    if (!score) return [];
    const sets = score.split(',');
    if (sets.length < 4) return [score];
    const half = Math.ceil(sets.length / 2);
    return [sets.slice(0, half).join(',') + ',', sets.slice(half).join(',')];
}

function getDateDay(date) {
    let days = ["ned", "pon", "uto", "sre", "čet", "pet", "sub"];
    let day = new Date(date).getDay();

    return days[day];
}

function getDateMonth(date) {
    let months = [
        "jan",
        "feb",
        "mar",
        "apr",
        "maj",
        "jun",
        "jul",
        "avg",
        "sep",
        "okt",
        "nov",
        "dec",
    ];
    let month = new Date(date).getMonth();

    return months[month];
}

const page = usePage();
const headerStats = computed(() => page.props.headerStats);

// Helper function to generate match URI with player names
const generateMatchUri = (match) => {
    const formatName = (name) => {
        return name
            .toLowerCase()
            // Replace Serbian Latin characters
            .replace(/č/g, 'c')
            .replace(/ć/g, 'c')
            .replace(/đ/g, 'dj')
            .replace(/š/g, 's')
            .replace(/ž/g, 'z')
            // Replace other common special characters
            .replace(/[àáâãäå]/g, 'a')
            .replace(/[èéêë]/g, 'e')
            .replace(/[ìíîï]/g, 'i')
            .replace(/[òóôõö]/g, 'o')
            .replace(/[ùúûü]/g, 'u')
            .replace(/[ýÿ]/g, 'y')
            .replace(/ñ/g, 'n')
            // Remove any remaining non-alphanumeric characters except spaces
            .replace(/[^a-z0-9\s]/g, '')
            // Replace spaces with dashes
            .replace(/\s+/g, '-')
            // Remove multiple consecutive dashes
            .replace(/-+/g, '-')
            // Remove leading/trailing dashes
            .replace(/^-+|-+$/g, '');
    };

    if (match.winner2_name && match.loser2_name) {
        // Doubles match: winner1-winner2-loser1-loser2-number
        return `/mec/${formatName(match.winner1_name)}-${formatName(match.winner2_name)}-${formatName(match.loser1_name)}-${formatName(match.loser2_name)}-${match.number}`;
    } else {
        // Singles match: winner-loser-number
        return `/mec/${formatName(match.winner1_name)}-${formatName(match.loser1_name)}-${match.number}`;
    }
};

const matchesText = computed(() => {
   //check last digit of headerStats.totalMatches
   const lastDigit = headerStats.value.totalMatches % 10;
   if(headerStats.value.totalMatches === 0){
       return "Mečevi";
   }
   else if(headerStats.value.totalMatches < 5){
       return utils.formatAsThousands(headerStats.value.totalMatches) + " Meča";
   }
   else if (lastDigit === 1) {
       return utils.formatAsThousands(headerStats.value.totalMatches) + " Meč";
   } else {
       return utils.formatAsThousands(headerStats.value.totalMatches) + " Mečeva";
   }
});
</script>
<template>

    <Head v-if="isHome" title="Mečevi -" />
    <h1 v-if="isHome" class="list-title matches">{{matchesText}}</h1>
    <div class="matches-wrapper" :class="{'home': isHome, 'mobile-mb-300': isHome}">
        <div id="desktop">
            <div class="matches-header" :class="{'home': isHome}" :style="{ top: isHome ? (140 - topOffset) + 'px' : ''}">
                <div class="spacer number sortable" :class="{ active: sortKey === 'number', asc: sortKey === 'number' && sortDir === 'asc' }" @click="toggleSort('number')"><span class="sort-label">broj</span></div>
                <div class="winner sortable" :class="{ active: sortKey === 'winner', asc: sortKey === 'winner' && sortDir === 'asc' }" @click="toggleSort('winner')"><span class="sort-label">pobednik</span></div>
                <div class="loser sortable" :class="{ active: sortKey === 'loser', asc: sortKey === 'loser' && sortDir === 'asc' }" @click="toggleSort('loser')"><span class="sort-label">gubitnik</span></div>
                <div class="score sortable" :class="{ active: sortKey === 'set_score', asc: sortKey === 'set_score' && sortDir === 'asc' }" @click="toggleSort('set_score')"><span class="sort-label">rezultat</span></div>
                <div class="location sortable" :class="{ active: sortKey === 'league', asc: sortKey === 'league' && sortDir === 'asc' }" @click="toggleSort('league')"><span class="sort-label">liga ili turnir</span></div>
                <div class="location sortable" :class="{ active: sortKey === 'court', asc: sortKey === 'court' && sortDir === 'asc' }" @click="toggleSort('court')"><span class="sort-label">teren</span></div>
                <div class="location sortable" :class="{ active: sortKey === 'county', asc: sortKey === 'county' && sortDir === 'asc' }" @click="toggleSort('county')"><span class="sort-label">opština / država</span></div>
                <div class="date sortable" :class="{ active: sortKey === 'date', asc: sortKey === 'date' && sortDir === 'asc' }" @click="toggleSort('date')"><span class="sort-label">datum</span></div>
            </div>
            <div v-if="props.showMessage">
                <p v-if="props.showMessage.wins" class="message">
                    Ovaj teniser nikada nije pobedio &#128577;
                </p>
                <p v-if="props.showMessage.league" class="message league">
                    ovaj turnir nema mečeve &#128577;
                </p>
                <p v-if="props.showMessage.loses" class="message">
                    Ovaj teniser nikada nije izgubio &#128578;
                </p>
            </div>
            
            <!-- Initial loading skeleton for desktop -->
            <div v-if="isInitialLoading && props.loadMatches" class="initial-loading-skeletons">
                <div v-for="n in 8" :key="`initial-desktop-skeleton-${n}`" class="match-entry skeleton">
                    <div class="number skeleton-item"></div>
                    <div class="winner">
                        <div class="players">
                            <div class="player-1">
                                <div class="skeleton-item skeleton-name"></div>
                                <div class="category-wrapp">
                                    <span class="skeleton-item skeleton-category"></span>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="loser">
                        <div class="players">
                            <div class="player-1">
                                <div class="skeleton-item skeleton-name"></div>
                                <div class="category-wrapp">
                                    <span class="skeleton-item skeleton-category"></span>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="score">
                        <div class="skeleton-item skeleton-score"></div>
                        <div class="skeleton-item skeleton-games"></div>
                    </div>
                    <div class="location smaller-font">
                        <div class="skeleton-item skeleton-location"></div>
                    </div>
                    <div class="location smaller-font">
                        <div class="skeleton-item skeleton-location"></div>
                    </div>
                    <div class="location smaller-font">
                        <div class="skeleton-item skeleton-location"></div>
                    </div>
                    <div class="date smaller-font">
                        <div class="skeleton-item skeleton-date"></div>
                    </div>
                </div>
            </div>
            
            <div class="match-entry" v-for="(match, index) in formatedMatchesDesktop" :key="index"
                v-show="!isInitialLoading || !props.loadMatches">
                <Link :class="{child: !isHome}" prefetch="false" class="edit-btn" v-if="$page.props.auth.user" :href="`/izmeni/${match.number}`">
                <EditIcon />
                </Link>
                <div style="place-self: center;;" class="number"><Link prefetch="false" :href="'/mec/'+match.uri">{{ match.number }}</Link></div>
                <div class="winner">
                    <div class="players">
                        <div class="player-1" :class="{ 'mt-10': match.winner2_name }">
                            <a target="_blank" prefetch="false" :href="`/${match.winner1_uri}`">{{
                                match.winner1_name
                            }}</a>
                            <div class="category-wrapp">
                                <span class="diamond"
                                    :style="{ border: `1px solid ${categoryColorsAll[match.winner1_category] || 'transparent'}` }">
                                    <span
                                        class="category"
                                        :class="{ 'category-unknown': match.winner1_category == '?',[`category-${match.winner1_category}`]: match.winner1_category  }">{{ match.winner1_category }}</span>
                                </span>

                            </div>
                        </div>
                        <div v-if="match.winner2_name" class="player-2">
                            <a target="_blank" prefetch="false" :href="`/${match.winner2_uri}`">{{
                                match.winner2_name
                            }}</a>
                            <div class="category-wrapp">
                                <span class="diamond"
                                    :style="{ border: `1px solid ${categoryColorsAll[match.winner2_category] || 'transparent'}` }">
                                    <span
                                        class="category"
                                        :class="{ 'category-unknown': match.winner2_category == '?',[`category-${match.winner2_category}`]: match.winner2_category }">{{ match.winner2_category }}</span>
                                </span>

                            </div>
                        </div>
                    </div>
                </div>
                <div class="loser">
                    <div class="players">
                        <div class="player-1" :class="{ 'mt-10': match.loser2_name }">
                            <a target="_blank" prefetch="false" :href="`/${match.loser1_uri}`">{{
                                match.loser1_name
                            }}</a>
                            <div class="category-wrapp">
                                <span class="diamond"
                                    :style="{ border: `1px solid ${categoryColorsAll[match.loser1_category] || 'transparent'}` }">
                                    <span
                                        class="category"
                                        :class="{ 'category-unknown': match.loser1_category == '?',[`category-${match.loser1_category}`]: match.loser1_category }">{{ match.loser1_category }}</span>
                                
                                </span>
                                

                            </div>

                        </div>
                        <div v-if="match.loser2_name" class="player-2">
                            <a target="_blank" prefetch="false" :href="`/${match.loser2_uri}`">{{
                                match.loser2_name
                            }}</a>
                            <div class="category-wrapp">
                                <span class="diamond"
                                    :style="{ border: `1px solid ${categoryColorsAll[match.loser2_category] || 'transparent'}` }">
                                    <span
                                        class="category"
                                        :class="{ 'category-unknown': match.loser2_category == '?',[`category-${match.loser2_category}`]: match.loser2_category }">{{ match.loser2_category }}</span>
                                </span>

                            </div>
                        </div>
                    </div>
                </div>
                <div class="score">
                    <Link prefetch="false" :href="'/mec/'+match.uri">
                    {{ match.set_score }}<br /><span class="gray"><span class="game-line" v-for="(line, i) in gameScoreLines(match.game_score)" :key="i">{{ line }}</span></span>
                    </Link>
                </div>
                <div class="location smaller-font" style="padding-right: 10px;">
                    <template v-if="match.league?.uri == ''">
                        {{ match.league?.name }}
                    </template>
                    <template v-else>
                        <a target="_blank" :href="`/${match.league?.uri}`">
                            {{ match.league?.name }}
                        </a>
                    </template>
                </div>
                <div class="location smaller-font">
                    <template v-if="match.court?.id == 1">
                        {{ match.court.name }}
                    </template>
                    <template v-else>
                        <a target="_blank" :href="`/tereni/${match.court?.uri}`">
                            {{ match.court?.name }}
                        </a>
                    </template>
                </div>
                <div class="location smaller-font">{{ match.county }}</div>
                <div class="date smaller-font">
                    {{ match.day }} {{ match.date }} {{ match.month }}
                    {{ match.year }}
                </div>
            </div>
            
            <!-- Loading skeleton for desktop -->
            <div v-if="isLoading && props.loadMatches" class="loading-skeletons">
                <div v-for="n in 5" :key="`desktop-skeleton-${n}`" class="match-entry skeleton">
                    <div class="number skeleton-item"></div>
                    <div class="winner">
                        <div class="players">
                            <div class="player-1">
                                <div class="skeleton-item skeleton-name"></div>
                                <div class="category-wrapp">
                                    <span class="skeleton-item skeleton-category"></span>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="loser">
                        <div class="players">
                            <div class="player-1">
                                <div class="skeleton-item skeleton-name"></div>
                                <div class="category-wrapp">
                                    <span class="skeleton-item skeleton-category"></span>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="score">
                        <div class="skeleton-item skeleton-score"></div>
                        <div class="skeleton-item skeleton-games"></div>
                    </div>
                    <div class="location smaller-font">
                        <div class="skeleton-item skeleton-location"></div>
                    </div>
                    <div class="location smaller-font">
                        <div class="skeleton-item skeleton-location"></div>
                    </div>
                    <div class="location smaller-font">
                        <div class="skeleton-item skeleton-location"></div>
                    </div>
                    <div class="date smaller-font">
                        <div class="skeleton-item skeleton-date"></div>
                    </div>
                </div>
            </div>
            
          
        </div>
        <div id="mobile">
            <!-- <div class="mobile-sort-filter">
                <Dropdown
                    label="name"
                    :options="sortOptions"
                    :sorted="false"
                    v-model="selectedSort"
                    :multiple="false"
                    :searchable="false"
                />
            </div> -->
            <div v-if="props.showMessage">
                <p v-if="props.showMessage.wins" class="message">
                    Ovaj teniser nikada nije pobedio &#128577;
                </p>
                <p v-if="props.showMessage.loses" class="message">
                    Ovaj teniser nikada nije izgubio &#128578;
                </p>
            </div>
            
            <!-- Initial loading skeleton for mobile -->
            <div v-if="isInitialLoading && props.loadMatches" class="initial-loading-skeletons">
                <div v-for="n in 8" :key="`initial-mobile-skeleton-${n}`" class="match-entry skeleton">
                    <div class="score">
                        <div class="skeleton-item skeleton-score"></div>
                        <div class="skeleton-item skeleton-games"></div>
                    </div>
                    <div class="info">
                        <div class="info-wrapp">
                            <div class="text">
                                <div class="skeleton-item skeleton-name"></div>
                                <div class="category-wrapp">
                                    <span class="skeleton-item skeleton-category"></span>
                                </div>
                            </div>
                        </div>
                        <div class="sep">:</div>
                        <div class="info-wrapp">
                            <div class="text">
                                <div class="skeleton-item skeleton-name"></div>
                                <div class="category-wrapp">
                                    <span class="skeleton-item skeleton-category"></span>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="location">
                        <div class="skeleton-item skeleton-location"></div>
                        <div class="skeleton-item skeleton-location"></div>
                        <div class="skeleton-item skeleton-location"></div>
                    </div>
                </div>
            </div>
            
            <div class="match-entry" v-for="(match, index) in formatedMatchesMobile" :key="index"
                v-show="!isInitialLoading || !props.loadMatches">
                <Link :class="{child: !isHome}" prefetch="false" class="edit-btn" v-if="$page.props.auth.user" :href="`/izmeni/${match.number}`">
                <EditIcon />
                </Link>
                <div class="score">
                    <Link prefetch="false" :href="'/mec/'+match.uri">
                    {{ match.set_score }}
                    <br v-if="match.game_score && match.game_score !== ''" />
                    <span class="games"><template v-for="(line, i) in gameScoreLines(match.game_score)" :key="i"><br v-if="i > 0" />{{ line }}</template></span>
                    </Link>
                </div>

                <div class="info">
                    <div class="info-wrapp">
                        <div class="text">
                            <Link prefetch="false" :href="`/${match.winner1_uri}`">{{ match.winner1_first_name
                            }}<br />{{
                                match.winner1_last_name
                            }}
                            </Link>
                            
                            <div class="category-wrapp">
                                <span class="diamond"
                                    :style="{ border: `1px solid ${categoryColorsAll[match.winner1_category] || 'transparent'}` }"></span><span
                                    class="category"
                                    :class="{ 'category-unknown': match.winner1_category == '?' ,[`category-${match.winner1_category}`]: match.winner1_category }">{{ match.winner1_category }}</span>

                            </div>
                        </div>

                        <div class="text" style="margin-top: 20px;"  v-if="match.winner2_name">
                            <Link prefetch="false" :href="`/${match.winner2_uri}`">{{ match.winner2_first_name
                            }}<br />{{
                                match.winner2_last_name
                            }}

</Link>
<div class="category-wrapp">
    <span class="diamond"
        :style="{ border: `1px solid ${categoryColorsAll[match.winner2_category] || 'transparent'}` }"></span><span
        class="category"
        :class="{ 'category-unknown': match.winner2_category == '?' ,[`category-${match.winner2_category}`]: match.winner2_category }">{{ match.winner2_category }}</span>

</div>

                        </div>
                    </div>

                    <div class="sep">:</div>

                    <div class="info-wrapp">
                        <div class="text">
                            <Link prefetch="false" :href="`/${match.loser1_uri}`">{{ match.loser1_first_name }}<br />{{
                                match.loser1_last_name
                            }}
                            
                          
                        </Link>
                          <div class="category-wrapp">
                                <span class="diamond"
                                    :style="{ border: `1px solid ${categoryColorsAll[match.loser1_category] || 'transparent'}` }"></span><span
                                    class="category"
                                    :class="{ 'category-unknown': match.loser1_category == '?' ,[`category-${match.loser1_category}`]: match.loser1_category }">{{ match.loser1_category }}</span>

                            </div>
                        </div>

                        <div class="text" v-if="match.loser2_name" style="margin-top: 20px;">
                            <Link prefetch="false" :href="`/${match.loser2_uri}`">{{ match.loser2_first_name }}<br />{{
                                match.loser2_last_name
                            }}</Link>
                              <div class="category-wrapp">
                                <span class="diamond"
                                    :style="{ border: `1px solid ${categoryColorsAll[match.loser2_category] || 'transparent'}` }"></span><span
                                    class="category"
                                    :class="{ 'category-unknown': match.loser2_category == '?' ,[`category-${match.loser2_category}`]: match.loser2_category }">{{ match.loser2_category }}</span>

                            </div>
                        </div>
                    </div>
                </div>

                <div class="location">
                    <span v-if="match.league?.uri !== ''">
                        <a class="league" target="_blank" :href="`/${match.league?.uri}`">{{
                            match.league?.name
                            }}</a>
                    </span>
                    <span class="placeholder" v-else>
                        {{ match.league?.name }}
                    </span>
                   
                    <br />
                    <span v-if="match.court?.id > 1">
                        <Link class="court" target="_blank" :href="`/tereni/${match.court?.uri}`">{{
                            match.court.name
                            }}</Link>
                    </span>
                    <br />
                    {{ match.county }}
                    <br />

                    {{ match.day }} {{ match.date }} {{ match.month }}
                    {{ match.year }}
                    <br />
                    <Link prefetch="false" :href="'/mec/'+match.uri">
                        {{ match.number || matches.length - index }}
                    </Link>
                </div>
            </div>
            
            <!-- Loading skeleton for mobile -->
            <div v-if="isLoading && props.loadMatches" class="loading-skeletons">
                <div v-for="n in 5" :key="`mobile-skeleton-${n}`" class="match-entry skeleton">
                    <div class="score">
                        <div class="skeleton-item skeleton-score"></div>
                        <div class="skeleton-item skeleton-games"></div>
                    </div>
                    <div class="info">
                        <div class="info-wrapp">
                            <div class="text">
                                <div class="skeleton-item skeleton-name"></div>
                                <div class="category-wrapp">
                                    <span class="skeleton-item skeleton-category"></span>
                                </div>
                            </div>
                        </div>
                        <div class="sep">:</div>
                        <div class="info-wrapp">
                            <div class="text">
                                <div class="skeleton-item skeleton-name"></div>
                                <div class="category-wrapp">
                                    <span class="skeleton-item skeleton-category"></span>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="location">
                        <div class="skeleton-item skeleton-location"></div>
                        <div class="skeleton-item skeleton-location"></div>
                        <div class="skeleton-item skeleton-location"></div>
                    </div>
                </div>
            </div>
            
         
        </div>
    </div>
</template>

<style scoped>
.loading-indicator {
    text-align: center;
    padding: 20px;
    color: #666;
    font-style: italic;
}

.no-more-data {
    text-align: center;
    margin-top: 30px;
    padding: 20px;
    padding-bottom: 0;;
    color: black;
    text-transform: lowercase;
    font-size: 14px;
}

/* Skeleton Loading Styles */
.skeleton-item {
    background: linear-gradient(90deg, #f0f0f0 25%, #e0e0e0 50%, #f0f0f0 75%);
    background-size: 200% 100%;
    animation: loading 1.5s infinite;
    border-radius: 4px;
}

@keyframes loading {
    0% {
        background-position: 200% 0;
    }
    100% {
        background-position: -200% 0;
    }
}

.match-entry.skeleton {
    opacity: 0.7;
    pointer-events: none;
}

.match-entry.skeleton .skeleton-item {
    color: transparent;
}

/* Desktop skeleton dimensions */
#desktop .skeleton-name {
    height: 16px;
    width: 120px;
    margin-bottom: 4px;
}

#desktop .skeleton-category {
    height: 12px;
    width: 20px;
    display: inline-block;
    margin-left: 4px;
}

#desktop .skeleton-score {
    height: 16px;
    width: 60px;
    margin-bottom: 4px;
}

#desktop .skeleton-games {
    height: 12px;
    width: 80px;
}

#desktop .skeleton-date {
    height: 14px;
    width: 100px;
}

#desktop .skeleton-location {
    height: 14px;
    width: 90px;
}

#desktop .number.skeleton-item {
    height: 20px;
    width: 40px;
}

/* Mobile skeleton dimensions */
#mobile .skeleton-name {
    height: 14px;
    width: 80px;
    margin-bottom: 4px;
}

#mobile .skeleton-category {
    height: 10px;
    width: 16px;
    display: inline-block;
    margin-left: 2px;
}

#mobile .skeleton-score {
    height: 18px;
    width: 50px;
    margin-bottom: 4px;
}

#mobile .skeleton-games {
    height: 12px;
    width: 60px;
}

#mobile .skeleton-location {
    height: 12px;
    width: 100px;
    margin-bottom: 2px;
}

/* Ensure skeleton items maintain layout structure */
.skeleton .category-wrapp {
    display: flex;
    align-items: center;
    margin: 4px 0;
}

.skeleton .players {
    display: flex;
    flex-direction: column;
    gap: 8px;
}

.skeleton .info {
    display: flex;
    align-items: center;
    gap: 10px;
}

.skeleton .info-wrapp {
    flex: 1;
}

.skeleton .sep {
    font-size: 20px;
    color: #ccc;
}

.loading-skeletons {
    opacity: 0.8;
}

.initial-loading-skeletons {
    opacity: 0.8;
}

.initial-loading-skeletons .match-entry {
    margin-bottom: 20px;
}

/* Enhanced skeleton animation for initial load */
.initial-loading-skeletons .skeleton-item {
    background: linear-gradient(90deg, #f0f0f0 25%, #e0e0e0 50%, #f0f0f0 75%);
    background-size: 200% 100%;
    animation: loading 1.2s infinite ease-in-out;
}

@keyframes loading {
    0% {
        background-position: 200% 0;
    }
    100% {
        background-position: -200% 0;
    }
}

.sortable {
    cursor: pointer;
    user-select: none;
    white-space: nowrap;
    /* Only the label and its arrow are clickable, not the empty space of the column */
    pointer-events: none;
    > *,
    &::after {
        pointer-events: auto;
    }
    &::before {
        content: '▼';
        font-size: 10px;
        margin-right: 4px;
        visibility: hidden;
    }
    &::after {
        content: '▼';
        font-size: 10px;
        margin-left: 4px;
        visibility: hidden;
    }
    &.active {
        color: #ec008c;
        &::after {
            visibility: visible;
            content: '▼';
        }
        &.asc::after {
            content: '▲';
        }
    }
    /* After .active, so hovering the active header turns it blue too */
    &:hover {
        color: #00aeef;
    }
}
.winner.sortable::before,
.loser.sortable::before {
    content: none;
}

/* .mobile-sort-filter {
    display: none;
    padding: 0 20px;
    max-width: 400px;
    margin: 20px auto 50px;
}

@media only screen and (max-width: 1200px) {
    .mobile-sort-filter {
        display: block;
    }
    .match-entry{
           &:first-of-type{
            border-top: 2px solid #e2e0e1 !important;
            }

    }
} */
</style>
