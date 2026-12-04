<script setup lang="ts">
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { ShieldAlert } from 'lucide-vue-next';
import { useAuthStore } from '@/stores/auth';

const router = useRouter();
const { t } = useI18n();
const authStore = useAuthStore();
</script>

<template>
  <div class="flex min-h-[60vh] flex-col items-center justify-center text-center">
    <ShieldAlert class="h-10 w-10 text-amber-800 dark:text-amber-300" />
    <h2 class="mt-4 font-display text-xl font-bold text-neutral-950 dark:text-white">{{ t('auth.unauthorizedTitle') }}</h2>
    <p class="mt-1.5 max-w-md text-sm font-medium text-neutral-700 dark:text-neutral-200">{{ t('auth.unauthorizedDesc') }}</p>
    <button
      type="button"
      @click="router.push(authStore.defaultRoute)"
      class="mt-5 rounded-lg bg-neutral-950 px-5 py-2.5 text-xs font-semibold text-amber-400 dark:bg-amber-400 dark:text-neutral-950"
    >
      Return to Dashboard
    </button>
  </div>
</template>
