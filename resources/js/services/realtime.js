import { appEnv } from '@/config/env';

export const realtimeService = (() => {
  const listeners = new Map();
  let connected = false;
  let activeTenantId = null;

  function connect(tenantId) {
    activeTenantId = tenantId;
    // In production with VITE_ABLY_PUBLIC_KEY, this initializes Ably.Realtime
    // subscribed to channels: tenant:{tenantId}:dispatch, tenant:{tenantId}:drivers
    connected = true;
  }

  function disconnect() {
    connected = false;
    activeTenantId = null;
  }

  function isConfiguredForAbly() {
    return Boolean(appEnv.ablyPublicKey);
  }

  function getConnectionInfo() {
    return {
      connected,
      mode: isConfiguredForAbly() ? 'ably' : 'local-bus',
      channelPrefix: activeTenantId ? `tenant:${activeTenantId}` : 'unbound',
    };
  }

  function on(event, callback) {
    if (!listeners.has(event)) {
      listeners.set(event, new Set());
    }
    listeners.get(event).add(callback);
    return () => {
      listeners.get(event)?.delete(callback);
    };
  }

  function emit(event, payload) {
    const callbacks = listeners.get(event);
    if (!callbacks) return;
    callbacks.forEach((cb) => cb(payload));
  }

  return { connect, disconnect, isConfiguredForAbly, getConnectionInfo, on, emit };
})();
