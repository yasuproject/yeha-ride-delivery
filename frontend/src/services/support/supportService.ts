import { appEnv } from '@/config/env';
import { httpClient } from '@/services/api/httpClient';
import { mockNotifications, mockNotificationTemplates, mockSupportTickets } from '@/services/api/mockDatabase';
import type { NotificationCampaign, NotificationTemplate, SupportTicket } from '@/types';

const ticketsState: SupportTicket[] = structuredClone(mockSupportTickets);
const notificationsState: NotificationCampaign[] = structuredClone(mockNotifications);

export const supportService = {
  async listTickets(companyId: string): Promise<SupportTicket[]> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get<{ data: SupportTicket[] }>('/support');
      return data.data;
    }
    return structuredClone(ticketsState.filter((t) => t.companyId === companyId));
  },

  async addTicketNote(ticketId: string, authorName: string, authorRole: string, content: string, isInternal: boolean): Promise<SupportTicket> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post<SupportTicket>(`/support/${ticketId}/notes`, { content, isInternal });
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

  async updateTicketStatus(ticketId: string, status: SupportTicket['status']): Promise<SupportTicket> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.patch<SupportTicket>(`/support/${ticketId}`, { status });
      return data;
    }
    const idx = ticketsState.findIndex((t) => t.id === ticketId);
    if (idx === -1) throw { status: 404, message: 'Ticket not found' };
    ticketsState[idx].status = status;
    return structuredClone(ticketsState[idx]);
  },

  async listCampaigns(companyId: string): Promise<NotificationCampaign[]> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.get<{ data: NotificationCampaign[] }>('/notifications');
      return data.data;
    }
    return structuredClone(notificationsState.filter((n) => n.companyId === companyId));
  },

  async listTemplates(): Promise<NotificationTemplate[]> {
    return structuredClone(mockNotificationTemplates);
  },

  async sendBroadcast(companyId: string, payload: Omit<NotificationCampaign, 'id' | 'companyId' | 'sentAt' | 'status'>): Promise<NotificationCampaign> {
    if (appEnv.apiMode === 'laravel') {
      const { data } = await httpClient.post<NotificationCampaign>('/notifications', payload);
      return data;
    }
    const created: NotificationCampaign = {
      ...payload,
      id: `not_${Date.now()}`,
      companyId,
      status: 'sent',
      sentAt: new Date().toISOString(),
    };
    notificationsState.unshift(created);
    return structuredClone(created);
  },
};
