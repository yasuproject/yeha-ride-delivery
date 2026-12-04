<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { Building2, Car, Plus, Route, Users } from 'lucide-vue-next';
import DataTable, { type TableColumn } from '@/components/ui/DataTable.vue';
import MetricCard from '@/components/ui/MetricCard.vue';
import SlideDrawer from '@/components/ui/SlideDrawer.vue';
import StatusLabel from '@/components/ui/StatusLabel.vue';
import { companyService } from '@/services/admin/companyService';
import { settingsService } from '@/services/settings/settingsService';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/tenant';
import { useToastStore } from '@/stores/toast';
import type { CompanyTenant } from '@/types';
import { formatCurrency, formatNumber } from '@/utils/formatters';

const { t } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const loading = ref(false);
const drawerOpen = ref(false);
const editingCompany = ref<CompanyTenant | null>(null);

const form = ref({
  companyName: '',
  slug: '',
  tagline: '',
  primaryColor: '#111111',
  secondaryColor: '#D4AF37',
  accentColor: '#C59B27',
  supportEmail: '',
  supportPhone: '',
  subscriptionPlan: 'growth' as CompanyTenant['subscriptionPlan'],
  deliveryModule: true,
  callCenterModule: true,
});

const companies = computed(() => tenantStore.companies);
const activeCount = computed(() => companies.value.filter((c) => c.status === 'active').length);
const suspendedCount = computed(() => companies.value.filter((c) => c.status === 'suspended').length);
const totalDrivers = computed(() => companies.value.reduce((s, c) => s + c.stats.totalDrivers, 0));
const totalPassengers = computed(() => companies.value.reduce((s, c) => s + c.stats.totalPassengers, 0));
const totalRides = computed(() => companies.value.reduce((s, c) => s + c.stats.totalRides, 0));
const platformRevenue = computed(() => companies.value.reduce((s, c) => s + c.stats.monthlyRevenue, 0));

const columns = computed<TableColumn[]>(() => [
  { key: 'company', label: t('nav.companies'), sortable: true },
  { key: 'subscriptionPlan', label: t('superAdmin.plan'), sortable: true },
  { key: 'drivers', label: t('nav.drivers'), align: 'right', sortable: true },
  { key: 'rides', label: t('nav.rides'), align: 'right', sortable: true },
  { key: 'revenue', label: t('superAdmin.platformRevenue'), align: 'right', sortable: true },
  { key: 'status', label: t('app.filter'), sortable: true },
  { key: 'actions', label: t('app.actions'), align: 'right' },
]);

function openCreateDrawer(): void {
  editingCompany.value = null;
  form.value = {
    companyName: '',
    slug: '',
    tagline: 'Urban Mobility Partner',
    primaryColor: '#111111',
    secondaryColor: '#D4AF37',
    accentColor: '#C59B27',
    supportEmail: '',
    supportPhone: '+251 34 ',
    subscriptionPlan: 'growth',
    deliveryModule: true,
    callCenterModule: true,
  };
  drawerOpen.value = true;
}

function openEditDrawer(comp: CompanyTenant): void {
  editingCompany.value = comp;
  form.value = {
    companyName: comp.branding.companyName,
    slug: comp.slug,
    tagline: comp.branding.tagline,
    primaryColor: comp.branding.primaryColor,
    secondaryColor: comp.branding.secondaryColor,
    accentColor: comp.branding.accentColor,
    supportEmail: comp.branding.supportEmail,
    supportPhone: comp.branding.supportPhone,
    subscriptionPlan: comp.subscriptionPlan,
    deliveryModule: comp.modules.delivery,
    callCenterModule: comp.modules.callCenter,
  };
  drawerOpen.value = true;
}

