// Drives administration components without a browser: a stubbed `Shopware` global, repositories
// over arrays and a route. The tests of a module import its pages after this file.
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
    // the lines of Shopware's format.date that matter here
    Utils: {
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

/** `delays`: milliseconds the entity with this id takes to load. */
function repository(stored, delays, saved) {
    return {
        create: () => entity({ id: 'new' }, true),
        get: async (id) => {
            await wait(delays[id] ?? 0);
            return entity(stored.find((candidate) => candidate.id === id), false);
        },
        // A new entity is inserted (POST), which the Admin API refuses for an id it has already.
        save: async (changed) => {
            if (changed.isNew() && stored.some(({ id }) => id === changed.id)) {
                throw new Error('Request failed with status code 400');
            }
            saved.push({ ...changed });
        },
    };
}

/** The routes of `module` for one of its entities, or its create page without an id. */
const routeTo = (module, id) => ({
    name: `${module.replace('-', '.')}.${id ? 'detail' : 'create'}`, path: id ?? 'create', params: id ? { id } : {},
});

/** Mounts `<module>-<page>` with the module's `stored` entities. */
export async function mount(module, page, { channels = [], stored = [], id, delays = {} }) {
    const config = components[`${module}-${page}`];
    const saved = [];
    const errors = [];
    const repositories = {
        [module.replace('-', '_')]: repository([stored].flat(), delays, saved),
        sales_channel: {
            search: async () => channels,
            get: async (channelId) => channels.find((candidate) => candidate.id === channelId),
        },
    };
    const vm = {
        ...config.data(),
        ...config.methods,
        module,
        watch: config.watch ?? {},
        saved,
        errors,
        template: config.template,
        $route: routeTo(module, id),
        $router: { push() {} },
        $tc: (key) => snippet(module, key),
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
export function goTo(vm, id) {
    const watchers = Object.entries(vm.watch);
    const read = () => watchers.map(([path]) => path.split('.').reduce((node, part) => node?.[part], vm));
    const before = read();
    vm.$route = routeTo(vm.module, id);
    read().forEach((value, index) => {
        if (value !== before[index]) watchers[index][1].call(vm, value, before[index]);
    });
}
