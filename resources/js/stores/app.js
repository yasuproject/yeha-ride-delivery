import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { companyService } from '@/modules/companies/services/companyService';
import { mockCompanies } from '@/services/mockDatabase';
import { appEnv } from '@/config/env';
import { httpClient } from '@/services/api';

export const useTenantStore = defineStore('tenant', () => {
  const companies = ref(structuredClone(mockCompanies));
  const activeCompanyId = ref(mockCompanies[0].id);
  const loading = ref(false);

  const activeTenant = computed(() => {
    return companies.value.find((c) => c.id === activeCompanyId.value) || companies.value[0];
  });

  const branding = computed(() => activeTenant.value.branding);
  const fareConfig = computed(() => activeTenant.value.fareConfig);
  const modules = computed(() => activeTenant.value.modules);

  function applyBrandingCss(config) {
    if (typeof document === 'undefined') return;
    const root = document.documentElement;
    root.style.setProperty('--brand-primary', config.primaryColor);
    root.style.setProperty('--brand-secondary', config.secondaryColor);
    root.style.setProperty('--brand-accent', config.accentColor);
    document.title = `${config.companyName} \u2014 ${config.tagline}`;
  }

  async function fetchCompanies() {
    loading.value = true;
    try {
      companies.value = await companyService.list();
      await fetchFareConfig();
    } finally {
      loading.value = false;
    }
  }

  async function fetchFareConfig() {
    if (appEnv.apiMode !== 'laravel') return;
    const { data } = await httpClient.get('/fares');
    const settings = data.data || [];
    const fareSetting =
      settings.find((item) => item.category === 'ride_standard') ||
      settings[0];
    if (fareSetting) {
      activeTenant.value.fareConfig = {
        ...activeTenant.value.fareConfig,
        currency: fareSetting.currency,
        category: fareSetting.category,
        label: fareSetting.label,
        baseFare: fareSetting.baseFare,
        perKm: fareSetting.perKm,
        perMinute: fareSetting.perMinute,
        minimumFare: fareSetting.minimumFare,
        commissionPercent: fareSetting.commissionPercent,
      };
    }
  }

  function setActiveTenant(companyId) {
    const found = companies.value.find((c) => c.id === companyId);
    if (found) {
      activeCompanyId.value = found.id;
      applyBrandingCss(found.branding);
    }
  }

  async function updateBranding(patch) {
    const updated = await companyService.update(activeTenant.value.id, {
      branding: { ...activeTenant.value.branding, ...patch },
    });
    const idx = companies.value.findIndex((c) => c.id === updated.id);
    if (idx !== -1) companies.value[idx] = updated;
    applyBrandingCss(updated.branding);
  }

  async function updateFareConfig(patch) {
    if (appEnv.apiMode === 'laravel') {
      const category = patch.category || 'ride_standard';
      const payload = {
        label: patch.label,
        baseFare: patch.baseFare,
        perKm: patch.perKm,
        perMinute: patch.perMinute,
        minimumFare: patch.minimumFare,
        commissionPercent: patch.commissionPercent,
        currency: patch.currency,
      };
      const { data } = await httpClient.patch(
        `/fares/${encodeURIComponent(category)}`,
        payload,
      );
      const saved = data.data;
      activeTenant.value.fareConfig = {
        ...activeTenant.value.fareConfig,
        category: saved.category,
        label: saved.label,
        currency: saved.currency,
        baseFare: saved.baseFare,
        perKm: saved.perKm,
        perMinute: saved.perMinute,
        minimumFare: saved.minimumFare,
        commissionPercent: saved.commissionPercent,
      };
      return saved;
    }

    const updated = await companyService.update(activeTenant.value.id, {
      fareConfig: { ...activeTenant.value.fareConfig, ...patch },
    });
    const idx = companies.value.findIndex((c) => c.id === updated.id);
    if (idx !== -1) companies.value[idx] = updated;
  }

  async function updateModules(patch) {
    const updated = await companyService.update(activeTenant.value.id, {
      modules: { ...activeTenant.value.modules, ...patch },
    });
    const idx = companies.value.findIndex((c) => c.id === updated.id);
    if (idx !== -1) companies.value[idx] = updated;
  }

  applyBrandingCss(activeTenant.value.branding);

  return {
    companies,
    activeCompanyId,
    activeTenant,
    branding,
    fareConfig,
    modules,
    loading,
    fetchCompanies,
    fetchFareConfig,
    setActiveTenant,
    updateBranding,
    updateFareConfig,
    updateModules,
  };
});
