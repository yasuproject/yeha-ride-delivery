import { defineStore } from 'pinia';
import { computed, ref } from 'vue';
import { authService } from '@/services/auth';
import { settingsService } from '@/modules/settings/services/settingsService';
import { registerHttpContext } from '@/services/api';
import { realtimeService } from '@/services/realtime';
import { useTenantStore } from '@/stores/app';

const SESSION_KEY = 'yeha_auth_session';

export const useAuthStore = defineStore('auth', () => {
  const user = ref(null);
  const token = ref(null);
  const roles = ref([]);
  const loading = ref(false);
  const sessionExpiredMessage = ref(false);

  function sessionKeyForRole(role) {
    return role ? `${SESSION_KEY}_${role}` : SESSION_KEY;
  }

  // Restore ephemeral session state (never permanently storing business data in localStorage)
  if (typeof window !== 'undefined') {
    // Prefer role-specific keys if present; fallback to legacy shared key
    const legacy = window.sessionStorage.getItem(SESSION_KEY);
    if (legacy) {
      try {
        const parsed = JSON.parse(legacy);
        user.value = parsed.user;
        token.value = parsed.token;
      } catch {
        window.sessionStorage.removeItem(SESSION_KEY);
      }
    } else {
      // Try to find any role-specific session (first match)
      for (const key of Object.keys(window.sessionStorage)) {
        if (key.startsWith(SESSION_KEY + '_')) {
          try {
            const parsed = JSON.parse(window.sessionStorage.getItem(key) || '{}');
            if (parsed?.user && parsed?.token) {
              user.value = parsed.user;
              token.value = parsed.token;
              break;
            }
          } catch {
            // ignore
          }
        }
      }
    }
  }

  const isAuthenticated = computed(() => Boolean(user.value && token.value));
  const isSuperAdmin = computed(() => user.value?.role === 'super_admin');

  const currentRoleDef = computed(() => {
    if (!user.value) return undefined;
    return roles.value.find((r) => r.key === user.value.role);
  });

  const defaultRoute = computed(() => {
    return currentRoleDef.value?.defaultRoute || '/admin';
  });

  function can(module, action = 'view') {
    if (!user.value) return false;
    if (user.value.role === 'super_admin') return true;
    const roleDef = currentRoleDef.value;
    if (!roleDef) return false;
    const perms = roleDef.permissions[module] || [];
    return perms.includes(action);
  }

  async function syncRoles() {
    roles.value = await settingsService.listRoles();
  }

  function persistSession() {
    if (typeof window === 'undefined') return;
    const key = sessionKeyForRole(user.value?.role);
    // Clear legacy key when using role-specific
    if (user.value?.role) {
      window.sessionStorage.removeItem(SESSION_KEY);
    }
    if (user.value && token.value) {
      window.sessionStorage.setItem(key, JSON.stringify({ user: user.value, token: token.value }));
    } else {
      window.sessionStorage.removeItem(key);
      window.sessionStorage.removeItem(SESSION_KEY);
    }
  }

  function applySession(authUser, authToken) {
    user.value = authUser;
    token.value = authToken;
    sessionExpiredMessage.value = false;
    persistSession();

    const tenantStore = useTenantStore();
    tenantStore.setActiveTenant(authUser.companyId);
    void realtimeService.connect(authUser.companyId).catch((error) => {
      console.warn('Realtime unavailable, continuing with polling', error);
    });
  }

  async function login(payload) {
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

  async function loginDemoRole(role) {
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

  async function logout(expired = false) {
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
    void realtimeService.connect(user.value.companyId).catch((error) => {
      console.warn('Realtime unavailable, continuing with polling', error);
    });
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
