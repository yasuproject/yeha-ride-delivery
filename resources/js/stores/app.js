import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { companyService } from '@/modules/companies/services/companyService';
import { mockCompanies } from '@/services/mockDatabase';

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
    } finally {
      loading.value = false;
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
    setActiveTenant,
    updateBranding,
    updateFareConfig,
    updateModules,
  };
});
