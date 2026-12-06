import { appEnv } from '@/config/env';
import { httpClient } from '@/services/api';
import { mockCompanies } from '@/services/mockDatabase';

const companiesState = structuredClone(mockCompanies);

export const companyService = {
  async list() {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get('/companies');
      return data.data;
    }
    return structuredClone(companiesState);
  },

  async getById(id) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get(`/companies/${id}`);
      return data;
    }
    return structuredClone(companiesState.find((c) => c.id === id));
  },

  async create(payload) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post('/companies', payload);
      return data;
    }
    const created = {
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

  async update(id, patch) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch(`/companies/${id}`, patch);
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

  async setStatus(id, status) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch(`/companies/${id}/status`, { status });
      return data;
    }
    return this.update(id, { status });
  },
};