async function saveCompany(): Promise<void> {
  if (!form.value.companyName.trim()) return;
  if (editingCompany.value) {
    await companyService.update(editingCompany.value.id, {
      subscriptionPlan: form.value.subscriptionPlan,
      branding: {
        ...editingCompany.value.branding,
        companyName: form.value.companyName,
        tagline: form.value.tagline,
        primaryColor: form.value.primaryColor,
        secondaryColor: form.value.secondaryColor,
        accentColor: form.value.accentColor,
        supportEmail: form.value.supportEmail,
        supportPhone: form.value.supportPhone,
      },
      modules: {
        ...editingCompany.value.modules,
        delivery: form.value.deliveryModule,
        callCenter: form.value.callCenterModule,
      },
    });
    settingsService.recordAudit({
      companyId: editingCompany.value.id,
      actorName: authStore.user?.name || 'Super Admin',
      actorRole: 'super_admin',
      action: 'company.updated',
      resource: form.value.companyName,
      details: 'Updated tenant branding, subscription plan, and module flags.',
    });
  } else {
    const slug =
      form.value.slug.trim() ||
      form.value.companyName.toLowerCase().replace(/[^a-z0-9]+/g, '-');
    await companyService.create({
      slug,
      status: 'active',
      subscriptionPlan: form.value.subscriptionPlan,
      subscriptionExpiresAt: '2027-12-31',
      branding: {
        companyName: form.value.companyName,
        tagline: form.value.tagline,
        logoText: form.value.companyName.slice(0, 4).toUpperCase(),
        primaryColor: form.value.primaryColor,
        secondaryColor: form.value.secondaryColor,
        accentColor: form.value.accentColor,
        supportPhone: form.value.supportPhone,
        supportEmail: form.value.supportEmail,
        address: 'Mekelle, Tigray, Ethiopia',
        website: `https://${slug}.et`,
        currency: 'ETB',
        timezone: 'Africa/Addis_Ababa',
        defaultLanguage: 'en',
        enabledLanguages: ['en', 'am', 'ti'],
        dateFormat: 'YYYY-MM-DD',
        numberFormat: '1,234.56',
      },
      modules: {
        rideHailing: true,
        delivery: form.value.deliveryModule,
        callCenter: form.value.callCenterModule,
        corporateAccounts: false,
        walletPayouts: true,
      },
      fareConfig: {
        baseFare: 130,
        perKm: 40,
        perMinute: 3,
        minimumFare: 150,
        commissionPercent: 15,
        deliveryBaseFare: 110,
        deliveryPerKm: 32,
        cancellationFee: 50,
        currency: 'ETB',
      },
    });
  }
  await tenantStore.fetchCompanies();
  drawerOpen.value = false;
  toastStore.push({ title: form.value.companyName, description: t('app.save'), variant: 'success' });
}

async function toggleStatus(comp: CompanyTenant): Promise<void> {
  const next = comp.status === 'active' ? 'suspended' : 'active';
  await companyService.setStatus(comp.id, next);
  await tenantStore.fetchCompanies();
  toastStore.push({
    title: comp.branding.companyName,
    description: t(`statuses.${next}`),
    variant: next === 'active' ? 'success' : 'warning',
  });
}

onMounted(async () => {
  loading.value = true;
  try {
    await tenantStore.fetchCompanies();
  } finally {
    loading.value = false;
  }
});
</script>

