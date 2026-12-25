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

const settled = () => new Promise((resolve) => { setTimeout(resolve); });

async function mount(name, { channels = [], stored = null, route = {} }) {
    const config = components[name];
    const saved = [];
    const repositories = {
        shopbite_holiday: {
            create: () => ({ id: 'new' }),
            get: async () => ({ ...stored }),
            save: async (entity) => { saved.push(entity); },
        },
        sales_channel: {
            search: async () => channels,
            get: async (id) => channels.find((entity) => entity.id === id),
        },
    };
    const vm = {
        ...config.data(),
        ...config.methods,
        saved,
        template: config.template,
        $route: { params: route },
        $router: { push() {} },
        $tc: (key) => key,
        createNotificationError: ({ message }) => assert.fail(message),
        repositoryFactory: { create: (entity) => repositories[entity] },
    };
    for (const [key, getter] of Object.entries(config.computed)) {
        Object.defineProperty(vm, key, { get: getter });
    }
    config.created?.call(vm);
    await settled();
    return vm;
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
