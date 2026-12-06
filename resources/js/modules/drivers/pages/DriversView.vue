<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { Plus, Star } from 'lucide-vue-next';
import DataTable from '@/components/tables/DataTable.vue';
import SlideDrawer from '@/components/common/SlideDrawer.vue';
import StatusLabel from '@/components/common/StatusLabel.vue';
import { MEKELLE_LANDMARKS } from '@/services/mockDatabase';
import { driverService } from '@/modules/drivers/services/driverService';
import { useAuthStore } from '@/stores/auth';
import { useTenantStore } from '@/stores/app';
import { useToastStore } from '@/stores/toast';
import { formatCurrency } from '@/utils/formatters';

const { t } = useI18n();
const authStore = useAuthStore();
const tenantStore = useTenantStore();
const toastStore = useToastStore();

const drivers = ref([]);
const loading = ref(false);
const filterMode = ref('all');
const selectedDriver = ref(null);
const createOpen = ref(false);

const serviceTypeOptions = [
  { value: 'ride', label: 'Ride' },
  { value: 'delivery', label: 'Delivery' },
  { value: 'carwash', label: 'Car Wash' },
];

const newDriver = ref({
  firstName: '',
  lastName: '',
  phone: '+2519',
  email: '',
  vehicleModel: '',
  vehicleColor: 'Black',
  plateNumber: 'TG-3-',
  vehicleType: 'sedan',
  drivingLicenseNumber: '',
  serviceTypes: ['ride'],
  carImage: null,
  driverLicenseImage: null,
  insuranceImage: null,
  businessLicenseImage: null,
  libreImage: null,
  nationalIdFrontImage: null,
  nationalIdBackImage: null,
});
const phoneError = ref('');

function normalizeEthiopianPhone(value) {
  let phone = String(value || '').replace(/[\s\-()]+/g, '').trim();
  if (phone.startsWith('+251')) phone = phone.slice(4);
  else if (phone.startsWith('251') && phone.length > 9) phone = phone.slice(3);
  if (phone.startsWith('0')) phone = phone.slice(1);
  phone = phone.replace(/\D+/g, '');
  return phone ? `+251${phone}` : '+251';
}

function isValidEthiopianPhone(value) {
  return /^\+251[97]\d{8}$/.test(normalizeEthiopianPhone(value));
}

function onPhoneInput(e) {
  const raw = e.target.value;
  const normalized = normalizeEthiopianPhone(raw);
  newDriver.value.phone = normalized;
  phoneError.value = normalized.length > 4 && !isValidEthiopianPhone(normalized)
    ? 'Use +251 followed by 9 or 7 and 8 digits (e.g. +2519XXXXXXXX).'
    : '';
}

function setFile(field, event) {
  const file = event.target.files?.[0] || null;
  newDriver.value[field] = file;
}

function toggleServiceType(type) {
  const current = newDriver.value.serviceTypes;
  if (current.includes(type)) {
    newDriver.value.serviceTypes = current.filter((t) => t !== type);
  } else {
    newDriver.value.serviceTypes = [...current, type];
  }
}

const filteredDrivers = computed(() => {
  if (filterMode.value === 'online') return drivers.value.filter((d) => d.availability === 'online');
  if (filterMode.value === 'pending') return drivers.value.filter((d) => d.verificationStatus === 'pending');
  if (filterMode.value === 'suspended') return drivers.value.filter((d) => d.verificationStatus === 'suspended');
  return drivers.value;
});

const columns = computed(() => [
  { key: 'name', label: t('drivers.title'), sortable: true },
  { key: 'vehicle', label: t('drivers.vehicle'), sortable: true },
  { key: 'availability', label: t('app.filter'), sortable: true },
  { key: 'verificationStatus', label: t('drivers.verification'), sortable: true },
  { key: 'rating', label: t('drivers.rating'), align: 'right', sortable: true },
  { key: 'walletBalance', label: t('drivers.wallet'), align: 'right', sortable: true },
]);

