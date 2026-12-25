// Drives administration components without a browser: a stubbed `Shopware` global, repositories
// over a stubbed Admin API and a route. The tests of a module import its pages after this file.
import { readFileSync } from 'node:fs';
import { registerHooks } from 'node:module';

registerHooks({
    load: (url, context, nextLoad) => url.endsWith('.html.twig')
        ? { format: 'module', shortCircuit: true, source: `export default ${JSON.stringify(readFileSync(new URL(url), 'utf8'))}` }
        : nextLoad(url, context),
});

export const user = { locale: 'de-DE', timeZone: 'UTC' };
export const components = {};

class EntityCollection extends Array {
    constructor(source, entityName, context, criteria, entities = []) {
        super();
        this.push(...entities);
    }

    add(added) {
        this.push(added);
    }
}

globalThis.Shopware = {
    Component: { register: (name, config) => { components[name] = config; } },
    Mixin: { getByName: () => ({}) },
    Data: { Criteria: class {}, EntityCollection },
    Context: { api: {} },
    Utils: {
        createId: () => crypto.randomUUID().replaceAll('-', ''),
        // the lines of Shopware's format.date that matter here
        format: {
            date: (value, options) => new Intl.DateTimeFormat(user.locale, {
                timeZone: user.timeZone, year: 'numeric', month: 'long', day: 'numeric', hour: 'numeric', minute: 'numeric', ...options,
            }).format(new Date(value)),
        },
    },
};

export const moduleUrl = (name) => new URL(`../../src/Resources/app/administration/src/module/${name}/`, import.meta.url);

export const wait = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });
export const settled = () => wait(0);
export const loaded = () => wait(20);

/** The text of a snippet in the user's language; like Shopware's, the key itself when it is missing. */
function snippet(module, key) {
    const snippets = JSON.parse(readFileSync(new URL(`snippet/${user.locale}.json`, moduleUrl(module)), 'utf8'));
    return key.split('.').reduce((node, part) => node?.[part], snippets) ?? key;
}

/** What the repository knows about an entity besides its fields; not enumerable, as Shopware's entities. */
const entity = (fields, isNew) => Object.defineProperty({ ...fields }, 'isNew', { value: () => isNew });

/** An answer of the server with a list of errors, as the HTTP client rejects with it. */
export const refusal = (status, code) => Object.assign(
    new Error(`Request failed with status code ${status}`),
    { response: { status, data: { errors: [{ status: String(status), code }] } } },
);

/**
 * The Admin API for one kind of entity, as Shopware's repository reaches it.
 *
 * - `delays`: milliseconds the entity with this id takes to load
 * - `saveDelay`: milliseconds a write takes
 * - `answer(row, request)`: an error that keeps this row from being stored; `request` counts writes from 1
 * - `loseAnswer`: the server stores the write, but the connection is lost before it answers
 */
function createServer(stored, delays) {
    let requests = 0;

    const server = {
        rows: new Map(stored.map((row) => [row.id, row])),
        writes: [],
        saveDelay: 0,
        answer: () => undefined,
        loseAnswer: false,
        /** One request stores all of its rows or none. */
        async write(rows) {
            requests += 1;
            const request = requests;
            await wait(server.saveDelay);
            const error = rows.map((row) => server.answer(row, request)).find(Boolean);
            if (error) throw error;

            rows.forEach((row) => {
                const id = row.id ?? `generated-${server.rows.size}`;
                server.rows.set(id, { ...row, id });
                server.writes.push({ ...row });
            });
            if (server.loseAnswer) throw new Error('Network Error');
        },
        repository: {
            create: (context, id = 'new') => entity({ id }, true),
            get: async (id) => {
                await wait(delays[id] ?? 0);
                const row = server.rows.get(id);
                return row ? entity(row, false) : null;
            },
            // One request per entity. A new entity is inserted (POST), which the Admin API refuses for
            // an id it has already. Resolves when the answer has no list of errors, as Shopware's does.
            save: async (changed) => {
                if (changed.isNew() && server.rows.has(changed.id)) throw refusal(400, 'FRAMEWORK__WRITE_TYPE_INTEND_ERROR');
                await server.write([changed]).catch((error) => {
                    if (error.response?.data?.errors) throw error;
                });
            },
            // One request for all entities (upsert), rejects however it fails; without a change there is none.
            sync: async (entities) => {
                if (entities.length > 0) await server.write([...entities]);
            },
        },
    };

    return server;
}

/** The routes of `module` for one of its entities, or its create page without an id. */
const routeTo = (module, id) => ({
    name: `${module.replace('-', '.')}.${id ? 'detail' : 'create'}`, path: id ?? 'create', params: id ? { id } : {},
});

/** Mounts `<module>-<page>` with the module's `stored` entities. */
export async function mount(module, page, { channels = [], stored = [], id, delays = {} }) {
    const component = components[`${module}-${page}`];
    const parts = [...component.mixins, component];
    const merged = (option) => Object.assign({}, ...parts.map((part) => part[option]));
    const hook = (name) => parts.forEach((part) => part[name]?.call(vm));
    const server = createServer([stored].flat(), delays);
    const visited = [];
    const errors = [];
    const repositories = {
        [module.replace('-', '_')]: server.repository,
        sales_channel: {
            search: async () => {
                await wait(delays.channels ?? 0);
                return channels;
            },
            get: async (channelId) => channels.find((candidate) => candidate.id === channelId),
        },
    };
    const vm = {
        ...Object.assign({}, ...parts.map((part) => part.data?.())),
        ...merged('methods'),
        module,
        watch: merged('watch'),
        /** The user opens a page of another component. */
        leave: () => hook('beforeUnmount'),
        server,
        saved: server.writes,
        errors,
        /** The routes the component sent the user to. */
        visited,
        template: component.template,
        $route: routeTo(module, id),
        $router: { push: ({ name }) => { visited.push(name); }, replace: ({ name }) => { visited.push(name); } },
        $tc: (key) => snippet(module, key),
        createNotificationError: ({ title = 'Fehler', message }) => { errors.push(`${title}: ${message}`); },
        repositoryFactory: { create: (name) => repositories[name] },
    };
    for (const [key, getter] of Object.entries(merged('computed'))) {
        Object.defineProperty(vm, key, { get: getter });
    }
    hook('created');
    await loaded();
    return vm;
}

/** Another address of the same component: Vue Router keeps the instance and only changes $route. */
export function goTo(vm, id) {
    const watchers = Object.entries(vm.watch);
    const read = () => watchers.map(([path]) => path.split('.').reduce((node, part) => node?.[part], vm));
    const before = read();
    vm.$route = routeTo(vm.module, id);
    read().forEach((value, index) => {
        if (value !== before[index]) watchers[index][1].call(vm, value, before[index]);
    });
}
