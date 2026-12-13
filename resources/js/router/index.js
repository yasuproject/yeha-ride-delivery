import { createRouter, createWebHistory } from 'vue-router';
import { useAuthStore } from '@/stores/auth';

const routes = [
  { path: '/login', name: 'login', component: () => import('@/modules/auth/pages/LoginView.vue'), meta: { layout: 'auth' } },
  { path: '/unauthorized', name: 'unauthorized', component: () => import('@/modules/auth/pages/UnauthorizedView.vue'), meta: { layout: 'auth' } },
  { path: '/admin', name: 'admin', component: () => import('@/modules/dashboard/pages/AdminDashboard.vue'), meta: { layout: 'dashboard', module: 'company_dashboard' } },
  { path: '/super-admin', name: 'super-admin', component: () => import('@/modules/super-admin/pages/SuperAdminDashboard.vue'), meta: { layout: 'dashboard', module: 'super_admin_dashboard' } },
  { path: '/dispatcher', name: 'dispatcher', component: () => import('@/modules/dispatch/pages/DispatcherView.vue'), meta: { layout: 'dashboard', module: 'dispatch' } },
  { path: '/call-center', name: 'call-center', component: () => import('@/modules/call-center/pages/CallCenterView.vue'), meta: { layout: 'dashboard', module: 'call_center' } },
  { path: '/drivers', name: 'drivers', component: () => import('@/modules/drivers/pages/DriversView.vue'), meta: { layout: 'dashboard', module: 'drivers' } },
  { path: '/places', name: 'places', component: () => import('@/modules/places/pages/PlacesView.vue'), meta: { layout: 'dashboard' } },
  { path: '/passengers', name: 'passengers', component: () => import('@/modules/passengers/pages/PassengersView.vue'), meta: { layout: 'dashboard', module: 'passengers' } },
  { path: '/rides', name: 'rides', component: () => import('@/modules/rides/pages/RidesView.vue'), meta: { layout: 'dashboard', module: 'rides' } },
  { path: '/deliveries', name: 'deliveries', component: () => import('@/modules/deliveries/pages/DeliveriesView.vue'), meta: { layout: 'dashboard', module: 'deliveries' } },
  { path: '/finance', name: 'finance', component: () => import('@/modules/finance/pages/FinanceView.vue'), meta: { layout: 'dashboard', module: 'finance' } },
  { path: '/wallet', name: 'wallet', component: () => import('@/modules/wallet/pages/WalletView.vue'), meta: { layout: 'dashboard', module: 'finance' } },
  { path: '/support', name: 'support', component: () => import('@/modules/support/pages/SupportView.vue'), meta: { layout: 'dashboard', module: 'support' } },
  { path: '/notifications', name: 'notifications', component: () => import('@/modules/notifications/pages/NotificationsView.vue'), meta: { layout: 'dashboard', module: 'notifications' } },
  { path: '/reports', name: 'reports', component: () => import('@/modules/reports/pages/ReportsView.vue'), meta: { layout: 'dashboard', module: 'reports' } },
  { path: '/settings', name: 'settings', component: () => import('@/modules/settings/pages/SettingsView.vue'), meta: { layout: 'dashboard', module: 'settings' } },
  { path: '/:pathMatch(.*)*', redirect: '/login' },
];

const base = (typeof window !== 'undefined' && window.config?.appBaseUrl)
  ? window.config.appBaseUrl + '/'
  : '/';

const router = createRouter({
  history: createWebHistory(base),
  routes,
});

router.beforeEach(async (to, from, next) => {
  const authStore = useAuthStore();

  if (to.meta.layout === 'auth') {
    if (authStore.isAuthenticated) {
      return next({ name: authStore.defaultRoute || 'admin' });
    }
    return next();
  }

  if (!authStore.isAuthenticated) {
    return next({ name: 'login' });
  }

  const requiredModule = to.meta.module;
  if (requiredModule && !authStore.can(requiredModule, 'view')) {
    return next({ name: 'unauthorized' });
  }

  next();
});

export { router };
