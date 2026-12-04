import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router';
import { useAuthStore } from '@/stores/auth';
import type { ResourceModule } from '@/types';

declare module 'vue-router' {
  interface RouteMeta {
    requiresAuth?: boolean;
    module?: ResourceModule;
    layout?: 'dashboard' | 'blank';
  }
}

const routes: RouteRecordRaw[] = [
  {
    path: '/',
    redirect: '/login',
  },
  {
    path: '/login',
    name: 'login',
    component: () => import('@/views/auth/LoginView.vue'),
    meta: { requiresAuth: false, layout: 'blank' },
  },
  {
    path: '/super-admin',
    name: 'super-admin',
    component: () => import('@/views/super-admin/SuperAdminDashboard.vue'),
    meta: { requiresAuth: true, module: 'super_admin_dashboard', layout: 'dashboard' },
  },
  {
    path: '/admin',
    name: 'admin',
    component: () => import('@/views/admin/CompanyAdminDashboard.vue'),
    meta: { requiresAuth: true, module: 'company_dashboard', layout: 'dashboard' },
  },
  {
    path: '/dispatcher',
    name: 'dispatcher',
    component: () => import('@/views/dispatcher/DispatcherView.vue'),
    meta: { requiresAuth: true, module: 'dispatch', layout: 'dashboard' },
  },
  {
    path: '/call-center',
    name: 'call-center',
    component: () => import('@/views/call-center/CallCenterView.vue'),
    meta: { requiresAuth: true, module: 'call_center', layout: 'dashboard' },
  },
  {
    path: '/drivers',
    name: 'drivers',
    component: () => import('@/views/drivers/DriversView.vue'),
    meta: { requiresAuth: true, module: 'drivers', layout: 'dashboard' },
  },
  {
    path: '/passengers',
    name: 'passengers',
    component: () => import('@/views/passengers/PassengersView.vue'),
    meta: { requiresAuth: true, module: 'passengers', layout: 'dashboard' },
  },
  {
    path: '/rides',
    name: 'rides',
    component: () => import('@/views/rides/RidesView.vue'),
    meta: { requiresAuth: true, module: 'rides', layout: 'dashboard' },
  },
  {
    path: '/deliveries',
    name: 'deliveries',
    component: () => import('@/views/deliveries/DeliveriesView.vue'),
    meta: { requiresAuth: true, module: 'deliveries', layout: 'dashboard' },
  },
  {
    path: '/finance',
    name: 'finance',
    component: () => import('@/views/finance/FinanceView.vue'),
    meta: { requiresAuth: true, module: 'finance', layout: 'dashboard' },
  },
  {
    path: '/support',
    name: 'support',
    component: () => import('@/views/support/SupportView.vue'),
    meta: { requiresAuth: true, module: 'support', layout: 'dashboard' },
  },
  {
    path: '/notifications',
    name: 'notifications',
    component: () => import('@/views/notifications/NotificationsView.vue'),
    meta: { requiresAuth: true, module: 'notifications', layout: 'dashboard' },
  },
  {
    path: '/reports',
    name: 'reports',
    component: () => import('@/views/reports/ReportsView.vue'),
    meta: { requiresAuth: true, module: 'reports', layout: 'dashboard' },
  },
  {
    path: '/settings',
    name: 'settings',
    component: () => import('@/views/settings/SettingsView.vue'),
    meta: { requiresAuth: true, module: 'settings', layout: 'dashboard' },
  },
  {
    path: '/unauthorized',
    name: 'unauthorized',
    component: () => import('@/views/auth/UnauthorizedView.vue'),
    meta: { requiresAuth: true, layout: 'dashboard' },
  },
  {
    path: '/:pathMatch(.*)*',
    redirect: '/login',
  },
];

export const router = createRouter({
  history: createWebHistory(),
  routes,
});

router.beforeEach((to) => {
  const authStore = useAuthStore();

  if (to.meta.requiresAuth && !authStore.isAuthenticated) {
    return '/login';
  }

  if (to.path === '/login' && authStore.isAuthenticated) {
    return authStore.defaultRoute;
  }

  if (to.meta.module && !authStore.can(to.meta.module, 'view')) {
    return '/unauthorized';
  }

  return true;
});
