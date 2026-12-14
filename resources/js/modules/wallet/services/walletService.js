import { httpClient } from '@/services/api';

export const walletService = {
  async overview() { const { data } = await httpClient.get('/admin/wallet/overview'); return data.data; },
  async recharges(status) { const { data } = await httpClient.get('/admin/wallet/recharges', { params: status ? { status } : {} }); return data.data; },
  async approve(id) { const { data } = await httpClient.post(`/admin/wallet/recharges/${id}/approve`); return data.data; },
  async reject(id, reason) { const { data } = await httpClient.post(`/admin/wallet/recharges/${id}/reject`, { reason }); return data.data; },
  async drivers() { const { data } = await httpClient.get('/admin/wallet/drivers'); return data.data; },
  async transactions(params = {}) { const { data } = await httpClient.get('/admin/wallet/transactions', { params }); return data.data; },
  async settings() { const { data } = await httpClient.get('/admin/wallet/settings'); return data.data; },
  async updateSettings(payload) { const { data } = await httpClient.put('/admin/wallet/settings', payload); return data.data; },
  async banks() { const { data } = await httpClient.get('/admin/wallet/banks'); return data.data; },
  async createBank(payload) { const { data } = await httpClient.post('/admin/wallet/banks', payload); return data.data; },
  async updateBank(id, payload) { const { data } = await httpClient.put(`/admin/wallet/banks/${id}`, payload); return data.data; },
  async deleteBank(id) { const { data } = await httpClient.delete(`/admin/wallet/banks/${id}`); return data.data; },
  async getFcmSettings() { const { data } = await httpClient.get('/settings/fcm'); return data; },
  async updateFcmSettings(payload) { const { data } = await httpClient.put('/settings/fcm', payload); return data; },
};
