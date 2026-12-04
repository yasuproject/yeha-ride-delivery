<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Plus } from 'lucide-vue-next';
import DoughnutChart from '@/components/charts/DoughnutChart.vue';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import MetricCard from '@/components/ui/MetricCard.vue';
import SlideDrawer from '@/components/ui/SlideDrawer.vue';
import StatusLabel from '@/components/ui/StatusLabel.vue';
import { financeService } from '@/services/finance/financeService';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/tenant';
import { useThemeStore } from '@/stores/theme';
import { useToastStore } from '@/stores/toast';
import type { PayoutRequest, Transaction } from '@/types';
import { formatCurrency, formatDateTime } from '@/utils/formatters';

const { t } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const themeStore = useThemeStore();
const toastStore = useToastStore();

const transactions = ref<Transaction[]>([]);
const payouts = ref<PayoutRequest[]>([]);
const loading = ref(false);
const entryDrawerOpen = ref(false);

const entryForm = ref({
  type: 'wallet_deposit' as 'wallet_deposit' | 'refund' | 'withdrawal',
  amount: 500,
  paymentMethod: 'telebirr' as Transaction['paymentMethod'],
  partyName: '',
  partyRole: 'passenger' as Transaction['partyRole'],
});

const totalInflow = computed(() =>
  transactions.value.filter((t) => t.direction === 'credit').reduce((s, t) => s + t.amount, 0)
);
const totalCommission = computed(() =>
  transactions.value.filter((t) => t.type === 'commission').reduce((s, t) => s + t.amount, 0)
);
const totalPayouts = computed(() =>
  transactions.value.filter((t) => t.type === 'driver_payout').reduce((s, t) => s + t.amount, 0)
);

const columns = computed<TableColumn[]>(() => [
  { key: 'reference', label: 'Ref', sortable: true },
  { key: 'type', label: 'Type', sortable: true },
  { key: 'partyName', label: 'Party', sortable: true },
  { key: 'paymentMethod', label: t('rides.paymentMethod'), sortable: true },
  { key: 'amount', label: 'Amount', align: 'right', sortable: true },
  { key: 'status', label: t('app.filter'), sortable: true },
]);

async function loadFinance(): Promise<void> {
  loading.value = true;
  try {
    const cid = tenantStore.activeCompanyId;
    const [txns, pay] = await Promise.all([
      financeService.listTransactions(cid),
      financeService.listPayouts(cid),
    ]);
    transactions.value = txns;
    payouts.value = pay;
  } finally {
    loading.value = false;
  }
}

async function handlePayout(id: string, action: 'approved' | 'rejected'): Promise<void> {
  await financeService.processPayout(id, action);
  await loadFinance();
  toastStore.push({ title: 'Payout Updated', description: t(`statuses.${action}`), variant: action === 'approved' ? 'success' : 'warning' });
}

async function handleRecordEntry(): Promise<void> {
  if (!entryForm.value.partyName.trim() || entryForm.value.amount <= 0) return;
  await financeService.recordManualEntry(tenantStore.activeCompanyId, {
    ...entryForm.value,
    currency: tenantStore.branding.currency,
  });
  entryDrawerOpen.value = false;
  await loadFinance();
  toastStore.push({ title: entryForm.value.partyName, description: 'Ledger entry recorded', variant: 'success' });
}

onMounted(loadFinance);
watch(() => tenantStore.activeCompanyId, loadFinance);
</script>

