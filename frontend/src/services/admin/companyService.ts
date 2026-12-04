import { appEnv } from '@/config/env';
import { httpClient } from '@/services/api/httpClient';
import { mockCompanies } from '@/services/api/mockDatabase';
import type { CompanyTenant } from '@/types';

const companiesState: CompanyTenant[] = structuredClone(mockCompanies);

export const companyService = {
  async list(): Promise<CompanyTenant[]> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get<{ data: CompanyTenant[] }>('/companies');
      return data.data;
    }
    return structuredClone(companiesState);
  },

  async getById(id: string): Promise<CompanyTenant | undefined> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get<CompanyTenant>(`/companies/${id}`);
      return data;
    }
    return structuredClone(companiesState.find((c) => c.id === id));
  },

  async create(payload: Omit<CompanyTenant, 'id' | 'createdAt' | 'stats'>): Promise<CompanyTenant> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post<CompanyTenant>('/companies', payload);
      return data;
    }
    const created: CompanyTenant = {
      ...payload,
      id: `comp_${Date.now()}`,
      createdAt: new Date().toISOString(),
      stats: {
        totalDrivers: 0,
        onlineDrivers: 0,
        totalPassengers: 0,
        totalRides: 0,
        monthlyRevenue: 0,
      },
    };
    companiesState.unshift(created);
    return structuredClone(created);
  },

  async update(id: string, patch: Partial<CompanyTenant>): Promise<CompanyTenant> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch<CompanyTenant>(`/companies/${id}`, patch);
      return data;
    }
    const idx = companiesState.findIndex((c) => c.id === id);
    if (idx === -1) throw { status: 404, message: 'Company not found' };
    companiesState[idx] = {
      ...companiesState[idx],
      ...patch,
      branding: patch.branding ? { ...companiesState[idx].branding, ...patch.branding } : companiesState[idx].branding,
      modules: patch.modules ? { ...companiesState[idx].modules, ...patch.modules } : companiesState[idx].modules,
      fareConfig: patch.fareConfig
        ? { ...companiesState[idx].fareConfig, ...patch.fareConfig }
        : companiesState[idx].fareConfig,
    };
    return structuredClone(companiesState[idx]);
  },

  async setStatus(id: string, status: 'active' | 'suspended'): Promise<CompanyTenant> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch<CompanyTenant>(`/companies/${id}/status`, { status });
      return data;
    }
    return this.update(id, { status });
  },
};
