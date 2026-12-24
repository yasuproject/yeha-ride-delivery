import { httpClient } from '@/services/api';
import { createClient } from '@ably/pubsub-device';

export const realtimeService = (() => {
  const listeners = new Map();
  let connected = false;
  let activeTenantId = null;
  let client = null;

  async function connect(tenantId) {
    await disconnect();
    activeTenantId = tenantId;
    const configResponse = await httpClient.get('/admin/realtime/config');
    const config = configResponse.data?.data || {};
    if (!config.enabled) {
      activeTenantId = null;
      return false;
    }
    const tokenResponse = await httpClient.post('/admin/realtime/ably-token', {});
    const tokenData = tokenResponse.data?.data || {};
    const clientId = tokenData.clientId || config.clientId;
    const channels = tokenData.channels || config.channels || {};
    if (!clientId || !channels.dispatch || !channels.drivers) {
      throw new Error('Ably realtime configuration is incomplete.');
    }

    client = createClient({
      clientId,
      authCallback: async (_tokenParams, callback) => {
        try {
          const response = await httpClient.post('/admin/realtime/ably-token', {});
          callback(null, response.data?.data?.tokenRequest);
        } catch (error) {
          callback(error);
        }
      },
    });

    const driverChannel = client.channels.get(channels.drivers);
    await driverChannel.subscribe(['driver.online', 'driver.offline', 'driver.on_trip', 'driver.location', 'availability.changed'], (message) => {
      emit('driver:presence', message.data);
    });
    await driverChannel.subscribe(['dispatch.offered', 'dispatch.accepted', 'dispatch.cancelled', 'dispatch.stage.changed', 'dispatch.update', 'DriverRequestSent', 'DispatchSearchStageChanged', 'RideAccepted', 'RideRejected', 'DriverWentOffline', 'ride.status', 'sos.created', 'sos.updated'], (message) => {
      emit('dispatch:update', { name: message.name, data: message.data || {} });
    });
    await client.connection.once('connected');
    connected = true;
    return true;
  }

  async function disconnect() {
    if (client) {
      await client.close();
      client = null;
    }
    connected = false;
    activeTenantId = null;
  }

  function isConfiguredForAbly() {
    return Boolean(client);
  }

  function getConnectionInfo() {
    return {
      connected,
      mode: isConfiguredForAbly() ? 'ably' : 'polling',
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
