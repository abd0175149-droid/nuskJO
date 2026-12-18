<template>
  <!-- نافذة اعتماد الفاتورة بالعمولة (قرار المالك 2026-12-18): نسبة واحدة من صافي الربح تُقسم حصصاً مجموعها 100%،
       أو «بلا عمولة». الحساب هنا للمعاينة فقط؛ الخادم يعيد الحساب من الربح المحفوظ ويرفض غير الصالح -->
  <AppModal :open="open" :title="`اعتماد الفاتورة ${invoice?.invoice_number || ''}`" size="lg" @close="$emit('close')">
    <div class="space-y-4 text-sm">
      <p v-if="loading" class="text-gray-500">جارٍ التحميل…</p>
      <template v-else>
        <div class="flex items-center justify-between rounded-xl px-4 py-3 bg-gray-50 dark:bg-gray-800">
          <span class="text-gray-600 dark:text-gray-300">صافي الربح</span>
          <bdi dir="ltr" class="font-mono font-bold" :class="profit >= 0 ? 'text-green-700 dark:text-green-400' : 'text-red-600'">{{ fmt(profit) }} JOD</bdi>
        </div>
        <p v-if="profit <= 0" class="rounded-lg px-3 py-2 bg-amber-50 dark:bg-amber-900/30 text-amber-900 dark:text-amber-200">الفاتورة بلا ربح، فعمولتها صفر.</p>

        <label class="flex items-center gap-2 cursor-pointer w-fit">
          <input v-model="none" type="checkbox" class="w-4 h-4" data-test="no-commission"/>
          <span class="font-bold">بلا عمولة</span>
        </label>

        <template v-if="!none">
          <label class="block">
            <span class="block mb-1 text-xs font-bold text-gray-600 dark:text-gray-300">نسبة العمولة من صافي الربح %</span>
            <input v-model="percent" type="number" step="0.01" min="0.01" max="100" inputmode="decimal" data-test="commission-percent"
                   class="w-40 px-3 py-2 rounded-xl border border-gray-200 dark:border-gray-700 dark:bg-gray-900 font-mono" dir="ltr"/>
            <span class="ms-3 text-gray-500">= <bdi dir="ltr" class="font-mono font-bold">{{ fmt(calc.total) }} JOD</bdi></span>
          </label>

          <div>
            <div class="flex items-center justify-between mb-1">
              <span class="text-xs font-bold text-gray-600 dark:text-gray-300">الحصص (المجموع 100%)</span>
              <span class="text-xs font-mono" :class="sumOk ? 'text-green-700 dark:text-green-400' : 'text-red-600'" dir="ltr">{{ sharesSum.toFixed(2) }}%</span>
            </div>
            <div v-for="(row, i) in shares" :key="i" class="flex items-center gap-2 mb-2">
              <div class="flex-1 min-w-0">
                <SearchableSelect v-model="row.employee_id" :options="options" placeholder="اختر الموظف" search-placeholder="ابحث عن موظف..." />
              </div>
              <input v-model="row.share" type="number" step="0.01" min="0.01" max="100" inputmode="decimal" aria-label="الحصة %"
                     class="w-24 px-2 py-2 rounded-xl border border-gray-200 dark:border-gray-700 dark:bg-gray-900 font-mono" dir="ltr"/>
              <bdi dir="ltr" class="w-24 text-end font-mono text-gray-600 dark:text-gray-300">{{ fmt(calc.amounts[i] ?? 0) }}</bdi>
              <button type="button" @click="removeRow(i)" aria-label="حذف الموظف" class="px-2 py-1 text-red-600 hover:bg-red-50 dark:hover:bg-red-900/30 rounded-lg">✕</button>
            </div>
            <button type="button" @click="addRow" class="px-3 py-1.5 text-xs font-bold text-gold-700 dark:text-gold-400 hover:bg-gold-50 dark:hover:bg-gold-900/30 rounded-lg">+ إضافة موظف</button>
          </div>
        </template>

        <p v-if="problem" class="text-red-600 dark:text-red-400" role="alert">{{ problem }}</p>
      </template>
    </div>
    <template #footer>
      <button type="button" @click="$emit('close')" class="px-4 py-2 rounded-xl text-gray-600 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-800">إلغاء</button>
      <button type="button" @click="submit" :disabled="loading || !!problem" data-test="approve-confirm"
              class="px-4 py-2 rounded-xl font-bold text-white bg-green-600 hover:bg-green-700 disabled:opacity-40 disabled:cursor-not-allowed">✅ اعتماد</button>
    </template>
  </AppModal>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import axios from 'axios';
