import { appEnv } from '@/config/env';
import { httpClient } from '@/services/api/httpClient';
import { mockAuditLogs, mockRoles } from '@/services/api/mockDatabase';
import type { AuditLog, PermissionAction, ResourceModule, RoleDefinition } from '@/types';

const rolesState: RoleDefinition[] = structuredClone(mockRoles);
const auditLogsState: AuditLog[] = structuredClone(mockAuditLogs);

export const settingsService = {
  async listRoles(): Promise<RoleDefinition[]> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get<{ data: RoleDefinition[] }>('/roles');
      return data.data;
    }
    return structuredClone(rolesState);
  },

  async togglePermission(roleKey: string, module: ResourceModule, action: PermissionAction): Promise<RoleDefinition> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch<RoleDefinition>(`/roles/${roleKey}/permissions`, { module, action });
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

  async listAuditLogs(companyId: string, isSuperAdmin = false): Promise<AuditLog[]> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get<{ data: AuditLog[] }>('/audit-logs');
      return data.data;
    }
    if (isSuperAdmin) return structuredClone(auditLogsState);
    return structuredClone(auditLogsState.filter((l) => l.companyId === companyId));
  },

  recordAudit(entry: Omit<AuditLog, 'id' | 'createdAt' | 'ipAddress'>): void {
    auditLogsState.unshift({
      ...entry,
      id: `aud_${Date.now()}`,
      ipAddress: '196.188.14.90',
      createdAt: new Date().toISOString(),
    });
  },
};
