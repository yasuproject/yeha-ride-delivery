<script setup>
import { computed, onMounted, ref } from 'vue';
import DataTable from '@/components/tables/DataTable.vue';
import SlideDrawer from '@/components/common/SlideDrawer.vue';
import { walletService } from '@/modules/wallet/services/walletService';
import { useToastStore } from '@/stores/toast';
import { useTenantStore } from '@/stores/app';
import { formatCurrency } from '@/utils/formatters';

const toast = useToastStore();
const tenantStore = useTenantStore();
const tab = ref('recharges');
const loading = ref(false);
const overview = ref({});
const recharges = ref([]);
const banks = ref([]);
const settings = ref({});
const fcmSettings = ref({ enabled: false, projectId: 'yeha-ride', serverKey: '', serviceAccountJson: '', hasServerKey: false, hasServiceAccount: false });
const fcmSaving = ref(false);
const transactions = ref([]);
const drivers = ref([]);
const statusFilter = ref('');
const rejectOpen = ref(false);
const rejectReason = ref('');
const selectedRecharge = ref(null);
const detailOpen = ref(false);
const bankFormOpen = ref(false);
const editingBank = ref(null);
const bankForm = ref({ bankName:'', accountHolderName:'', accountNumber:'', isActive:true });
const ethiopiaBanks = ['Commercial Bank of Ethiopia','Awash Bank','Bank of Abyssinia','Dashen Bank','Cooperative Bank of Oromia','Hibret Bank','Wegagen Bank','Nib International Bank','Zemen Bank','Telebirr'];

const rechargeCols = [
  { key:'driverName', label:'Driver' },
  { key:'driverPhone', label:'Phone' },
  { key:'amount', label:'Amount', align:'right' },
  { key:'bankName', label:'Bank' },
  { key:'transactionReference', label:'Reference' },
  { key:'status', label:'Status' },
  { key:'createdAt', label:'Requested' },
];
const txCols = [
  { key:'createdAt', label:'Date' },
  { key:'driverId', label:'Driver' },
  { key:'type', label:'Type' },
  { key:'amount', label:'Amount', align:'right' },
  { key:'previousBalance', label:'Prev', align:'right' },
  { key:'newBalance', label:'New', align:'right' },
  { key:'status', label:'Status' },
];
const driverCols = [
  { key:'name', label:'Driver' },
  { key:'phone', label:'Phone' },
  { key:'walletBalance', label:'Wallet', align:'right' },
  { key:'totalDeposited', label:'Deposited', align:'right' },
  { key:'totalCommissionDeducted', label:'Commission', align:'right' },
  { key:'totalTrips', label:'Trips', align:'right' },
];

const filteredRecharges = computed(() => statusFilter.value ? recharges.value.filter(r => (r.status||'').toUpperCase()===statusFilter.value) : recharges.value);

async function loadAll() {
  loading.value = true;
  try {
    const [o, r, b, s, t, d, f] = await Promise.all([
      walletService.overview(), walletService.recharges(), walletService.banks(), walletService.settings(), walletService.transactions(), walletService.drivers(), walletService.getFcmSettings().catch(() => null)
    ]);
    overview.value = o || {}; recharges.value = r || []; banks.value = b || []; settings.value = s || {}; transactions.value = t || []; drivers.value = d || [];
    if (f) fcmSettings.value = { ...fcmSettings.value, ...f, serverKey: '', serviceAccountJson: '' };
  } catch (e) { toast.error(e?.response?.data?.message || e.message || 'Failed to load wallet data'); }
  finally { loading.value = false; }
}