<template>
  <div class="space-y-6">
    <!-- Top KPI Grid -->
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
      <MetricCard
        :label="t('superAdmin.totalCompanies')"
        :value="companies.length"
        :detail="`${activeCount} ${t('statuses.active')} · ${suspendedCount} ${t('statuses.suspended')}`"
      >
        <template #icon><Building2 class="h-4 w-4 text-amber-800 dark:text-amber-300" /></template>
      </MetricCard>
      <MetricCard
        :label="t('superAdmin.totalDrivers')"
        :value="formatNumber(totalDrivers)"
        :detail="`${formatNumber(totalPassengers)} ${t('superAdmin.totalPassengers')}`"
      >
        <template #icon><Car class="h-4 w-4 text-neutral-700 dark:text-neutral-200" /></template>
      </MetricCard>
      <MetricCard
        :label="t('superAdmin.totalRides')"
        :value="formatNumber(totalRides)"
        :detail="t('app.thisMonth')"
      >
        <template #icon><Route class="h-4 w-4 text-neutral-700 dark:text-neutral-200" /></template>
      </MetricCard>
      <MetricCard
        :label="t('superAdmin.platformRevenue')"
        :value="formatCurrency(platformRevenue)"
        :detail="t('app.thisMonth')"
        accent
      >
        <template #icon><Users class="h-4 w-4 text-amber-800 dark:text-amber-300" /></template>
      </MetricCard>
    </div>

    <!-- Companies Management Table -->
    <DataTable :columns="columns" :rows="companies" :loading="loading" @row-click="openEditDrawer">
      <template #toolbar>
        <button
          type="button"
          @click="openCreateDrawer"
          class="inline-flex items-center gap-2 rounded-lg bg-neutral-950 px-4 py-2 text-xs font-semibold text-amber-400 hover:bg-neutral-800 dark:bg-amber-400 dark:text-neutral-950 dark:hover:bg-amber-300"
        >
          <Plus class="h-3.5 w-3.5" />
          <span>{{ t('superAdmin.registerCompany') }}</span>
        </button>
      </template>

      <template #cell-company="{ row }">
        <div class="flex items-center gap-3">
          <div
            class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md text-xs font-bold"
            :style="{ backgroundColor: row.branding.primaryColor, color: row.branding.secondaryColor }"
          >
            {{ row.branding.logoText.slice(0, 2) }}
          </div>
          <div>
            <div class="font-semibold text-neutral-950 dark:text-white">{{ row.branding.companyName }}</div>
            <div class="text-xs font-medium text-neutral-700 dark:text-neutral-300">{{ row.branding.supportEmail }}</div>
          </div>
        </div>
      </template>

      <template #cell-subscriptionPlan="{ row }">
        <span class="capitalize text-xs font-semibold text-neutral-800 dark:text-neutral-200">
          {{ row.subscriptionPlan }} · {{ row.subscriptionExpiresAt }}
        </span>
      </template>

      <template #cell-drivers="{ row }">
        {{ formatNumber(row.stats.totalDrivers) }}
      </template>

      <template #cell-rides="{ row }">
        {{ formatNumber(row.stats.totalRides) }}
      </template>

      <template #cell-revenue="{ row }">
        <span class="font-semibold">{{ formatCurrency(row.stats.monthlyRevenue) }}</span>
      </template>

      <template #cell-status="{ row }">
        <StatusLabel :status="row.status" />
      </template>

      <template #cell-actions="{ row }">
        <div class="flex items-center justify-end gap-2" @click.stop>
          <button
            type="button"
            @click="tenantStore.setActiveTenant(row.id)"
            class="rounded-md border border-neutral-300 px-2.5 py-1 text-xs font-semibold text-neutral-900 hover:bg-neutral-100 dark:border-neutral-700 dark:text-white dark:hover:bg-neutral-800"
          >
            Inspect
          </button>
          <button
            type="button"
            @click="toggleStatus(row)"
            class="rounded-md border border-neutral-300 px-2.5 py-1 text-xs font-semibold hover:bg-neutral-100 dark:border-neutral-700 dark:hover:bg-neutral-800"
            :class="row.status === 'active' ? 'text-red-800 dark:text-red-300' : 'text-emerald-800 dark:text-emerald-300'"
          >
            {{ row.status === 'active' ? t('app.suspend') : t('app.activate') }}
          </button>
        </div>
      </template>
    </DataTable>

    <!-- System Integration Readiness Summary -->
    <div class="rounded-xl border border-neutral-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900">
      <h3 class="font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('superAdmin.systemHealth') }}</h3>
      <div class="mt-4 grid gap-4 sm:grid-cols-3 text-xs">
        <div class="border-t border-neutral-200 pt-3 dark:border-neutral-800">
          <div class="font-bold text-neutral-950 dark:text-white">Laravel 12 API Gateway</div>
          <div class="mt-1 font-medium text-neutral-700 dark:text-neutral-200">Tenant isolation enforced via X-Tenant-ID &amp; Sanctum</div>
        </div>
        <div class="border-t border-neutral-200 pt-3 dark:border-neutral-800">
          <div class="font-bold text-neutral-950 dark:text-white">Ably Real-Time Channels</div>
          <div class="mt-1 font-medium text-neutral-700 dark:text-neutral-200">Scoped channels: tenant:{id}:dispatch &amp; drivers</div>
        </div>
        <div class="border-t border-neutral-200 pt-3 dark:border-neutral-800">
          <div class="font-bold text-neutral-950 dark:text-white">Google Maps Dispatch</div>
          <div class="mt-1 font-medium text-neutral-700 dark:text-neutral-200">AdvancedMarkerElement + Routes API configured</div>
        </div>
      </div>
    </div>

    <!-- Register / Edit Company Drawer -->
    <SlideDrawer
      :open="drawerOpen"
      :title="editingCompany ? t('superAdmin.editCompany') : t('superAdmin.registerCompany')"
      @close="drawerOpen = false"
    >
      <form class="space-y-4" @submit.prevent="saveCompany">
        <div>
          <label class="block text-xs font-semibold text-neutral-700 dark:text-neutral-300">{{ t('settings.companyName') }}</label>
          <input
            v-model="form.companyName"
            required
            type="text"
            class="mt-1 w-full rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900"
          />
        </div>
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-semibold text-neutral-700 dark:text-neutral-300">Support Email</label>
            <input
              v-model="form.supportEmail"
              type="email"
              class="mt-1 w-full rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900"
            />
          </div>
          <div>
            <label class="block text-xs font-semibold text-neutral-700 dark:text-neutral-300">Support Phone</label>
            <input
              v-model="form.supportPhone"
              type="text"
              class="mt-1 w-full rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900"
            />
          </div>
        </div>
        <div>
          <label class="block text-xs font-semibold text-neutral-700 dark:text-neutral-300">{{ t('superAdmin.plan') }}</label>
          <select
            v-model="form.subscriptionPlan"
            class="mt-1 w-full rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900"
          >
            <option value="starter">Starter</option>
            <option value="growth">Growth</option>
            <option value="enterprise">Enterprise</option>
          </select>
        </div>
        <div class="grid grid-cols-3 gap-3">
          <div>
            <label class="block text-xs font-semibold text-neutral-700 dark:text-neutral-300">{{ t('settings.primaryColor') }}</label>
            <input v-model="form.primaryColor" type="color" class="mt-1 h-9 w-full rounded border border-neutral-200" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-neutral-700 dark:text-neutral-300">{{ t('settings.secondaryColor') }}</label>
            <input v-model="form.secondaryColor" type="color" class="mt-1 h-9 w-full rounded border border-neutral-200" />
          </div>
          <div>
            <label class="block text-xs font-semibold text-neutral-700 dark:text-neutral-300">{{ t('settings.accentColor') }}</label>
            <input v-model="form.accentColor" type="color" class="mt-1 h-9 w-full rounded border border-neutral-200" />
          </div>
        </div>
        <div class="space-y-2 border-t border-neutral-200 pt-3 dark:border-neutral-800">
          <div class="text-xs font-semibold text-neutral-700 dark:text-neutral-300">{{ t('superAdmin.modules') }}</div>
          <label class="flex items-center gap-2 text-xs text-neutral-700 dark:text-neutral-300">
            <input v-model="form.deliveryModule" type="checkbox" class="rounded text-amber-600" />
            <span>{{ t('nav.deliveries') }}</span>
          </label>
          <label class="flex items-center gap-2 text-xs text-neutral-700 dark:text-neutral-300">
            <input v-model="form.callCenterModule" type="checkbox" class="rounded text-amber-600" />
            <span>{{ t('nav.callCenter') }}</span>
          </label>
        </div>
      </form>
      <template #footer>
        <div class="flex justify-end gap-2">
          <button type="button" @click="drawerOpen = false" class="rounded-lg border border-neutral-200 px-4 py-2 text-xs font-medium dark:border-neutral-700">
            {{ t('app.cancel') }}
          </button>
          <button
            type="button"
            @click="saveCompany"
            class="rounded-lg bg-neutral-950 px-4 py-2 text-xs font-semibold text-amber-400 dark:bg-amber-400 dark:text-neutral-950"
          >
            {{ t('app.save') }}
          </button>
        </div>
      </template>
    </SlideDrawer>
  </div>
</template>
