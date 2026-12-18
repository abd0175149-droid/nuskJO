import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('axios', () => ({ default: { get: vi.fn() } }));

import axios from 'axios';
import ApproveCommissionDialog from '@/Components/Invoices/ApproveCommissionDialog.vue';

// نافذة اعتماد الفاتورة بالعمولة: نسبة من صافي الربح تُقسم حصصاً مجموعها 100%، أو «بلا عمولة»
const invoice = { id: 9, invoice_number: 'INV-0009', profit_jod: 200 };
const employees = [{ id: 1, name: 'سارة' }, { id: 2, name: 'أسيل' }, { id: 3, name: 'دانة' }];
const mounted = [];

async function make(details) {
    axios.get.mockResolvedValue({ data: details });
    const w = mount(ApproveCommissionDialog, { props: { open: true, invoice, employees }, attachTo: document.body });
    mounted.push(w);
    await flushPromises();
    return w;
}
const shareInputs = (w) => w.findAll('input[aria-label="الحصة %"]');
const approveButton = (w) => w.find('[data-test="approve-confirm"]');

beforeEach(() => axios.get.mockReset());
afterEach(() => {
    while (mounted.length) mounted.pop().unmount();
    document.body.innerHTML = '';
});

describe('ApproveCommissionDialog', () => {
    it('prefills the seller rate and shows the commission on net profit', async () => {
        const w = await make({ profit_jod: '200.000', commission_prefill: { percent: 10, shares: [{ employee_id: 1, share: 100 }] } });

        expect(axios.get).toHaveBeenCalledWith('/api/invoices/9/details', expect.anything());
        expect(w.find('[data-test="commission-percent"]').element.value).toBe('10');
        expect(w.text()).toContain('20.000 JOD');
        expect(approveButton(w).attributes('disabled')).toBeUndefined();

        await approveButton(w).trigger('click');
        expect(w.emitted('approve')[0][0]).toEqual({ percent: 10, shares: [{ employee_id: 1, share: 100 }] });
    });

    it('adding an employee splits the shares equally and keeps the total', async () => {
        const w = await make({ profit_jod: '200.000', commission_prefill: { percent: 10, shares: [{ employee_id: 1, share: 100 }] } });

        await w.find('button.text-gold-700').trigger('click');
        await w.find('button.text-gold-700').trigger('click');

        // ثلاثة: 33.34 للأول و33.33 للبقية، فالمجموع 100 تماماً
        expect(shareInputs(w).map((i) => Number(i.element.value))).toEqual([33.34, 33.33, 33.33]);
        expect(w.text()).toContain('100.00%');
        // لم يُختر موظف للسطرين الجديدين: لا اعتماد
        expect(approveButton(w).attributes('disabled')).toBeDefined();
        expect(w.find('[role="alert"]').text()).toBe('اختر الموظف في كل سطر.');
    });

    it('refuses shares that do not total 100', async () => {
        const w = await make({ profit_jod: '200.000', commission_prefill: { percent: 10, shares: [{ employee_id: 1, share: 60 }, { employee_id: 2, share: 30 }] } });

        expect(w.find('[role="alert"]').text()).toBe('مجموع الحصص يجب أن يكون 100%.');
        expect(approveButton(w).attributes('disabled')).toBeDefined();
    });

    it('asks for a rate when there is no default, and «بلا عمولة» approves with null', async () => {
        const w = await make({ profit_jod: '200.000', commission_prefill: { percent: null, shares: [{ employee_id: 2, share: 100 }] } });

        expect(w.find('[role="alert"]').text()).toContain('حدّد نسبة العمولة');
        await w.find('[data-test="no-commission"]').setValue(true);
        expect(w.find('[role="alert"]').exists()).toBe(false);

        await approveButton(w).trigger('click');
        expect(w.emitted('approve')[0][0]).toBeNull();
    });

    it('a loss invoice shows zero commission', async () => {
        const w = await make({ profit_jod: '-50.000', commission_prefill: { percent: 10, shares: [{ employee_id: 1, share: 100 }] } });

        expect(w.text()).toContain('الفاتورة بلا ربح، فعمولتها صفر.');
        expect(w.text()).toContain('0.000 JOD');
    });

    it('keeps an existing share of an employee who is no longer active, labelled as such', async () => {
        const w = await make({
            profit_jod: '100.000',
            commission_prefill: { percent: 10, shares: [{ employee_id: 77, share: 100 }] },
            commission: { percent: 10, total: 10, shares: [{ employee_id: 77, name: 'غادر', share: 100, amount: 10 }] },
        });

        expect(w.text()).toContain('غادر (غير نشط)');
        await approveButton(w).trigger('click');
        expect(w.emitted('approve')[0][0]).toEqual({ percent: 10, shares: [{ employee_id: 77, share: 100 }] });
    });
});