async function loadDrivers() {
  loading.value = true;
  try {
    drivers.value = await driverService.list(tenantStore.activeCompanyId);
  } finally {
    loading.value = false;
  }
}

async function handleCreateDriver() {
  const phone = normalizeEthiopianPhone(newDriver.value.phone);
  newDriver.value.phone = phone;
  if (!newDriver.value.firstName.trim() || !newDriver.value.lastName.trim() || !newDriver.value.plateNumber.trim()) return;
  if (!isValidEthiopianPhone(phone)) {
    phoneError.value = 'Use +251 followed by 9 or 7 and 8 digits (e.g. +251914000000).';
    return;
  }
  if (!newDriver.value.serviceTypes.length) {
    toastStore.push({ title: 'Service type required', description: 'Select at least one service type.', variant: 'warning' });
    return;
  }

  const created = await driverService.create(tenantStore.activeCompanyId, {
    firstName: newDriver.value.firstName.trim(),
    lastName: newDriver.value.lastName.trim(),
    phone,
    email: newDriver.value.email.trim(),
    vehicleModel: newDriver.value.vehicleModel.trim() || 'Toyota Corolla',
    vehicleColor: newDriver.value.vehicleColor.trim() || 'Black',
    plateNumber: newDriver.value.plateNumber.trim(),
    drivingLicenseNumber: newDriver.value.drivingLicenseNumber.trim(),
    vehicleType: newDriver.value.vehicleType,
    serviceTypes: newDriver.value.serviceTypes,
    availability: 'offline',
    verificationStatus: 'pending',
    location: MEKELLE_LANDMARKS[1],
    carImage: newDriver.value.carImage,
    driverLicenseImage: newDriver.value.driverLicenseImage,
    insuranceImage: newDriver.value.insuranceImage,
    businessLicenseImage: newDriver.value.businessLicenseImage,
    libreImage: newDriver.value.libreImage,
    nationalIdFrontImage: newDriver.value.nationalIdFrontImage,
    nationalIdBackImage: newDriver.value.nationalIdBackImage,
    documents: [
      {
        id: `doc_${Date.now()}`,
        type: 'driving_license',
        documentNumber: newDriver.value.drivingLicenseNumber || 'ETH-DL-NEW',
        expiresAt: '2029-01-01',
        status: 'pending',
      },
    ],
  });

  drivers.value.unshift(created);
  createOpen.value = false;
  phoneError.value = '';
  newDriver.value = {
    firstName: '',
    lastName: '',
    phone: '+2519',
    email: '',
    vehicleModel: '',
    vehicleColor: 'Black',
    plateNumber: 'TG-3-',
    vehicleType: 'sedan',
    drivingLicenseNumber: '',
    serviceTypes: ['ride'],
    carImage: null,
    driverLicenseImage: null,
    insuranceImage: null,
    businessLicenseImage: null,
    libreImage: null,
    nationalIdFrontImage: null,
    nationalIdBackImage: null,
  };
  toastStore.push({ title: created.name, description: t('drivers.registerDriver'), variant: 'success' });
}

async function handleVerification(drv, status) {
  const updated = await driverService.updateVerification(drv.id, status);
  const idx = drivers.value.findIndex((d) => d.id === updated.id);
  if (idx !== -1) drivers.value[idx] = updated;
  selectedDriver.value = updated;
  toastStore.push({ title: updated.name, description: t(`statuses.${status}`), variant: 'info' });
}

onMounted(loadDrivers);
watch(() => tenantStore.activeCompanyId, loadDrivers);
</script>

