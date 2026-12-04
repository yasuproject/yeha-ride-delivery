import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { authService } from '@/services/auth/authService';
import { settingsService } from '@/services/settings/settingsService';
import { registerHttpContext } from '@/services/api/httpClient';
import { realtimeService } from '@/services/notifications/realtimeService';
import { useTenantStore } from '@/stores/tenant';
import type { AuthUser, LoginPayload, PermissionAction, ResourceModule, RoleDefinition, RoleKey } from '@/types';
import { mockRoles } from '@/services/api/mockDatabase';

const SESSION_KEY = 'yeha_auth_session';

export const useAuthStore = defineStore('auth', () => {
  const user = ref<AuthUser | null>(null);
  const token = ref<string | null>(null);
  const roles = ref<RoleDefinition[]>(structuredClone(mockRoles));
  const loading = ref(false);
  const sessionExpiredMessage = ref(false);

  // Restore ephemeral session state (never permanently storing business data in localStorage)
  if (typeof window !== 'undefined') {
    const raw = window.sessionStorage.getItem(SESSION_KEY);
    if (raw) {
      try {
        const parsed = JSON.parse(raw) as { user: AuthUser; token: string };
        user.value = parsed.user;
        token.value = parsed.token;
      } catch {
        window.sessionStorage.removeItem(SESSION_KEY);
      }
    }
  }

  const isAuthenticated = computed(() => Boolean(user.value && token.value));
  const isSuperAdmin = computed(() => user.value?.role === 'super_admin');

  const currentRoleDef = computed<RoleDefinition | undefined>(() => {
    if (!user.value) return undefined;
    return roles.value.find((r) => r.key === user.value!.role);
  });

  const defaultRoute = computed<string>(() => {
    return currentRoleDef.value?.defaultRoute || '/admin';
  });

  function can(module: ResourceModule, action: PermissionAction = 'view'): boolean {
    if (!user.value) return false;
    if (user.value.role === 'super_admin') return true;
    const roleDef = currentRoleDef.value;
    if (!roleDef) return false;
    const perms = roleDef.permissions[module] || [];
    return perms.includes(action);
  }

  async function syncRoles(): Promise<void> {
    roles.value = await settingsService.listRoles();
  }

  function persistSession(): void {
    if (typeof window === 'undefined') return;
    if (user.value && token.value) {
      window.sessionStorage.setItem(SESSION_KEY, JSON.stringify({ user: user.value, token: token.value }));
    } else {
      window.sessionStorage.removeItem(SESSION_KEY);
    }
  }

  function applySession(authUser: AuthUser, authToken: string): void {
    user.value = authUser;
    token.value = authToken;
    sessionExpiredMessage.value = false;
    persistSession();

    const tenantStore = useTenantStore();
    tenantStore.setActiveTenant(authUser.companyId);
    realtimeService.connect(authUser.companyId);
  }

  async function login(payload: LoginPayload): Promise<string> {
    loading.value = true;
    try {
      const res = await authService.login(payload);
      applySession(res.user, res.token);
      await syncRoles();
      return defaultRoute.value;
    } finally {
      loading.value = false;
    }
  }

  async function loginDemoRole(role: RoleKey): Promise<string> {
    loading.value = true;
    try {
      const res = await authService.loginWithDemoRole(role);
      applySession(res.user, res.token);
      await syncRoles();
      return defaultRoute.value;
    } finally {
      loading.value = false;
    }
  }

  async function logout(expired = false): Promise<void> {
    try {
      if (!expired && token.value) {
        await authService.logout();
      }
    } finally {
      user.value = null;
      token.value = null;
      sessionExpiredMessage.value = expired;
      persistSession();
      realtimeService.disconnect();
    }
  }

  // Wire centralized Axios context
  registerHttpContext({
    getToken: () => token.value,
    getTenantId: () => {
      const tenantStore = useTenantStore();
      return user.value?.role === 'super_admin'
        ? tenantStore.activeCompanyId
        : user.value?.companyId || null;
    },
    onUnauthorized: () => {
      void logout(true);
    },
  });

  if (user.value) {
    const tenantStore = useTenantStore();
    tenantStore.setActiveTenant(user.value.companyId);
    realtimeService.connect(user.value.companyId);
  }

  return {
    user,
    token,
    roles,
    loading,
    sessionExpiredMessage,
    isAuthenticated,
    isSuperAdmin,
    currentRoleDef,
    defaultRoute,
    can,
    syncRoles,
    login,
    loginDemoRole,
    logout,
  };
});
