// Holidays are whole days: the days picked in the form are the days the order check closes
// (OrderingWindow: dates of start and end in the sales channel's time zone, both included).
//
// `pick()` stands in for Shopware's datepicker: it reads and writes instants, in the zone of its
// `timeZone` prop or else of the user's profile (UTC unless the user changed it), and a `date`
// picker keeps some time of day.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { goTo, loaded, moduleUrl, mount as mountPage, refusal, settled, user, wait } from './administration.mjs';

const MODULE = moduleUrl('shopbite-holiday');
await import(new URL('page/shopbite-holiday-detail/index.js', MODULE));
await import(new URL('page/shopbite-holiday-list/index.js', MODULE));

const mount = (page, options) => mountPage('shopbite-holiday', page, options);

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

/** The datepicker of a field as the template declares it. */
function picker(vm, field) {
    const tag = vm.template.match(/<sw-datepicker[^>]*>/g).find((candidate) => candidate.includes(`"holiday.${field}"`));
    const attribute = (name) => tag.match(new RegExp(`\\s${name}="([^"]*)"`))?.[1];
    return { type: attribute('dateType'), timeZone: attribute('timeZone') ?? user.timeZone };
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
        user.timeZone = profile;
        const vm = await mount('detail', { channels: [channel(shop)] });

        pick(vm, 'start', '2026-12-24', '00:00');
        pick(vm, 'end', '2026-12-26', '23:59');
        vm.onSave();
        await settled();

        assert.equal(vm.saved.length, 1);
        assert.deepEqual(closedDays(vm.saved[0], shop ?? 'Europe/Berlin'), ['2026-12-24', '2026-12-26']);
    });
}

test('one form closes sales channels in different time zones on the same days', async () => {
    user.timeZone = 'UTC';
    const zones = ['Europe/Berlin', 'Pacific/Auckland', 'America/New_York'];
    const vm = await mount('detail', { channels: zones.map((zone) => channel(zone, zone)) });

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

    for (user.timeZone of ['UTC', 'Europe/Berlin', 'America/Los_Angeles']) {
        const form = await mount('detail', { channels: [salesChannel], stored, id: 'old' });
        assert.deepEqual([shownInForm(form, 'start'), shownInForm(form, 'end')], ['2026-12-24', '2026-12-27']);

        const list = await mount('list', {});
        user.locale = 'de-DE';
        assert.equal(list.formatDate(stored.end, salesChannel), '27.12.2026');
        user.locale = 'en-GB';
        assert.equal(list.formatDate(stored.end, salesChannel), '27/12/2026');
    }
});

test('the form asks for days, not for times', async () => {
    const vm = await mount('detail', { channels: [] });

    assert.deepEqual([picker(vm, 'start').type, picker(vm, 'end').type], ['date', 'date']);
});

for (const [locale, error] of [
    ['de-DE', 'Feiertag nicht gespeichert: Der letzte Schließtag liegt vor dem ersten.'],
    ['en-GB', 'Holiday not saved: The last closed day is before the first one.'],
]) {
    test(`a holiday that ends before it starts is not saved: ${locale}`, async () => {
        user.timeZone = 'UTC';
        user.locale = locale;
        const vm = await mount('detail', { channels: [channel(null)] });

        pick(vm, 'start', '2026-12-26', '00:00');
        pick(vm, 'end', '2026-12-24', '23:59');
        vm.onSave();
        await settled();

        assert.deepEqual(vm.saved, []);
        assert.deepEqual(vm.errors, [error]);
        assert.equal(vm.isLoading, false);
    });
}

test('a holiday the server refuses because it ends before it starts says so in the form', async () => {
    user.locale = 'de-DE';
    const stored = { id: 'old', start: '2026-12-24T12:00:00.000+00:00', end: '2026-12-26T12:00:00.000+00:00', salesChannelId: 'channel' };
    const vm = await mount('detail', { channels: [channel(null)], stored, id: 'old' });
    vm.server.answer = () => refusal(400, 'SHOPBITE__HOLIDAY_ENDS_BEFORE_START');

    pick(vm, 'end', '2026-12-25', '00:00');
    vm.onSave();
    await settled();

    assert.deepEqual(vm.errors, ['Feiertag nicht gespeichert: Der letzte Schließtag liegt vor dem ersten.']);
    assert.deepEqual([vm.saved, vm.visited, vm.isLoading], [[], [], false]);
});

