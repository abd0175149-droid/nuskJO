import { describe, it, expect, vi, beforeEach } from 'vitest';
import { reactive, ref, computed } from 'vue';
import { useClientPhoneLookup } from '@/composables/useClientPhoneLookup';

// الرقم الكامل يجد عميل الزميل، لكنه لا يبدّل عميلاً مختاراً ولا يعمل أثناء تعديل فاتورة قائمة
const colleague = { id: 9, name: 'زبون الزميل', code: 'CLT-009', phone: '0792222222' };

function setup({ clientId = '', editing = null } = {}) {
    const pos = reactive({ client_id: clientId, client_phone: '' });
    const own = [{ id: 1, name: 'عميلي', code: 'CLT-001', phone: '0791111111' }];
    const extra = ref([]);
    const all = computed(() => [...own, ...extra.value]);
    const lookup = useClientPhoneLookup(pos, all, extra, ref(editing));
    return { pos, extra, ...lookup };
}

beforeEach(() => {
    globalThis.fetch = vi.fn(async () => ({ ok: true, status: 200, json: async () => colleague }));
});

describe('useClientPhoneLookup', () => {
    it('selects a colleague client by full phone when no client is chosen', async () => {
        const { pos, extra, lookupClientByPhone, phoneLookup } = setup();
        pos.client_phone = '0792222222';
        await lookupClientByPhone();
        expect(pos.client_id).toBe(9);
        expect(extra.value.map((c) => c.id)).toEqual([9]);
        expect(phoneLookup.found).toBe(true);
    });

    it('never replaces an already selected client', async () => {
        const { pos, lookupClientByPhone } = setup({ clientId: 1 });
        pos.client_phone = '0792222222';
        await lookupClientByPhone();
        expect(pos.client_id).toBe(1);
        expect(globalThis.fetch).not.toHaveBeenCalled();
    });

    it('does nothing while editing an existing invoice', async () => {
        const { pos, lookupClientByPhone } = setup({ editing: 55 });
        pos.client_phone = '0792222222';
        await lookupClientByPhone();
        expect(pos.client_id).toBe('');
        expect(globalThis.fetch).not.toHaveBeenCalled();
    });

    it('ignores partial numbers', async () => {
        const { pos, lookupClientByPhone } = setup();
        pos.client_phone = '0792';
        await lookupClientByPhone();
        expect(globalThis.fetch).not.toHaveBeenCalled();
    });
});