async function approve(r) {
  try {
    const updated = await walletService.approve(r.id);
    recharges.value = recharges.value.map(x => x.id === r.id ? { ...x, ...(updated || {}), status: 'APPROVED' } : x);
    if (selectedRecharge.value?.id === r.id) selectedRecharge.value = { ...selectedRecharge.value, ...(updated || {}), status: 'APPROVED' };
    toast.success('Recharge approved');
    walletService.overview().then(o => overview.value = o || overview.value).catch(() => {});
    walletService.drivers().then(d => drivers.value = d || drivers.value).catch(() => {});
  } catch (e) { toast.error(e?.response?.data?.message || e.message || 'Approval failed'); }
}
function openReject(r) { selectedRecharge.value = r; rejectReason.value=''; rejectOpen.value=true; }
async function submitReject() {
  if (!rejectReason.value.trim()) return toast.error('Rejection reason is required');
  try {
    const updated = await walletService.reject(selectedRecharge.value.id, rejectReason.value.trim());
    const reason = rejectReason.value.trim();
    recharges.value = recharges.value.map(x => x.id === selectedRecharge.value.id ? { ...x, ...(updated || {}), status: 'REJECTED', rejectionReason: reason } : x);
    if (selectedRecharge.value) selectedRecharge.value = { ...selectedRecharge.value, ...(updated || {}), status: 'REJECTED', rejectionReason: reason };
    toast.success('Recharge rejected'); rejectOpen.value=false;
    walletService.overview().then(o => overview.value = o || overview.value).catch(() => {});
  } catch (e) { toast.error(e?.response?.data?.message || e.message || 'Reject failed'); }
}

function openBank(bank=null) {
  editingBank.value = bank;
  bankForm.value = bank ? { bankName:bank.bankName||'', accountHolderName:bank.accountHolderName||'', accountNumber:bank.accountNumber||'', isActive:!!bank.isActive } : { bankName:'', accountHolderName:'', accountNumber:'', isActive:true };
  bankFormOpen.value = true;
}
async function saveBank() {
  try {
    if (editingBank.value) await walletService.updateBank(editingBank.value.id, bankForm.value);
    else await walletService.createBank(bankForm.value);
    toast.success('Bank saved'); bankFormOpen.value=false; await loadAll();
  } catch (e) { toast.error(e?.response?.data?.message || e.message || 'Save failed'); }
}
async function removeBank(bank) {
  if (!confirm('Delete this bank?')) return;
  try { await walletService.deleteBank(bank.id); toast.success('Bank deleted'); await loadAll(); }
  catch (e) { toast.error(e?.response?.data?.message || e.message || 'Delete failed'); }
}
async function toggleBank(bank) {
  try { await walletService.updateBank(bank.id, { isActive: !bank.isActive }); toast.success(bank.isActive ? 'Bank deactivated' : 'Bank activated'); await loadAll(); }
  catch (e) { toast.error(e?.response?.data?.message || e.message || 'Update failed'); }
}
async function saveSettings() {
  try {
    await walletService.updateSettings({
      minimumRechargeAmount:Number(settings.value.minimumRechargeAmount||0),
      minimumTripWalletBalance:Number(settings.value.minimumTripWalletBalance||0),
      lowBalanceWarning:Number(settings.value.lowBalanceWarning||0),
      walletEnabled:!!settings.value.walletEnabled,
      automaticCommissionDeduction:!!settings.value.automaticCommissionDeduction,
      allowReceiptUpload:!!settings.value.allowReceiptUpload,
    });
    toast.success('Wallet settings saved'); await loadAll();
  } catch (e) { toast.error(e?.response?.data?.message || e.message || 'Save failed'); }
}

async function saveFcmSettings() {
  fcmSaving.value = true;
  try {
    const payload = {
      enabled: !!fcmSettings.value.enabled,
      projectId: fcmSettings.value.projectId || '',
    };
    if (fcmSettings.value.serverKey && fcmSettings.value.serverKey !== '********') payload.serverKey = fcmSettings.value.serverKey;
    if (fcmSettings.value.serviceAccountJson && fcmSettings.value.serviceAccountJson !== '[saved]') payload.serviceAccountJson = fcmSettings.value.serviceAccountJson;
    const res = await walletService.updateFcmSettings(payload);
    fcmSettings.value = { ...fcmSettings.value, ...res, serverKey: '', serviceAccountJson: '' };
    toast.success('FCM settings saved');
  } catch (e) { toast.error(e?.response?.data?.message || e.message || 'Failed to save FCM settings'); }
  finally { fcmSaving.value = false; }
}

function money(v){ return formatCurrency(Number(v||0), tenantStore.branding.currency || 'ETB'); }
onMounted(loadAll);
</script>

