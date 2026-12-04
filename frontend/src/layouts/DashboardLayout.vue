<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import {
  BarChart3,
  Bell,
  Building2,
  Car,
  ChevronLeft,
  ChevronRight,
  Headphones,
  LayoutDashboard,
  LifeBuoy,
  LogOut,
  MapPin,
  Menu,
  Moon,
  Package,
  Route as RouteIcon,
  Settings,
  ShieldCheck,
  Sun,
  Users,
  Wallet,
  X,
} from 'lucide-vue-next';
import AppBrandLogo from '@/components/ui/AppBrandLogo.vue';
import { setAppLocale } from '@/i18n';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/tenant';
import { useThemeStore } from '@/stores/theme';
import { useToastStore } from '@/stores/toast';
import type { LanguageCode, ResourceModule } from '@/types';

interface NavItem {
  to: string;
  labelKey: string;
  module: ResourceModule;
  icon: any;
  requiresDeliveryModule?: boolean;
}

const route = useRoute();
const router = useRouter();
const { t, locale } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const themeStore = useThemeStore();
const toastStore = useToastStore();

const sidebarCollapsed = ref(false);
const mobileMenuOpen = ref(false);
const mainScrollRef = ref<HTMLElement | null>(null);

const allNavItems: NavItem[] = [
  { to: '/super-admin', labelKey: 'nav.superAdmin', module: 'super_admin_dashboard', icon: ShieldCheck },
  { to: '/admin', labelKey: 'nav.dashboard', module: 'company_dashboard', icon: LayoutDashboard },
  { to: '/dispatcher', labelKey: 'nav.dispatch', module: 'dispatch', icon: MapPin },
  { to: '/call-center', labelKey: 'nav.callCenter', module: 'call_center', icon: Headphones },
  { to: '/drivers', labelKey: 'nav.drivers', module: 'drivers', icon: Car },
  { to: '/passengers', labelKey: 'nav.passengers', module: 'passengers', icon: Users },
  { to: '/rides', labelKey: 'nav.rides', module: 'rides', icon: RouteIcon },
  { to: '/deliveries', labelKey: 'nav.deliveries', module: 'deliveries', icon: Package, requiresDeliveryModule: true },
  { to: '/finance', labelKey: 'nav.finance', module: 'finance', icon: Wallet },
  { to: '/support', labelKey: 'nav.support', module: 'support', icon: LifeBuoy },
  { to: '/notifications', labelKey: 'nav.notifications', module: 'notifications', icon: Bell },
  { to: '/reports', labelKey: 'nav.reports', module: 'reports', icon: BarChart3 },
  { to: '/settings', labelKey: 'nav.settings', module: 'settings', icon: Settings },
];

const visibleNavItems = computed(() =>
  allNavItems.filter((item) => {
    if (!authStore.can(item.module, 'view')) return false;
    if (item.requiresDeliveryModule && !tenantStore.modules.delivery) return false;
    return true;
  })
);

const currentPageTitle = computed(() => {
  const matched = visibleNavItems.value.find((n) => route.path.startsWith(n.to));
  return matched ? t(matched.labelKey) : tenantStore.branding.companyName;
});

function handleLocaleChange(event: Event): void {
  const value = (event.target as HTMLSelectElement).value as LanguageCode;
  setAppLocale(value);
}

function handleTenantSwitch(event: Event): void {
  const id = (event.target as HTMLSelectElement).value;
  tenantStore.setActiveTenant(id);
  toastStore.push({
    title: tenantStore.branding.companyName,
    description: t('nav.switchTenant'),
    variant: 'info',
  });
}

async function handleLogout(): Promise<void> {
  await authStore.logout();
  await router.push('/login');
}

watch(
  () => route.fullPath,
  () => {
    if (mainScrollRef.value) {
      mainScrollRef.value.scrollTop = 0;
    }
  }
);
</script>

