<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import {
  ChevronLeft,
  ChevronRight,
  Loader2,
  Star,
  Trash2,
} from 'lucide-vue-next';
import SlideDrawer from '@/components/common/SlideDrawer.vue';
import { placeService } from '@/modules/places/services/placeService';
import { useToastStore } from '@/stores/toast';

const { t } = useI18n();
const toastStore = useToastStore();

const places = ref([]);
const categories = ref([]);
const meta = ref({ total: 0, page: 1, lastPage: 1, perPage: 30 });
const loading = ref(false);
const error = ref(null);

const query = ref('');
const category = ref('');
const page = ref(1);
const perPage = 30;

const editorOpen = ref(false);
const saving = ref(false);
const editing = ref(null);
const formError = ref(null);
const form = reactive(emptyForm());
const errors = reactive({});

let searchTimer = null;
let requestId = 0;

function emptyForm() {
  return {
    name: '',
    nameTig: '',
    category: '',
    subcategory: '',
    latitude: '13.496700',
    longitude: '39.475300',
    isSuggested: false,
    isActive: true,
  };
}

const rangeLabel = computed(() => {
  if (meta.value.total === 0) return '0';
  const start = (meta.value.page - 1) * meta.value.perPage + 1;
  const end = Math.min(meta.value.page * meta.value.perPage, meta.value.total);
  return `${start}–${end}`;
});

async function loadPlaces() {
  const id = ++requestId;
  loading.value = true;
  error.value = null;
  try {
    const params = {
      page: page.value,
      per_page: perPage,
    };
    if (query.value.trim()) params.q = query.value.trim();
    if (category.value) params.category = category.value;

    const result = await placeService.list(params);
    if (id !== requestId) return;
    places.value = result.items;
    meta.value = result.meta;
  } catch (err) {
    if (id !== requestId) return;
    error.value = err.message || t('places.saveFailed');
  } finally {
    if (id === requestId) loading.value = false;
  }
}

async function loadCategories() {
  try {
    categories.value = await placeService.categories();
  } catch {
    // Filters degrade gracefully; the list itself still works.
  }
}

function scheduleSearch() {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(() => {
    page.value = 1;
    loadPlaces();
  }, 350);
}

function resetFilters() {
  query.value = '';
  category.value = '';
  page.value = 1;
  loadPlaces();
}

function goToPage(next) {
  if (next < 1 || next > meta.value.lastPage) return;
  page.value = next;
  loadPlaces();
}

function openCreate() {
  editing.value = null;
  Object.assign(form, emptyForm());
  Object.keys(errors).forEach((key) => delete errors[key]);
  formError.value = null;
  editorOpen.value = true;
}

function openEdit(place) {
  editing.value = place;
  Object.assign(form, {
    name: place.name ?? '',
    nameTig: place.nameTig ?? '',
    category: place.category ?? '',
    subcategory: place.subcategory ?? '',
    latitude: String(place.latitude ?? ''),
    longitude: String(place.longitude ?? ''),
    isSuggested: Boolean(place.isSuggested),
    isActive: Boolean(place.isActive),
  });
  Object.keys(errors).forEach((key) => delete errors[key]);
  formError.value = null;
  editorOpen.value = true;
}

const deleteTarget = ref(null);

function confirmDelete(place) {
  deleteTarget.value = place;
}

function cancelDelete() {
  deleteTarget.value = null;
}

async function remove() {
  const place = deleteTarget.value;
  if (!place) return;
  saving.value = true;
  try {
    await placeService.remove(place.id);
    toastStore.push({ title: t('places.deleted'), variant: 'success' });
    deleteTarget.value = null;
    await Promise.all([loadPlaces(), loadCategories()]);
  } catch (err) {
    toastStore.push({
      title: err.message || t('places.deleteFailed'),
      variant: 'error',
    });
  } finally {
    saving.value = false;
  }
}

function validate() {
  Object.keys(errors).forEach((key) => delete errors[key]);
  if (!form.name.trim()) errors.name = t('places.required');
  if (!form.category.trim()) errors.category = t('places.required');

  const lat = Number(form.latitude);
  if (!Number.isFinite(lat) || lat < -90 || lat > 90) {
    errors.latitude = t('places.invalidCoordinate');
  }
  const lng = Number(form.longitude);
  if (!Number.isFinite(lng) || lng < -180 || lng > 180) {
    errors.longitude = t('places.invalidCoordinate');
  }
  return Object.keys(errors).length === 0;
}

