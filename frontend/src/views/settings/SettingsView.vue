<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { appEnv } from '@/config/env';
import { settingsService } from '@/services/settings/settingsService';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/tenant';
import { useToastStore } from '@/stores/toast';
import type { AuditLog, PermissionAction, ResourceModule, RoleDefinition } from '@/types';
import { formatDateTime } from '@/utils/formatters';

const { t } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const activeTab = ref<'branding' | 'pricing' | 'integrations' | 'rbac' | 'audit'>('branding');

const brandForm = ref({ ...tenantStore.branding });
const fareForm = ref({ ...tenantStore.fareConfig });
const moduleForm = ref({ ...tenantStore.modules });

const roles = ref<RoleDefinition[]>([]);
const selectedRoleKey = ref<string>('dispatcher');
const auditLogs = ref<AuditLog[]>([]);

const rbacModules: ResourceModule[] = [
  'company_dashboard',
  'dispatch',
  'call_center',
  'drivers',
  'passengers',
  'rides',
  'deliveries',
  'finance',
  'support',
  'notifications',
  'reports',
  'settings',
  'rbac',
  'audit_logs',
];

const rbacActions: PermissionAction[] = [
  'view',
  'create',
  'edit',
  'delete',
  'approve',
  'reject',
  'assign',
  'export',
  'manage_settings',
];

function syncForms(): void {
  brandForm.value = { ...tenantStore.branding };
  fareForm.value = { ...tenantStore.fareConfig };
  moduleForm.value = { ...tenantStore.modules };
}

async function loadSecurityData(): Promise<void> {
  const [roleList, logs] = await Promise.all([
    settingsService.listRoles(),
    settingsService.listAuditLogs(tenantStore.activeCompanyId, authStore.isSuperAdmin),
  ]);
  roles.value = roleList;
  auditLogs.value = logs;
}

async function saveBranding(): Promise<void> {
  await tenantStore.updateBranding(brandForm.value);
  settingsService.recordAudit({
    companyId: tenantStore.activeCompanyId,
    actorName: authStore.user?.name || 'Admin',
    actorRole: authStore.user?.role || 'company_admin',
    action: 'settings.branding_updated',
    resource: brandForm.value.companyName,
    details: 'Updated white-label branding and localization settings.',
  });
  await loadSecurityData();
  toastStore.push({ title: t('settings.branding'), description: t('app.save'), variant: 'success' });
}

async function savePricing(): Promise<void> {
  await tenantStore.updateFareConfig(fareForm.value);
  settingsService.recordAudit({
    companyId: tenantStore.activeCompanyId,
    actorName: authStore.user?.name || 'Admin',
    actorRole: authStore.user?.role || 'company_admin',
    action: 'settings.fare_updated',
    resource: 'Fare Configuration',
    details: `Base ${fareForm.value.baseFare}, PerKm ${fareForm.value.perKm}, Commission ${fareForm.value.commissionPercent}%`,
  });
  await loadSecurityData();
  toastStore.push({ title: t('settings.pricing'), description: t('app.save'), variant: 'success' });
}

async function saveModules(): Promise<void> {
  await tenantStore.updateModules(moduleForm.value);
  toastStore.push({ title: t('settings.integrations'), description: t('app.save'), variant: 'success' });
}

async function togglePerm(module: ResourceModule, action: PermissionAction): Promise<void> {
  const updated = await settingsService.togglePermission(selectedRoleKey.value, module, action);
  const idx = roles.value.findIndex((r) => r.key === updated.key);
  if (idx !== -1) roles.value[idx] = updated;
  await authStore.syncRoles();
  toastStore.push({ title: updated.name, description: `${module} · ${action}`, variant: 'info' });
}

onMounted(() => {
  syncForms();
  void loadSecurityData();
});

watch(() => tenantStore.activeCompanyId, () => {
  syncForms();
  void loadSecurityData();
});
</script>

