// Holidays are whole days: the days picked in the form are the days the order check closes
// (OrderingWindow: dates of start and end in the sales channel's time zone, both included).
//
// Drives the two holiday components without a browser. `pick()` stands in for Shopware's
// datepicker: it reads and writes instants, in the zone of its `timeZone` prop or else of the
// user's profile (UTC unless the user changed it), and a `date` picker keeps some time of day.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { registerHooks } from 'node:module';
import { test } from 'node:test';

const MODULE = new URL('../../src/Resources/app/administration/src/module/shopbite-holiday/', import.meta.url);

registerHooks({
    load: (url, context, nextLoad) => url.endsWith('.html.twig')
        ? { format: 'module', shortCircuit: true, source: `export default ${JSON.stringify(readFileSync(new URL(url), 'utf8'))}` }
        : nextLoad(url, context),
});

let userLocale = 'de-DE';
let userTimeZone = 'UTC';
const components = {};
globalThis.Shopware = {
    Component: { register: (name, config) => { components[name] = config; } },
    Mixin: { getByName: () => ({}) },
    Data: { Criteria: class {}, EntityCollection: class extends Array { add(entity) { this.push(entity); } } },
    Context: { api: {} },
    // the lines of Shopware's format.date that matter here
    Utils: {
        format: {
            date: (value, options) => new Intl.DateTimeFormat(userLocale, {
                timeZone: userTimeZone, year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: 'numeric', ...options,
            }).format(new Date(value)),
        },
    },
};
await import(new URL('page/shopbite-holiday-detail/index.js', MODULE));
await import(new URL('page/shopbite-holiday-list/index.js', MODULE));

const channel = (businessTimeZone, id = 'channel') => ({ id, name: id, businessTimeZone });

function dayIn(instant, timeZone) {
    return new Intl.DateTimeFormat('sv-SE', { timeZone }).format(new Date(instant));
}

/** The instant at which clocks in `timeZone` show `day` and `time`. */
function instantAt(day, time, timeZone) {
    const wanted = Date.parse(`${day}T${time}:00Z`);
    const shown = (ms) => Date.parse(`${new Date(ms).toLocaleString('sv-SE', { timeZone }).replace(' ', 'T')}Z`);
    return new Date(wanted - (shown(wanted) - wanted)).toISOString();
}

/** The text of a snippet in the user's language; like Shopware's, the key itself when it is missing. */
function snippet(key) {
    const snippets = JSON.parse(readFileSync(new URL(`snippet/${userLocale}.json`, MODULE), 'utf8'));
    return key.split('.').reduce((node, part) => node?.[part], snippets) ?? key;
}

/** What the repository knows about an entity besides its fields; not enumerable, as Shopware's entities. */
const entity = (fields, isNew) => Object.defineProperty({ ...fields }, 'isNew', { value: () => isNew });

const settled = () => new Promise((resolve) => { setTimeout(resolve); });
const loaded = () => new Promise((resolve) => { setTimeout(resolve, 20); });

const routeTo = (id) => ({ name: `shopbite.holiday.${id ? 'detail' : 'create'}`, path: id ?? 'create', params: id ? { id } : {} });

/** `delays`: milliseconds the holiday with this id takes to load. */
async function mount(name, { channels = [], stored = [], route = {}, delays = {} }) {
    const holidays = [stored].flat();
    const config = components[name];
    const saved = [];
    const errors = [];
    const repositories = {
        shopbite_holiday: {
            create: () => entity({ id: 'new' }, true),
            get: async (id) => {
                await new Promise((resolve) => { setTimeout(resolve, delays[id] ?? 0); });
                return entity(holidays.find((candidate) => candidate.id === id), false);
            },
            // A new entity is inserted (POST), which the Admin API refuses for an id it has already.
            save: async (holiday) => {
                if (holiday.isNew() && holidays.some(({ id }) => id === holiday.id)) {
                    throw new Error('Request failed with status code 400');
                }
                saved.push({ ...holiday });
            },
        },
        sales_channel: {
            search: async () => channels,
            get: async (id) => channels.find((candidate) => candidate.id === id),
        },
    };
    const vm = {
        ...config.data(),
        ...config.methods,
        saved,
        errors,
        template: config.template,
        $route: routeTo(route.id),
        $router: { push() {} },
        $tc: snippet,
        createNotificationError: ({ title, message }) => { errors.push(`${title}: ${message}`); },
        repositoryFactory: { create: (name) => repositories[name] },
    };
    for (const [key, getter] of Object.entries(config.computed)) {
        Object.defineProperty(vm, key, { get: getter });
    }
    config.created?.call(vm);
    await loaded();
    return vm;
}

/** Another address of the same component: Vue Router keeps the instance and only changes $route. */
function goTo(vm, id) {
    const watchers = Object.entries(components['shopbite-holiday-detail'].watch ?? {});
    const read = () => watchers.map(([path]) => path.split('.').reduce((node, part) => node?.[part], vm));
    const before = read();
    vm.$route = routeTo(id);
    read().forEach((value, index) => {
        if (value !== before[index]) watchers[index][1].call(vm, value, before[index]);
    });
}

