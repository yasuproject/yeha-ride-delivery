<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import SlideDrawer from '@/components/ui/SlideDrawer.vue';
import StatusLabel from '@/components/ui/StatusLabel.vue';
import { supportService } from '@/services/support/supportService';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/tenant';
import { useToastStore } from '@/stores/toast';
import type { SupportTicket } from '@/types';
import { formatDateTime } from '@/utils/formatters';

const { t } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const tickets = ref<SupportTicket[]>([]);
const loading = ref(false);
const selectedTicket = ref<SupportTicket | null>(null);
const noteText = ref('');
const isInternalNote = ref(true);

const columns = computed<TableColumn[]>(() => [
  { key: 'ticketNumber', label: t('support.ticketNumber'), sortable: true },
  { key: 'subject', label: t('support.subject'), sortable: true },
  { key: 'reporterName', label: t('support.reporter'), sortable: true },
  { key: 'priority', label: t('support.priority'), sortable: true },
  { key: 'status', label: t('app.filter'), sortable: true },
]);

async function loadTickets(): Promise<void> {
  loading.value = true;
  try {
    tickets.value = await supportService.listTickets(tenantStore.activeCompanyId);
  } finally {
    loading.value = false;
  }
}

async function handleAddNote(): Promise<void> {
  if (!selectedTicket.value || !noteText.value.trim()) return;
  const updated = await supportService.addTicketNote(
    selectedTicket.value.id,
    authStore.user?.name || 'Support Agent',
    t(`roles.${authStore.user?.role || 'customer_support'}`),
    noteText.value.trim(),
    isInternalNote.value
  );
  const idx = tickets.value.findIndex((tk) => tk.id === updated.id);
  if (idx !== -1) tickets.value[idx] = updated;
  selectedTicket.value = updated;
  noteText.value = '';
  toastStore.push({ title: updated.ticketNumber, description: 'Update posted', variant: 'success' });
}

async function handleResolve(): Promise<void> {
  if (!selectedTicket.value) return;
  const updated = await supportService.updateTicketStatus(selectedTicket.value.id, 'resolved');
  const idx = tickets.value.findIndex((tk) => tk.id === updated.id);
  if (idx !== -1) tickets.value[idx] = updated;
  selectedTicket.value = updated;
  toastStore.push({ title: updated.ticketNumber, description: t('statuses.resolved'), variant: 'success' });
}

onMounted(loadTickets);
watch(() => tenantStore.activeCompanyId, loadTickets);
</script>

<template>
  <div class="space-y-4">
    <DataTable :columns="columns" :rows="tickets" :loading="loading" @row-click="(tk) => (selectedTicket = tk)">
      <template #cell-ticketNumber="{ row }">
        <div class="font-mono font-bold text-neutral-950 dark:text-white">{{ row.ticketNumber }}</div>
        <div class="text-xs font-medium text-neutral-700 dark:text-neutral-300">{{ formatDateTime(row.createdAt) }}</div>
      </template>
      <template #cell-subject="{ row }">
        <div class="font-semibold text-neutral-950 dark:text-white">{{ row.subject }}</div>
        <div class="text-xs font-medium text-neutral-700 dark:text-neutral-300 capitalize">{{ row.category.replace(/_/g, ' ') }} · {{ row.rideReference || 'General' }}</div>
      </template>
      <template #cell-reporterName="{ row }">
        <div class="font-medium text-neutral-950 dark:text-white">{{ row.reporterName }}</div>
        <div class="text-xs font-medium text-neutral-700 dark:text-neutral-300 capitalize">{{ row.reporterType }} · {{ row.reporterPhone }}</div>
      </template>
      <template #cell-priority="{ row }">
        <span
          class="text-xs font-bold uppercase"
          :class="row.priority === 'high' || row.priority === 'urgent' ? 'text-red-800 dark:text-red-300' : 'text-neutral-800 dark:text-neutral-200'"
        >
          {{ row.priority }}
        </span>
      </template>
      <template #cell-status="{ row }">
        <StatusLabel :status="row.status" />
      </template>
    </DataTable>

    <SlideDrawer
      :open="Boolean(selectedTicket)"
      :title="selectedTicket ? `${selectedTicket.ticketNumber} · ${selectedTicket.subject}` : ''"
      :subtitle="selectedTicket ? `${selectedTicket.reporterName} (${selectedTicket.reporterPhone})` : ''"
      @close="selectedTicket = null"
    >
      <div v-if="selectedTicket" class="space-y-4 text-sm">
        <div class="flex items-center justify-between">
          <StatusLabel :status="selectedTicket.status" />
          <button
            v-if="selectedTicket.status !== 'resolved'"
            type="button"
            @click="handleResolve"
            class="rounded-lg bg-emerald-700 px-3 py-1.5 text-xs font-bold text-white hover:bg-emerald-800"
          >
            {{ t('support.markResolved') }}
          </button>
        </div>

        <div class="space-y-2.5 border-t border-neutral-200 pt-4 dark:border-neutral-800">
          <div v-for="note in selectedTicket.notes" :key="note.id" class="rounded-lg border border-neutral-200 p-3 text-xs dark:border-neutral-800">
            <div class="flex items-center justify-between text-neutral-700 dark:text-neutral-300">
              <span class="font-bold text-neutral-950 dark:text-white">{{ note.authorName }} · {{ note.isInternal ? 'Internal' : 'Reply' }}</span>
              <span class="font-medium">{{ formatDateTime(note.createdAt) }}</span>
            </div>
            <p class="mt-1.5 font-medium text-neutral-900 dark:text-neutral-100">{{ note.content }}</p>
          </div>
          <p v-if="selectedTicket.notes.length === 0" class="text-xs font-medium text-neutral-700 dark:text-neutral-300">No notes yet.</p>
        </div>

        <form class="space-y-3 border-t border-neutral-200 pt-4 dark:border-neutral-800" @submit.prevent="handleAddNote">
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('support.internalNote') }}</label>
          <textarea
            v-model="noteText"
            rows="3"
            class="w-full rounded-lg border border-neutral-300 bg-neutral-50 p-3 text-xs text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white"
          />
          <div class="flex items-center justify-between">
            <label class="flex items-center gap-2 text-xs font-medium text-neutral-800 dark:text-neutral-200">
              <input v-model="isInternalNote" type="checkbox" class="rounded text-amber-600" />
              <span>Internal staff note</span>
            </label>
            <button type="submit" class="rounded-lg bg-neutral-950 px-4 py-2 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950">
              {{ t('support.sendReply') }}
            </button>
          </div>
        </form>
      </div>
    </SlideDrawer>
  </div>
</template>
