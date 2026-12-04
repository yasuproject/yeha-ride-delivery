<script setup lang="ts" generic="T extends Record<string, any>">
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { ArrowDown, ArrowUp, ChevronLeft, ChevronRight, Search } from 'lucide-vue-next';

export interface TableColumn {
  key: string;
  label: string;
  sortable?: boolean;
  align?: 'left' | 'right';
}

const props = withDefaults(
  defineProps<{
    columns: TableColumn[];
    rows: T[];
    loading?: boolean;
    error?: string | null;
    searchPlaceholder?: string;
    pageSize?: number;
    rowKey?: string;
  }>(),
  {
    loading: false,
    error: null,
    searchPlaceholder: '',
    pageSize: 8,
    rowKey: 'id',
  }
);

const emit = defineEmits<{
  (e: 'retry'): void;
  (e: 'row-click', row: T): void;
}>();

const { t } = useI18n();
const searchQuery = ref('');
const sortKey = ref<string | null>(null);
const sortDir = ref<'asc' | 'desc'>('asc');
const currentPage = ref(1);

const filteredRows = computed(() => {
  const q = searchQuery.value.trim().toLowerCase();
  let result = props.rows;
  if (q) {
    result = result.filter((row) =>
      Object.values(row).some((val) => {
        if (val === null || val === undefined) return false;
        if (typeof val === 'object') return JSON.stringify(val).toLowerCase().includes(q);
        return String(val).toLowerCase().includes(q);
      })
    );
  }
  if (sortKey.value) {
    const k = sortKey.value;
    result = [...result].sort((a, b) => {
      const av = a[k];
      const bv = b[k];
      if (av === bv) return 0;
      if (typeof av === 'number' && typeof bv === 'number') {
        return sortDir.value === 'asc' ? av - bv : bv - av;
      }
      return sortDir.value === 'asc'
        ? String(av ?? '').localeCompare(String(bv ?? ''))
        : String(bv ?? '').localeCompare(String(av ?? ''));
    });
  }
  return result;
});

const totalPages = computed(() => Math.max(1, Math.ceil(filteredRows.value.length / props.pageSize)));
const paginatedRows = computed(() => {
  const page = Math.min(currentPage.value, totalPages.value);
  const start = (page - 1) * props.pageSize;
  return filteredRows.value.slice(start, start + props.pageSize);
});

function toggleSort(col: TableColumn): void {
  if (!col.sortable) return;
  if (sortKey.value === col.key) {
    sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
  } else {
    sortKey.value = col.key;
    sortDir.value = 'asc';
  }
}
</script>

