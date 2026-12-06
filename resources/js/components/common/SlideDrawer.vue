<script setup>
import { X } from 'lucide-vue-next';

defineProps({
  open: Boolean,
  title: String,
  subtitle: { type: String, default: undefined },
});

const emit = defineEmits({
  'close': () => true,
});
</script>

<template>
  <Teleport to="body">
    <div v-if="open" class="fixed inset-0 z-50 flex justify-end overflow-hidden">
      <div class="fixed inset-0 bg-black/55 backdrop-blur-[1px]" @click="emit('close')" />
      <aside
        class="relative z-10 flex h-dvh w-full max-w-xl flex-col border-l border-neutral-200 bg-white text-neutral-950 shadow-2xl dark:border-neutral-800 dark:bg-neutral-950 dark:text-white"
      >
        <div class="flex shrink-0 items-start justify-between gap-4 border-b border-neutral-200 px-6 py-4 dark:border-neutral-800">
          <div class="min-w-0">
            <h2 class="truncate font-display text-lg font-bold text-neutral-950 dark:text-white">{{ title }}</h2>
            <p v-if="subtitle" class="mt-0.5 text-xs font-medium text-neutral-700 dark:text-neutral-200">{{ subtitle }}</p>
          </div>
          <button
            type="button"
            @click="emit('close')"
            class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-neutral-700 hover:bg-neutral-100 hover:text-neutral-950 dark:text-neutral-200 dark:hover:bg-neutral-800 dark:hover:text-white"
            aria-label="Close panel"
          >
            <X class="h-4 w-4" />
          </button>
        </div>
        <div class="flex-1 min-h-0 overflow-y-auto overscroll-contain px-6 py-5">
          <slot />
        </div>
        <div v-if="$slots.footer" class="shrink-0 border-t border-neutral-200 px-6 py-4 dark:border-neutral-800">
          <slot name="footer" />
        </div>
      </aside>
    </div>
  </Teleport>
</template>
