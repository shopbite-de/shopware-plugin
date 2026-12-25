// Opening hours: a weekday and two times (HH:MM, as text) of one sales channel per entry.
//
// The tests read and fill the form through the values and update events its fields have in the template.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { goTo, loaded, moduleUrl, mount as mountPage, settled, wait } from './administration.mjs';

const MODULE = moduleUrl('shopbite-business_hour');
await import(new URL('page/shopbite-business_hour-detail/index.js', MODULE));
await import(new URL('page/shopbite-business_hour-list/index.js', MODULE));

const mount = (page, options) => mountPage('shopbite-business_hour', page, options);

const channels = [{ id: 'main', name: 'Main' }, { id: 'other', name: 'Other' }];
const friday = { id: 'a', dayOfWeek: 5, openingTime: '17:00', closingTime: '22:00', salesChannelId: 'main' };
const sunday = { id: 'b', dayOfWeek: 7, openingTime: '11:30', closingTime: '14:00', salesChannelId: 'other' };

/** An expression of the template, read from the component or, with a value, assigned to it. */
function evaluate(vm, expression, ...value) {
    return new Function('vm', 'value', `with (vm) { return ${expression}${value.length ? ' = value' : ''}; }`)(vm, value[0]);
}

/** The visible field with this label. */
function field(vm, label) {
    let previous = true;
    const visible = vm.template.match(/<sw-[^>]*\s(?:v-model)?:(?:value|entityCollection)=[^>]*>/g).filter((tag) => {
        const condition = tag.match(/\sv-if="([^"]*)"/)?.[1];
        const shown = /\sv-else\s/.test(tag) ? !previous : !condition || Boolean(evaluate(vm, condition));
        previous = shown;
        return shown;
    });
    const tag = visible.find((candidate) => candidate.includes(`detail.label${label}'`));
    return {
        multiple: tag.includes('-multi-select'),
        value: tag.match(/\s(?:v-model)?:(?:value|entityCollection)="([^"]*)"/)[1],
        onUpdate: tag.match(/\s@update:value="([^"]*)"/)?.[1],
    };
}

/** The values a field shows, of a sales channel its id. */
const shown = (vm, label) => [evaluate(vm, field(vm, label).value)].flat().map((value) => value?.id ?? value);

function fill(vm, label, input) {
    const { multiple, value, onUpdate } = field(vm, label);
    if (onUpdate) vm[onUpdate](input);
    else evaluate(vm, value, multiple ? [input].flat() : input);
}

const shownInForm = (vm) => ['DayOfWeek', 'OpeningTime', 'ClosingTime', 'SalesChannel'].flatMap((label) => shown(vm, label));

async function save(vm) {
    vm.onSave();
    await settled();
}

test('an existing entry shows its day, times and sales channel', async () => {
    const vm = await mount('detail', { channels, stored: [friday, sunday], id: 'b' });

    assert.deepEqual(shownInForm(vm), [7, '11:30', '14:00', 'other']);
});

test('an existing entry is changed, not entered a second time', async () => {
    const vm = await mount('detail', { channels, stored: [friday, sunday], id: 'a' });

    fill(vm, 'ClosingTime', '23:30');
    await save(vm);

    assert.deepEqual(vm.errors, []);
    assert.deepEqual(vm.saved, [{ ...friday, closingTime: '23:30' }]);
});

test('an existing entry moves to another day and sales channel', async () => {
    const vm = await mount('detail', { channels, stored: friday, id: 'a' });

    fill(vm, 'DayOfWeek', 6);
    if (field(vm, 'SalesChannel').multiple) fill(vm, 'SalesChannel', channels[1]);
    else fill(vm, 'SalesChannel', 'other');
    await save(vm);

    assert.deepEqual(vm.errors, []);
    assert.deepEqual(vm.saved, [{ ...friday, dayOfWeek: 6, salesChannelId: 'other' }]);
});

test('an existing entry belongs to one day and one sales channel', async () => {
    const vm = await mount('detail', { channels, stored: friday, id: 'a' });

    assert.deepEqual([field(vm, 'DayOfWeek').multiple, field(vm, 'SalesChannel').multiple], [false, false]);
});

for (const [openingTime, closingTime] of [
    ['09:05', '14:30'], ['18:00', '24:00'], ['18:00', '00:00'], ['00:00', '24:00'], ['18:00', '02:00'],
]) {
    test(`saving without a change keeps ${openingTime} to ${closingTime}`, async () => {
        const stored = { ...friday, openingTime, closingTime };
        const vm = await mount('detail', { channels, stored, id: 'a' });

        await save(vm);

        assert.deepEqual(vm.errors, []);
        assert.deepEqual(vm.saved, [stored]);
    });
}