test('a holiday of one day is saved, whatever the time of day in the datepickers', async () => {
    const vm = await mount('detail', { channels: [channel(null)] });

    pick(vm, 'start', '2026-12-24', '23:59');
    pick(vm, 'end', '2026-12-24', '00:00');
    vm.onSave();
    await settled();

    assert.deepEqual(vm.errors, []);
    assert.deepEqual(vm.saved.map((holiday) => closedDays(holiday, 'Europe/Berlin')), [['2026-12-24', '2026-12-24']]);
});

test('an existing holiday is changed, not entered a second time', async () => {
    const stored = { id: 'old', start: '2026-12-24T12:00:00.000+00:00', end: '2026-12-26T12:00:00.000+00:00', salesChannelId: 'channel' };
    const vm = await mount('detail', { channels: [channel(null)], stored, id: 'old' });

    pick(vm, 'end', '2026-12-27', '00:00');
    vm.onSave();
    await settled();

    assert.deepEqual(vm.errors, []);
    assert.deepEqual(vm.saved, [{ ...stored, end: '2026-12-27T12:00:00.000+00:00' }]);
});

test('an existing holiday that ends before it starts can be opened and corrected', async () => {
    const stored = { id: 'old', start: '2026-12-26T12:00:00.000+00:00', end: '2026-12-24T12:00:00.000+00:00', salesChannelId: 'channel' };
    const vm = await mount('detail', { channels: [channel(null)], stored, id: 'old' });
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
    const vm = await mount('detail', { channels: [channel(null), auckland], stored, id: 'old' });

    vm.onSalesChannelChange('auckland', auckland);
    vm.onSave();
    await settled();

    assert.deepEqual(vm.saved.map(({ id, salesChannelId }) => [id, salesChannelId]), [['old', 'auckland']]);
    assert.deepEqual(closedDays(vm.saved[0], 'Pacific/Auckland'), ['2026-12-24', '2026-12-26']);
});

const christmas = { id: 'a', start: '2026-12-24T12:00:00.000+00:00', end: '2026-12-26T12:00:00.000+00:00', salesChannelId: 'channel' };
const newYear = { id: 'b', start: '2027-01-01T12:00:00.000+00:00', end: '2027-01-02T12:00:00.000+00:00', salesChannelId: 'other' };

test('the address of another holiday loads that holiday, and saving changes that one', async () => {
    const vm = await mount('detail', {
        channels: [channel(null), channel(null, 'other')], stored: [christmas, newYear], id: 'a',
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
    const vm = await mount('detail', {
        channels: [channel(null), channel(null, 'other')], stored: [christmas, newYear], id: 'a', delays: { a: 60 },
    });

    goTo(vm, 'b');
    await wait(100);

    assert.equal(vm.holiday.id, 'b');
    assert.equal(vm.salesChannel.id, 'other');
});

test('the create address after an existing holiday shows an empty form for new holidays', async () => {
    const vm = await mount('detail', { channels: [channel(null), channel(null, 'other')], stored: christmas, id: 'a' });

    goTo(vm, undefined);
    await loaded();
    assert.deepEqual([vm.holidayId, vm.holiday.start, vm.holiday.end], [null, undefined, undefined]);

    pick(vm, 'start', '2027-01-01', '00:00');
    pick(vm, 'end', '2027-01-01', '00:00');
    vm.onSave();
    await settled();
    assert.deepEqual(vm.errors, []);
    assert.deepEqual(vm.saved.map(({ salesChannelId }) => salesChannelId), ['channel', 'other']);
    assert.deepEqual(vm.server.rows.get('a'), christmas);
});

test('the list leads to the edit page of a holiday: menu entry and linked first day', async () => {
    const { template } = await mount('list', {});

    assert.match(template, /<sw-entity-listing[^>]*\sdetailRoute="shopbite\.holiday\.detail"/);
    assert.match(template, /#column-start="\{ item \}">\s*<router-link [^>]*:to="\{ name: 'shopbite\.holiday\.detail', params: \{ id: item\.id \} \}"/);
});