async function save() {
  if (!validate()) return;
  saving.value = true;
  formError.value = null;

  const payload = {
    name: form.name.trim(),
    name_tig: form.nameTig.trim() || null,
    category: form.category.trim(),
    subcategory: form.subcategory.trim() || null,
    latitude: Number(form.latitude),
    longitude: Number(form.longitude),
    is_suggested: form.isSuggested,
    is_active: form.isActive,
  };

  try {
    if (editing.value) {
      await placeService.update(editing.value.id, payload);
    } else {
      await placeService.create(payload);
    }
    editorOpen.value = false;
    toastStore.push({ title: t('places.saved'), variant: 'success' });
    await Promise.all([loadPlaces(), loadCategories()]);
  } catch (err) {
    if (err.errors) {
      Object.entries(err.errors).forEach(([key, messages]) => {
        const mapped = key === 'name_tig' ? 'nameTig' : key;
        errors[mapped] = messages[0];
      });
      formError.value = Object.values(err.errors)[0]?.[0] ?? err.message;
    } else {
      formError.value = err.message || t('places.saveFailed');
    }
  } finally {
    saving.value = false;
  }
}

async function toggleSuggestion(place) {
  const next = !place.isSuggested;
  try {
    const updated = await placeService.update(place.id, { is_suggested: next });
    const idx = places.value.findIndex((p) => p.id === place.id);
    if (idx !== -1) {
      places.value[idx] = { ...places.value[idx], ...updated };
    }
    toastStore.push({
      title: next ? t('places.suggested') : t('places.unsuggested'),
      variant: 'success',
    });
  } catch (err) {
    toastStore.push({
      title: err.message || t('places.saveFailed'),
      variant: 'error',
    });
  }
}

watch(category, () => {
  page.value = 1;
  loadPlaces();
});

onMounted(() => {
  loadPlaces();
  loadCategories();
});

onBeforeUnmount(() => clearTimeout(searchTimer));
</script>