<template>
  <div class="space-y-4">
    <DataTable :columns="columns" :rows="filteredDrivers" :loading="loading" @row-click="(d) => (selectedDriver = d)">
      <template #toolbar>
        <div class="flex flex-wrap items-center gap-1 rounded-lg bg-neutral-100 p-1 dark:bg-neutral-800">
          <button
            v-for="tab in ['all', 'online', 'pending', 'suspended']"
            :key="tab"
            type="button"
            @click="filterMode = tab"
            class="rounded-md px-3 py-1.5 text-xs font-semibold capitalize transition-colors"
            :class="filterMode === tab ? 'bg-white text-neutral-950 shadow-xs dark:bg-neutral-900 dark:text-white' : 'text-neutral-700 hover:text-neutral-950 dark:text-neutral-200 dark:hover:text-white'"
          >
            {{ tab === 'all' ? t('app.all') : t(`statuses.${tab}`) }}
          </button>
        </div>

        <button
          v-if="authStore.can('drivers', 'create')"
          type="button"
          @click="createOpen = true"
          class="inline-flex items-center gap-1.5 rounded-lg bg-neutral-950 px-3.5 py-2 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950"
        >
          <Plus class="h-3.5 w-3.5" />
          <span>{{ t('drivers.registerDriver') }}</span>
        </button>
      </template>

      <template #cell-name="{ row }">
        <div class="flex items-center gap-2.5">
          <img
            v-if="row.avatarUrl"
            :src="row.avatarUrl"
            :alt="row.name"
            referrerPolicy="no-referrer"
            class="h-8 w-8 rounded-full object-cover"
          />
          <div v-else class="flex h-8 w-8 items-center justify-center rounded-full bg-neutral-900 text-[11px] font-bold text-amber-300">
            {{ row.name.slice(0, 2).toUpperCase() }}
          </div>
          <div>
            <div class="font-bold text-neutral-950 dark:text-white">{{ row.name }}</div>
            <div class="text-xs font-medium text-neutral-700 dark:text-neutral-300">{{ row.phone }}</div>
          </div>
        </div>
      </template>

      <template #cell-vehicle="{ row }">
        <div class="font-medium text-neutral-950 dark:text-white">{{ row.vehicleModel }}</div>
        <div class="text-xs font-mono font-medium text-neutral-700 dark:text-neutral-300">{{ row.plateNumber }}</div>
      </template>

      <template #cell-availability="{ row }">
        <StatusLabel :status="row.availability" />
      </template>

      <template #cell-verificationStatus="{ row }">
        <StatusLabel :status="row.verificationStatus" />
      </template>

      <template #cell-rating="{ row }">
        <span class="inline-flex items-center gap-1 font-semibold text-neutral-950 dark:text-white">
          <Star class="h-3.5 w-3.5 text-amber-500 fill-amber-500" />
          {{ row.rating.toFixed(2) }}
        </span>
      </template>

      <template #cell-walletBalance="{ row }">
        <span class="font-semibold">{{ formatCurrency(row.walletBalance, tenantStore.branding.currency) }}</span>
      </template>
    </DataTable>

    <!-- Driver Detail Drawer -->
    <SlideDrawer
      :open="Boolean(selectedDriver)"
      :title="selectedDriver?.name || ''"
      :subtitle="selectedDriver ? `${selectedDriver.vehicleModel} A� ${selectedDriver.plateNumber}` : ''"
      @close="selectedDriver = null"
    >
      <div v-if="selectedDriver" class="space-y-5 text-sm">
        <div class="grid grid-cols-2 gap-4 rounded-xl border border-neutral-200 p-4 dark:border-neutral-800">
          <div>
            <div class="text-xs font-semibold text-neutral-700 dark:text-neutral-300">{{ t('drivers.earnings') }}</div>
            <div class="mt-1 font-bold text-neutral-950 dark:text-white tabular-nums">{{ formatCurrency(selectedDriver.earningsToday, tenantStore.branding.currency) }}</div>
          </div>
          <div>
            <div class="text-xs font-semibold text-neutral-700 dark:text-neutral-300">{{ t('drivers.wallet') }}</div>
            <div class="mt-1 font-bold text-neutral-950 dark:text-white tabular-nums">{{ formatCurrency(selectedDriver.walletBalance, tenantStore.branding.currency) }}</div>
          </div>
          <div>
            <div class="text-xs font-semibold text-neutral-700 dark:text-neutral-300">{{ t('rides.title') }}</div>
            <div class="mt-1 font-semibold text-neutral-950 dark:text-white tabular-nums">{{ selectedDriver.totalRides }}</div>
          </div>
          <div>
            <div class="text-xs font-semibold text-neutral-700 dark:text-neutral-300">{{ t('drivers.complaints') }}</div>
            <div class="mt-1 font-semibold text-neutral-950 dark:text-white tabular-nums">{{ selectedDriver.complaintsCount }}</div>
          </div>
        </div>

        <div>
          <h4 class="font-display text-xs font-bold uppercase tracking-wider text-neutral-800 dark:text-neutral-200">{{ t('drivers.license') }}</h4>
          <div class="mt-2 space-y-2">
            <div
              v-for="doc in selectedDriver.documents"
              :key="doc.id"
              class="flex items-center justify-between rounded-lg border border-neutral-200 px-3.5 py-2.5 text-xs dark:border-neutral-800"
            >
              <div>
                <div class="font-bold capitalize text-neutral-950 dark:text-white">{{ doc.type.replace(/_/g, ' ') }}</div>
                <div class="font-mono font-medium text-neutral-700 dark:text-neutral-300">{{ doc.documentNumber }} A� Exp {{ doc.expiresAt }}</div>
              </div>
              <StatusLabel :status="doc.status" />
            </div>
          </div>
        </div>

        <div v-if="authStore.can('drivers', 'approve')" class="flex flex-wrap gap-2 border-t border-neutral-200 pt-4 dark:border-neutral-800">
          <button
            type="button"
            @click="handleVerification(selectedDriver, 'approved')"
            class="rounded-lg bg-emerald-700 px-4 py-2 text-xs font-bold text-white hover:bg-emerald-800"
          >
            {{ t('app.approve') }}
          </button>
          <button
            type="button"
            @click="handleVerification(selectedDriver, 'rejected')"
            class="rounded-lg border border-red-400 px-4 py-2 text-xs font-bold text-red-800 hover:bg-red-50 dark:border-red-700 dark:text-red-300"
          >
            {{ t('app.reject') }}
          </button>
          <button
            type="button"
            @click="handleVerification(selectedDriver, 'suspended')"
            class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-bold text-neutral-900 hover:bg-neutral-100 dark:border-neutral-700 dark:text-white"
          >
            {{ t('app.suspend') }}
          </button>
        </div>
      </div>
    </SlideDrawer>

    <!-- Register Driver Drawer -->
    <SlideDrawer :open="createOpen" :title="t('drivers.registerDriver')" @close="createOpen = false">
      <form class="space-y-4" @submit.prevent="handleCreateDriver">
        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">First Name</label>
            <input v-model="newDriver.firstName" required type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Last Name</label>
            <input v-model="newDriver.lastName" required type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Phone Number (Ethiopia)</label>
            <input
              :value="newDriver.phone"
              @input="onPhoneInput"
              required
              type="tel"
              placeholder="+2519XXXXXXXX"
              class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white"
            />
            <p class="mt-1 text-[11px] text-neutral-600 dark:text-neutral-300">Format: +251 then 9/7 + 8 digits (0 after +251 is removed automatically).</p>
            <p v-if="phoneError" class="mt-1 text-[11px] font-medium text-red-600">{{ phoneError }}</p>
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Email</label>
            <input v-model="newDriver.email" type="email" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Vehicle Model / Name</label>
            <input v-model="newDriver.vehicleModel" required type="text" placeholder="Toyota Corolla 2022" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Plate Number</label>
            <input v-model="newDriver.plateNumber" required type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
        </div>

        <div class="grid grid-cols-2 gap-3">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Driving License Number</label>
            <input v-model="newDriver.drivingLicenseNumber" type="text" placeholder="TG-DL-..." class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Vehicle Color</label>
            <input v-model="newDriver.vehicleColor" type="text" class="mt-1 w-full rounded-lg border border-neutral-300 bg-neutral-50 px-3 py-2 text-sm text-neutral-950 dark:border-neutral-700 dark:bg-neutral-900 dark:text-white" />
          </div>
        </div>

        <div>
          <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Drive Method (select one or more)</label>
          <div class="mt-2 flex flex-wrap gap-3">
            <label
              v-for="opt in serviceTypeOptions"
              :key="opt.value"
              class="inline-flex items-center gap-2 rounded-full border px-3 py-2 text-xs font-semibold cursor-pointer"
              :class="newDriver.serviceTypes.includes(opt.value)
                ? 'border-amber-500 bg-amber-50 text-amber-900 dark:border-amber-400 dark:bg-amber-950/30 dark:text-amber-200'
                : 'border-neutral-300 text-neutral-800 dark:border-neutral-700 dark:text-neutral-200'"
            >
              <input
                type="checkbox"
                class="h-3.5 w-3.5 rounded-full border-neutral-400 text-amber-600 focus:ring-amber-500"
                :checked="newDriver.serviceTypes.includes(opt.value)"
                @change="toggleServiceType(opt.value)"
              />
              <span>{{ opt.label }}</span>
            </label>
          </div>
        </div>

        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Car Image</label>
            <input type="file" accept="image/*" @change="setFile('carImage', $event)" class="mt-1 block w-full text-xs text-neutral-700 dark:text-neutral-200 file:mr-3 file:rounded-md file:border-0 file:bg-neutral-900 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-amber-300" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Driver License Image</label>
            <input type="file" accept="image/*" @change="setFile('driverLicenseImage', $event)" class="mt-1 block w-full text-xs text-neutral-700 dark:text-neutral-200 file:mr-3 file:rounded-md file:border-0 file:bg-neutral-900 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-amber-300" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Insurance Subscription Image</label>
            <input type="file" accept="image/*" @change="setFile('insuranceImage', $event)" class="mt-1 block w-full text-xs text-neutral-700 dark:text-neutral-200 file:mr-3 file:rounded-md file:border-0 file:bg-neutral-900 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-amber-300" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Business License Image</label>
            <input type="file" accept="image/*" @change="setFile('businessLicenseImage', $event)" class="mt-1 block w-full text-xs text-neutral-700 dark:text-neutral-200 file:mr-3 file:rounded-md file:border-0 file:bg-neutral-900 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-amber-300" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">Libre Image</label>
            <input type="file" accept="image/*" @change="setFile('libreImage', $event)" class="mt-1 block w-full text-xs text-neutral-700 dark:text-neutral-200 file:mr-3 file:rounded-md file:border-0 file:bg-neutral-900 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-amber-300" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">National ID (Front)</label>
            <input type="file" accept="image/*" @change="setFile('nationalIdFrontImage', $event)" class="mt-1 block w-full text-xs text-neutral-700 dark:text-neutral-200 file:mr-3 file:rounded-md file:border-0 file:bg-neutral-900 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-amber-300" />
          </div>
          <div>
            <label class="block text-xs font-bold text-neutral-900 dark:text-neutral-100">National ID (Back)</label>
            <input type="file" accept="image/*" @change="setFile('nationalIdBackImage', $event)" class="mt-1 block w-full text-xs text-neutral-700 dark:text-neutral-200 file:mr-3 file:rounded-md file:border-0 file:bg-neutral-900 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-amber-300" />
          </div>
        </div>
      </form>
      <template #footer>
        <div class="flex justify-end gap-2">
          <button type="button" @click="createOpen = false" class="rounded-lg border border-neutral-300 px-4 py-2 text-xs font-semibold text-neutral-900 dark:border-neutral-700 dark:text-white">{{ t('app.cancel') }}</button>
          <button type="button" @click="handleCreateDriver" class="rounded-lg bg-neutral-950 px-4 py-2 text-xs font-bold text-amber-300 dark:bg-amber-400 dark:text-neutral-950">{{ t('app.create') }}</button>
        </div>
      </template>
    </SlideDrawer>
  </div>
</template>