/** The datepicker of a field as the template declares it. */
function picker(vm, field) {
    const tag = vm.template.match(/<sw-datepicker[^>]*>/g).find((candidate) => candidate.includes(`"holiday.${field}"`));
    const attribute = (name) => tag.match(new RegExp(`\\s${name}="([^"]*)"`))?.[1];
    return { type: attribute('dateType'), timeZone: attribute('timeZone') ?? userTimeZone };
}

function pick(vm, field, day, time) {
    vm.holiday[field] = instantAt(day, time, picker(vm, field).timeZone);
}

function shownInForm(vm, field) {
    return dayIn(vm.holiday[field], picker(vm, field).timeZone);
}

const closedDays = ({ start, end }, timeZone) => [dayIn(start, timeZone), dayIn(end, timeZone)];

for (const [profile, shop] of [
    ['UTC', undefined],
    ['Europe/Berlin', 'Europe/Berlin'],
    ['Asia/Tokyo', 'Europe/Berlin'],
    ['America/Los_Angeles', null],
    ['Europe/Berlin', 'Pacific/Auckland'],
    ['UTC', 'Pacific/Kiritimati'],
    ['UTC', 'Pacific/Pago_Pago'],
]) {
    test(`the shop closes on the picked days: profile ${profile}, shop ${shop ?? 'without a time zone'}`, async () => {
        userTimeZone = profile;
        const vm = await mount('shopbite-holiday-detail', { channels: [channel(shop)] });

        pick(vm, 'start', '2026-12-24', '00:00');
        pick(vm, 'end', '2026-12-26', '23:59');
        vm.onSave();
        await settled();

        assert.equal(vm.saved.length, 1);
        assert.deepEqual(closedDays(vm.saved[0], shop ?? 'Europe/Berlin'), ['2026-12-24', '2026-12-26']);
    });
}

test('one form closes sales channels in different time zones on the same days', async () => {
    userTimeZone = 'UTC';
    const zones = ['Europe/Berlin', 'Pacific/Auckland', 'America/New_York'];
    const vm = await mount('shopbite-holiday-detail', { channels: zones.map((zone) => channel(zone, zone)) });

    pick(vm, 'start', '2026-07-01', '00:00');
    pick(vm, 'end', '2026-07-01', '23:59');
    vm.onSave();
    await settled();

    assert.deepEqual(
        vm.saved.map((holiday) => closedDays(holiday, holiday.salesChannelId)),
        zones.map(() => ['2026-07-01', '2026-07-01']),
    );
});

test('an existing holiday shows the days it closes, in the form and in the list', async () => {
    // Entered as 24 to 26 December 23:59 in UTC: closed on 27 December too, in Berlin.
    const stored = { id: 'old', start: '2026-12-24T00:00:00.000+00:00', end: '2026-12-26T23:59:00.000+00:00', salesChannelId: 'channel' };
    const salesChannel = channel(null);

    for (userTimeZone of ['UTC', 'Europe/Berlin', 'America/Los_Angeles']) {
        const form = await mount('shopbite-holiday-detail', { channels: [salesChannel], stored, route: { id: 'old' } });
        assert.deepEqual([shownInForm(form, 'start'), shownInForm(form, 'end')], ['2026-12-24', '2026-12-27']);

        const list = await mount('shopbite-holiday-list', {});
        userLocale = 'de-DE';
        assert.equal(list.formatDate(stored.end, salesChannel), '27.12.2026');
        userLocale = 'en-GB';
        assert.equal(list.formatDate(stored.end, salesChannel), '27/12/2026');
    }
});

test('the form asks for days, not for times', async () => {
    const vm = await mount('shopbite-holiday-detail', { channels: [] });

    assert.deepEqual([picker(vm, 'start').type, picker(vm, 'end').type], ['date', 'date']);
});

for (const [locale, error] of [
    ['de-DE', 'Feiertag nicht gespeichert: Der letzte Schließtag liegt vor dem ersten.'],
    ['en-GB', 'Holiday not saved: The last closed day is before the first one.'],
]) {
    test(`a holiday that ends before it starts is not saved: ${locale}`, async () => {
        userTimeZone = 'UTC';
        userLocale = locale;
        const vm = await mount('shopbite-holiday-detail', { channels: [channel(null)] });

        pick(vm, 'start', '2026-12-26', '00:00');
        pick(vm, 'end', '2026-12-24', '23:59');
        vm.onSave();
        await settled();

        assert.deepEqual(vm.saved, []);
        assert.deepEqual(vm.errors, [error]);
        assert.equal(vm.isLoading, false);
    });
}

test('a holiday of one day is saved, whatever the time of day in the datepickers', async () => {
    const vm = await mount('shopbite-holiday-detail', { channels: [channel(null)] });

    pick(vm, 'start', '2026-12-24', '23:59');
    pick(vm, 'end', '2026-12-24', '00:00');
    vm.onSave();
    await settled();

    assert.deepEqual(vm.errors, []);
    assert.deepEqual(vm.saved.map((holiday) => closedDays(holiday, 'Europe/Berlin')), [['2026-12-24', '2026-12-24']]);
});

