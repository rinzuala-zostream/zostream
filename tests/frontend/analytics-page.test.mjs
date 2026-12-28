import { test, after, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { build } from 'esbuild';
import { parse, compileScript } from '@vue/compiler-sfc';

const temp = await mkdtemp(join(tmpdir(), 'zostream-analytics-page-'));
after(() => rm(temp, { recursive: true, force: true }));
const outfile = join(temp, 'analytics.mjs');
await build({
    stdin: { contents: `export { createRenderer, nextTick, h } from 'vue'; export { default as AnalyticsPage } from './resources/js/admin/pages/AnalyticsPage.vue';`, resolveDir: resolve('.'), loader: 'js' },
    outfile, bundle: true, platform: 'node', format: 'esm', logLevel: 'silent',
    plugins: [{ name: 'analytics-page', setup(builder) {
        builder.onLoad({ filter: /[/\\]admin[/\\]lib[/\\]api\.js$/ }, () => ({ contents: `
            export const api = (path, options = {}) => globalThis.__analyticsApi(path, options);
            export const getSession = () => ({ uid: 'admin' });
            export const queryString = values => '?' + new URLSearchParams(Object.entries(values).filter(([, value]) => value !== '' && value != null));
        ` }));
        builder.onLoad({ filter: /\.vue$/ }, async ({ path }) => {
            if (!path.endsWith('/pages/AnalyticsPage.vue')) return { contents: `import { h } from 'vue'; export default { props: ['message'], setup(props, { slots }) { return () => h('aside', {}, [props.message || '', ...(slots.default?.() || [])]); } };`, resolveDir: resolve('.') };
            const { descriptor } = parse(await readFile(path, 'utf8'), { filename: path });
            return { contents: compileScript(descriptor, { id: path, inlineTemplate: true, templateOptions: { compilerOptions: { hoistStatic: false } } }).content, loader: 'js', resolveDir: resolve(path, '..') };
        });
    } }],
});
const { createRenderer, nextTick, h, AnalyticsPage } = await import(pathToFileURL(outfile));
globalThis.Document = class {};
globalThis.ShadowRoot = class {};
globalThis.document = Object.assign(new Document(), { hidden: false, activeElement: null });
const timers = new Map(); let timerId = 0;
globalThis.window = { setInterval(fn) { timers.set(++timerId, fn); return timerId; }, clearInterval(id) { timers.delete(id); } };
const node = (tag, text = '') => ({ tag, text, props: {}, children: [], parent: null, style: {}, listeners: {}, tagName: tag.toUpperCase(),
    getRootNode() { return document; }, addEventListener(name, fn) { this.listeners[name] = fn; }, removeEventListener() {},
    get options() { return this.children.filter(child => child.tag === 'option'); },
});
const renderer = createRenderer({
    createElement: tag => node(tag), createText: text => node('#text', text), createComment: () => node('#comment'),
    setText: (el, text) => { el.text = text; }, setElementText: (el, text) => { el.text = text; el.children = []; },
    patchProp: (el, key, _, value) => { el.props[key] = value; el[key] = value; },
    parentNode: el => el.parent, nextSibling: el => el.parent?.children[el.parent.children.indexOf(el) + 1] || null,
    insert(el, parent, anchor = null) { if (el.parent) el.parent.children.splice(el.parent.children.indexOf(el), 1); el.parent = parent; const i = parent.children.indexOf(anchor); parent.children.splice(i < 0 ? parent.children.length : i, 0, el); },
    remove(el) { if (el.parent) { el.parent.children.splice(el.parent.children.indexOf(el), 1); el.parent = null; } },
});
const text = el => String(el.text || '') + el.children.map(text).join(' ');
const find = (el, predicate) => predicate(el) ? el : el.children.map(child => find(child, predicate)).find(Boolean);
const button = (root, label) => find(root, el => el.tag === 'button' && text(el).trim() === label);
const settle = async () => { await new Promise(setImmediate); await nextTick(); await new Promise(setImmediate); await nextTick(); };
const summary = count => ({ overview: { playback_starts: count }, engagement: {}, watch_trend: [], streaming_health: [], platforms: [], top_content: [], product_events: [] });
const pending = () => { let resolve; const promise = new Promise(done => { resolve = done; }); return { promise, resolve }; };
const mounted = [];
afterEach(() => { for (const app of mounted.splice(0)) app.unmount(); document.hidden = false; });
function mount(handler = () => undefined) {
    const calls = [];
    globalThis.__analyticsApi = async (path, options) => {
        calls.push({ path, options });
        let data = await handler(path, options);
        if (data === undefined) {
            if (path.includes('/config')) data = { enabled: true };
            else if (path.includes('/presence')) data = { available: true, online_users: 37, online_devices: 40, platforms: [], devices: [] };
            else if (path.includes('/overview')) data = summary(42);
            else if (path.includes('/quality')) data = [];
            else data = { data: [], current_page: 1, last_page: 1, total: 0 };
        }
        return options.withMeta ? { data, meta: {} } : data;
    };
    const root = node('root'); const app = renderer.createApp({ render: () => h(AnalyticsPage) }); app.mount(root); mounted.push(app);
    return { root, calls, app };
}

test('presence and quality remain visible while the overview is slow or fails', async () => {
    const slow = pending();
    const { root } = mount(path => path.includes('/overview') ? slow.promise : undefined);
    await settle();
    assert.match(text(root), /37 users online now/);
    assert.match(text(root), /Loading historical report/);
    assert.match(text(root), /No app quality data yet/);
    assert.doesNotMatch(text(root), /Qualified views/);
    slow.resolve(summary(42)); await settle();
    assert.match(text(root), /Qualified views/);
    assert.match(text(root), /37 users online now/);
});

test('refresh on a detail tab skips overview and returning to overview reuses recent data', async () => {
    const { root, calls } = mount(); await settle();
    button(root, 'Content').props.onClick(); await settle();
    assert.equal(calls.filter(call => call.path.includes('/reports/content')).length, 1);
    button(root, 'Refresh').props.onClick(); await settle();
    assert.equal(calls.filter(call => call.path.includes('/reports/content')).length, 2);
    assert.equal(calls.filter(call => call.path.includes('/reports/overview')).length, 1);
    assert.equal(calls.filter(call => call.path.includes('/reports/quality')).length, 1);
    button(root, 'Overview').props.onClick(); await settle();
    assert.equal(calls.filter(call => call.path.includes('/reports/overview')).length, 1);
});

test('a quality failure does not remove an already loaded overview or presence', async () => {
    const { root } = mount(path => { if (path.includes('/quality')) throw new Error('Quality temporarily unavailable'); });
    await settle();
    assert.match(text(root), /37 users online now/);
    assert.match(text(root), /Qualified views/);
    assert.match(text(root), /Quality temporarily unavailable/);
});

test('the timer only refreshes presence and stops in background or on unmount', async () => {
    const { root, calls, app } = mount(); await settle();
    const timer = [...timers.values()].at(-1);
    timer(); timer(); await settle();
    assert.equal(calls.filter(call => call.path.includes('/reports/presence')).length, 2);
    assert.equal(calls.filter(call => call.path.includes('/reports/overview')).length, 1);
    document.hidden = true; timer(); await settle();
    assert.equal(calls.filter(call => call.path.includes('/reports/presence')).length, 2);
    document.hidden = false; button(root, 'Content').props.onClick(); await settle(); timer(); await settle();
    assert.equal(calls.filter(call => call.path.includes('/reports/presence')).length, 2);
    app.unmount(); mounted.splice(mounted.indexOf(app), 1);
    timer(); await settle();
    assert.equal(timers.size, 0);
});

test('an overview failure leaves independent sections visible', async () => {
    const { root } = mount(path => { if (path.includes('/overview')) throw new Error('Historical report temporarily unavailable'); });
    await settle();
    assert.match(text(root), /37 users online now/);
    assert.match(text(root), /No app quality data yet/);
    assert.match(text(root), /Historical report temporarily unavailable/);
});