<template>
  <div class="space-y-6">
    <!-- Financial KPIs -->
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      <MetricCard :label="t('admin.todayRevenue')" :value="formatCurrency(totalInflow, tenantStore.branding.currency)" accent />
      <MetricCard :label="t('admin.companyCommission')" :value="formatCurrency(totalCommission, tenantStore.branding.currency)" :detail="`${tenantStore.fareConfig.commissionPercent}% rate`" />
      <MetricCard :label="t('finance.payoutQueue')" :value="payouts.filter((p) => p.status === 'pending').length" :detail="formatCurrency(totalPayouts, tenantStore.branding.currency) + ' settled'" />
      <MetricCard
        :label="t('finance.fareModel')"
        :value="`${tenantStore.fareConfig.baseFare} ${tenantStore.branding.currency}`"
        :detail="`${tenantStore.fareConfig.perKm}/km · ${tenantStore.fareConfig.perMinute}/min`"
      />
    </div>

    <!-- Payout Queue & Payment Split -->
    <div class="grid gap-6 lg:grid-cols-12">
      <div class="rounded-xl border border-neutral-200 bg-white p-5 lg:col-span-7 dark:border-neutral-800 dark:bg-neutral-900">
        <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('finance.payoutQueue') }}</h2>
        <div class="mt-3 divide-y divide-neutral-200 dark:divide-neutral-800">
          <div v-for="pay in payouts" :key="pay.id" class="flex flex-wrap items-center justify-between gap-3 py-3 text-xs">
            <div>
              <div class="font-bold text-neutral-950 dark:text-white">{{ pay.driverName }}</div>
              <div class="font-medium text-neutral-700 dark:text-neutral-300">{{ pay.method.toUpperCase() }} · {{ pay.accountRef }} · {{ formatDateTime(pay.requestedAt) }}</div>
            </div>
            <div class="flex items-center gap-3">
              <span class="font-bold text-neutral-950 dark:text-white tabular-nums">{{ formatCurrency(pay.amount, pay.currency) }}</span>
              <StatusLabel :status="pay.status" />
              <div v-if="pay.status === 'pending' && authStore.can('finance', 'approve')" class="flex gap-1.5">
                <button type="button" @click="handlePayout(pay.id, 'approved')" class="rounded bg-emerald-700 px-2.5 py-1 text-[11px] font-bold text-white">{{ t('app.approve') }}</button>
                <button type="button" @click="handlePayout(pay.id, 'rejected')" class="rounded border border-red-400 px-2.5 py-1 text-[11px] font-bold text-red-800 dark:border-red-700 dark:text-red-300">{{ t('app.reject') }}</button>
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="rounded-xl border border-neutral-200 bg-white p-5 lg:col-span-5 dark:border-neutral-800 dark:bg-neutral-900">
        <h2 class="mb-3 font-display text-sm font-bold text-neutral-950 dark:text-white">Payment Channels</h2>
        <DoughnutChart
          :labels="[t('finance.cashPayments'), t('finance.digitalPayments'), 'Wallet']"
          :values="[42, 46, 12]"
          :colors="[themeStore.isDark ? '#E5E5E5' : '#111111', '#D4AF37', '#16A34A']"
        />
      </div>
    </div>

    <!-- Transactions Ledger -->
    <DataTable :columns="columns" :rows="transactions" :loading="loading">
      <template #toolbar>
        <button
          v-if="authStore.can('finance', 'create')"
          type="button"
          @click="entryDrawerOpen = true"
          class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-950 px-3.5 py-2 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950"
        >
          <Plus class="h-3.5 w-3.5" />
          <span>{{ t('finance.recordDeposit') }}</span>
        </button>
      </template>

      <template #cell-reference="{ row }">
        <div class="font-mono font-bold text-neutral-950 dark:text-white">{{ row.reference }}</div>
        <div class="text-xs font-medium text-neutral-700 dark:text-neutral-300">{{ formatDateTime(row.createdAt) }}</div>
      </template>
      <template #cell-type="{ row }">
        <span class="capitalize text-xs font-semibold text-neutral-950 dark:text-white">{{ row.type.replace(/_/g, ' ') }}</span>
      </template>
      <template #cell-paymentMethod="{ row }">
        <span class="uppercase text-xs font-semibold text-neutral-800 dark:text-neutral-200">{{ row.paymentMethod.replace('_', ' ') }}</span>
      </template>
      <template #cell-amount="{ row }">
        <span :class="row.direction === 'credit' ? 'text-emerald-800 dark:text-emerald-300' : 'text-red-800 dark:text-red-300'" class="font-bold">
          {{ row.direction === 'credit' ? '+' : '-' }}{{ formatCurrency(row.amount, row.currency) }}
        </span>
      </template>
      <template #cell-status="{ row }">
        <StatusLabel :status="row.status" />
      </template>
    </DataTable>

    <SlideDrawer :open="entryDrawerOpen" :title="t('finance.recordDeposit')" @close="entryDrawerOpen = false">
      <form class="space-y-4" @submit.prevent="handleRecordEntry">
        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Entry Type</label>
          <select v-model="entryForm.type" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white">
            <option value="wallet_deposit">Wallet Deposit</option>
            <option value="refund">Refund</option>
            <option value="withdrawal">Withdrawal</option>
          </select>
        </div>
        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Account / Party Name</label>
          <input v-model="entryForm.partyName" required type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Amount ({{ tenantStore.branding.currency }})</label>
            <input v-model.number="entryForm.amount" required min="1" type="number" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Method</label>
            <select v-model="entryForm.paymentMethod" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white">
              <option value="telebirr">Telebirr</option>
              <option value="cbe_birr">CBE Birr</option>
              <option value="cash">Cash</option>
              <option value="bank_transfer">Bank Transfer</option>
            </select>
          </div>
        </div>
      </form>
      <template #footer>
        <div class="flex justify-end gap-2">
          <button type="button" @click="entryDrawerOpen = false" class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-semibold text-neutral-900 dark:border-neutral-700 dark:text-white">{{ t('app.cancel') }}</button>
          <button type="button" @click="handleRecordEntry" class="rounded-lg bg-neutral-950 px-4 py-2 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950">{{ t('app.save') }}</button>
        </div>
      </template>
    </SlideDrawer>
  </div>
</template>