test('an existing holiday is changed, not entered a second time', async () => {
    const stored = { id: 'old', start: '2026-12-24T12:00:00.000+00:00', end: '2026-12-26T12:00:00.000+00:00', salesChannelId: 'channel' };
    const vm = await mount('shopbite-holiday-detail', { channels: [channel(null)], stored, route: { id: 'old' } });

    pick(vm, 'end', '2026-12-27', '00:00');
    vm.onSave();
    await settled();

    assert.deepEqual(vm.errors, []);
    assert.deepEqual(vm.saved, [{ ...stored, end: '2026-12-27T12:00:00.000+00:00' }]);
});

test('an existing holiday that ends before it starts can be opened and corrected', async () => {
    const stored = { id: 'old', start: '2026-12-26T12:00:00.000+00:00', end: '2026-12-24T12:00:00.000+00:00', salesChannelId: 'channel' };
    const vm = await mount('shopbite-holiday-detail', { channels: [channel(null)], stored, route: { id: 'old' } });
    assert.deepEqual([shownInForm(vm, 'start'), shownInForm(vm, 'end')], ['2026-12-26', '2026-12-24']);

    pick(vm, 'start', '2026-12-23', '00:00');
    vm.onSave();
    await settled();

    assert.deepEqual(vm.errors, []);
    assert.deepEqual(vm.saved, [{ ...stored, start: '2026-12-23T12:00:00.000+00:00' }]);
});

test('an existing holiday moved to another sales channel closes it on the same days', async () => {
    const stored = { id: 'old', start: '2026-12-24T12:00:00.000+00:00', end: '2026-12-26T12:00:00.000+00:00', salesChannelId: 'channel' };
    const auckland = channel('Pacific/Auckland', 'auckland');
    const vm = await mount('shopbite-holiday-detail', { channels: [channel(null), auckland], stored, route: { id: 'old' } });

    vm.onSalesChannelChange('auckland', auckland);
    vm.onSave();
    await settled();

    assert.deepEqual(vm.saved.map(({ id, salesChannelId }) => [id, salesChannelId]), [['old', 'auckland']]);
    assert.deepEqual(closedDays(vm.saved[0], 'Pacific/Auckland'), ['2026-12-24', '2026-12-26']);
});

const christmas = { id: 'a', start: '2026-12-24T12:00:00.000+00:00', end: '2026-12-26T12:00:00.000+00:00', salesChannelId: 'channel' };
const newYear = { id: 'b', start: '2027-01-01T12:00:00.000+00:00', end: '2027-01-02T12:00:00.000+00:00', salesChannelId: 'other' };

test('the address of another holiday loads that holiday, and saving changes that one', async () => {
    const vm = await mount('shopbite-holiday-detail', {
        channels: [channel(null), channel(null, 'other')], stored: [christmas, newYear], route: { id: 'a' },
    });

    goTo(vm, 'b');
    assert.equal(vm.holiday, null, 'the first holiday is gone while the second one loads');
    await loaded();
    assert.deepEqual([shownInForm(vm, 'start'), shownInForm(vm, 'end')], ['2027-01-01', '2027-01-02']);

    pick(vm, 'end', '2027-01-03', '00:00');
    vm.onSave();
    await settled();
    assert.deepEqual(vm.saved, [{ ...newYear, end: '2027-01-03T12:00:00.000+00:00' }]);
});

test('a holiday that loads slowly does not replace the one opened after it', async () => {
    const vm = await mount('shopbite-holiday-detail', {
        channels: [channel(null), channel(null, 'other')], stored: [christmas, newYear], route: { id: 'a' }, delays: { a: 60 },
    });

    goTo(vm, 'b');
    await new Promise((resolve) => { setTimeout(resolve, 100); });

    assert.equal(vm.holiday.id, 'b');
    assert.equal(vm.salesChannel.id, 'other');
});

test('the create address after an existing holiday shows an empty form for new holidays', async () => {
    const vm = await mount('shopbite-holiday-detail', { channels: [channel(null), channel(null, 'other')], stored: christmas, route: { id: 'a' } });

    goTo(vm, undefined);
    await loaded();
    assert.deepEqual([vm.holidayId, vm.holiday.start, vm.holiday.end], [null, undefined, undefined]);

    pick(vm, 'start', '2027-01-01', '00:00');
    pick(vm, 'end', '2027-01-01', '00:00');
    vm.onSave();
    await settled();
    assert.deepEqual(vm.errors, []);
    assert.deepEqual(vm.saved.map(({ id, salesChannelId }) => [id, salesChannelId]), [[undefined, 'channel'], [undefined, 'other']]);
});

test('the list leads to the edit page of a holiday: menu entry and linked first day', async () => {
    const { template } = await mount('shopbite-holiday-list', {});

    assert.match(template, /<sw-entity-listing[^>]*\sdetailRoute="shopbite\.holiday\.detail"/);
    assert.match(template, /#column-start="\{ item \}">\s*<router-link [^>]*:to="\{ name: 'shopbite\.holiday\.detail', params: \{ id: item\.id \} \}"/);
});
