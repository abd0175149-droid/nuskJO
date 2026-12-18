<template>
  <AppLayout>
    <template #header>{{ seesAll ? 'العمولات' : 'عمولاتي' }}</template>
    <div class="space-y-6">
      <div class="flex flex-wrap items-end gap-4">
        <div>
          <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">من تاريخ</label>
          <input v-model="from" type="date" dir="ltr" class="px-4 py-2.5 rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 text-sm dark:text-white"/>
        </div>
        <div>
          <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">إلى تاريخ</label>
          <input v-model="to" type="date" dir="ltr" class="px-4 py-2.5 rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 text-sm dark:text-white"/>
        </div>
        <div v-if="seesAll">
          <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-1">الموظف</label>
          <select v-model="employeeId" class="px-4 py-2.5 rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 text-sm dark:text-white">
            <option value="">👥 كل الموظفين</option>
            <option v-for="e in employees" :key="e.id" :value="e.id">{{ e.name }}</option>
          </select>
        </div>
        <button @click="load" class="px-5 py-2.5 rounded-xl font-bold text-sm text-black bg-gradient-to-r from-gold-500 to-gold-400 shadow-md">🔍 عرض</button>
        <div class="bg-green-50 dark:bg-green-900/20 border border-green-200 dark:border-green-800 rounded-xl px-5 py-3 ms-auto">
          <span class="text-xs text-gray-500">إجمالي العمولات:</span>
          <span class="font-bold font-mono text-green-700 dark:text-green-400 ms-2" dir="ltr">{{ fmt(total) }} JOD</span>
        </div>
      </div>

      <p class="text-xs text-gray-400">العمولة = نسبة من صافي ربح الفاتورة يحددها المدير عند الاعتماد، مقسومة حصصاً بين الموظفين. الفواتير المعتمدة بتاريخ الفاتورة. رقم للمتابعة لا قيد محاسبي.</p>

      <div v-if="seesAll && summary?.length" class="rounded-xl border overflow-hidden shadow-sm bg-white dark:bg-gray-900 border-gray-200 dark:border-gray-700">
        <div class="overflow-x-auto">
          <table class="w-full text-sm">
            <thead><tr class="bg-gray-50 dark:bg-gray-800/50 text-gray-600 dark:text-gray-400">
              <th class="px-4 py-3 text-start font-bold">الموظف</th>
              <th class="px-4 py-3 text-center font-bold">الفواتير</th>
              <th class="px-4 py-3 text-center font-bold hide-mobile">صافي الربح (د.أ)</th>
              <th class="px-4 py-3 text-center font-bold">العمولة (د.أ)</th>
            </tr></thead>
            <tbody>
              <tr v-for="s in summary" :key="s.employee_id" class="border-t border-gray-100 dark:border-gray-700/50">
                <td class="px-4 py-2.5 text-start font-medium text-gray-800 dark:text-gray-200">{{ s.employee }}</td>
                <td class="px-4 py-2.5 text-center font-mono" dir="ltr">{{ s.invoices }}</td>
                <td class="px-4 py-2.5 text-center font-mono text-xs hide-mobile" dir="ltr">{{ fmt(s.profit) }}</td>
                <td class="px-4 py-2.5 text-center font-mono font-bold text-green-700 dark:text-green-400" dir="ltr">{{ fmt(s.amount) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <div class="rounded-xl border overflow-hidden shadow-sm bg-white dark:bg-gray-900 border-gray-200 dark:border-gray-700">
        <div class="overflow-x-auto">
          <table class="w-full text-sm">
            <thead><tr class="bg-gray-50 dark:bg-gray-800/50 text-gray-600 dark:text-gray-400">
              <th class="px-4 py-3 text-start font-bold">الفاتورة</th>
              <th class="px-4 py-3 text-start font-bold hide-mobile">التاريخ</th>
              <th class="px-4 py-3 text-start font-bold hide-mobile">العميل</th>
              <th v-if="seesAll" class="px-4 py-3 text-start font-bold">الموظف</th>
              <th class="px-4 py-3 text-center font-bold hide-mobile">صافي الربح</th>
              <th class="px-4 py-3 text-center font-bold">النسبة</th>
              <th class="px-4 py-3 text-center font-bold">الحصة</th>
              <th class="px-4 py-3 text-center font-bold">العمولة (د.أ)</th>
            </tr></thead>
            <tbody>
              <tr v-for="(r, i) in rows" :key="i" class="border-t border-gray-100 dark:border-gray-700/50 hover:bg-gray-50 dark:hover:bg-gray-800/30">
                <td class="px-4 py-2.5 text-start font-mono text-xs text-gold-700" dir="ltr">{{ r.invoice_number }}</td>
                <td class="px-4 py-2.5 text-start font-mono text-xs hide-mobile" dir="ltr">{{ r.invoice_date }}</td>
                <td class="px-4 py-2.5 text-start hide-mobile">{{ r.client || '—' }}</td>
                <td v-if="seesAll" class="px-4 py-2.5 text-start">{{ r.employee }}</td>
                <td class="px-4 py-2.5 text-center font-mono text-xs hide-mobile" dir="ltr">{{ fmt(r.profit) }}</td>
                <td class="px-4 py-2.5 text-center font-mono" dir="ltr">{{ r.percent }}%</td>
                <td class="px-4 py-2.5 text-center font-mono" dir="ltr">{{ r.share }}%</td>
                <td class="px-4 py-2.5 text-center font-mono font-bold text-green-700 dark:text-green-400" dir="ltr">{{ fmt(r.amount) }}</td>
              </tr>
              <tr v-if="!rows.length"><td :colspan="seesAll ? 8 : 7" class="px-5 py-12 text-center text-gray-400">لا توجد عمولات في هذه الفترة</td></tr>
            </tbody>
            <tfoot v-if="rows.length" class="bg-gray-50 dark:bg-gray-800/50 font-bold">
              <tr class="border-t-2 border-gray-300 dark:border-gray-600">
                <td :colspan="seesAll ? 7 : 6" class="px-4 py-3 text-start">الإجمالي</td>
                <td class="px-4 py-3 text-center font-mono text-green-700" dir="ltr">{{ fmt(total) }}</td>
              </tr>
            </tfoot>
          </table>
        </div>
      </div>
    </div>
  </AppLayout>
</template>
<script setup>
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import AppLayout from '@/Components/Layout/SmartLayout.vue';
const props = defineProps({
  rows: { type: Array, default: () => [] },
  summary: { type: Array, default: null },
  employees: { type: Array, default: () => [] },
  filters: Object,
  seesAll: Boolean,
  total: Number,
});
const from = ref(props.filters?.from || '');
const to = ref(props.filters?.to || '');
const employeeId = ref(props.filters?.employee_id ?? '');
const fmt = (v) => Number(v || 0).toLocaleString('en', { minimumFractionDigits: 3, maximumFractionDigits: 3 });
const load = () => router.get('/reports/commissions', { from: from.value, to: to.value, employee_id: employeeId.value || undefined }, { preserveState: true, replace: true });
</script>
