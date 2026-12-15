import { appEnv } from '@/config/env';
import { httpClient } from '@/services/api';
import { mockNotifications, mockNotificationTemplates, mockSupportTickets } from '@/services/mockDatabase';

const ticketsState = structuredClone(mockSupportTickets);
const notificationsState = structuredClone(mockNotifications);

export const supportService = {
  async listTickets(companyId) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get('/support');
      return data.data;
    }
    return structuredClone(ticketsState.filter((t) => t.companyId === companyId));
  },

  async addTicketNote(ticketId, authorName, authorRole, content, isInternal) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post(`/support/${ticketId}/notes`, { content, isInternal });
      return data;
    }
    const idx = ticketsState.findIndex((t) => t.id === ticketId);
    if (idx === -1) throw { status: 404, message: 'Ticket not found' };
    ticketsState[idx].notes.push({
      id: `tn_${Date.now()}`,
      authorName,
      authorRole,
      content,
      isInternal,
      createdAt: new Date().toISOString(),
    });
    if (ticketsState[idx].status === 'open') {
      ticketsState[idx].status = 'in_progress';
    }
    return structuredClone(ticketsState[idx]);
  },

  async updateTicketStatus(ticketId, status) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch(`/support/${ticketId}`, { status });
      return data;
    }
    const idx = ticketsState.findIndex((t) => t.id === ticketId);
    if (idx === -1) throw { status: 404, message: 'Ticket not found' };
    ticketsState[idx].status = status;
    return structuredClone(ticketsState[idx]);
  },

  async listCampaigns(companyId) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get('/notifications');
      return data.data;
    }
    return structuredClone(notificationsState.filter((n) => n.companyId === companyId));
  },

  async listTemplates() {
    return structuredClone(mockNotificationTemplates);
  },

  async sendBroadcast(companyId, payload) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post('/notifications', payload);
      return data?.data ?? data;
    }
    const created = {
      ...payload,
      id: `not_${Date.now()}`,
      companyId,
      status: 'sent',
      sentAt: new Date().toISOString(),
    };
    notificationsState.unshift(created);
    return structuredClone(created);
  },
  async testBroadcast(companyId, payload) {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post('/notifications/test', payload);
      return data?.data ?? data;
    }
    return this.sendBroadcast(companyId, { ...payload, test: true });
  },
};
