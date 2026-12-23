<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Loader2, MapPin, X } from 'lucide-vue-next';
import { callCenterService } from '@/modules/call-center/services/callCenterService';

const props = defineProps({
  id: { type: String, required: true },
  label: { type: String, required: true },
  placeholder: { type: String, default: 'Search Mekelle place or pick on map' },
  modelValue: { type: Object, default: null }, // { name, nameTig?, lat, lng, placeId? }
  badge: { type: String, default: 'P' }, // 'P' | 'D'
  tone: { type: String, default: 'emerald' }, // 'emerald' | 'red'
  pickingOnMap: { type: Boolean, default: false },
  near: { type: Object, default: null }, // { lat, lng }
  error: { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue', 'pick-map', 'clear']);

const query = ref(props.modelValue?.name || '');
const open = ref(false);
const loading = ref(false);
const results = ref([]);
const highlightedIndex = ref(-1);
const containerRef = ref(null);

let debounceTimer = null;
let searchSeq = 0;

const badgeClass = computed(() =>
  props.tone === 'red'
    ? 'bg-red-600 text-white'
    : 'bg-emerald-600 text-white'
);

const pickBtnClass = computed(() => {
  if (props.pickingOnMap) {
    return props.tone === 'red'
      ? 'bg-red-600 text-white border-red-600'
      : 'bg-emerald-600 text-white border-emerald-600';
  }
  return 'border-neutral-200 bg-neutral-50 text-neutral-700 hover:bg-neutral-100 hover:text-neutral-950 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200 dark:hover:bg-neutral-700';
});

const listboxId = computed(() => `${props.id}-listbox`);

watch(
  () => props.modelValue,
  (val) => {
    query.value = val?.name || '';
  },
  { deep: true }
);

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
    address: place.name,
    lat: Number(place.latitude ?? place.lat),
    lng: Number(place.longitude ?? place.lng),
    placeId: place.id || null,
  };
  query.value = selected.name;
  open.value = false;
  highlightedIndex.value = -1;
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

    <div class="flex items-stretch gap-1.5">
      <div class="relative flex-1">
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
          :class="[
            error
              ? 'border-red-500 focus:border-red-500 focus:ring-red-500/20'
              : pickingOnMap
                ? tone === 'red'
                  ? 'border-red-500 ring-2 ring-red-500/20'
                  : 'border-emerald-500 ring-2 ring-emerald-500/20'
                : 'border-neutral-300 focus:border-amber-500 focus:ring-amber-500/20 dark:border-neutral-700',
          ]"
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

      <button
        type="button"
        class="inline-flex shrink-0 items-center gap-1 rounded-lg border px-2.5 text-xs font-semibold transition-colors focus:outline-none focus:ring-2 focus:ring-amber-500/30"
        :class="pickBtnClass"
        :title="pickingOnMap ? 'Click on map now (or click to cancel)' : `Pick ${label} on map`"
        :aria-pressed="pickingOnMap"
        @click="emit('pick-map')"
      >
        <MapPin class="h-3.5 w-3.5" />
        <span class="hidden sm:inline">{{ pickingOnMap ? 'Picking' : 'Map' }}</span>
      </button>
    </div>

    <p v-if="error" class="mt-1 text-[11px] font-medium text-red-600 dark:text-red-400">{{ error }}</p>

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
        No saved place found. Click <strong>Map</strong> to drop a pin anywhere in Mekelle.
      </li>
    </ul>
  </div>
</template>
