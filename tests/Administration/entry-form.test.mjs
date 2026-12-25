// What the forms for opening hours and for holidays share (src/mixin/entry-form.js): loading the
// entry of the address, and saving without losing, doubling or hiding anything.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { goTo, loaded, moduleUrl, mount, refusal, settled, user, wait } from './administration.mjs';

await import(new URL('page/shopbite-business_hour-detail/index.js', moduleUrl('shopbite-business_hour')));
await import(new URL('page/shopbite-holiday-detail/index.js', moduleUrl('shopbite-holiday')));

const channels = [{ id: 'main', name: 'Main' }, { id: 'other', name: 'Other' }];

const hours = { dayOfWeek: 5, openingTime: '17:00', closingTime: '22:00' };
const days = { start: '2026-12-24T12:00:00.000+00:00', end: '2026-12-26T12:00:00.000+00:00' };

const forms = [{
    module: 'shopbite-business_hour',
    list: 'shopbite.business_hour.list',
    stored: [{ id: 'a', salesChannelId: 'main', ...hours }, { id: 'b', salesChannelId: 'other', ...hours }],
    change: (vm) => { vm.businessHour.closingTime = '23:00'; },
    isChanged: (row) => row.closingTime === '23:00',
    fillNew: (vm) => { Object.assign(vm.businessHour, { openingTime: '10:00', closingTime: '12:00' }); },
    newEntries: 14, // seven days, two sales channels
    notSaved: { 'de-DE': 'Öffnungszeit nicht gespeichert', 'en-GB': 'Business hour not saved' },
    notFound: { 'de-DE': 'Diese Öffnungszeit gibt es nicht mehr.', 'en-GB': 'This business hour no longer exists.' },
}, {
    module: 'shopbite-holiday',
    list: 'shopbite.holiday.list',
    stored: [{ id: 'a', salesChannelId: 'main', ...days }, { id: 'b', salesChannelId: 'other', ...days }],
    change: (vm) => { vm.holiday.end = '2026-12-27T00:00:00.000Z'; },
    isChanged: (row) => row.end.startsWith('2026-12-27'),
    fillNew: (vm) => { Object.assign(vm.holiday, { start: '2027-01-01T00:00:00.000Z', end: '2027-01-02T00:00:00.000Z' }); },
    newEntries: 2, // two sales channels
    notSaved: { 'de-DE': 'Feiertag nicht gespeichert', 'en-GB': 'Holiday not saved' },
    notFound: { 'de-DE': 'Diesen Feiertag gibt es nicht mehr.', 'en-GB': 'This holiday no longer exists.' },
}];

const failures = {
    'a lost connection': () => new Error('Network Error'),
    'a 502 with a page': () => Object.assign(new Error('Request failed with status code 502'), { response: { status: 502, data: '<h1>Bad Gateway</h1>' } }),
    'a 500 without errors': () => Object.assign(new Error('Request failed with status code 500'), { response: { status: 500, data: {} } }),
    'a 403 with errors': () => refusal(403, 'FRAMEWORK__MISSING_PRIVILEGE_ERROR'),
};