<template>
  <div class="space-y-6">
    <!-- Tab Selector -->
    <div class="flex flex-wrap items-center gap-1 rounded-xl border border-neutral-200 bg-white p-1.5 dark:border-neutral-800 dark:bg-neutral-900">
      <button
        v-for="tab in ([
          { key: 'branding', label: t('settings.branding') },
          { key: 'pricing', label: t('settings.pricing') },
          { key: 'integrations', label: t('settings.integrations') },
          { key: 'rbac', label: t('settings.rbac') },
          { key: 'audit', label: t('settings.auditLogs') },
        ] as const)"
        :key="tab.key"
        type="button"
        @click="activeTab = tab.key"
        class="rounded-lg px-3.5 py-2 text-xs font-bold transition-colors whitespace-nowrap"
        :class="
          activeTab === tab.key
            ? 'bg-neutral-950 text-amber-300 dark:bg-amber-400 dark:text-neutral-950'
            : 'text-neutral-800 hover:bg-neutral-100 dark:text-neutral-200 dark:hover:bg-neutral-800'
        "
      >
        {{ tab.label }}
      </button>
    </div>

    <!-- White-Label Branding & Localization -->
    <div v-if="activeTab === 'branding'" class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
      <form class="space-y-5 max-w-3xl" @submit.prevent="saveBranding">
        <div class="grid gap-4 sm:grid-cols-2">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('settings.companyName') }}</label>
            <input v-model="brandForm.companyName" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Tagline</label>
            <input v-model="brandForm.tagline" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Support Phone</label>
            <input v-model="brandForm.supportPhone" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Support Email</label>
            <input v-model="brandForm.supportEmail" type="email" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Currency</label>
            <input v-model="brandForm.currency" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Time Zone</label>
            <input v-model="brandForm.timezone" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
        </div>

        <div class="grid gap-4 sm:grid-cols-3">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('settings.primaryColor') }}</label>
            <input v-model="brandForm.primaryColor" type="color" class="mt-1 h-10 w-full rounded border border-neutral-300 dark:border-neutral-700" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('settings.secondaryColor') }}</label>
            <input v-model="brandForm.secondaryColor" type="color" class="mt-1 h-10 w-full rounded border border-neutral-300 dark:border-neutral-700" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('settings.accentColor') }}</label>
            <input v-model="brandForm.accentColor" type="color" class="mt-1 h-10 w-full rounded border border-neutral-300 dark:border-neutral-700" />
          </div>
        </div>

        <button type="submit" class="rounded-lg bg-neutral-950 px-5 py-2.5 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950">
          {{ t('app.save') }}
        </button>
      </form>
    </div>

    <!-- Fare & Commission Pricing -->
    <div v-if="activeTab === 'pricing'" class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
      <form class="space-y-4 max-w-2xl" @submit.prevent="savePricing">
        <div class="grid gap-4 sm:grid-cols-2">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('finance.baseFare') }} ({{ fareForm.currency }})</label>
            <input v-model.number="fareForm.baseFare" type="number" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 tabular-nums dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('finance.perKm') }} ({{ fareForm.currency }})</label>
            <input v-model.number="fareForm.perKm" type="number" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 tabular-nums dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('finance.perMinute') }} ({{ fareForm.currency }})</label>
            <input v-model.number="fareForm.perMinute" type="number" step="0.5" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 tabular-nums dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('finance.commission') }} (%)</label>
            <input v-model.number="fareForm.commissionPercent" type="number" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 tabular-nums dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Delivery Base Fare ({{ fareForm.currency }})</label>
            <input v-model.number="fareForm.deliveryBaseFare" type="number" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 tabular-nums dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Delivery Per Km ({{ fareForm.currency }})</label>
            <input v-model.number="fareForm.deliveryPerKm" type="number" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 tabular-nums dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
        </div>
        <button type="submit" class="rounded-lg bg-neutral-950 px-5 py-2.5 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950">
          {{ t('app.save') }}
        </button>
      </form>
    </div>

    <!-- Integrations & Modules -->
    <div v-if="activeTab === 'integrations'" class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
      <div class="space-y-5 max-w-2xl">
        <div class="space-y-2">
          <h3 class="font-display text-sm font-bold text-neutral-950 dark:text-white">Tenant Feature Modules</h3>
          <label class="flex items-center gap-2.5 text-sm font-medium text-neutral-900 dark:text-neutral-100">
            <input v-model="moduleForm.delivery" type="checkbox" class="rounded text-amber-600" />
            <span>Enable Delivery &amp; Courier Module</span>
          </label>
          <label class="flex items-center gap-2.5 text-sm font-medium text-neutral-900 dark:text-neutral-100">
            <input v-model="moduleForm.callCenter" type="checkbox" class="rounded text-amber-600" />
            <span>Enable Call Center Desk</span>
          </label>
          <label class="flex items-center gap-2.5 text-sm font-medium text-neutral-900 dark:text-neutral-100">
            <input v-model="moduleForm.walletPayouts" type="checkbox" class="rounded text-amber-600" />
            <span>Enable Driver Wallet &amp; Telebirr/CBE Payouts</span>
          </label>
        </div>

        <div class="border-t border-neutral-200 pt-4 text-xs space-y-1.5 dark:border-neutral-800">
          <div><span class="font-bold text-neutral-950 dark:text-white">Laravel API Endpoint:</span> <span class="font-mono font-medium text-neutral-700 dark:text-neutral-200">{{ appEnv.apiBaseUrl }}</span></div>
          <div><span class="font-bold text-neutral-950 dark:text-white">API Mode:</span> <span class="font-mono font-medium text-neutral-700 dark:text-neutral-200">{{ appEnv.apiMode }}</span></div>
          <div><span class="font-bold text-neutral-950 dark:text-white">Google Maps Key:</span> <span class="font-mono font-medium text-neutral-700 dark:text-neutral-200">{{ appEnv.googleMapsApiKey ? 'Configured via VITE_GOOGLE_MAPS_API_KEY' : 'Tactical Fallback Active' }}</span></div>
        </div>

        <button type="button" @click="saveModules" class="rounded-lg bg-neutral-950 px-5 py-2.5 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950">
          {{ t('app.save') }}
        </button>
      </div>
    </div>

    <!-- Visual RBAC Permission Matrix -->
    <div v-if="activeTab === 'rbac'" class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
      <div class="flex flex-wrap items-center justify-between gap-4 mb-4">
        <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('settings.rbac') }}</h2>
        <select v-model="selectedRoleKey" class="rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-xs font-bold text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
          <option v-for="r in roles" :key="r.key" :value="r.key">{{ r.name }}</option>
        </select>
      </div>

      <div class="overflow-x-auto overscroll-x-contain">
        <table class="w-full border-collapse text-left text-xs">
          <thead>
            <tr class="border-b border-neutral-200 text-neutral-800 dark:border-neutral-800 dark:text-neutral-100">
              <th class="py-2.5 pr-4 font-bold">Module</th>
              <th v-for="act in rbacActions" :key="act" class="px-2 py-2.5 text-center font-bold capitalize">
                {{ act.replace('_', ' ') }}
              </th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-200 dark:divide-neutral-800">
            <tr v-for="mod in rbacModules" :key="mod">
              <td class="py-2.5 pr-4 font-semibold capitalize text-neutral-950 dark:text-white">
                {{ mod.replace(/_/g, ' ') }}
              </td>
              <td v-for="act in rbacActions" :key="act" class="px-2 py-2.5 text-center">
                <input
                  type="checkbox"
                  :disabled="selectedRoleKey === 'super_admin'"
                  :checked="Boolean(roles.find((r) => r.key === selectedRoleKey)?.permissions[mod]?.includes(act))"
                  @change="togglePerm(mod, act)"
                  class="rounded border-neutral-400 text-amber-600 focus:ring-amber-500"
                />
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Audit Logs -->
    <div v-if="activeTab === 'audit'" class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
      <h2 class="mb-4 font-display text-sm font-bold text-neutral-950 dark:text-white">{{ t('settings.auditLogs') }}</h2>
      <div class="divide-y divide-neutral-200 dark:divide-neutral-800">
        <div v-for="log in auditLogs" :key="log.id" class="flex flex-wrap items-center justify-between gap-2 py-3 text-xs">
          <div>
            <div class="font-bold text-neutral-950 dark:text-white">
              {{ log.actorName }} · <span class="font-mono text-amber-800 dark:text-amber-300">{{ log.action }}</span>
            </div>
            <div class="mt-0.5 font-medium text-neutral-700 dark:text-neutral-200">{{ log.resource }} — {{ log.details }}</div>
          </div>
          <div class="font-mono font-medium text-neutral-700 dark:text-neutral-300 text-right">
            <div>{{ formatDateTime(log.createdAt) }}</div>
            <div>{{ log.ipAddress }}</div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>