test('clicking into the closing time and out again keeps 24:00', async () => {
    const stored = { ...friday, closingTime: '24:00' };
    const vm = await mount('detail', { channels, stored, id: 'a' });

    // Shopware's time picker shows 24:00 as 00:00 and reports that when it closes
    fill(vm, 'ClosingTime', '00:00');
    await save(vm);

    assert.deepEqual(vm.errors, []);
    assert.deepEqual(vm.saved, [stored]);
});

test('the address of another entry loads that entry, and saving changes that one', async () => {
    const vm = await mount('detail', { channels, stored: [friday, sunday], id: 'a' });

    goTo(vm, 'b');
    assert.equal(vm.businessHour, null, 'the first entry is gone while the second one loads');
    await loaded();
    assert.deepEqual(shownInForm(vm), [7, '11:30', '14:00', 'other']);

    fill(vm, 'OpeningTime', '12:00');
    await save(vm);
    assert.deepEqual(vm.errors, []);
    assert.deepEqual(vm.saved, [{ ...sunday, openingTime: '12:00' }]);
});

test('an entry that loads slowly does not replace the one opened after it', async () => {
    const vm = await mount('detail', { channels, stored: [friday, sunday], id: 'a', delays: { a: 60 } });

    goTo(vm, 'b');
    await loaded();
    assert.equal(vm.isLoading, false);
    await wait(80);

    assert.deepEqual(shownInForm(vm), [7, '11:30', '14:00', 'other']);
});

test('an entry that loads slowly does not replace the create form opened after it', async () => {
    const vm = await mount('detail', { channels, stored: friday, id: 'a', delays: { a: 60 } });

    goTo(vm, undefined);
    await wait(80);

    assert.deepEqual(shownInForm(vm), [1, 2, 3, 4, 5, 6, 7, undefined, undefined, 'main', 'other']);
});

test('the create address after an existing entry shows an empty form for new entries', async () => {
    const vm = await mount('detail', { channels, stored: friday, id: 'a' });

    goTo(vm, undefined);
    await loaded();
    assert.deepEqual(shownInForm(vm), [1, 2, 3, 4, 5, 6, 7, undefined, undefined, 'main', 'other']);

    fill(vm, 'DayOfWeek', 1);
    fill(vm, 'OpeningTime', '10:00');
    fill(vm, 'ClosingTime', '12:00');
    await save(vm);
    assert.deepEqual(vm.errors, []);
    assert.deepEqual(vm.saved.map(({ salesChannelId }) => salesChannelId), ['main', 'other']);
    assert.deepEqual(vm.server.rows.get('a'), friday);
});

test('the create form adds an entry for every selected day and sales channel', async () => {
    const vm = await mount('detail', { channels });
    assert.deepEqual(shownInForm(vm), [1, 2, 3, 4, 5, 6, 7, undefined, undefined, 'main', 'other']);

    fill(vm, 'DayOfWeek', [2, 3]);
    fill(vm, 'OpeningTime', '17:00');
    fill(vm, 'ClosingTime', '22:00');
    await save(vm);

    const times = { openingTime: '17:00', closingTime: '22:00' };
    assert.deepEqual(vm.errors, []);
    assert.deepEqual(vm.saved.map(({ id, ...fields }) => fields), [
        { ...times, salesChannelId: 'main', dayOfWeek: 2 },
        { ...times, salesChannelId: 'main', dayOfWeek: 3 },
        { ...times, salesChannelId: 'other', dayOfWeek: 2 },
        { ...times, salesChannelId: 'other', dayOfWeek: 3 },
    ]);
    assert.equal(vm.server.rows.size, 4);
});

test('the list leads to the edit page of an entry: menu entry and linked day', async () => {
    const { template } = await mount('list', {});

    assert.match(template, /<sw-entity-listing[^>]*\sdetailRoute="shopbite\.business_hour\.detail"/);
    assert.match(template, /#column-dayOfWeek="\{ item \}">\s*<router-link [^>]*:to="\{ name: 'shopbite\.business_hour\.detail', params: \{ id: item\.id \} \}"/);
});

test('a double click in the list opens no inline edit', async () => {
    const { columns } = await mount('list', {});

    // Shopware's data grid opens it when a column has the key, whatever its value
    assert.deepEqual(columns.filter((column) => 'inlineEdit' in column), []);
});

test('both pages link to routes that exist', async () => {
    const [form, list] = [await mount('detail', { channels }), await mount('list', {})];
    const links = [form.template, list.template].flatMap((template) => [...template.matchAll(/name: '([^']*)'/g)].map(([, name]) => name));
    links.push(...list.columns.map(({ routerLink }) => routerLink).filter(Boolean));

    assert.notEqual(links.length, 0);
    assert.deepEqual(links.filter((name) => !/^shopbite\.business_hour\.(list|detail|create)$/.test(name)), []);
});