for (const { module, list, stored, change, isChanged, fillNew, newEntries, notSaved, notFound } of forms) {
    const open = (options) => mount(module, 'detail', { channels, stored, ...options });
    const changed = (vm) => [...vm.server.rows.values()].filter(isChanged).map(({ id }) => id);

    async function save(vm) {
        vm.onSave();
        await settled();
    }

    for (const [name, failure] of Object.entries(failures)) {
        test(`${module}: ${name} is reported, and the form stays open for another try`, async () => {
            for (const id of ['a', undefined]) {
                user.locale = 'de-DE';
                const vm = await open({ id });
                vm.server.answer = failure;

                (id ? change : fillNew)(vm);
                await save(vm);

                assert.deepEqual(vm.errors, [`${notSaved['de-DE']}: ${failure().message}`]);
                assert.deepEqual([vm.saved, vm.visited, vm.isLoading, vm.processSuccess], [[], [], false, false]);

                vm.server.answer = () => undefined;
                await save(vm);
                assert.equal(vm.saved.length, id ? 1 : newEntries);
                assert.deepEqual(vm.visited, [list]);
            }
        });
    }

    test(`${module}: when one of several new entries fails, none is stored, and the next try stores each once`, async () => {
        const vm = await open({ stored: [] });
        vm.server.answer = (row, request) => (row.salesChannelId === 'other' && request <= newEntries ? refusal(500, '0') : undefined);

        fillNew(vm);
        await save(vm);
        assert.equal(vm.errors.length, 1);
        assert.equal(vm.server.rows.size, 0);

        vm.server.answer = () => undefined;
        await save(vm);
        assert.equal(vm.server.rows.size, newEntries);
    });

    test(`${module}: when only the answer was lost, the next try stores no second set`, async () => {
        const vm = await open({ stored: [] });
        vm.server.loseAnswer = true;

        fillNew(vm);
        await save(vm);
        assert.equal(vm.errors.length, 1);

        vm.server.loseAnswer = false;
        await save(vm);
        assert.equal(vm.server.rows.size, newEntries);
        assert.deepEqual(vm.visited, [list]);
    });

    test(`${module}: without a sales channel nothing is saved, and the form stays`, async () => {
        const vm = await open({});

        fillNew(vm);
        vm.salesChannels = [];
        await save(vm);

        assert.deepEqual([vm.saved, vm.visited, vm.isLoading], [[], [], false]);
    });

    test(`${module}: a slow save leaves the entry opened meanwhile alone`, async () => {
        const vm = await open({ id: 'a', delays: { b: 60 } });
        vm.server.saveDelay = 40;

        change(vm);
        vm.onSave();
        goTo(vm, 'b');
        await wait(50);
        assert.deepEqual(changed(vm), ['a']);
        assert.equal(vm.isLoading, true, 'the second entry is still loading');

        await wait(30);
        assert.deepEqual([vm.isLoading, vm.processSuccess, vm.visited], [false, false, []]);
    });

    test(`${module}: a slow save leaves the user on the page opened meanwhile`, async () => {
        const vm = await open({ id: 'a' });
        vm.server.saveDelay = 20;

        change(vm);
        vm.onSave();
        vm.leave();
        await wait(40);

        assert.deepEqual(changed(vm), ['a']);
        assert.deepEqual(vm.visited, []);
    });

    test(`${module}: a slow save leaves the same entry alone when it was opened again`, async () => {
        const vm = await open({ id: 'a' });
        vm.server.saveDelay = 60;

        change(vm);
        vm.onSave();
        goTo(vm, 'b');
        await loaded();
        goTo(vm, 'a');
        await wait(80);

        assert.deepEqual([vm.isLoading, vm.visited], [false, []]);
    });

    test(`${module}: a slow save that fails is reported on the entry opened meanwhile`, async () => {
        const vm = await open({ id: 'a' });
        vm.server.saveDelay = 20;
        vm.server.answer = failures['a lost connection'];

        change(vm);
        vm.onSave();
        goTo(vm, 'b');
        await wait(40);

        assert.equal(vm.errors.length, 1);
        assert.deepEqual([vm.isLoading, vm.visited], [false, []]);
    });

    test(`${module}: Save waits for the sales channels`, async () => {
        const vm = await open({ delays: { channels: 60 } });

        // Shopware disables the button while it is loading
        assert.match(vm.template, /<sw-button-process[^>]*\s:isLoading="isLoading"/);
        assert.equal(vm.isLoading, true);

        await wait(60);
        assert.equal(vm.isLoading, false);
        fillNew(vm);
        await save(vm);
        assert.equal(vm.saved.length, newEntries);
    });

    for (const locale of ['de-DE', 'en-GB']) {
        test(`${module}: the address of an entry that no longer exists leads to the list with a message: ${locale}`, async () => {
            user.locale = locale;
            const vm = await open({ id: 'gone' });

            assert.deepEqual(vm.errors, [`Fehler: ${notFound[locale]}`]);
            assert.deepEqual(vm.visited, [list]);
        });
    }
}
