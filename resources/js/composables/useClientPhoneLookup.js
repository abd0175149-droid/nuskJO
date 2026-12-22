import { reactive } from 'vue';

/**
 * اختيار العميل برقمه الكامل في نموذج الفاتورة (2026-12-21): الخادم يطابق مطابقة تامة (api/clients/by-phone).
 * يختار العميل فقط حين لا عميل مختاراً ولا تعديل لفاتورة قائمة: «هاتف العميل» حقل للفاتورة قد يكون رقماً آخر
 * (قريب أو رقم ثانٍ)، فلا يجوز أن يبدّل الطرف المدين بصمت.
 *
 * @param pos      حالة النموذج (client_id, client_phone)
 * @param allClients computed: عملاء الموظف ومعهم ما وُجد بالرقم
 * @param extraClients ref: ما وُجد بالرقم ويُضاف إلى القائمة
 * @param editingId ref: رقم الفاتورة قيد التعديل، أو null
 */
export function useClientPhoneLookup(pos, allClients, extraClients, editingId) {
    const phoneLookup = reactive({ msg: '', found: false });

    const lookupClientByPhone = async () => {
        const digits = (pos.client_phone || '').replace(/\D/g, '');
        if (digits.length < 9 || pos.client_id || editingId.value) return;
        try {
            const res = await fetch('/api/clients/by-phone?phone=' + encodeURIComponent(pos.client_phone), { headers: { Accept: 'application/json' } });
            if (!res.ok) {
                phoneLookup.found = false;
                phoneLookup.msg = res.status === 404 ? 'لا عميل بهذا الرقم: اختر من القائمة أو أضفه من «العملاء»' : '';
                return;
            }
            const c = await res.json();
            if (!allClients.value.some((x) => x.id === c.id)) extraClients.value.push(c);
            pos.client_id = c.id;
            phoneLookup.found = true;
            phoneLookup.msg = `عميل موجود: ${c.name} (${c.code})`;
        } catch (e) {
            phoneLookup.msg = '';
        }
    };

    return { phoneLookup, lookupClientByPhone };
}