<template>
  <div class="rounded-xl border border-neutral-200 bg-white dark:border-neutral-800 dark:bg-neutral-900">
    <!-- Toolbar -->
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-neutral-200 px-5 py-3.5 dark:border-neutral-800">
      <div class="relative w-full sm:w-72">
        <Search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-700 dark:text-neutral-300" />
        <input
          v-model="searchQuery"
          type="text"
          @input="currentPage = 1"
          :placeholder="searchPlaceholder || t('app.search')"
          class="w-full rounded-lg border border-neutral-300 bg-neutral-50 py-2 pl-9 pr-3 text-sm text-neutral-950 placeholder:text-neutral-600 focus:border-amber-500 focus:bg-white focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:text-white dark:placeholder:text-neutral-300 dark:focus:border-amber-400"
        />
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <slot name="toolbar" />
      </div>
    </div>

    <!-- Error state -->
    <div v-if="error" class="flex flex-col items-center justify-center px-6 py-12 text-center">
      <p class="text-sm font-medium text-red-600 dark:text-red-400">{{ error }}</p>
      <button
        type="button"
        @click="emit('retry')"
        class="mt-3 rounded-lg border border-neutral-300 px-4 py-2 text-xs font-medium text-neutral-800 hover:bg-neutral-50 dark:border-neutral-700 dark:text-neutral-200 dark:hover:bg-neutral-800"
      >
        {{ t('app.retry') }}
      </button>
    </div>

    <!-- Loading skeleton -->
    <div v-else-if="loading" class="divide-y divide-neutral-100 dark:divide-neutral-800">
      <div v-for="idx in 5" :key="idx" class="flex items-center gap-4 px-5 py-3.5">
        <div class="h-4 w-28 animate-pulse rounded bg-neutral-200 dark:bg-neutral-800" />
        <div class="h-4 w-40 animate-pulse rounded bg-neutral-100 dark:bg-neutral-800/70" />
        <div class="ml-auto h-4 w-20 animate-pulse rounded bg-neutral-200 dark:bg-neutral-800" />
      </div>
    </div>

    <!-- Empty state -->
    <div v-else-if="paginatedRows.length === 0" class="flex flex-col items-center justify-center px-6 py-14 text-center">
      <p class="text-sm font-bold text-neutral-950 dark:text-white">{{ t('app.noData') }}</p>
      <p class="mt-1 text-xs font-medium text-neutral-700 dark:text-neutral-200">{{ t('app.noDataHint') }}</p>
    </div>

    <!-- Table -->
    <div v-else class="overflow-x-auto overscroll-x-contain">
      <table class="w-full border-collapse text-left text-sm">
        <thead>
          <tr class="border-b border-neutral-200 bg-neutral-100/80 text-xs font-bold text-neutral-800 dark:border-neutral-800 dark:bg-neutral-950 dark:text-neutral-100">
            <th
              v-for="col in columns"
              :key="col.key"
              @click="toggleSort(col)"
              class="px-5 py-3 whitespace-nowrap select-none"
              :class="[
                col.align === 'right' ? 'text-right' : 'text-left',
                col.sortable ? 'cursor-pointer hover:text-neutral-950 dark:hover:text-amber-300' : '',
              ]"
            >
              <span class="inline-flex items-center gap-1">
                <span>{{ col.label }}</span>
                <ArrowUp v-if="col.sortable && sortKey === col.key && sortDir === 'asc'" class="h-3 w-3" />
                <ArrowDown v-else-if="col.sortable && sortKey === col.key && sortDir === 'desc'" class="h-3 w-3" />
              </span>
            </th>
          </tr>
        </thead>
        <tbody class="divide-y divide-neutral-200 dark:divide-neutral-800">
          <tr
            v-for="row in paginatedRows"
            :key="String(row[rowKey])"
            @click="emit('row-click', row)"
            class="transition-colors hover:bg-neutral-50 dark:hover:bg-neutral-800/60 cursor-pointer"
          >
            <td
              v-for="col in columns"
              :key="col.key"
              class="px-5 py-3 align-middle text-neutral-950 dark:text-white"
              :class="col.align === 'right' ? 'text-right tabular-nums' : 'text-left'"
            >
              <slot :name="`cell-${col.key}`" :row="row" :value="row[col.key]">
                {{ row[col.key] }}
              </slot>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Pagination -->
    <div
      v-if="!loading && !error && filteredRows.length > 0"
      class="flex items-center justify-between border-t border-neutral-200 px-5 py-3 text-xs font-medium text-neutral-800 dark:border-neutral-800 dark:text-neutral-200"
    >
      <span class="tabular-nums">
        {{ (Math.min(currentPage, totalPages) - 1) * pageSize + 1 }}–{{ Math.min(Math.min(currentPage, totalPages) * pageSize, filteredRows.length) }} / {{ filteredRows.length }}
      </span>
      <div class="flex items-center gap-1">
        <button
          type="button"
          :disabled="currentPage <= 1"
          @click="currentPage = Math.max(1, currentPage - 1)"
          class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-neutral-200 text-neutral-700 hover:bg-neutral-50 disabled:opacity-40 dark:border-neutral-700 dark:text-neutral-300 dark:hover:bg-neutral-800"
        >
          <ChevronLeft class="h-4 w-4" />
        </button>
        <span class="px-2 tabular-nums">{{ Math.min(currentPage, totalPages) }} / {{ totalPages }}</span>
        <button
          type="button"
          :disabled="currentPage >= totalPages"
          @click="currentPage = Math.min(totalPages, currentPage + 1)"
          class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-neutral-200 text-neutral-700 hover:bg-neutral-50 disabled:opacity-40 dark:border-neutral-700 dark:text-neutral-300 dark:hover:bg-neutral-800"
        >
          <ChevronRight class="h-4 w-4" />
        </button>
      </div>
    </div>
  </div>
</template>
