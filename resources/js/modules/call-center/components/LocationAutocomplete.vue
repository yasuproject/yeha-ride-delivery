<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { ChevronDown, Clock3, Loader2, MapPin, Star, X } from 'lucide-vue-next';
import { callCenterService } from '@/modules/call-center/services/callCenterService';

const props = defineProps({
  id: { type: String, required: true },
  label: { type: String, required: true },
  placeholder: { type: String, default: 'Search Mekelle place' },
  modelValue: { type: Object, default: null }, // { name, nameTig?, lat, lng, placeId? }
  badge: { type: String, default: 'P' }, // 'P' | 'D'
  tone: { type: String, default: 'emerald' }, // 'emerald' | 'red'
  near: { type: Object, default: null }, // { lat, lng }
  error: { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue', 'clear']);

const HISTORY_KEY = 'yeha_call_center_place_history_v1';
const HISTORY_LIMIT = 40;

const query = ref(props.modelValue?.name || '');
const open = ref(false);
const loading = ref(false);
const results = ref([]);
const highlightedIndex = ref(-1);
const containerRef = ref(null);
const showQuickPicks = ref(false);
const quickLoading = ref(false);
const quickSuggested = ref([]);
const placeHistory = ref(loadPlaceHistory());

let debounceTimer = null;
let searchSeq = 0;
let quickSeq = 0;

const badgeClass = computed(() =>
  props.tone === 'red'
    ? 'bg-red-600 text-white'
    : 'bg-emerald-600 text-white'
);



const listboxId = computed(() => `${props.id}-listbox`);

const recentPlaces = computed(() => {
  return [...placeHistory.value]
    .sort((a, b) => (b.lastUsedAt || 0) - (a.lastUsedAt || 0))
    .slice(0, 5);
});

const mostUsedPlaces = computed(() => {
  const recentIds = new Set(recentPlaces.value.map(placeKey));
  return [...placeHistory.value]
    .sort((a, b) => (b.count || 0) - (a.count || 0) || (b.lastUsedAt || 0) - (a.lastUsedAt || 0))
    .filter((p) => !recentIds.has(placeKey(p)))
    .slice(0, 5);
});

const suggestedPlaces = computed(() => {
  const known = new Set([...recentPlaces.value, ...mostUsedPlaces.value].map(placeKey));
  return quickSuggested.value.filter((p) => !known.has(placeKey(p))).slice(0, 6);
});

const hasQuickPicks = computed(() => recentPlaces.value.length > 0 || mostUsedPlaces.value.length > 0 || suggestedPlaces.value.length > 0);

watch(
  () => props.modelValue,
  (val) => {
    query.value = val?.name || '';
  },
  { deep: true }
);

function placeKey(place) {
  if (!place) return '';
  const id = place.placeId ?? place.id;
  if (id !== null && id !== undefined && String(id) !== '') return `id:${id}`;
  const name = String(place.name || '').trim().toLowerCase();
  const lat = Number(place.lat ?? place.latitude);
  const lng = Number(place.lng ?? place.longitude);
  if (Number.isFinite(lat) && Number.isFinite(lng)) return `geo:${name}:${lat.toFixed(5)}:${lng.toFixed(5)}`;
  return `name:${name}`;
}

function normalizePlace(place) {
  return {
    id: place.placeId ?? place.id ?? null,
    placeId: place.placeId ?? place.id ?? null,
    name: String(place.name || '').trim(),
    nameTig: place.nameTig || null,
    lat: Number(place.lat ?? place.latitude),
    lng: Number(place.lng ?? place.longitude),
    category: place.category || null,
  };
}

function loadPlaceHistory() {
  if (typeof window === 'undefined') return [];
  try {
    const raw = window.localStorage.getItem(HISTORY_KEY);
    const parsed = raw ? JSON.parse(raw) : [];
    if (!Array.isArray(parsed)) return [];
    return parsed
      .map((p) => ({
        ...normalizePlace(p),
        count: Math.max(1, Number(p?.count || 1)),
        lastUsedAt: Number(p?.lastUsedAt || 0),
      }))
      .filter((p) => p.name && Number.isFinite(p.lat) && Number.isFinite(p.lng));
  } catch {
    return [];
  }
}

function savePlaceHistory(items) {
  placeHistory.value = items;
  if (typeof window === 'undefined') return;
  try {
    window.localStorage.setItem(HISTORY_KEY, JSON.stringify(items.slice(0, HISTORY_LIMIT)));
  } catch {
    // ignore storage quota/private mode
  }
}

function rememberPlace(place) {
  const normalized = normalizePlace(place);
  if (!normalized.name || !Number.isFinite(normalized.lat) || !Number.isFinite(normalized.lng)) return;
  const key = placeKey(normalized);
  const now = Date.now();
  const existing = placeHistory.value.find((p) => placeKey(p) === key);
  const next = [
    {
      ...normalized,
      count: (existing?.count || 0) + 1,
      lastUsedAt: now,
    },
    ...placeHistory.value.filter((p) => placeKey(p) !== key),
  ]
    .sort((a, b) => (b.lastUsedAt || 0) - (a.lastUsedAt || 0))
    .slice(0, HISTORY_LIMIT);
  savePlaceHistory(next);
}

async function loadQuickSuggested() {
  const seq = ++quickSeq;
  quickLoading.value = true;
  try {
    const items = await callCenterService.searchPlaces('', {
      perPage: 8,
      lat: props.near?.lat,
      lng: props.near?.lng,
    });
    if (seq !== quickSeq) return;
    quickSuggested.value = (items || []).map(normalizePlace).filter((p) => p.name && Number.isFinite(p.lat) && Number.isFinite(p.lng));
  } catch {
    if (seq !== quickSeq) return;
    quickSuggested.value = [];
  } finally {
    if (seq === quickSeq) quickLoading.value = false;
  }
}

async function toggleQuickPicks() {
  showQuickPicks.value = !showQuickPicks.value;
  if (showQuickPicks.value && quickSuggested.value.length === 0 && !quickLoading.value) {
    await loadQuickSuggested();
  }
}

async function runSearch(term) {
  const seq = ++searchSeq;
  loading.value = true;
  try {
    const items = await callCenterService.searchPlaces(term, {
      perPage: 10,
      lat: props.near?.lat,
      lng: props.near?.lng,
    });
    if (seq !== searchSeq) return;
    results.value = items;
    highlightedIndex.value = items.length > 0 ? 0 : -1;
  } catch {
    if (seq !== searchSeq) return;
    results.value = [];
  } finally {
    if (seq === searchSeq) loading.value = false;
  }
}

function handleInput(event) {
  const value = event.target.value;
  query.value = value;
  open.value = true;

  if (props.modelValue && value !== props.modelValue.name) {
    emit('update:modelValue', null);
  }

  clearTimeout(debounceTimer);
  debounceTimer = setTimeout(() => runSearch(value), 220);
}

function handleFocus() {
  open.value = true;
  if (results.value.length === 0) {
    runSearch(props.modelValue ? '' : query.value);
  }
}

function selectPlace(place) {
  const selected = {
    name: place.name,
    nameTig: place.nameTig || null,
    address: place.address || place.name,
    lat: Number(place.latitude ?? place.lat),
    lng: Number(place.longitude ?? place.lng),
    placeId: place.placeId ?? place.id ?? null,
    category: place.category || null,
  };
  rememberPlace(selected);
  query.value = selected.name;
  open.value = false;
  highlightedIndex.value = -1;
  showQuickPicks.value = false;
  emit('update:modelValue', selected);
}

function clearSelection() {
  query.value = '';
  results.value = [];
  open.value = false;
  highlightedIndex.value = -1;
  emit('update:modelValue', null);
  emit('clear');
}

function onKeydown(event) {
  if (!open.value && (event.key === 'ArrowDown' || event.key === 'ArrowUp')) {
    open.value = true;
    runSearch(query.value);
    return;
  }
  if (!open.value) return;

  if (event.key === 'ArrowDown') {
    event.preventDefault();
    if (results.value.length > 0) {
      highlightedIndex.value = (highlightedIndex.value + 1) % results.value.length;
    }
  } else if (event.key === 'ArrowUp') {
    event.preventDefault();
    if (results.value.length > 0) {
      highlightedIndex.value = (highlightedIndex.value - 1 + results.value.length) % results.value.length;
    }
  } else if (event.key === 'Enter' && highlightedIndex.value >= 0 && results.value[highlightedIndex.value]) {
    event.preventDefault();
    selectPlace(results.value[highlightedIndex.value]);
  } else if (event.key === 'Escape') {
    open.value = false;
  }
}

function onDocumentClick(event) {
  if (containerRef.value && !containerRef.value.contains(event.target)) {
    open.value = false;
  }
}

if (typeof document !== 'undefined') {
  document.addEventListener('mousedown', onDocumentClick);
}

onBeforeUnmount(() => {
  clearTimeout(debounceTimer);
  if (typeof document !== 'undefined') {
    document.removeEventListener('mousedown', onDocumentClick);
  }
});
</script>

<template>
  <div ref="containerRef" class="relative">
    <div class="mb-1 flex items-center justify-between gap-2">
      <label :for="id" class="flex items-center gap-1.5 text-xs font-semibold text-neutral-800 dark:text-neutral-200">
        <span
          class="inline-flex h-4 w-4 items-center justify-center rounded-full text-[10px] font-bold"
          :class="badgeClass"
          aria-hidden="true"
        >
          {{ badge }}
        </span>
        <span>{{ label }}</span>
      </label>
      <span
        v-if="modelValue && Number.isFinite(Number(modelValue.lat))"
        class="font-mono text-[10px] text-neutral-500 dark:text-neutral-400 tabular-nums"
      >
        {{ Number(modelValue.lat).toFixed(4) }}, {{ Number(modelValue.lng).toFixed(4) }}
      </span>
    </div>

    <div class="relative">
      <input
        :id="id"
        type="text"
        :value="query"
        :placeholder="placeholder"
        role="combobox"
        aria-autocomplete="list"
        :aria-expanded="open"
        :aria-controls="listboxId"
        autocomplete="off"
        class="w-full rounded-lg border bg-white py-2.5 pl-3 pr-9 text-sm font-medium text-neutral-950 transition-colors focus:outline-none focus:ring-2 dark:bg-neutral-950 dark:text-white"
        :class="error
          ? 'border-red-500 focus:border-red-500 focus:ring-red-500/20'
          : 'border-neutral-300 focus:border-amber-500 focus:ring-amber-500/20 dark:border-neutral-700'"
        @input="handleInput"
        @focus="handleFocus"
        @keydown="onKeydown"
      />

      <div class="absolute inset-y-0 right-2 flex items-center">
        <Loader2 v-if="loading" class="h-4 w-4 animate-spin text-neutral-500" />
        <button
          v-else-if="query"
          type="button"
          class="rounded p-0.5 text-neutral-500 hover:bg-neutral-100 hover:text-neutral-900 dark:hover:bg-neutral-800 dark:hover:text-white"
          :aria-label="`Clear ${label}`"
          @click="clearSelection"
        >
          <X class="h-4 w-4" />
        </button>
      </div>
    </div>

    <p v-if="error" class="mt-1 text-[11px] font-medium text-red-600 dark:text-red-400">{{ error }}</p>

    <div class="mt-1.5">
      <button
        type="button"
        class="inline-flex items-center gap-1 rounded-md border border-neutral-200 bg-neutral-50 px-2 py-1 text-[10px] font-semibold text-neutral-700 transition hover:bg-neutral-100 dark:border-neutral-700 dark:bg-neutral-800/70 dark:text-neutral-200 dark:hover:bg-neutral-800"
        :aria-expanded="showQuickPicks"
        :aria-controls="`${id}-quick-picks`"
        @click="toggleQuickPicks"
      >
        <MapPin class="h-3 w-3 text-amber-600 dark:text-amber-400" />
        <span>{{ showQuickPicks ? 'Hide places' : 'Show places' }}</span>
        <ChevronDown class="h-3 w-3 transition-transform" :class="showQuickPicks ? 'rotate-180' : ''" />
      </button>

      <div
        v-if="showQuickPicks"
        :id="`${id}-quick-picks`"
        class="mt-1.5 rounded-lg border border-neutral-200 bg-white/90 p-2 shadow-sm dark:border-neutral-700 dark:bg-neutral-900/80"
      >
        <div v-if="quickLoading && !hasQuickPicks" class="flex items-center gap-2 px-1 py-1 text-[11px] text-neutral-500 dark:text-neutral-400">
          <Loader2 class="h-3.5 w-3.5 animate-spin" />
          <span>Loading places...</span>
        </div>

        <div v-else-if="!hasQuickPicks" class="px-1 py-1 text-[11px] text-neutral-500 dark:text-neutral-400">
          No saved places yet. Selected locations will appear here.
        </div>

        <div v-else class="space-y-2">
          <div v-if="suggestedPlaces.length > 0">
            <div class="mb-1 flex items-center gap-1 text-[10px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">
              <MapPin class="h-3 w-3" />
              <span>Suggested</span>
            </div>
            <div class="flex flex-wrap gap-1.5">
              <button
                v-for="place in suggestedPlaces"
                :key="`s-${placeKey(place)}`"
                type="button"
                class="max-w-full truncate rounded-full border border-neutral-200 bg-neutral-50 px-2.5 py-1 text-[11px] font-medium text-neutral-800 hover:border-amber-300 hover:bg-amber-50 hover:text-neutral-950 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200 dark:hover:border-amber-500/50 dark:hover:bg-amber-500/10 dark:hover:text-white"
                :title="place.name"
                @click="selectPlace(place)"
              >
                {{ place.name }}
              </button>
            </div>
          </div>

          <div v-if="recentPlaces.length > 0">
            <div class="mb-1 flex items-center gap-1 text-[10px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">
              <Clock3 class="h-3 w-3" />
              <span>Recent</span>
            </div>
            <div class="flex flex-wrap gap-1.5">
              <button
                v-for="place in recentPlaces"
                :key="`r-${placeKey(place)}`"
                type="button"
                class="max-w-full truncate rounded-full border border-amber-200 bg-amber-50 px-2.5 py-1 text-[11px] font-medium text-amber-900 hover:bg-amber-100 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-100 dark:hover:bg-amber-500/20"
                :title="place.name"
                @click="selectPlace(place)"
              >
                {{ place.name }}
              </button>
            </div>
          </div>

          <div v-if="mostUsedPlaces.length > 0">
            <div class="mb-1 flex items-center gap-1 text-[10px] font-semibold uppercase tracking-wide text-neutral-500 dark:text-neutral-400">
              <Star class="h-3 w-3" />
              <span>Most used</span>
            </div>
            <div class="flex flex-wrap gap-1.5">
              <button
                v-for="place in mostUsedPlaces"
                :key="`m-${placeKey(place)}`"
                type="button"
                class="max-w-full truncate rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-[11px] font-medium text-emerald-900 hover:bg-emerald-100 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-100 dark:hover:bg-emerald-500/20"
                :title="place.name"
                @click="selectPlace(place)"
              >
                {{ place.name }}
              </button>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Autocomplete Dropdown -->
    <ul
      v-if="open && (results.length > 0 || loading || query.trim().length > 0)"
      :id="listboxId"
      role="listbox"
      class="absolute left-0 right-0 z-50 mt-1 max-h-60 overflow-y-auto rounded-lg border border-neutral-200 bg-white py-1 shadow-lg dark:border-neutral-700 dark:bg-neutral-900"
    >
      <li v-if="loading && results.length === 0" class="px-3 py-2.5 text-xs text-neutral-500 dark:text-neutral-400">
        Searching places…
      </li>
      <li
        v-for="(place, idx) in results"
        :key="place.id || `${place.name}-${idx}`"
        role="option"
        :aria-selected="idx === highlightedIndex"
        class="flex cursor-pointer items-center justify-between gap-2 px-3 py-2 text-xs transition-colors"
        :class="idx === highlightedIndex ? 'bg-amber-50 text-neutral-950 dark:bg-amber-500/15 dark:text-white' : 'text-neutral-800 hover:bg-neutral-50 dark:text-neutral-200 dark:hover:bg-neutral-800'"
        @mouseenter="highlightedIndex = idx"
        @mousedown.prevent="selectPlace(place)"
      >
        <div class="min-w-0 flex-1">
          <div class="truncate font-semibold">{{ place.name }}</div>
          <div v-if="place.nameTig || place.category" class="truncate text-[11px] text-neutral-500 dark:text-neutral-400">
            <span v-if="place.nameTig">{{ place.nameTig }}</span>
            <span v-if="place.nameTig && place.category"> · </span>
            <span v-if="place.category" class="capitalize">{{ String(place.category).replace(/_/g, ' ') }}</span>
          </div>
        </div>
        <span
          v-if="place.distanceKm !== undefined"
          class="shrink-0 font-mono text-[11px] text-neutral-500 dark:text-neutral-400 tabular-nums"
        >
          {{ Number(place.distanceKm).toFixed(1) }} km
        </span>
      </li>
      <li
        v-if="!loading && results.length === 0"
        class="px-3 py-2.5 text-xs text-neutral-500 dark:text-neutral-400"
      >
        No saved place found. Try a different search.
      </li>
    </ul>
  </div>
</template>
