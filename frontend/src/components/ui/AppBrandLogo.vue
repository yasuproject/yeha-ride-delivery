<script setup lang="ts">
import { computed } from 'vue';
import { useTenantStore } from '@/stores/tenant';

const props = withDefaults(
  defineProps<{
    compact?: boolean;
  }>(),
  { compact: false }
);

const tenantStore = useTenantStore();
const brand = computed(() => tenantStore.branding);
const initials = computed(() => (brand.value.logoText || 'YR').slice(0, 2).toUpperCase());
</script>

<template>
  <div class="flex items-center gap-3 min-w-0">
    <div
      class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-black/10 dark:border-white/10 shadow-xs"
      :style="{ backgroundColor: brand.primaryColor, color: brand.secondaryColor }"
    >
      <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" aria-hidden="true">
        <path
          d="M4 5L12 13L20 5M12 13V20"
          stroke="currentColor"
          stroke-width="2.4"
          stroke-linecap="round"
          stroke-linejoin="round"
        />
        <circle cx="12" cy="5" r="1.6" fill="currentColor" />
      </svg>
    </div>
    <div v-if="!props.compact" class="min-w-0">
      <div class="truncate font-display text-sm font-bold tracking-tight text-neutral-950 dark:text-white">
        {{ brand.companyName }}
      </div>
      <div class="truncate text-[11px] font-medium text-neutral-700 dark:text-neutral-200">
        {{ brand.tagline || initials }}
      </div>
    </div>
  </div>
</template>