<template>
  <div class="flex min-h-0 flex-1 overflow-hidden bg-neutral-50 text-neutral-950 dark:bg-neutral-950 dark:text-white">
    <!-- Mobile Drawer Backdrop -->
    <div
      v-if="mobileMenuOpen"
      class="fixed inset-0 z-40 bg-black/55 lg:hidden"
      @click="mobileMenuOpen = false"
    />

    <!-- Fixed Sidebar Shell -->
    <aside
      class="fixed inset-y-0 left-0 z-50 flex h-full flex-col border-r border-neutral-200 bg-white transition-transform duration-200 lg:static lg:h-full lg:shrink-0 lg:translate-x-0 dark:border-neutral-800 dark:bg-neutral-900"
      :class="[
        sidebarCollapsed ? 'lg:w-[74px]' : 'lg:w-64',
        mobileMenuOpen ? 'w-64 translate-x-0' : '-translate-x-full',
      ]"
    >
      <div class="flex h-16 shrink-0 items-center justify-between border-b border-neutral-200 px-4 dark:border-neutral-800">
        <AppBrandLogo :compact="sidebarCollapsed" />
        <button
          type="button"
          class="inline-flex h-8 w-8 items-center justify-center rounded-lg text-neutral-700 hover:bg-neutral-100 lg:hidden dark:text-neutral-200 dark:hover:bg-neutral-800"
          @click="mobileMenuOpen = false"
        >
          <X class="h-4 w-4" />
        </button>
        <button
          type="button"
          class="hidden h-8 w-8 items-center justify-center rounded-lg text-neutral-700 hover:bg-neutral-100 lg:inline-flex dark:text-neutral-200 dark:hover:bg-neutral-800"
          @click="sidebarCollapsed = !sidebarCollapsed"
          title="Toggle sidebar"
        >
          <ChevronRight v-if="sidebarCollapsed" class="h-4 w-4" />
          <ChevronLeft v-else class="h-4 w-4" />
        </button>
      </div>

      <nav class="flex-1 min-h-0 space-y-1 overflow-y-auto overscroll-contain px-3 py-4">
        <RouterLink
          v-for="item in visibleNavItems"
          :key="item.to"
          :to="item.to"
          @click="mobileMenuOpen = false"
          class="flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm font-semibold transition-colors whitespace-nowrap"
          :class="
            route.path === item.to
              ? 'bg-neutral-950 text-amber-300 dark:bg-amber-400 dark:text-neutral-950'
              : 'text-neutral-800 hover:bg-neutral-100 hover:text-neutral-950 dark:text-neutral-200 dark:hover:bg-neutral-800 dark:hover:text-white'
          "
        >
          <component :is="item.icon" class="h-4 w-4 shrink-0" />
          <span v-if="!sidebarCollapsed" class="truncate">{{ t(item.labelKey) }}</span>
        </RouterLink>
      </nav>

      <!-- User Footer -->
      <div class="shrink-0 border-t border-neutral-200 p-3 dark:border-neutral-800">
        <div v-if="!sidebarCollapsed && authStore.user" class="mb-2.5 px-2">
          <div class="truncate text-xs font-bold text-neutral-950 dark:text-white">
            {{ authStore.user.name }}
          </div>
          <div class="truncate text-[11px] font-medium text-neutral-700 dark:text-neutral-300">
            {{ t(`roles.${authStore.user.role}`) }}
          </div>
        </div>
        <button
          type="button"
          @click="handleLogout"
          class="flex w-full items-center gap-3 rounded-lg px-3 py-2 text-sm font-semibold text-neutral-800 hover:bg-red-50 hover:text-red-700 dark:text-neutral-200 dark:hover:bg-red-950/50 dark:hover:text-red-300 whitespace-nowrap"
        >
          <LogOut class="h-4 w-4 shrink-0" />
          <span v-if="!sidebarCollapsed">{{ t('nav.logout') }}</span>
        </button>
      </div>
    </aside>

    <!-- Fixed Header + Independently Scrollable Content Viewport -->
    <div class="flex min-w-0 min-h-0 flex-1 flex-col overflow-hidden">
      <header class="z-30 flex h-16 shrink-0 items-center justify-between gap-4 border-b border-neutral-200 bg-white px-4 sm:px-6 dark:border-neutral-800 dark:bg-neutral-900">
        <div class="flex min-w-0 items-center gap-3">
          <button
            type="button"
            class="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-neutral-300 text-neutral-900 lg:hidden dark:border-neutral-700 dark:text-white"
            @click="mobileMenuOpen = true"
          >
            <Menu class="h-4 w-4" />
          </button>
          <div class="min-w-0">
            <h1 class="truncate font-display text-base font-bold text-neutral-950 sm:text-lg dark:text-white">
              {{ currentPageTitle }}
            </h1>
          </div>
        </div>

        <div class="flex items-center gap-2.5 shrink-0">
          <!-- Active Company / Tenant Switcher (shows dropdown only if multiple tenants exist) -->
          <div v-if="authStore.isSuperAdmin && tenantStore.companies.length > 1" class="hidden sm:flex items-center gap-1.5">
            <Building2 class="h-4 w-4 text-neutral-700 dark:text-neutral-300" />
            <select
              :value="tenantStore.activeCompanyId"
              @change="handleTenantSwitch"
              class="rounded-lg border border-neutral-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-neutral-950 focus:border-amber-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
            >
              <option v-for="c in tenantStore.companies" :key="c.id" :value="c.id">
                {{ c.branding.companyName }}
              </option>
            </select>
          </div>
          <div
            v-else-if="authStore.isSuperAdmin"
            class="hidden sm:flex items-center gap-1.5 rounded-lg border border-neutral-300 bg-neutral-100 px-2.5 py-1.5 text-xs font-semibold text-neutral-950 dark:border-neutral-700 dark:bg-neutral-950 dark:text-amber-300"
          >
            <Building2 class="h-3.5 w-3.5 text-amber-800 dark:text-amber-300" />
            <span>{{ tenantStore.branding.companyName }}</span>
          </div>

          <!-- Language Selector -->
          <select
            :value="locale"
            @change="handleLocaleChange"
            aria-label="Language selector"
            class="rounded-lg border border-neutral-300 bg-white px-2.5 py-1.5 text-xs font-semibold text-neutral-950 focus:border-amber-500 focus:outline-none dark:border-neutral-700 dark:bg-neutral-950 dark:text-white"
          >
            <option value="en">EN</option>
            <option value="am">አማርኛ</option>
            <option value="ti">ትግርኛ</option>
          </select>

          <!-- Theme Toggle -->
          <button
            type="button"
            @click="themeStore.toggleTheme()"
            class="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-neutral-300 text-neutral-900 hover:bg-neutral-100 dark:border-neutral-700 dark:text-white dark:hover:bg-neutral-800"
            :title="themeStore.isDark ? t('app.lightTheme') : t('app.darkTheme')"
          >
            <Sun v-if="themeStore.isDark" class="h-4 w-4 text-amber-300" />
            <Moon v-else class="h-4 w-4 text-neutral-900" />
          </button>
        </div>
      </header>

      <main ref="mainScrollRef" class="flex-1 min-h-0 overflow-y-auto overflow-x-hidden overscroll-contain p-4 sm:p-6">
        <slot />
      </main>
    </div>

    <!-- Toast Notifications -->
    <div class="fixed bottom-4 right-4 z-50 flex w-80 max-w-[calc(100vw-2rem)] flex-col gap-2">
      <div
        v-for="item in toastStore.items"
        :key="item.id"
        class="flex items-start justify-between gap-3 rounded-xl border bg-white p-3.5 shadow-lg dark:bg-neutral-900"
        :class="{
          'border-emerald-400 dark:border-emerald-700': item.variant === 'success',
          'border-red-400 dark:border-red-700': item.variant === 'error',
          'border-amber-400 dark:border-amber-700': item.variant === 'warning',
          'border-neutral-300 dark:border-neutral-700': item.variant === 'info',
        }"
      >
        <div class="min-w-0">
          <p class="text-xs font-bold text-neutral-950 dark:text-white">{{ item.title }}</p>
          <p v-if="item.description" class="mt-0.5 text-xs font-medium text-neutral-700 dark:text-neutral-200">
            {{ item.description }}
          </p>
        </div>
        <button
          type="button"
          @click="toastStore.remove(item.id)"
          class="text-neutral-700 hover:text-neutral-950 dark:text-neutral-300 dark:hover:text-white"
        >
          <X class="h-3.5 w-3.5" />
        </button>
      </div>
    </div>
  </div>
</template>
