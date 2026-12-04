<script setup lang="ts">
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Eye, EyeOff, Lock, Mail, Moon, Smartphone, Sun, X } from 'lucide-vue-next';
import AppBrandLogo from '@/components/ui/AppBrandLogo.vue';
import { appEnv } from '@/config/env';
import { setAppLocale } from '@/i18n';
import { authService } from '@/services/auth/authService';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/tenant';
import { useThemeStore } from '@/stores/theme';
import { useToastStore } from '@/stores/toast';
import type { LanguageCode, RoleKey } from '@/types';

const router = useRouter();
const { t, locale } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const themeStore = useThemeStore();
const toastStore = useToastStore();

const identifier = ref('');
const password = ref('');
const rememberMe = ref(false);
const showPassword = ref(false);
const errorMessage = ref('');

const showForgotModal = ref(false);
const resetIdentifier = ref('');
const resetSent = ref(false);

const showOtpModal = ref(false);
const otpPhone = ref('');
const otpSent = ref(false);

const heroImagePath = '/src/assets/images/yeha_login_hero_1796402449629.jpg';

const demoRoles: { key: RoleKey; labelKey: string }[] = [
  { key: 'super_admin', labelKey: 'roles.super_admin' },
  { key: 'company_admin', labelKey: 'roles.company_admin' },
  { key: 'dispatcher', labelKey: 'roles.dispatcher' },
  { key: 'call_center', labelKey: 'roles.call_center' },
  { key: 'finance_manager', labelKey: 'roles.finance_manager' },
  { key: 'customer_support', labelKey: 'roles.customer_support' },
  { key: 'auditor', labelKey: 'roles.auditor' },
];

async function handleLogin(): Promise<void> {
  errorMessage.value = '';
  if (!identifier.value.trim() || !password.value.trim()) {
    errorMessage.value = t('auth.invalidCredentials');
    return;
  }
  try {
    const targetRoute = await authStore.login({
      identifier: identifier.value,
      password: password.value,
      rememberMe: rememberMe.value,
    });
    await router.push(targetRoute);
  } catch (err: any) {
    if (err?.message === 'account_locked') {
      errorMessage.value = t('auth.accountLocked');
    } else {
      errorMessage.value = t('auth.invalidCredentials');
    }
  }
}

async function handleDemoRole(role: RoleKey): Promise<void> {
  try {
    const targetRoute = await authStore.loginDemoRole(role);
    toastStore.push({
      title: tenantStore.branding.companyName,
      description: `${t(`roles.${role}`)}`,
      variant: 'success',
    });
    await router.push(targetRoute);
  } catch {
    errorMessage.value = t('auth.invalidCredentials');
  }
}

async function handleForgotSubmit(): Promise<void> {
  if (!resetIdentifier.value.trim()) return;
  await authService.requestPasswordReset(resetIdentifier.value);
  resetSent.value = true;
}

async function handleOtpSubmit(): Promise<void> {
  if (!otpPhone.value.trim()) return;
  await authService.requestOtp(otpPhone.value);
  otpSent.value = true;
}

function handleLocaleChange(event: Event): void {
  setAppLocale((event.target as HTMLSelectElement).value as LanguageCode);
}
</script>

