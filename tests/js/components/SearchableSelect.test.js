import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { nextTick } from 'vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';

// النافذة على <dialog> الأصلي في الطبقة العليا وما خارجها inert: قائمة نُقلت إلى body تظهر خلفها ولا تُنقر
const options = [{ value: 1, label: 'saramoqbel' }, { value: 2, label: 'Dana Alawamleh' }];
const wrappers = [];
function mountIn(host) {
    const w = mount(SearchableSelect, { props: { modelValue: '', options }, attachTo: host });
    wrappers.push(w);
    return w;
}
const list = () => [...document.querySelectorAll('li')].find(li => li.textContent.includes('Dana'))?.closest('div[style]');

afterEach(() => {
    while (wrappers.length) wrappers.pop().unmount();
    document.body.innerHTML = '';
});

describe('SearchableSelect', () => {
    it('opens its list inside the dialog it sits in, so the list is above the modal and clickable', async () => {
        const dialog = document.createElement('dialog');
        dialog.setAttribute('open', '');
        const host = document.createElement('div');
        dialog.appendChild(host);
        document.body.appendChild(dialog);
        const w = mountIn(host);

        await w.find('button').trigger('click');
        await nextTick();

        expect(list()).toBeTruthy();
        expect(dialog.contains(list())).toBe(true);
    });

    it('still opens its list on body outside any dialog, and selecting emits the value', async () => {
        const host = document.createElement('div');
        document.body.appendChild(host);
        const w = mountIn(host);

        await w.find('button').trigger('click');
        await nextTick();
        expect(list().parentElement).toBe(document.body);

        [...document.querySelectorAll('li')].find(li => li.textContent.includes('Dana')).dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        [...document.querySelectorAll('li')].find(li => li.textContent.includes('Dana'))?.click();
        await nextTick();
        expect(w.emitted('update:modelValue')?.[0]).toEqual([2]);
    });
});
