import { appEnv } from '@/config/env';
import { httpClient } from '@/services/api';
import { mockAuditLogs, mockRoles } from '@/services/mockDatabase';

const rolesState = structuredClone(mockRoles);
const auditLogsState = structuredClone(mockAuditLogs);

export const settingsService = {
  async listRoles() {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get('/roles');
      return data.data;
    }
    return structuredClone(rolesState);
  },

  async togglePermission(roleKey, module, action) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch(`/roles/${roleKey}/permissions`, { module, action });
      return data;
    }
    const idx = rolesState.findIndex((r) => r.key === roleKey);
    if (idx === -1) throw { status: 404, message: 'Role not found' };
    const current = rolesState[idx].permissions[module] || [];
    if (current.includes(action)) {
      rolesState[idx].permissions[module] = current.filter((a) => a !== action);
    } else {
      rolesState[idx].permissions[module] = [...current, action];
    }
    return structuredClone(rolesState[idx]);
  },

  async listUsers() {
    const { data } = await httpClient.get('/users');
    return data.data || [];
  },

  async createUser(payload) {
    const { data } = await httpClient.post('/users', payload);
    return data;
  },

  async updateUser(id, payload) {
    const { data } = await httpClient.patch(`/users/${id}`, payload);
    return data;
  },

  async uploadCompanyLogo(companyId, file) {
    const formData = new FormData();
    formData.append('logo', file);
    const { data } = await httpClient.post(`/companies/${companyId}/logo`, formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });
    return data;
  },

  async listAuditLogs(companyId, isSuperAdmin = false) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get('/audit-logs');
      return data.data;
    }
    if (isSuperAdmin) return structuredClone(auditLogsState);
    return structuredClone(auditLogsState.filter((l) => l.companyId === companyId));
  },

  recordAudit(entry) {
    auditLogsState.unshift({
      ...entry,
      id: `aud_${Date.now()}`,
      ipAddress: '196.188.14.90',
      createdAt: new Date().toISOString(),
    });
  },

  async getAppUpdateSettings() {
    const { data } = await httpClient.get('/settings/app-update');
    return data.android || data;
  },

  async updateAppUpdateSettings(payload) {
    const { data } = await httpClient.put('/settings/app-update', payload);
    return data.android || data;
  },

};