import AppModal from '@/Components/AppModal.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';

const props = defineProps({
  open: Boolean,
  invoice: { type: Object, default: null },
  employees: { type: Array, default: () => [] },
});
const emit = defineEmits(['close', 'approve']);

const loading = ref(false);
const profit = ref(0);
const percent = ref('');
const shares = ref([]);
const none = ref(false);
// أسماء أصحاب الحصص السابقة: قد يكون أحدهم غير نشط فلا يظهر في قائمة الموظفين
const extraNames = ref({});

const round3 = (x) => Math.round((x + Number.EPSILON) * 1000) / 1000;
const fmt = (x) => Number(x || 0).toFixed(3);

const options = computed(() => {
  const list = props.employees.map((e) => ({ value: e.id, label: e.name }));
  for (const [id, name] of Object.entries(extraNames.value)) {
    if (!list.some((o) => o.value === Number(id))) list.push({ value: Number(id), label: `${name} (غير نشط)` });
  }
  return list;
});

// توزيع متساوٍ بمنزلتين، والباقي للأول فيكون المجموع 100 تماماً
function resplit() {
  const n = shares.value.length;
  if (!n) return;
  const each = Math.floor(10000 / n) / 100;
  shares.value.forEach((r) => { r.share = each; });
  shares.value[0].share = Math.round((100 - each * (n - 1)) * 100) / 100;
}
function addRow() { shares.value.push({ employee_id: '', share: 0 }); resplit(); }
function removeRow(i) { shares.value.splice(i, 1); resplit(); }

const sharesSum = computed(() => shares.value.reduce((s, r) => s + Number(r.share || 0), 0));
const sumOk = computed(() => Math.abs(sharesSum.value - 100) <= 0.01);

// نفس حساب الخادم: المجموع من الربح الموجب، والحصص منه، وفارق التقريب لصاحب الحصة الأكبر
const calc = computed(() => {
  const p = Number(percent.value || 0);
  const total = round3(Math.max(profit.value, 0) * p / 100);
  const amounts = shares.value.map((r) => round3(total * Number(r.share || 0) / 100));
  const diff = round3(total - amounts.reduce((s, a) => s + a, 0));
  if (amounts.length && diff !== 0) {
    let big = 0;
    shares.value.forEach((r, i) => { if (Number(r.share) > Number(shares.value[big].share)) big = i; });
    amounts[big] = round3(amounts[big] + diff);
  }
  return { total, amounts };
});

const problem = computed(() => {
  if (none.value) return '';
  const p = Number(percent.value);
  if (!(p > 0 && p <= 100)) return 'حدّد نسبة العمولة (أكبر من صفر ولا تتجاوز 100%)، أو اختر «بلا عمولة».';
  if (!shares.value.length) return 'أضف موظفاً واحداً على الأقل.';
  if (shares.value.some((r) => !r.employee_id)) return 'اختر الموظف في كل سطر.';
  if (shares.value.some((r) => !(Number(r.share) > 0 && Number(r.share) <= 100))) return 'حصة كل موظف أكبر من صفر ولا تتجاوز 100%.';
  const ids = shares.value.map((r) => Number(r.employee_id));
  if (new Set(ids).size !== ids.length) return 'لا يتكرر الموظف في الحصص.';
  if (!sumOk.value) return 'مجموع الحصص يجب أن يكون 100%.';
  return '';
});

async function load() {
  if (!props.invoice?.id) return;
  loading.value = true;
  none.value = false;
  try {
    const { data } = await axios.get(`/api/invoices/${props.invoice.id}/details`, { headers: { Accept: 'application/json' } });
    profit.value = Number(data.profit_jod || 0);
    const pre = data.commission_prefill || { percent: null, shares: [] };
    percent.value = pre.percent ?? '';
    shares.value = (pre.shares || []).map((s) => ({ employee_id: Number(s.employee_id), share: Number(s.share) }));
    extraNames.value = Object.fromEntries((data.commission?.shares || []).map((s) => [s.employee_id, s.name]));
  } catch {
    profit.value = Number(props.invoice.profit_jod || 0);
    percent.value = '';
    shares.value = [];
  } finally {
    loading.value = false;
  }
}

watch(() => props.open, (v) => { if (v) load(); }, { immediate: true });

function submit() {
  if (problem.value) return;
  emit('approve', none.value ? null : {
    percent: Number(percent.value),
    shares: shares.value.map((r) => ({ employee_id: Number(r.employee_id), share: Number(r.share) })),
  });
}
</script>
