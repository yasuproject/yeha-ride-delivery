<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import DashboardLayout from '@/layouts/DashboardLayout.vue';

const route = useRoute();
const quotaExceeded = ref(false);

const useDashboardLayout = computed(() => route.meta.layout === 'dashboard');

function handleQuotaExceeded(): void {
  quotaExceeded.value = true;
}

onMounted(() => {
  window.addEventListener('gmp-quota-exceeded', handleQuotaExceeded);
});

onBeforeUnmount(() => {
  window.removeEventListener('gmp-quota-exceeded', handleQuotaExceeded);
});
</script>

<template>
  <div
    :class="
      useDashboardLayout
        ? 'flex h-dvh flex-col overflow-hidden bg-neutral-50 text-neutral-950 dark:bg-neutral-950 dark:text-white'
        : 'min-h-dvh overflow-y-auto bg-white text-neutral-950 dark:bg-neutral-950 dark:text-white'
    "
  >
    <div
      v-if="quotaExceeded"
      class="shrink-0 bg-amber-100 border-b border-amber-300 text-amber-950 px-4 py-2.5 text-xs md:text-sm text-center z-50 shadow-sm"
    >
      <span>
        Google Maps Platform quota reached. If you are the app owner, visit
        <a
          href="https://developers.google.com/maps/ai/ai-studio?utm_campaign=gmp_mcp_codeassist_v1_aistudio#quota_exceeded_errors"
          target="_blank"
          rel="noopener noreferrer"
          class="underline font-bold text-amber-950 hover:text-amber-800"
        >
          maps developer site
        </a>
        for instructions to update your account.
      </span>
    </div>

    <DashboardLayout v-if="useDashboardLayout">
      <RouterView />
    </DashboardLayout>
    <RouterView v-else />
  </div>
</template>