<template>
  <div class="space-y-4">
    <!-- Header -->
    <div class="flex flex-wrap items-end justify-between gap-3">
      <div class="min-w-0">
        <div class="flex items-center gap-2">
          <span class="inline-flex h-8 w-8 items-center justify-center rounded-lg bg-neutral-950 text-amber-400 dark:bg-amber-400 dark:text-neutral-950">
            <MapPinned class="h-4 w-4" />
          </span>
          <h2 class="font-display text-lg font-bold text-neutral-950 dark:text-white">
            {{ t('places.title') }}
          </h2>
        </div>
        <p class="mt-1 text-xs font-medium text-neutral-700 dark:text-neutral-300">
          {{ t('places.subtitle') }}
        </p>
      </div>
      <button
        type="button"
        @click="openCreate"
        class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-950 px-3.5 py-2 text-xs font-semibold text-amber-400 dark:bg-amber-400 dark:text-neutral-950"
      >
        <Plus class="h-3.5 w-3.5" />
        <span>{{ t('places.addPlace') }}</span>
      </button>
    </div>

    <!-- Filters -->
    <div class="flex flex-wrap items-center gap-2 rounded-xl border border-neutral-200 bg-white p-3 dark:border-neutral-800 dark:bg-neutral-900">
      <div class="relative w-full sm:w-72">
        <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-700 dark:text-neutral-300" />
        <input
          v-model="query"
          type="text"
          :placeholder="t('places.searchPlaceholder')"
          class="w-full rounded-lg border border-neutral-300 bg-neutral-50 py-2 pl-9 pr-3 text-sm text-neutral-950 placeholder:text-neutral-600 focus:border-amber-500 focus:bg-white focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:text-white dark:placeholder:text-neutral-300 dark:focus:border-amber-400"
          @input="scheduleSearch"
        />
      </div>
      <select
        v-model="category"
        class="rounded-lg border border-neutral-300 bg-white px-2.5 py-2 text-xs font-semibold text-neutral-950 focus:border-amber-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
      >
        <option value="">{{ t('places.allCategories') }}</option>
        <option v-for="item in categories" :key="item.key" :value="item.key">
          {{ item.key.replaceAll('_', ' ') }} ({{ item.count }})
        </option>
      </select>
      <button
        type="button"
        class="rounded-lg border border-neutral-300 px-3 py-2 text-xs font-semibold text-neutral-800 hover:bg-neutral-50 dark:border-neutral-700 dark:text-neutral-200 dark:hover:bg-neutral-800"
        @click="resetFilters"
      >
        {{ t('places.reset') }}
      </button>
      <span class="ml-auto text-xs font-semibold text-neutral-700 dark:text-neutral-300 tabular-nums">
        {{ meta.total }} {{ t('places.total') }}
      </span>
    </div>

    <!-- Error -->
    <div
      v-if="error"
      class="flex flex-col items-center justify-center rounded-xl border border-neutral-200 bg-white px-6 py-12 text-center dark:border-neutral-800 dark:bg-neutral-900"
    >
      <p class="text-sm font-medium text-red-600 dark:text-red-400">{{ error }}</p>
      <button
        type="button"
        class="mt-3 rounded-lg border border-neutral-300 px-4 py-2 text-xs font-medium text-neutral-800 hover:bg-neutral-50 dark:border-neutral-700 dark:text-neutral-200 dark:hover:bg-neutral-800"
        @click="loadPlaces"
      >
        {{ t('app.retry') }}
      </button>
    </div>

    <!-- Table -->
    <div v-else class="rounded-xl border border-neutral-200 bg-white dark:border-neutral-800 dark:bg-neutral-900">
      <div v-if="loading" class="divide-y divide-neutral-100 dark:divide-neutral-800">
        <div v-for="idx in 6" :key="idx" class="flex items-center gap-4 px-5 py-3.5">
          <div class="h-4 w-40 animate-pulse rounded bg-neutral-200 dark:bg-neutral-800" />
          <div class="h-4 w-24 animate-pulse rounded bg-neutral-100 dark:bg-neutral-800/70" />
          <div class="ml-auto h-4 w-28 animate-pulse rounded bg-neutral-200 dark:bg-neutral-800" />
        </div>
      </div>

      <div
        v-else-if="places.length === 0"
        class="flex flex-col items-center justify-center px-6 py-14 text-center"
      >
        <MapPinned class="h-8 w-8 text-neutral-400" />
        <p class="mt-2 text-sm font-bold text-neutral-950 dark:text-white">{{ t('app.noData') }}</p>
        <p class="mt-1 text-xs font-medium text-neutral-700 dark:text-neutral-200">
          {{ t('app.noDataHint') }}
        </p>
      </div>

      <div v-else class="overflow-x-auto overscroll-x-contain">
        <table class="w-full border-collapse text-left text-sm">
          <thead>
            <tr class="border-b border-neutral-200 bg-neutral-100/80 text-xs font-bold text-neutral-800 dark:border-neutral-800 dark:bg-neutral-950 dark:text-neutral-100">
              <th class="px-5 py-3">{{ t('places.name') }}</th>
              <th class="px-5 py-3">{{ t('places.category') }}</th>
              <th class="px-5 py-3 whitespace-nowrap">{{ t('places.coordinates') }}</th>
              <th class="px-5 py-3">{{ t('places.suggested') }}</th>
              <th class="px-5 py-3 text-right">{{ t('app.actions') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-200 dark:divide-neutral-800">
            <tr
              v-for="place in places"
              :key="place.id"
              class="transition-colors hover:bg-neutral-50 dark:hover:bg-neutral-800/60"
            >
              <td class="px-5 py-3 align-middle">
                <div class="font-bold text-neutral-950 dark:text-white">{{ place.name }}</div>
                <div v-if="place.nameTig" class="text-xs font-medium text-neutral-700 dark:text-neutral-300">
                  {{ place.nameTig }}
                </div>
                <div class="mt-0.5 text-[11px] font-medium text-neutral-500 dark:text-neutral-400">
                  {{ place.id }}
                </div>
              </td>
              <td class="px-5 py-3 align-middle">
                <span class="inline-flex rounded-full bg-neutral-100 px-2 py-0.5 text-[11px] font-semibold text-neutral-800 dark:bg-neutral-800 dark:text-neutral-100">
                  {{ place.category.replaceAll('_', ' ') }}
                </span>
                <div v-if="place.subcategory" class="mt-1 text-[11px] font-medium text-neutral-500 dark:text-neutral-400">
                  {{ place.subcategory }}
                </div>
              </td>
              <td class="px-5 py-3 align-middle whitespace-nowrap text-xs font-medium tabular-nums text-neutral-700 dark:text-neutral-300">
                {{ Number(place.latitude).toFixed(5) }}, {{ Number(place.longitude).toFixed(5) }}
              </td>
              <td class="px-5 py-3 align-middle">
                <button
                  type="button"
                  class="inline-flex items-center gap-1.5 rounded-lg px-2 py-1 text-xs font-semibold transition-colors hover:bg-neutral-100 dark:hover:bg-neutral-800"
                  :class="place.isSuggested ? 'text-amber-600 dark:text-amber-400' : 'text-neutral-500 dark:text-neutral-400'"
                  :title="place.isSuggested ? t('places.suggested') : t('places.unsuggested')"
                  @click="toggleSuggestion(place)"
                >
                  <Star class="h-4 w-4" :class="place.isSuggested ? 'fill-current' : ''" />
                  <span v-if="!place.isSuggested">{{ t('places.unsuggested') }}</span>
                  <span v-else>{{ t('places.suggested') }}</span>
                </button>
              </td>
              <td class="px-5 py-3 align-middle">
                <div class="flex items-center justify-end gap-1">
                  <button
                    type="button"
                    class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-neutral-200 text-neutral-700 hover:bg-neutral-50 dark:border-neutral-700 dark:text-neutral-300 dark:hover:bg-neutral-800"
                    :title="t('places.editPlace')"
                    @click="openEdit(place)"
                  >
                    <Pencil class="h-3.5 w-3.5" />
                  </button>
                  <button
                    type="button"
                    class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-red-200 text-red-600 hover:bg-red-50 dark:border-red-900 dark:text-red-400 dark:hover:bg-red-950/40"
                    :title="t('app.delete')"
                    @click="confirmDelete(place)"
                  >
                    <Trash2 class="h-3.5 w-3.5" />
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>

      <div
        v-if="!loading && places.length > 0"
        class="flex items-center justify-between border-t border-neutral-200 px-5 py-3 text-xs font-medium text-neutral-800 dark:border-neutral-800 dark:text-neutral-200"
      >
        <span class="tabular-nums">{{ rangeLabel }} / {{ meta.total }}</span>
        <div class="flex items-center gap-1">
          <button
            type="button"
            :disabled="meta.page <= 1"
            class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-neutral-200 text-neutral-700 hover:bg-neutral-50 disabled:opacity-40 dark:border-neutral-700 dark:text-neutral-300 dark:hover:bg-neutral-800"
            @click="goToPage(meta.page - 1)"
          >
            <ChevronLeft class="h-4 w-4" />
          </button>
          <span class="px-2 tabular-nums">{{ meta.page }} / {{ meta.lastPage }}</span>
          <button
            type="button"
            :disabled="meta.page >= meta.lastPage"
            class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-neutral-200 text-neutral-700 hover:bg-neutral-50 disabled:opacity-40 dark:border-neutral-700 dark:text-neutral-300 dark:hover:bg-neutral-800"
            @click="goToPage(meta.page + 1)"
          >
            <ChevronRight class="h-4 w-4" />
          </button>
        </div>
      </div>
    </div>

    <!-- Editor -->
    <SlideDrawer
      :open="editorOpen"
      :title="editing ? t('places.editPlace') : t('places.addPlace')"
      :subtitle="editing ? editing.id : t('places.subtitle')"
      @close="editorOpen = false"
    >
      <form class="space-y-4" @submit.prevent="save">
        <div>
          <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">
            {{ t('places.name') }} *
          </label>
          <input
            v-model="form.name"
            type="text"
            class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm text-neutral-950 focus:border-amber-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
          />
          <p v-if="errors.name" class="mt-1 text-[11px] font-medium text-red-600 dark:text-red-400">{{ errors.name }}</p>
        </div>

        <div>
          <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">
            {{ t('places.nameTig') }}
          </label>
          <input
            v-model="form.nameTig"
            type="text"
            class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm text-neutral-950 focus:border-amber-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
          />
          <p v-if="errors.nameTig" class="mt-1 text-[11px] font-medium text-red-600 dark:text-red-400">{{ errors.nameTig }}</p>
        </div>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">
              {{ t('places.category') }} *
            </label>
            <input
              v-model="form.category"
              type="text"
              list="place-categories"
              class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm text-neutral-950 focus:border-amber-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
            />
            <datalist id="place-categories">
              <option v-for="item in categories" :key="item.key" :value="item.key" />
            </datalist>
            <p v-if="errors.category" class="mt-1 text-[11px] font-medium text-red-600 dark:text-red-400">{{ errors.category }}</p>
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">
              {{ t('places.subcategory') }}
            </label>
            <input
              v-model="form.subcategory"
              type="text"
              class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm text-neutral-950 focus:border-amber-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
            />
          </div>
        </div>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">
              {{ t('places.latitude') }} *
            </label>
            <input
              v-model="form.latitude"
              type="number"
              step="any"
              min="-90"
              max="90"
              class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm tabular-nums text-neutral-950 focus:border-amber-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
            />
            <p v-if="errors.latitude" class="mt-1 text-[11px] font-medium text-red-600 dark:text-red-400">{{ errors.latitude }}</p>
          </div>
          <div>
            <label class="mb-1 block text-xs font-bold text-neutral-800 dark:text-neutral-100">
              {{ t('places.longitude') }} *
            </label>
            <input
              v-model="form.longitude"
              type="number"
              step="any"
              min="-180"
              max="180"
              class="w-full rounded-lg border border-neutral-300 bg-white px-3 py-2 text-sm tabular-nums text-neutral-950 focus:border-amber-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
            />
            <p v-if="errors.longitude" class="mt-1 text-[11px] font-medium text-red-600 dark:text-red-400">{{ errors.longitude }}</p>
          </div>
        </div>

        <label class="flex items-center justify-between gap-3 rounded-lg border border-neutral-200 px-3 py-2.5 dark:border-neutral-800">
          <span class="text-xs font-semibold text-neutral-800 dark:text-neutral-100">
            {{ t('places.showInSuggestions') }}
          </span>
          <input v-model="form.isSuggested" type="checkbox" class="h-4 w-4 accent-amber-500" />
        </label>

        <p v-if="formError" class="rounded-lg bg-red-50 px-3 py-2 text-[11px] font-medium text-red-700 dark:bg-red-950/40 dark:text-red-300">
          {{ formError }}
        </p>

        <div class="flex items-center justify-end gap-2 pt-1">
          <button
            type="button"
            class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-semibold text-neutral-800 hover:bg-neutral-50 dark:border-neutral-700 dark:text-neutral-200 dark:hover:bg-neutral-800"
            @click="editorOpen = false"
          >
            {{ t('app.cancel') }}
          </button>
          <button
            type="submit"
            :disabled="saving"
            class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-950 px-4 py-2 text-xs font-semibold text-amber-400 disabled:opacity-60 dark:bg-amber-400 dark:text-neutral-950"
          >
            <Loader2 v-if="saving" class="h-3.5 w-3.5 animate-spin" />
            <span>{{ t('places.save') }}</span>
          </button>
        </div>
      </form>
    </SlideDrawer>

    <!-- Modern Delete Confirmation Modal -->
    <Teleport to="body">
      <Transition
        name="modal"
        enter-active-class="transition duration-200 ease-out"
        leave-active-class="transition duration-150 ease-in"
        enter-from-class="opacity-0"
        leave-to-class="opacity-0"
      >
        <div
          v-if="deleteTarget"
          class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-sm"
          @click.self="cancelDelete"
        >
          <div
            class="mx-4 w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl dark:bg-neutral-900"
            role="dialog"
            aria-modal="true"
            aria-labelledby="delete-modal-title"
          >
            <div class="flex items-start gap-4">
              <div class="flex h-12 w-12 shrink-0 items-center justify-center rounded-full bg-red-100 dark:bg-red-950/40">
                <Trash2 class="h-6 w-6 text-red-600 dark:text-red-400" />
              </div>
              <div class="flex-1">
                <h3
                  id="delete-modal-title"
                  class="text-base font-bold text-neutral-950 dark:text-white"
                >
                  {{ t('places.confirmDeleteTitle') }}
                </h3>
                <p class="mt-1 text-sm text-neutral-600 dark:text-neutral-300">
                  {{ t('places.confirmDeleteMessage') }}
                </p>
                <p
                  v-if="deleteTarget"
                  class="mt-2 rounded-lg bg-neutral-50 px-3 py-2 text-sm font-semibold text-neutral-950 dark:bg-neutral-800 dark:text-white"
                >
                  {{ deleteTarget.name }}
                </p>
              </div>
            </div>

            <div class="mt-6 flex justify-end gap-2">
              <button
                type="button"
                class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-semibold text-neutral-800 hover:bg-neutral-50 dark:border-neutral-700 dark:text-neutral-200 dark:hover:bg-neutral-800"
                :disabled="saving"
                @click="cancelDelete"
              >
                {{ t('app.cancel') }}
              </button>
              <button
                type="button"
                class="inline-flex items-center gap-1.5 rounded-lg bg-red-600 px-4 py-2 text-xs font-semibold text-white hover:bg-red-700 disabled:opacity-60 dark:bg-red-500 dark:hover:bg-red-600"
                :disabled="saving"
                @click="remove"
              >
                <Loader2 v-if="saving" class="h-3.5 w-3.5 animate-spin" />
                <Trash2 v-else class="h-3.5 w-3.5" />
                <span>{{ t('app.delete') }}</span>
              </button>
            </div>
          </div>
        </div>
      </Transition>
    </Teleport>
  </div>
</template>