<template>
  <div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h2 class="font-display text-xl font-bold text-neutral-950 dark:text-white">Driver Wallet Management</h2>
        <p class="text-sm text-neutral-600 dark:text-neutral-300">Recharge approvals, wallet balances, commission and bank settings.</p>
      </div>
      <button class="rounded-lg border border-neutral-300 px-4 py-2 text-sm font-semibold dark:border-neutral-700" @click="loadAll">Refresh</button>
    </div>

    <div class="grid grid-cols-2 gap-4 lg:grid-cols-6">
      <div class="rounded-xl border border-neutral-200 bg-white p-4 dark:border-neutral-800 dark:bg-neutral-900"><div class="text-xs text-neutral-500">Total Wallet Balances</div><div class="mt-1 text-lg font-bold">{{ money(overview.totalWalletBalances) }}</div></div>
      <div class="rounded-xl border border-neutral-200 bg-white p-4 dark:border-neutral-800 dark:bg-neutral-900"><div class="text-xs text-neutral-500">Pending Recharges</div><div class="mt-1 text-lg font-bold">{{ money(overview.totalPendingRechargeAmount) }}</div></div>
      <div class="rounded-xl border border-neutral-200 bg-white p-4 dark:border-neutral-800 dark:bg-neutral-900"><div class="text-xs text-neutral-500">Approved Deposits</div><div class="mt-1 text-lg font-bold">{{ money(overview.totalApprovedDeposits) }}</div></div>
      <div class="rounded-xl border border-neutral-200 bg-white p-4 dark:border-neutral-800 dark:bg-neutral-900"><div class="text-xs text-neutral-500">Commission Collected</div><div class="mt-1 text-lg font-bold">{{ money(overview.totalCommissionCollected) }}</div></div>
      <div class="rounded-xl border border-neutral-200 bg-white p-4 dark:border-neutral-800 dark:bg-neutral-900"><div class="text-xs text-neutral-500">Below Minimum</div><div class="mt-1 text-lg font-bold text-red-600">{{ overview.driversBelowMinimum || 0 }}</div></div>
      <div class="rounded-xl border border-neutral-200 bg-white p-4 dark:border-neutral-800 dark:bg-neutral-900"><div class="text-xs text-neutral-500">Pending Requests</div><div class="mt-1 text-lg font-bold text-amber-600">{{ overview.pendingRechargeRequests || 0 }}</div></div>
    </div>

    <div class="flex flex-wrap gap-2">
      <button v-for="t in ['recharges','banks','settings','transactions','drivers']" :key="t" @click="tab=t" class="rounded-lg px-4 py-2 text-sm font-semibold" :class="tab===t ? 'bg-neutral-950 text-amber-300 dark:bg-amber-400 dark:text-neutral-950' : 'border border-neutral-300 dark:border-neutral-700'">{{ t[0].toUpperCase()+t.slice(1) }}</button>
    </div>

    <div v-if="tab==='recharges'" class="space-y-3">
      <div class="flex gap-2">
        <select v-model="statusFilter" class="rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900"><option value="">All statuses</option><option value="PENDING">Pending</option><option value="APPROVED">Approved</option><option value="REJECTED">Rejected</option></select>
      </div>
      <DataTable :columns="rechargeCols" :rows="filteredRecharges" :loading="loading" row-key="id" @row-click="(row)=>{selectedRecharge=row; detailOpen=true;}">
        <template #cell-amount="{ row }">{{ money(row.amount) }}</template>
        <template #cell-status="{ row }"><span class="rounded-full px-2 py-1 text-xs font-bold" :class="row.status==='APPROVED'?'bg-emerald-100 text-emerald-800':row.status==='REJECTED'?'bg-red-100 text-red-800':'bg-amber-100 text-amber-800'">{{ row.status }}</span></template>
        <template #actions="{ row }">
          <div class="flex gap-2">
            <button class="rounded-lg border border-neutral-300 px-3 py-1.5 text-xs font-bold" @click.stop="selectedRecharge=row; detailOpen=true">View</button>
            <button v-if="row.status==='PENDING'" class="rounded-lg bg-emerald-700 px-3 py-1.5 text-xs font-bold text-white" @click.stop="approve(row)">Approve</button>
            <button v-if="row.status==='PENDING'" class="rounded-lg border border-red-400 px-3 py-1.5 text-xs font-bold text-red-700" @click.stop="openReject(row)">Reject</button>
          </div>
        </template>
      </DataTable>
    </div>

    <div v-if="tab==='banks'" class="space-y-3">
      <div class="flex justify-end"><button class="rounded-lg bg-neutral-950 px-4 py-2 text-sm font-semibold text-amber-300 dark:bg-amber-400 dark:text-neutral-950" @click="openBank()">Add bank</button></div>
      <DataTable :columns="[{key:'bankName',label:'Bank name'},{key:'accountHolderName',label:'Account holder'},{key:'accountNumber',label:'Account number'},{key:'isActive',label:'Active'}]" :rows="banks" row-key="id">
        <template #cell-isActive="{ row }">
          <button class="rounded-full px-2 py-1 text-xs font-bold" :class="row.isActive ? 'bg-emerald-100 text-emerald-800' : 'bg-neutral-200 text-neutral-700'" @click="toggleBank(row)">{{ row.isActive ? 'Active' : 'Inactive' }}</button>
        </template>
        <template #actions="{ row }">
          <div class="flex gap-2">
            <button class="rounded-lg border border-neutral-300 px-3 py-1.5 text-xs font-bold" @click="openBank(row)">Edit</button>
            <button class="rounded-lg border border-red-300 px-3 py-1.5 text-xs font-bold text-red-700" @click="removeBank(row)">Delete</button>
          </div>
        </template>
      </DataTable>
    </div>

    <div v-if="tab==='settings'" class="max-w-2xl rounded-xl border border-neutral-200 bg-white p-5 dark:border-neutral-800 dark:bg-neutral-900 space-y-4">
      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <label class="text-sm">Minimum recharge (ETB)<input v-model="settings.minimumRechargeAmount" type="number" class="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-950" /></label>
        <label class="text-sm">Minimum trip wallet balance (ETB)<input v-model="settings.minimumTripWalletBalance" type="number" class="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-950" /></label>
        <label class="text-sm">Low balance warning (ETB)<input v-model="settings.lowBalanceWarning" type="number" class="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-950" /></label>
      </div>
      <div class="flex flex-wrap gap-4 text-sm">
        <label class="flex items-center gap-2"><input type="checkbox" v-model="settings.walletEnabled" /> Wallet enabled</label>
        <label class="flex items-center gap-2"><input type="checkbox" v-model="settings.automaticCommissionDeduction" /> Automatic commission deduction</label>
        <label class="flex items-center gap-2"><input type="checkbox" v-model="settings.allowReceiptUpload" /> Allow receipt upload</label>
      </div>
      <button class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white" @click="saveSettings">Save settings</button>

      <div class="mt-6 border-t border-neutral-200 pt-5 dark:border-neutral-800">
        <h3 class="text-base font-bold">Firebase / FCM Notifications</h3>
        <p class="mt-1 text-sm text-neutral-600 dark:text-neutral-300">Save FCM config here to send wallet/recharge push notifications to driver app and dashboard.</p>
        <div class="mt-4 space-y-4">
          <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="fcmSettings.enabled" /> Enable FCM notifications</label>
          <label class="block text-sm">Firebase Project ID
            <input v-model="fcmSettings.projectId" type="text" placeholder="yeha-ride" class="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-950" />
          </label>
          <label class="block text-sm">FCM Server Key (legacy, optional)
            <input v-model="fcmSettings.serverKey" type="password" :placeholder="fcmSettings.hasServerKey ? 'Saved (leave blank to keep)' : 'Paste server key'" class="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-950" />
          </label>
          <label class="block text-sm">Service Account JSON (recommended, HTTP v1)
            <textarea v-model="fcmSettings.serviceAccountJson" rows="6" :placeholder="fcmSettings.hasServiceAccount ? 'Saved (leave blank to keep)' : 'Paste full Firebase service account JSON'" class="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 font-mono text-xs dark:border-neutral-700 dark:bg-neutral-950"></textarea>
          </label>
          <div class="text-xs text-neutral-500 dark:text-neutral-400">
            <div>Server key saved: {{ fcmSettings.hasServerKey ? 'Yes' : 'No' }}</div>
            <div>Service account saved: {{ fcmSettings.hasServiceAccount ? 'Yes' : 'No' }}</div>
          </div>
          <button class="rounded-lg bg-neutral-950 px-4 py-2 text-sm font-semibold text-amber-300 dark:bg-amber-400 dark:text-neutral-950" :disabled="fcmSaving" @click="saveFcmSettings">{{ fcmSaving ? 'Saving...' : 'Save FCM settings' }}</button>
        </div>
      </div>
    </div>

    <div v-if="tab==='transactions'">
      <DataTable :columns="txCols" :rows="transactions" :loading="loading" row-key="id">
        <template #cell-amount="{ row }">{{ money(row.amount) }}</template>
        <template #cell-previousBalance="{ row }">{{ money(row.previousBalance) }}</template>
        <template #cell-newBalance="{ row }">{{ money(row.newBalance) }}</template>
      </DataTable>
    </div>

    <div v-if="tab==='drivers'">
      <DataTable :columns="driverCols" :rows="drivers" :loading="loading" row-key="id">
        <template #cell-walletBalance="{ row }">{{ money(row.walletBalance) }}</template>
        <template #cell-totalDeposited="{ row }">{{ money(row.totalDeposited) }}</template>
        <template #cell-totalCommissionDeducted="{ row }">{{ money(row.totalCommissionDeducted) }}</template>
      </DataTable>
    </div>

    <SlideDrawer :open="rejectOpen" title="Reject recharge request" @close="rejectOpen=false">
      <div class="space-y-4">
        <p class="text-sm text-neutral-600 dark:text-neutral-300">Provide a reason. The driver will see it.</p>
        <textarea v-model="rejectReason" rows="4" class="w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-950" placeholder="Reason for rejection"></textarea>
        <div class="flex gap-2"><button class="rounded-lg bg-red-700 px-4 py-2 text-sm font-semibold text-white" @click="submitReject">Reject</button><button class="rounded-lg border border-neutral-300 px-4 py-2 text-sm font-semibold" @click="rejectOpen=false">Cancel</button></div>
      </div>
    </SlideDrawer>

    <SlideDrawer :open="detailOpen" title="Recharge request details" @close="detailOpen=false">
      <div v-if="selectedRecharge" class="space-y-4">
        <div class="grid grid-cols-2 gap-3 rounded-xl border border-neutral-200 p-4 text-sm dark:border-neutral-800">
          <div><div class="text-xs text-neutral-500">Driver</div><div class="font-semibold">{{ selectedRecharge.driverName || '-' }}</div></div>
          <div><div class="text-xs text-neutral-500">Phone</div><div class="font-semibold">{{ selectedRecharge.driverPhone || '-' }}</div></div>
          <div><div class="text-xs text-neutral-500">Amount</div><div class="font-semibold">{{ money(selectedRecharge.amount) }}</div></div>
          <div><div class="text-xs text-neutral-500">Bank</div><div class="font-semibold">{{ selectedRecharge.bankName || '-' }}</div></div>
          <div><div class="text-xs text-neutral-500">Reference</div><div class="font-semibold">{{ selectedRecharge.transactionReference || '-' }}</div></div>
          <div><div class="text-xs text-neutral-500">Status</div><div class="font-semibold">{{ selectedRecharge.status || '-' }}</div></div>
          <div class="col-span-2" v-if="selectedRecharge.rejectionReason"><div class="text-xs text-neutral-500">Rejection reason</div><div class="font-semibold text-red-700">{{ selectedRecharge.rejectionReason }}</div></div>
        </div>
        <div v-if="selectedRecharge.status==='PENDING'" class="flex gap-2">
          <button class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white" @click="approve(selectedRecharge); detailOpen=false">Approve</button>
          <button class="rounded-lg border border-red-400 px-4 py-2 text-sm font-semibold text-red-700" @click="detailOpen=false; openReject(selectedRecharge)">Reject</button>
        </div>
      </div>
    </SlideDrawer>

    <SlideDrawer :open="bankFormOpen" :title="editingBank ? 'Edit bank' : 'Add bank'" @close="bankFormOpen=false">
      <div class="space-y-3">
        <label class="block text-sm">Bank name<input v-model="bankForm.bankName" class="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-950" placeholder="Enter bank name" /></label>
        <label class="block text-sm">Account holder<input v-model="bankForm.accountHolderName" class="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-950" /></label>
        <label class="block text-sm">Account number<input v-model="bankForm.accountNumber" class="mt-1 w-full rounded-lg border border-neutral-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-950" /></label>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" v-model="bankForm.isActive" /> Active</label>
        <div class="flex gap-2"><button class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white" @click="saveBank">Save</button><button class="rounded-lg border border-neutral-300 px-4 py-2 text-sm font-semibold" @click="bankFormOpen=false">Cancel</button></div>
      </div>
    </SlideDrawer>
  </div>
</template>
