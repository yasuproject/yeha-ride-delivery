<script setup>
import { onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { appEnv } from '@/config/env';
import { settingsService } from '@/modules/settings/services/settingsService';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/app';
import { useToastStore } from '@/stores/toast';

import { formatDateTime } from '@/utils/formatters';

const { t } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const activeTab = ref('branding');

const brandForm = ref({ ...tenantStore.branding });
const fareForm = ref({ ...tenantStore.fareConfig });
const moduleForm = ref({ ...tenantStore.modules });

const smsForm = ref({
  provider: window.config?.smsProvider || 'sms_ethiopia',
  baseUrl: window.config?.smsBaseUrl || 'https://smsethiopia.com',
  apiKey: '',
  sendPath: '/api/v2/sms/send',
  statusPathPrefix: '/api/v2/sms/',
});
const smsConfiguredOnServer = Boolean(window.config?.smsConfigured);

const appUpdateForm = ref({
  latestVersion: '1.0.0',
  latestBuild: 1,
  minSupportedBuild: 1,
  force: false,
  title: 'Update available',
  message: '',
  apkUrl: '',
  updatedAt: null,
});
const savingAppUpdate = ref(false);

const roles = ref([]);
const users = ref([]);
const userForm = ref({ name: '', email: '', phone: '', role: 'company_admin', password: '', status: 'active' });
const editingUserId = ref(null);
const selectedRoleKey = ref('company_admin');
const auditLogs = ref([]);

const rbacModules = [
  'company_dashboard',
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

const rbacActions = [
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

function smsStorageKey() {
  return `yr_sms_gateway_${tenantStore.activeCompanyId || 'default'}`;
}

function loadSmsConfig() {
  const fromCompany = tenantStore.activeTenant?.modules?.smsGateway || {};
  smsForm.value = {
    ...smsForm.value,
    provider: fromCompany.provider || window.config?.smsProvider || 'sms_ethiopia',
    baseUrl: fromCompany.baseUrl || window.config?.smsBaseUrl || 'https://smsethiopia.com',
    sendPath: fromCompany.sendPath || '/api/v2/sms/send',
    statusPathPrefix: fromCompany.statusPathPrefix || '/api/v2/sms/',
  };
  try {
    const raw = localStorage.getItem(smsStorageKey());
    if (raw) {
      const parsed = JSON.parse(raw);
      // keep API key local-only reference
      if (parsed.apiKey) smsForm.value.apiKey = parsed.apiKey;
    }
  } catch {
    // ignore local config errors
  }
}

async function saveSmsConfig() {
  const payload = {
    provider: smsForm.value.provider,
    baseUrl: smsForm.value.baseUrl,
    sendPath: smsForm.value.sendPath,
    statusPathPrefix: smsForm.value.statusPathPrefix,
  };
  await tenantStore.updateModules({
    ...(tenantStore.activeTenant?.modules || {}),
    smsGateway: payload,
  });
  // API key stays local only (never stored in DB)
  localStorage.setItem(smsStorageKey(), JSON.stringify({ apiKey: smsForm.value.apiKey || '' }));
  settingsService.recordAudit({
    companyId: tenantStore.activeCompanyId,
    actorName: authStore.user?.name || 'Admin',
    actorRole: authStore.user?.role || 'company_admin',
    action: 'settings.sms_gateway_updated',
    resource: 'SMS Gateway',
    details: `Provider ${payload.provider}, Base URL ${payload.baseUrl}`,
  });
  toastStore.push({ title: 'SMS Gateway', description: t('app.save'), variant: 'success' });
}

async function loadAppUpdateSettings() {
  try {
    const data = await settingsService.getAppUpdateSettings();
    appUpdateForm.value = { ...appUpdateForm.value, ...data };
  } catch (error) {
    // keep defaults if endpoint unavailable
  }
}

async function saveAppUpdateSettings() {
  savingAppUpdate.value = true;
  try {
    const saved = await settingsService.updateAppUpdateSettings({
      latestVersion: appUpdateForm.value.latestVersion,
      latestBuild: Number(appUpdateForm.value.latestBuild || 0),
      minSupportedBuild: Number(appUpdateForm.value.minSupportedBuild || 0),
      force: Boolean(appUpdateForm.value.force),
      title: appUpdateForm.value.title,
      message: appUpdateForm.value.message,
      apkUrl: appUpdateForm.value.apkUrl,
    });
    appUpdateForm.value = { ...appUpdateForm.value, ...saved };
    toastStore.push({ title: 'App Update', description: 'Update settings saved.', variant: 'success' });
  } catch (error) {
    toastStore.push({ title: 'App Update', description: error?.message || 'Could not save update settings.', variant: 'danger' });
  } finally {
    savingAppUpdate.value = false;
  }
}

function syncForms() {
  brandForm.value = { ...tenantStore.branding };
  fareForm.value = { ...tenantStore.fareConfig };
  moduleForm.value = { ...tenantStore.modules };
  loadSmsConfig();
}

async function loadSecurityData() {
  const [roleList, logs] = await Promise.all([
    settingsService.listRoles(),
    settingsService.listAuditLogs(tenantStore.activeCompanyId, authStore.isSuperAdmin),
  ]);
  roles.value = roleList;
  auditLogs.value = logs;
}

async function loadUsers() {
  try {
    users.value = await settingsService.listUsers();
  } catch (e) {
    users.value = [];
  }
}

async function createUser() {
  try {
    if (!userForm.value.name || !userForm.value.email || !userForm.value.password) {
      toastStore.push({ title: 'Users', description: 'Name, email and password are required.', variant: 'error' });
      return;
    }
    await settingsService.createUser({ ...userForm.value });
    toastStore.push({ title: 'User created', description: userForm.value.email, variant: 'success' });
    userForm.value = { name: '', email: '', phone: '', role: 'company_admin', password: '', status: 'active' };
    editingUserId.value = null;
    await loadUsers();
  } catch (e) {
    toastStore.push({ title: 'Users', description: e?.response?.data?.message || 'Could not create user.', variant: 'error' });
  }
}

function startEditUser(u) {
  editingUserId.value = u.id;
  userForm.value = { name: u.name || '', email: u.email || '', phone: u.phone || '', role: u.role || 'company_admin', password: '', status: u.status || 'active' };
}

function cancelEditUser() {
  editingUserId.value = null;
  userForm.value = { name: '', email: '', phone: '', role: 'company_admin', password: '', status: 'active' };
}

async function toggleUserStatus(u) {
  try {
    const newStatus = u.status === 'suspended' ? 'active' : 'suspended';
    await settingsService.updateUser(u.id, { status: newStatus });
    toastStore.push({ title: 'User updated', description: `${u.email} is now ${newStatus}.`, variant: 'success' });
    await loadUsers();
  } catch (e) {
    toastStore.push({ title: 'Users', description: 'Could not update status.', variant: 'error' });
  }
}


async function saveBranding() {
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

async function uploadLogo(event) {
  const file = event.target?.files?.[0];
  if (!file) return;
  try {
    const updated = await settingsService.uploadCompanyLogo(tenantStore.activeCompanyId, file);
    // update local form and store
    if (updated?.branding) {
      brandForm.value = { ...brandForm.value, ...updated.branding };
      // refresh tenant store data
      await tenantStore.fetchCompanies();
      syncForms();
    }
    toastStore.push({ title: 'Logo uploaded', description: 'Company logo updated.', variant: 'success' });
  } catch (e) {
    toastStore.push({ title: 'Logo upload failed', description: e?.response?.data?.message || 'Could not upload logo.', variant: 'error' });
  }
  // clear input
  if (event.target) event.target.value = '';
}

async function savePricing() {
  try {
    const saved = await tenantStore.updateFareConfig(fareForm.value);
    fareForm.value = {
      ...fareForm.value,
      category: saved.category,
      label: saved.label,
      currency: saved.currency,
      baseFare: saved.baseFare,
      perKm: saved.perKm,
      perMinute: saved.perMinute,
      minimumFare: saved.minimumFare,
      commissionPercent: saved.commissionPercent,
    };
    await tenantStore.fetchFareConfig();
    syncForms();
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
  } catch (error) {
    toastStore.push({
      title: t('settings.pricing'),
      description: error?.message || 'Could not save fare settings.',
      variant: 'error',
    });
  }
}

async function saveModules() {
  await tenantStore.updateModules(moduleForm.value);
  toastStore.push({ title: t('settings.integrations'), description: t('app.save'), variant: 'success' });
}

async function togglePerm(module, action) {
  const updated = await settingsService.togglePermission(selectedRoleKey.value, module, action);
  const idx = roles.value.findIndex((r) => r.key === updated.key);
  if (idx !== -1) roles.value[idx] = updated;
  await authStore.syncRoles();
  toastStore.push({ title: updated.name, description: `${module} · ${action}`, variant: 'info' });
}

onMounted(async () => {
  if (appEnv.apiMode === 'laravel') {
    await tenantStore.fetchFareConfig();
  }
  syncForms();
  void loadSecurityData();
  void loadUsers();
  void loadAppUpdateSettings();
});

watch(() => tenantStore.activeCompanyId, () => {
  syncForms();
  void loadSecurityData();
});

watch(
  () => tenantStore.fareConfig,
  () => syncForms(),
  { deep: true },
);
</script>

<template>
  <div class="space-y-6">
    <!-- Tab Selector -->
    <div class="flex flex-wrap items-center gap-1 rounded-xl border border-neutral-200 bg-white p-1.5 dark:border-neutral-800 dark:bg-neutral-900">
      <button
        v-for="tab in [
          { key: 'branding', label: t('settings.branding') },
          { key: 'pricing', label: t('settings.pricing') },
          { key: 'integrations', label: t('settings.integrations') },
          { key: 'app-update', label: 'App Update' },
          { key: 'users', label: 'Users' },
          { key: 'rbac', label: t('settings.rbac') },
          { key: 'audit', label: t('settings.auditLogs') },
        ]"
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
            <select v-model="brandForm.timezone" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
              <option value="Africa/Addis_Ababa">Africa/Addis_Ababa (EAT, UTC+3)</option>
              <option value="UTC">UTC</option>
              <option value="Africa/Nairobi">Africa/Nairobi (EAT, UTC+3)</option>
              <option value="Europe/London">Europe/London (GMT/BST)</option>
              <option value="America/New_York">America/New_York (EST/EDT)</option>
              <option value="Asia/Dubai">Asia/Dubai (GST, UTC+4)</option>
            </select>
          </div>
        </div>

        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Company Logo</label>
          <div class="mt-1 flex items-center gap-3">
            <input type="file" accept="image/*" @change="uploadLogo" class="block text-sm text-neutral-700 dark:text-neutral-200" />
          </div>
          <div v-if="brandForm.logoUrl" class="mt-2">
            <img :src="brandForm.logoUrl" alt="Logo" class="h-16 max-w-[200px] object-contain rounded border border-neutral-200 dark:border-neutral-700 bg-white p-1" />
          </div>
        </div>

        <div class="grid gap-4 sm:grid-cols-3">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('settings.primaryColor') }}</label>
            <input v-model="brandForm.primaryColor" type="color" class="mt-1 h-10 w-full rounded border border-neutral-300 dark:border-neutral-700" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Secondary Gold</label>
            <input v-model="brandForm.secondaryColor" type="color" class="mt-1 h-10 w-full rounded border border-neutral-300 dark:border-neutral-700" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">{{ t('settings.accentColor') }}</label>
            <input v-model="brandForm.accentColor" type="color" class="mt-1 h-10 w-full rounded border border-neutral-300 dark:border-neutral-700" />
          </div>
        </div>

        <div class="border-t border-neutral-200 dark:border-neutral-800 pt-4 mt-2">
          <h3 class="text-xs font-bold text-neutral-900 dark:text-neutral-100 mb-3">Admin Controls</h3>
          <label class="flex items-center gap-2 text-sm text-neutral-800 dark:text-neutral-200">
            <input type="checkbox" v-model="brandForm.allowDriverProfileEdit" class="rounded" />
            Allow drivers to edit profile from app
          </label>
          <label class="flex items-center gap-2 text-sm text-neutral-800 dark:text-neutral-200 mt-2">
            <input type="checkbox" v-model="brandForm.showCompanyLogo" class="rounded" />
            Show company logo in dashboards
          </label>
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
            <input v-model="moduleForm.walletPayouts" type="checkbox" class="rounded text-amber-600" />
            <span>Enable Driver Wallet &amp; Telebirr/CBE Payouts</span>
          </label>
        </div>

        <div class="border-t border-neutral-200 pt-4 space-y-4 dark:border-neutral-800">
          <div class="flex items-center justify-between gap-3">
            <div>
              <h3 class="font-display text-sm font-bold text-neutral-950 dark:text-white">SMS Gateway (SMS Ethiopia v2)</h3>
              <p class="mt-1 text-xs text-neutral-600 dark:text-neutral-300">Configure SMS API for OTP/notifications. Server key should be set in <span class="font-mono">.env</span> (never expose in frontend).</p>
            </div>
            <span class="rounded-full px-2.5 py-1 text-[10px] font-bold" :class="smsConfiguredOnServer ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300'">
              {{ smsConfiguredOnServer ? 'Server Key Configured' : 'Server Key Missing' }}
            </span>
          </div>

          <div class="grid gap-4 sm:grid-cols-2">
            <div>
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Provider</label>
              <input v-model="smsForm.provider" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
            </div>
            <div>
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Base URL</label>
              <input v-model="smsForm.baseUrl" type="url" placeholder="https://smsethiopia.com" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
            </div>
            <div>
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Send Endpoint (v2)</label>
              <input v-model="smsForm.sendPath" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white font-mono" />
            </div>
            <div>
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Status Endpoint Prefix</label>
              <input v-model="smsForm.statusPathPrefix" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white font-mono" />
            </div>
            <div class="sm:col-span-2">
              <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">API Key (local reference only)</label>
              <input v-model="smsForm.apiKey" type="password" placeholder="Set real key in server .env: SMS_ETHIOPIA_API_KEY" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
              <p class="mt-1 text-[11px] text-neutral-600 dark:text-neutral-300">For production, set <span class="font-mono">SMS_ETHIOPIA_API_KEY</span> in server <span class="font-mono">.env</span>. This field is stored locally in browser settings for admin reference.</p>
            </div>
          </div>

          <div class="rounded-lg bg-neutral-50 border border-neutral-200 p-3 text-[11px] text-neutral-700 dark:bg-neutral-950 dark:border-neutral-800 dark:text-neutral-200 space-y-1">
            <div><span class="font-semibold">Send URL:</span> <span class="font-mono">{{ (smsForm.baseUrl || '').replace(/\/$/, '') + smsForm.sendPath }}</span></div>
            <div><span class="font-semibold">Status URL:</span> <span class="font-mono">{{ (smsForm.baseUrl || '').replace(/\/$/, '') + smsForm.statusPathPrefix + '{id}' }}</span></div>
            <div><span class="font-semibold">Auth header:</span> <span class="font-mono">KEY: &lt;SMS_ETHIOPIA_API_KEY&gt;</span></div>
          </div>

          <button type="button" @click="saveSmsConfig" class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-bold text-neutral-900 dark:border-neutral-700 dark:text-white">
            Save SMS Gateway Config
          </button>
        </div>

        <button type="button" @click="saveModules" class="rounded-lg bg-neutral-950 px-5 py-2.5 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950">
          {{ t('app.save') }}
        </button>
      </div>
    </div>

    <!-- Users Management -->
    <div v-if="activeTab === 'app-update'" class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
      <div class="flex items-start justify-between gap-4">
        <div>
          <h3 class="text-lg font-extrabold tracking-tight text-neutral-950 dark:text-white">Android App Update</h3>
          <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">Control the driver app update dialog (version, force update, APK URL).</p>
        </div>
        <span class="rounded-full px-2.5 py-1 text-[10px] font-bold" :class="appUpdateForm.force ? 'bg-rose-100 text-rose-800 dark:bg-rose-900/40 dark:text-rose-300' : 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-300'">
          {{ appUpdateForm.force ? 'Force Update ON' : 'Optional Update' }}
        </span>
      </div>

      <form class="mt-6 space-y-4 max-w-3xl" @submit.prevent="saveAppUpdateSettings">
        <div class="grid gap-4 sm:grid-cols-3">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Latest Version (display)</label>
            <input v-model="appUpdateForm.latestVersion" type="text" placeholder="1.2.0" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Latest Build Number</label>
            <input v-model.number="appUpdateForm.latestBuild" type="number" min="1" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
            <p class="mt-1 text-[11px] text-neutral-500">Must be higher than app build to trigger update.</p>
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Minimum Supported Build</label>
            <input v-model.number="appUpdateForm.minSupportedBuild" type="number" min="0" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
            <p class="mt-1 text-[11px] text-neutral-500">Older builds will be forced to update.</p>
          </div>
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Dialog Title</label>
            <input v-model="appUpdateForm.title" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div class="flex items-end">
            <label class="inline-flex items-center gap-3 rounded-lg border border-neutral-200 px-4 py-2.5 text-sm font-semibold text-neutral-900 dark:border-neutral-700 dark:text-neutral-100">
              <input v-model="appUpdateForm.force" type="checkbox" class="h-4 w-4 rounded border-neutral-300 text-amber-500 focus:ring-amber-400" />
              Force update (hide Later, fullscreen)
            </label>
          </div>
        </div>

        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Update Message</label>
          <textarea v-model="appUpdateForm.message" rows="3" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" placeholder="A new version is available. Please update for the latest fixes."></textarea>
        </div>

        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">APK Download URL</label>
          <input v-model="appUpdateForm.apkUrl" type="url" placeholder="https://.../yeha-ride.apk" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          <p class="mt-1 text-[11px] text-neutral-500">Direct HTTPS APK URL. The app downloads and opens the installer automatically.</p>
        </div>

        <div class="flex items-center gap-3 pt-2">
          <button type="submit" :disabled="savingAppUpdate" class="rounded-lg bg-neutral-950 px-5 py-2.5 text-xs font-bold text-amber-300 disabled:opacity-60 dark:bg-amber-400 dark:text-neutral-950">
            {{ savingAppUpdate ? 'Saving...' : 'Save App Update Settings' }}
          </button>
          <span v-if="appUpdateForm.updatedAt" class="text-[11px] text-neutral-500">Last updated: {{ formatDateTime(appUpdateForm.updatedAt) }}</span>
        </div>
      </form>
    </div>

    <div v-if="activeTab === 'users'" class="rounded-xl border border-neutral-200 bg-white p-6 dark:border-neutral-800 dark:bg-neutral-900">
      <h2 class="font-display text-sm font-bold text-neutral-950 dark:text-white mb-4">User Management</h2>
      <form class="space-y-4 max-w-2xl mb-6" @submit.prevent="createUser">
        <div class="grid gap-4 sm:grid-cols-2">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Name</label>
            <input v-model="userForm.name" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Email</label>
            <input v-model="userForm.email" type="email" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Phone</label>
            <input v-model="userForm.phone" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Role</label>
            <select v-model="userForm.role" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
              <option v-for="r in roles" :key="r.key" :value="r.key">{{ r.name }}</option>
            </select>
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Password {{ editingUserId ? '(leave blank to keep)' : '' }}</label>
            <input v-model="userForm.password" type="password" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Status</label>
            <select v-model="userForm.status" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950 dark:text-white">
              <option value="active">Active</option>
              <option value="suspended">Suspended</option>
            </select>
          </div>
        </div>
        <div class="flex gap-2">
          <button type="submit" class="rounded-lg bg-neutral-950 px-4 py-2 text-sm font-bold text-amber-300 hover:bg-neutral-800 dark:bg-amber-400 dark:text-neutral-950">{{ editingUserId ? 'Update User' : 'Create User' }}</button>
          <button v-if="editingUserId" type="button" @click="cancelEditUser" class="rounded-lg border border-neutral-300 px-4 py-2 text-sm font-bold dark:border-neutral-700">Cancel</button>
        </div>
      </form>
      <div class="overflow-x-auto">
        <table class="w-full text-left text-xs">
          <thead class="border-b border-neutral-200 dark:border-neutral-800">
            <tr><th class="py-2 pr-4">Name</th><th class="py-2 pr-4">Email</th><th class="py-2 pr-4">Role</th><th class="py-2 pr-4">Status</th><th class="py-2 pr-4">Actions</th></tr>
          </thead>
          <tbody>
            <tr v-for="u in users" :key="u.id" class="border-b border-neutral-100 dark:border-neutral-800">
              <td class="py-2 pr-4">{{ u.name }}</td>
              <td class="py-2 pr-4">{{ u.email }}</td>
              <td class="py-2 pr-4">{{ u.role }}</td>
              <td class="py-2 pr-4">{{ u.status }}</td>
              <td class="py-2 pr-4 flex gap-2">
                <button type="button" @click="startEditUser(u)" class="text-amber-600 hover:underline">Edit</button>
                <button type="button" @click="toggleUserStatus(u)" class="text-blue-600 hover:underline">{{ u.status === 'suspended' ? 'Activate' : 'Suspend' }}</button>
              </td>
            </tr>
          </tbody>
        </table>
        <p v-if="!users.length" class="py-4 text-neutral-500 text-sm">No users yet.</p>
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









