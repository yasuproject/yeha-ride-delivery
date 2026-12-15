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

  async getFcmSettings() {
    if (appEnv.apiMode === 'laravel') { const { data } = await httpClient.get('/settings/fcm'); return data; }
    return { enabled: false, projectId: '', serverKey: '', hasServiceAccount: false, serviceAccountJson: '' };
  },
  async updateFcmSettings(payload) {
    if (appEnv.apiMode === 'laravel') { const { data } = await httpClient.put('/settings/fcm', payload); return data; }
    return payload;
  },
  async getMapsSettings() {
    if (appEnv.apiMode === 'laravel') { const { data } = await httpClient.get('/settings/maps'); return data; }
    return { apiKey: '', mapId: '', hasApiKey: false };
  },
  async updateMapsSettings(payload) {
    if (appEnv.apiMode === 'laravel') { const { data } = await httpClient.put('/settings/maps', payload); return data; }
    return payload;
  },
  async getAblySettings() {
    if (appEnv.apiMode === 'laravel') { const { data } = await httpClient.get('/settings/ably'); return data; }
    return { publicKey: '', serverKey: '', hasServerKey: false, channelPrefix: 'yeha' };
  },
  async updateAblySettings(payload) {
    if (appEnv.apiMode === 'laravel') { const { data } = await httpClient.put('/settings/ably', payload); return data; }
    return payload;
  },
};