<template>
  <div class="grid min-h-screen lg:grid-cols-12 bg-white dark:bg-neutral-950">
    <!-- Left Showcase Column -->
    <div class="relative hidden lg:col-span-6 lg:flex lg:flex-col lg:justify-between overflow-hidden bg-neutral-950">
      <img
        :src="heroImagePath"
        alt="Yeha Ride executive sedan in Mekelle, Tigray"
        referrerPolicy="no-referrer"
        class="absolute inset-0 h-full w-full object-cover opacity-80"
      />
      <div class="absolute inset-0 bg-gradient-to-t from-black/90 via-black/45 to-black/60" />

      <div class="relative z-10 flex items-center justify-between p-10">
        <div class="flex items-center gap-3">
          <div class="flex h-10 w-10 items-center justify-center rounded-lg bg-amber-400 text-neutral-950 font-display font-bold">
            YR
          </div>
          <span class="font-display text-lg font-bold text-white">{{ tenantStore.branding.companyName }}</span>
        </div>
      </div>

      <div class="relative z-10 p-10 max-w-xl">
        <p class="text-xs font-semibold tracking-wide text-amber-400">
          {{ tenantStore.branding.tagline }}
        </p>
        <h2 class="mt-2 font-display text-3xl font-bold leading-tight text-white [text-wrap:balance]">
          {{ t('auth.subtitle') }}
        </h2>
        <div class="mt-6 grid grid-cols-3 gap-6 border-t border-white/15 pt-6 text-white">
          <div>
            <div class="font-display text-xl font-bold tabular-nums">130 ETB</div>
            <div class="text-xs text-neutral-300">{{ t('finance.baseFare') }}</div>
          </div>
          <div>
            <div class="font-display text-xl font-bold tabular-nums">15%</div>
            <div class="text-xs text-neutral-300">{{ t('finance.commission') }}</div>
          </div>
          <div>
            <div class="font-display text-xl font-bold tabular-nums">3</div>
            <div class="text-xs text-neutral-300">{{ t('app.language') }} (EN / አማ / ትግ)</div>
          </div>
        </div>
      </div>
    </div>

    <!-- Right Form Column -->
    <div class="flex flex-col justify-between px-6 py-8 sm:px-12 lg:col-span-6 lg:px-16">
      <!-- Top Controls -->
      <div class="flex items-center justify-between">
        <div class="lg:hidden">
          <AppBrandLogo />
        </div>
        <div class="ml-auto flex items-center gap-2">
          <select
            :value="locale"
            @change="handleLocaleChange"
            aria-label="Language"
            class="rounded-lg border border-neutral-200 bg-neutral-50 px-2.5 py-1.5 text-xs font-medium text-neutral-800 focus:border-amber-500 focus:outline-none dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-200"
          >
            <option value="en">English</option>
            <option value="am">አማርኛ</option>
            <option value="ti">ትግርኛ</option>
          </select>
          <button
            type="button"
            @click="themeStore.toggleTheme()"
            class="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-neutral-200 text-neutral-700 hover:bg-neutral-100 dark:border-neutral-800 dark:text-neutral-200 dark:hover:bg-neutral-900"
            :title="themeStore.isDark ? t('app.lightTheme') : t('app.darkTheme')"
          >
            <Sun v-if="themeStore.isDark" class="h-4 w-4 text-amber-400" />
            <Moon v-else class="h-4 w-4" />
          </button>
        </div>
      </div>

      <!-- Auth Form Container -->
      <div class="mx-auto my-auto w-full max-w-md py-8">
        <div class="hidden lg:block mb-6">
          <AppBrandLogo />
        </div>

        <h1 class="font-display text-2xl font-bold tracking-tight text-neutral-950 dark:text-white [text-wrap:balance]">
          {{ t('auth.welcomeBack') }}
        </h1>
        <p class="mt-1.5 text-sm font-medium text-neutral-700 dark:text-neutral-200">
          {{ tenantStore.branding.supportEmail }} · {{ appEnv.apiMode === 'mock' ? t('app.mockBadge') : t('app.laravelReady') }}
        </p>

        <div
          v-if="authStore.sessionExpiredMessage"
          class="mt-4 rounded-lg border border-amber-400 bg-amber-50 px-4 py-2.5 text-xs font-medium text-amber-950 dark:border-amber-700 dark:bg-amber-950/60 dark:text-amber-200"
        >
          {{ t('auth.sessionExpired') }}
        </div>

        <div
          v-if="errorMessage"
          class="mt-4 rounded-lg border border-red-400 bg-red-50 px-4 py-2.5 text-xs font-medium text-red-900 dark:border-red-700 dark:bg-red-950/60 dark:text-red-200"
        >
          {{ errorMessage }}
        </div>

        <form class="mt-6 space-y-4" @submit.prevent="handleLogin">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">
              {{ t('auth.identifierLabel') }}
            </label>
            <div class="relative mt-1.5">
              <Mail class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-700 dark:text-neutral-300" />
              <input
                v-model="identifier"
                type="text"
                autocomplete="username"
                :placeholder="t('auth.identifierPlaceholder')"
                class="w-full rounded-lg border border-neutral-300 bg-neutral-50 py-2.5 pl-10 pr-3 text-sm text-neutral-950 placeholder:text-neutral-600 focus:border-amber-500 focus:bg-white focus:outline-none dark:border-neutral-700 dark:bg-neutral-900 dark:text-white dark:placeholder:text-neutral-300 dark:focus:border-amber-400"
              />
            </div>
          </div>

          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">
              {{ t('auth.passwordLabel') }}
            </label>
            <div class="relative mt-1.5">
              <Lock class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-neutral-700 dark:text-neutral-300" />
              <input
                v-model="password"
                :type="showPassword ? 'text' : 'password'"
                autocomplete="current-password"
                :placeholder="t('auth.passwordPlaceholder')"
                class="w-full rounded-lg border border-neutral-300 bg-neutral-50 py-2.5 pl-10 pr-10 text-sm text-neutral-950 placeholder:text-neutral-600 focus:border-amber-500 focus:bg-white focus:outline-none dark:border-neutral-700 dark:bg-neutral-900 dark:text-white dark:placeholder:text-neutral-300 dark:focus:border-amber-400"
              />
              <button
                type="button"
                @click="showPassword = !showPassword"
                class="absolute right-3 top-1/2 -translate-y-1/2 text-neutral-700 hover:text-neutral-950 dark:text-neutral-300 dark:hover:text-white"
              >
                <EyeOff v-if="showPassword" class="h-4 w-4" />
                <Eye v-else class="h-4 w-4" />
              </button>
            </div>
          </div>

          <div class="flex items-center justify-between text-xs">
            <label class="flex items-center gap-2 font-medium text-neutral-800 dark:text-neutral-200 cursor-pointer">
              <input v-model="rememberMe" type="checkbox" class="rounded border-neutral-400 text-amber-600 focus:ring-amber-500" />
              <span>{{ t('auth.rememberMe') }}</span>
            </label>
            <button
              type="button"
              @click="showForgotModal = true; resetSent = false"
              class="font-bold text-amber-800 hover:underline dark:text-amber-300"
            >
              {{ t('auth.forgotPassword') }}
            </button>
          </div>

          <button
            type="submit"
            :disabled="authStore.loading"
            class="w-full rounded-lg bg-neutral-950 py-2.5 text-sm font-bold text-amber-300 transition-colors hover:bg-neutral-800 disabled:opacity-50 dark:bg-amber-400 dark:text-neutral-950 dark:hover:bg-amber-300"
          >
            {{ authStore.loading ? t('auth.signingIn') : t('auth.signIn') }}
          </button>

          <button
            type="button"
            @click="showOtpModal = true; otpSent = false"
            class="flex w-full items-center justify-center gap-2 rounded-lg border border-neutral-300 py-2.5 text-xs font-bold text-neutral-900 hover:bg-neutral-100 dark:border-neutral-700 dark:text-white dark:hover:bg-neutral-900"
          >
            <Smartphone class="h-3.5 w-3.5" />
            <span>{{ t('auth.otpLogin') }}</span>
          </button>
        </form>

        <!-- Mock Mode Role Access Switcher -->
        <div v-if="appEnv.apiMode === 'mock'" class="mt-8 border-t border-neutral-200 pt-5 dark:border-neutral-800">
          <p class="text-xs font-bold text-neutral-800 dark:text-neutral-200">
            {{ t('auth.quickDemoRoles') }}
          </p>
          <div class="mt-3 grid grid-cols-2 gap-2">
            <button
              v-for="role in demoRoles"
              :key="role.key"
              type="button"
              @click="handleDemoRole(role.key)"
              class="rounded-lg border border-neutral-300 px-3 py-2 text-left text-xs font-semibold text-neutral-950 transition-colors hover:border-amber-500 hover:bg-amber-50/60 dark:border-neutral-700 dark:text-white dark:hover:border-amber-400 dark:hover:bg-amber-950/30"
            >
              {{ t(role.labelKey) }}
            </button>
          </div>
        </div>
      </div>

      <div class="text-xs font-medium text-neutral-700 dark:text-neutral-300">
        {{ tenantStore.branding.address }} · {{ tenantStore.branding.supportPhone }}
      </div>
    </div>

    <!-- Forgot Password Modal -->
    <div v-if="showForgotModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/55 p-4">
      <div class="w-full max-w-md rounded-xl border border-neutral-200 bg-white p-6 shadow-xl dark:border-neutral-800 dark:bg-neutral-900">
        <div class="flex items-center justify-between">
          <h3 class="font-display text-base font-bold text-neutral-950 dark:text-white">{{ t('auth.resetTitle') }}</h3>
          <button type="button" @click="showForgotModal = false" class="text-neutral-700 hover:text-neutral-950 dark:text-neutral-200">
            <X class="h-4 w-4" />
          </button>
        </div>
        <p class="mt-2 text-xs font-medium text-neutral-700 dark:text-neutral-200">{{ t('auth.resetDescription') }}</p>
        <div v-if="resetSent" class="mt-4 rounded-lg bg-emerald-50 p-3 text-xs text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">
          {{ t('auth.resetSent') }}
        </div>
        <form v-else class="mt-4 space-y-3" @submit.prevent="handleForgotSubmit">
          <input
            v-model="resetIdentifier"
            type="text"
            :placeholder="t('auth.identifierPlaceholder')"
            class="w-full rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950"
          />
          <div class="flex justify-end gap-2">
            <button type="button" @click="showForgotModal = false" class="rounded-lg border border-neutral-200 px-4 py-2 text-xs font-medium dark:border-neutral-700">
              {{ t('app.cancel') }}
            </button>
            <button type="submit" class="rounded-lg bg-neutral-950 px-4 py-2 text-xs font-semibold text-amber-400 dark:bg-amber-400 dark:text-neutral-950">
              {{ t('auth.sendReset') }}
            </button>
          </div>
        </form>
      </div>
    </div>

    <!-- OTP Modal -->
    <div v-if="showOtpModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
      <div class="w-full max-w-md rounded-xl border border-neutral-200 bg-white p-6 shadow-xl dark:border-neutral-800 dark:bg-neutral-900">
        <div class="flex items-center justify-between">
          <h3 class="font-display text-base font-bold text-neutral-950 dark:text-white">{{ t('auth.otpLogin') }}</h3>
          <button type="button" @click="showOtpModal = false" class="text-neutral-700 hover:text-neutral-950 dark:text-neutral-200">
            <X class="h-4 w-4" />
          </button>
        </div>
        <p class="mt-2 text-xs font-medium text-neutral-700 dark:text-neutral-200">{{ t('auth.otpPrompt') }}</p>
        <div v-if="otpSent" class="mt-4 rounded-lg bg-emerald-50 p-3 text-xs text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">
          OTP verification endpoint ready for Laravel Sanctum integration (`/api/v1/auth/otp/request`).
        </div>
        <form v-else class="mt-4 space-y-3" @submit.prevent="handleOtpSubmit">
          <input
            v-model="otpPhone"
            type="tel"
            placeholder="+251 914 000 000"
            class="w-full rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950"
          />
          <div class="flex justify-end gap-2">
            <button type="button" @click="showOtpModal = false" class="rounded-lg border border-neutral-200 px-4 py-2 text-xs font-medium dark:border-neutral-700">
              {{ t('app.cancel') }}
            </button>
            <button type="submit" class="rounded-lg bg-neutral-950 px-4 py-2 text-xs font-semibold text-amber-400 dark:bg-amber-400 dark:text-neutral-950">
              {{ t('auth.sendOtp') }}
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>
