<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Send } from 'lucide-vue-next';
import { supportService } from '@/services/support/supportService';
import { useTenantStore } from '@/stores/tenant';
import { useToastStore } from '@/stores/toast';
import type { NotificationCampaign, NotificationTemplate } from '@/types';
import { formatDateTime, formatNumber } from '@/utils/formatters';

const { t } = useI18n();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const campaigns = ref<NotificationCampaign[]>([]);
const templates = ref<NotificationTemplate[]>([]);

const form = ref({
  title: '',
  message: '',
  audience: 'all_drivers' as NotificationCampaign['audience'],
  channel: 'push' as NotificationCampaign['channel'],
});

async function loadNotifications(): Promise<void> {
  const [hist, tpls] = await Promise.all([
    supportService.listCampaigns(tenantStore.activeCompanyId),
    supportService.listTemplates(),
  ]);
  campaigns.value = hist;
  templates.value = tpls;
}

function applyTemplate(tpl: NotificationTemplate): void {
  form.value.title = tpl.subject;
  form.value.message = tpl.body;
  form.value.channel = tpl.channel;
}

async function handleSend(): Promise<void> {
  if (!form.value.title.trim() || !form.value.message.trim()) return;
  const stats = tenantStore.activeTenant.stats;
  const recipientCount =
    form.value.audience === 'all_drivers'
      ? stats.totalDrivers
      : form.value.audience === 'all_passengers'
      ? stats.totalPassengers
      : 1;
  const created = await supportService.sendBroadcast(tenantStore.activeCompanyId, {
    ...form.value,
    recipientCount,
  });
  campaigns.value.unshift(created);
  form.value.title = '';
  form.value.message = '';
  toastStore.push({ title: created.title, description: 'Broadcast queued', variant: 'success' });
}

onMounted(loadNotifications);
watch(() => tenantStore.activeCompanyId, loadNotifications);
</script>

<template>
  <div class="grid gap-6 lg:grid-cols-12">
    <!-- Compose Broadcast -->
    <div class="rounded-xl border border-neutral-200 bg-white p-5 lg:col-span-5 dark:border-neutral-800 dark:bg-neutral-900">
      <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('notifications.compose') }}</h2>
      <form class="mt-4 space-y-3" @submit.prevent="handleSend">
        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('notifications.audience') }}</label>
          <select v-model="form.audience" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
            <option value="all_drivers">All Drivers</option>
            <option value="all_passengers">All Passengers</option>
            <option value="group">Targeted Fleet Group</option>
            <option value="individual">Individual User</option>
          </select>
        </div>
        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('notifications.channel') }}</label>
          <select v-model="form.channel" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
            <option value="push">Firebase Cloud Messaging (Push)</option>
            <option value="ably">Ably Live In-App Banner</option>
            <option value="sms">Ethio Telecom SMS Gateway</option>
            <option value="email">SMTP / Laravel Mail</option>
          </select>
        </div>
        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Subject / Title</label>
          <input v-model="form.title" required type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
        </div>
        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Message</label>
          <textarea v-model="form.message" required rows="4" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 p-3 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
        </div>
        <button type="submit" class="inline-flex w-full items-center justify-center gap-2 rounded-lg bg-neutral-950 py-2.5 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950">
          <Send class="h-3.5 w-3.5" />
          <span>{{ t('notifications.sendBroadcast') }}</span>
        </button>
      </form>

      <div class="mt-6 border-t border-neutral-200 pt-4 dark:border-neutral-800">
        <h3 class="text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('notifications.templates') }}</h3>
        <div class="mt-2 space-y-2">
          <button
            v-for="tpl in templates"
            :key="tpl.id"
            type="button"
            @click="applyTemplate(tpl)"
            class="block w-full rounded-lg border border-neutral-300 p-2.5 text-left text-xs hover:border-amber-500 dark:border-neutral-700"
          >
            <div class="font-bold text-neutral-950 dark:text-white">{{ tpl.name }} · {{ tpl.channel.toUpperCase() }}</div>
            <div class="truncate font-medium text-neutral-700 dark:text-neutral-300">{{ tpl.body }}</div>
          </button>
        </div>
      </div>
    </div>

    <!-- Broadcast History -->
    <div class="rounded-xl border border-neutral-200 bg-white p-5 lg:col-span-7 dark:border-neutral-800 dark:bg-neutral-900">
      <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('notifications.history') }}</h2>
      <div class="mt-4 divide-y divide-neutral-200 dark:divide-neutral-800">
        <div v-for="camp in campaigns" :key="camp.id" class="py-3.5 text-sm">
          <div class="flex items-center justify-between gap-2">
            <span class="font-bold text-neutral-950 dark:text-white">{{ camp.title }}</span>
            <span class="text-xs font-mono font-medium text-neutral-700 dark:text-neutral-300">{{ formatDateTime(camp.sentAt) }}</span>
          </div>
          <p class="mt-1 text-xs font-medium text-neutral-800 dark:text-neutral-200">{{ camp.message }}</p>
          <div class="mt-2 text-[11px] font-semibold text-neutral-700 dark:text-neutral-300 tabular-nums">
            {{ camp.channel.toUpperCase() }} · {{ camp.audience.replace('_', ' ') }} · {{ formatNumber(camp.recipientCount) }} recipients
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
