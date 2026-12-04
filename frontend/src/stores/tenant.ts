import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { companyService } from '@/services/admin/companyService';
import { mockCompanies } from '@/services/api/mockDatabase';
import type { CompanyTenant, FareConfig, WhiteLabelConfig } from '@/types';

export const useTenantStore = defineStore('tenant', () => {
  const companies = ref<CompanyTenant[]>(structuredClone(mockCompanies));
  const activeCompanyId = ref<string>(mockCompanies[0].id);
  const loading = ref(false);

  const activeTenant = computed<CompanyTenant>(() => {
    return companies.value.find((c) => c.id === activeCompanyId.value) || companies.value[0];
  });

  const branding = computed<WhiteLabelConfig>(() => activeTenant.value.branding);
  const fareConfig = computed<FareConfig>(() => activeTenant.value.fareConfig);
  const modules = computed(() => activeTenant.value.modules);

  function applyBrandingCss(config: WhiteLabelConfig): void {
    if (typeof document === 'undefined') return;
    const root = document.documentElement;
    root.style.setProperty('--brand-primary', config.primaryColor);
    root.style.setProperty('--brand-secondary', config.secondaryColor);
    root.style.setProperty('--brand-accent', config.accentColor);
    document.title = `${config.companyName} — ${config.tagline}`;
  }

  async function fetchCompanies(): Promise<void> {
    loading.value = true;
    try {
      companies.value = await companyService.list();
    } finally {
      loading.value = false;
    }
  }

  function setActiveTenant(companyId: string): void {
    const found = companies.value.find((c) => c.id === companyId);
    if (found) {
      activeCompanyId.value = found.id;
      applyBrandingCss(found.branding);
    }
  }

  async function updateBranding(patch: Partial<WhiteLabelConfig>): Promise<void> {
    const updated = await companyService.update(activeTenant.value.id, {
      branding: { ...activeTenant.value.branding, ...patch },
    });
    const idx = companies.value.findIndex((c) => c.id === updated.id);
    if (idx !== -1) companies.value[idx] = updated;
    applyBrandingCss(updated.branding);
  }

  async function updateFareConfig(patch: Partial<FareConfig>): Promise<void> {
    const updated = await companyService.update(activeTenant.value.id, {
      fareConfig: { ...activeTenant.value.fareConfig, ...patch },
    });
    const idx = companies.value.findIndex((c) => c.id === updated.id);
    if (idx !== -1) companies.value[idx] = updated;
  }

  async function updateModules(patch: Partial<CompanyTenant['modules']>): Promise<void> {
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
