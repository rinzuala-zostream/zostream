import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, readFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { build } from 'esbuild';
import { parse, compileScript } from '@vue/compiler-sfc';

const temp = await mkdtemp(join(tmpdir(), 'zostream-owner-payments-'));
after(() => rm(temp, { recursive: true, force: true }));
const outfile = join(temp, 'component.mjs');
await build({
    stdin: { contents: `export { createRenderer, nextTick, h } from 'vue'; export { default as OwnerPayments } from './resources/js/admin/components/PpvOwnerPayments.vue'; export { default as PpvDetail } from './resources/js/admin/pages/PpvDetailPage.vue';`, resolveDir: resolve('.'), loader: 'js' },
    outfile, bundle: true, platform: 'node', format: 'esm', logLevel: 'silent',
    plugins: [{ name: 'owner-payments-test', setup(builder) {
        builder.onResolve({ filter: /^vue-router$/ }, () => ({ path: 'router', namespace: 'owner-test' }));
        builder.onLoad({ filter: /.*/, namespace: 'owner-test' }, () => ({ contents: `export const useRoute = () => ({ params: { type: 'movie', id: 'movie-one' } });` }));
        builder.onLoad({ filter: /UserLookup\.vue$/ }, () => ({ contents: `import { h } from 'vue'; export default { props: ['modelValue'], emits: ['update:modelValue'], setup: (p,{emit}) => () => h('input', { value: p.modelValue, onInput: e => emit('update:modelValue', e.target.value) }) };`, resolveDir: resolve('.') }));
        builder.onLoad({ filter: /[/\\]admin[/\\]lib[/\\]api\.js$/ }, () => ({ contents: `export const api = (path, options = {}) => globalThis.__ownerApi(path, options); export const apiBlob = path => globalThis.__ownerPdf(path);` }));
        builder.onLoad({ filter: /\.vue$/ }, async ({ path }) => {
            const { descriptor } = parse(await readFile(path, 'utf8'), { filename: path });
            return { contents: compileScript(descriptor, { id: path, inlineTemplate: true }).content, loader: 'js', resolveDir: resolve(path, '..') };
        });
    } }],
});
const { createRenderer, nextTick, h, OwnerPayments, PpvDetail } = await import(pathToFileURL(outfile));
globalThis.Document = class {};
globalThis.ShadowRoot = class {};
globalThis.document = Object.assign(new Document(), { activeElement: null });
const node = (tag, text = '') => ({ tag, text, props: {}, children: [], parent: null, tagName: tag.toUpperCase(), open: false,
    getRootNode() { return globalThis.document; },
    addEventListener() {}, removeEventListener() {}, showModal() { this.open = true; }, close() { this.open = false; },
    get options() { return this.children.filter(c => c.tag === 'option'); },
});
const renderer = createRenderer({
    createElement: tag => node(tag), createText: text => node('#text', text), createComment: text => node('#comment', text),
    setText: (el, text) => { el.text = text; }, setElementText: (el, text) => { el.text = text; el.children = []; },
    patchProp: (el, key, previous, value) => { el.props[key] = value; el[key] = value; },
    parentNode: el => el.parent, nextSibling: el => el.parent?.children[el.parent.children.indexOf(el) + 1] || null,
    insert(el, parent, anchor = null) { if (el.parent) el.parent.children.splice(el.parent.children.indexOf(el), 1); el.parent = parent; const i = parent.children.indexOf(anchor); parent.children.splice(i < 0 ? parent.children.length : i, 0, el); },
    remove(el) { if (el.parent) el.parent.children.splice(el.parent.children.indexOf(el), 1); },
});
function find(root, predicate) { if (predicate(root)) return root; for (const child of root.children) { const found = find(child, predicate); if (found) return found; } }
const text = el => el.tag === '#comment' ? '' : el.text + el.children.map(text).join(' ');
const button = (root, label) => find(root, el => el.tag === 'button' && text(el).trim() === label);
const input = (root, label) => {
    const el = find(root, el => el.tag === 'label' && text(el).trim().startsWith(label));
    assert.ok(el, `Missing ${label}`);
    return find(el, el => ['input','select','textarea'].includes(el.tag));
};
async function settle() { for (let i = 0; i < 4; i++) { await nextTick(); await new Promise(setImmediate); } }
async function mount() { const root = node('root'); const app = renderer.createApp(OwnerPayments, { type: 'movie', contentId: 'movie-one' }); app.mount(root); await settle(); return { root, app }; }
const total = { currency: 'INR', earned_cents: 14000, paid_cents: 5000, balance_cents: 9000, status: 'Partially paid' };
const report = { totals: [total], all_time: [{ ...total, balance_cents: 15000 }], periods: [{ start: '2026-11-01', end: '2026-11-30', totals: [total] }], payments: [], invoices: [], undated_count: 0, share_configured: true };

test('weekly requests use Monday through Sunday and monthly requests use calendar month boundaries', async () => {
    const paths = [];
    globalThis.__ownerApi = async path => { paths.push(path); return { data: report }; };
    const { root, app } = await mount();
    try {
        button(root, 'Payment history').props.onClick(); await settle();
        input(root, 'Period containing').props['onUpdate:modelValue']('2026-11-04'); await settle();
        let query = new URL('https://example.test' + paths.at(-1)).searchParams;
        assert.equal(query.get('start'), '2026-11-01'); assert.equal(query.get('end'), '2026-11-30');
        button(root, 'Weekly').props.onClick(); await settle();
        query = new URL('https://example.test' + paths.at(-1)).searchParams;
        assert.equal(query.get('start'), '2026-11-02'); assert.equal(query.get('end'), '2026-11-08');
        assert.match(text(root), /La pek tur/); assert.match(text(root), /View by/);
        find(root, el => el.props['aria-label'] === 'Previous period').props.onClick(); await settle();
        query = new URL('https://example.test' + paths.at(-1)).searchParams;
        assert.equal(query.get('start'), '2026-10-26'); assert.equal(query.get('end'), '2026-11-01');
    } finally { app.unmount(); }
});

test('payment retry preserves its idempotency key and draft; duplicate submits are blocked while saving', async () => {
    const writes = []; let resolveWrite;
    globalThis.__ownerApi = async (path, options) => {
        if (options.method === 'POST') {
            writes.push(structuredClone(options.body));
            if (writes.length === 1) throw new Error('Connection interrupted. Retry to confirm this payment.');
            return new Promise(resolve => { resolveWrite = resolve; });
        }
        return { data: report };
    };
    const { root, app } = await mount();
    try {
        button(root, 'Payment history').props.onClick(); await settle();
        input(root, 'Period containing').props['onUpdate:modelValue']('2026-11-04'); await settle();
        await button(root, 'Partial payment').props.onClick(); await settle();
        const dialog = find(root, el => el.tag === 'dialog' && el.props['aria-labelledby'] === 'owner-payment-title'); assert.equal(dialog.open, true);
        input(dialog, 'Content owner / payee').props['onUpdate:modelValue']('Studio One');
        input(dialog, 'Amount paid').props['onUpdate:modelValue']('50.00');
        const form = find(dialog, el => el.tag === 'form');
        form.props.onSubmit({ preventDefault() {} }); await settle();
        assert.equal(dialog.open, true); assert.match(text(dialog), /Connection interrupted/);
        assert.equal(input(dialog, 'Content owner / payee').value, 'Studio One');
        form.props.onSubmit({ preventDefault() {} }); await settle();
        form.props.onSubmit({ preventDefault() {} }); await settle();
        assert.equal(writes.length, 2); assert.equal(writes[0].request_id, writes[1].request_id);
        assert.equal(writes[1].start, '2026-11-01'); assert.equal(writes[1].end, '2026-11-30');
        resolveWrite({ data: { id: 'payment-one' } }); await settle();
        assert.equal(dialog.open, false); assert.match(text(root), /Payment recorded/);
    } finally { app.unmount(); }
});

test('stale reports cannot overwrite the currently selected period and an empty period disables payment', async () => {
    let pending; let calls = 0;
    globalThis.__ownerApi = async () => {
        calls++;
        if (calls === 2) return new Promise(resolve => { pending = resolve; });
        return { data: calls === 1 ? report : { ...report, totals: [] } };
    };
    const { root, app } = await mount();
    try {
        button(root, 'Payment history').props.onClick(); await settle();
        input(root, 'Period containing').props['onUpdate:modelValue']('2026-10-04'); await settle();
        input(root, 'Period containing').props['onUpdate:modelValue']('2026-09-04'); await settle();
        pending({ data: report }); await settle();
        assert.match(text(root), /No owner earnings for this period/);
        assert.equal(button(root, 'Partial payment').props.disabled, true);
    } finally { app.unmount(); }
});

const scheduled = () => {
    const unpaid = { currency: 'INR', earned_cents: 7000, paid_cents: 0, balance_cents: 7000, status: 'Unpaid' };
    return { ...structuredClone(report), schedule: { cadence: 'monthly', owner_name: 'Content Owner', starts_on: '2026-10-01', next_start: '2027-01-01' },
        settlements: [
            { id: '00000000-0000-4000-8000-000000000001', starts_on: '2026-10-01', ends_on: '2026-10-31', cadence: 'monthly', owner_name: 'Content Owner', closed_at: '2026-11-01', invoice_id: 'invoice-one', invoice_number: 'PPV-ONE', invoice_totals: [structuredClone(unpaid)], totals: [structuredClone(unpaid)], status: 'Unpaid' },
            { id: '00000000-0000-4000-8000-000000000002', starts_on: '2026-11-01', ends_on: '2026-11-30', cadence: 'monthly', owner_name: 'Content Owner', closed_at: '2026-12-01', invoice_id: 'invoice-two', invoice_number: 'PPV-TWO', invoice_totals: [structuredClone(unpaid)], totals: [structuredClone(unpaid)], status: 'Unpaid' },
            { id: '00000000-0000-4000-8000-000000000003', starts_on: '2026-12-01', ends_on: '2026-12-31', cadence: 'monthly', owner_name: 'Content Owner', closed_at: null, invoice_id: null, invoice_totals: [], totals: [structuredClone(unpaid)], status: 'Unpaid' },
        ], closed_outstanding: [{ ...unpaid, earned_cents: 14000, balance_cents: 14000, owner_name: 'Content Owner' }],
        first_earned_on: '2026-10-03',
    };
};

test('saving the schedule sends only owner and cadence so the server derives the start from the first purchase', async () => {
    let configured = false; const writes = [];
    globalThis.__ownerApi = async (path, options) => {
        if (options.method === 'PUT') { writes.push(options.body); configured = true; return { data: { cadence: 'weekly', owner_name: 'Studio One', starts_on: '2026-11-02' } }; }
        return { data: configured ? { ...scheduled(), schedule: { cadence: 'weekly', owner_name: 'Studio One', starts_on: '2026-11-02' } } : structuredClone(report) };
    };
    const { root, app } = await mount();
    try {
        input(root, 'Content owner / payee').props['onUpdate:modelValue']('Studio One');
        input(root, 'Payment schedule').props['onUpdate:modelValue']('weekly');
        find(root, el => el.tag === 'form' && text(el).includes('Start automatic records')).props.onSubmit({ preventDefault() {} }); await settle();
        assert.deepEqual(writes, [{ cadence: 'weekly', owner_name: 'Studio One' }]);
        assert.match(text(root), /Studio One Weekly schedule/);
        assert.doesNotMatch(text(root), /First period containing/);
        button(root, 'Payment settings').props.onClick(); await settle();
        assert.match(text(root), /first successful PPV purchase/);
        assert.match(text(root), /Schedule saved/);
    } finally { app.unmount(); }
});

test('marking one period paid refreshes its status and the total while leaving the other period unpaid', async () => {
    const state = scheduled(); const writes = [];
    globalThis.__ownerApi = async (path, options) => {
        if (options.method === 'POST') {
            writes.push({ path, body: structuredClone(options.body) });
            state.settlements[0].status = 'Paid';
            Object.assign(state.settlements[0].totals[0], { status: 'Paid', paid_cents: 7000, balance_cents: 0 });
            state.closed_outstanding[0].balance_cents = 7000;
            return { data: { id: 'paid-one' } };
        }
        return { data: structuredClone(state) };
    };
    const { root, app } = await mount();
    try {
        input(root, 'Payment date').props['onUpdate:modelValue']('2026-12-03'); await settle();
        await button(root, 'Mark as paid').props.onClick(); await settle();
        assert.equal(writes.length, 1); assert.match(writes[0].path, /owner-settlements\/pay$/);
        assert.equal(writes[0].body.mode, 'period'); assert.equal(writes[0].body.period_id, state.settlements[0].id);
        assert.equal(writes[0].body.expected_balance_cents, 7000); assert.equal(writes[0].body.paid_on, '2026-12-03');
        assert.equal(writes[0].body.amount, undefined);
        assert.match(text(root), /Period marked paid/);
        const records = [];
        function walk(el) { if (el.tag === 'article' && el.props.class === 'settlement-record') records.push(el); el.children.forEach(walk); } walk(root);
        assert.match(text(records[0]), /Paid/); assert.doesNotMatch(text(records[0]), /Mark as paid/);
        assert.match(text(records[1]), /Unpaid/); assert.match(text(records[1]), /Mark as paid/);
        assert.match(text(records[2]), /In progress/); assert.doesNotMatch(text(records[2]), /Mark as paid/);
        assert.equal(find(root, el => el.tag === 'dialog' && el.props['aria-labelledby'] === 'owner-payment-title').open, false);
    } finally { app.unmount(); }
});

test('pay all retries with the same request key and clears completed unpaid periods without paying the current period', async () => {
    const state = scheduled(); const writes = []; let resolvePayment;
    globalThis.__ownerApi = async (path, options) => {
        if (options.method === 'POST') {
            writes.push(structuredClone(options.body));
            if (writes.length === 1) throw new Error('Connection interrupted. Retry to confirm.');
            return new Promise(resolve => { resolvePayment = () => {
                for (const row of state.settlements.filter(p => p.closed_at)) { row.status = 'Paid'; Object.assign(row.totals[0], { status: 'Paid', paid_cents: 7000, balance_cents: 0 }); }
                state.closed_outstanding[0].balance_cents = 0;
                resolve({ data: { id: 'paid-all' } });
            }; });
        }
        return { data: structuredClone(state) };
    };
    const { root, app } = await mount();
    try {
        await button(root, 'Pay all outstanding').props.onClick(); await settle();
        assert.match(text(root), /Connection interrupted/);
        const pending = button(root, 'Pay all outstanding').props.onClick(); await settle();
        await button(root, 'Pay all outstanding').props.onClick(); await settle();
        assert.equal(writes.length, 2); assert.equal(writes[0].request_id, writes[1].request_id);
        assert.equal(writes[1].mode, 'all'); assert.equal(writes[1].owner_name, 'Content Owner');
        assert.equal(writes[1].expected_balance_cents, 14000);
        resolvePayment(); await pending; await settle();
        assert.equal(button(root, 'Pay all outstanding'), undefined);
        assert.equal(button(root, 'Mark as paid'), undefined);
        assert.match(text(root), /In progress/); assert.match(text(root), /All outstanding periods/);
    } finally { app.unmount(); }
});


test('a saved schedule without purchases displays a waiting state without invented periods', async () => {
    globalThis.__ownerApi = async () => ({ data: { ...structuredClone(report),
        schedule: { cadence: 'monthly', owner_name: 'Content Owner', starts_on: null, next_start: null },
        totals: [], all_time: [], settlements: [], closed_outstanding: [], invoices: [] } });
    const { root, app } = await mount();
    try {
        assert.match(text(root), /Waiting for the first successful PPV purchase/);
        assert.equal(button(root, 'Mark as paid'), undefined);
        assert.equal(button(root, 'Pay all outstanding'), undefined);
    } finally { app.unmount(); }
});


test('schedule settings and report filters have distinct controls and switching record tabs makes no writes', async () => {
    const writes = []; let reads = 0;
    globalThis.__ownerApi = async (path, options) => { if (options.method) writes.push(options); else reads++; return { data: scheduled() }; };
    const { root, app } = await mount();
    try {
        assert.equal(button(root, 'Monthly'), undefined);
        assert.equal(find(root, el => el.tag === 'select'), find(find(root, el => el.tag === 'dialog' && el.props['aria-labelledby'] === 'owner-payment-title'), el => el.tag === 'select'));
        assert.ok(button(root, 'Mark as paid'));
        button(root, 'Invoices').props.onClick(); await settle();
        assert.equal(button(root, 'Mark as paid'), undefined);
        assert.match(text(root), /No invoices yet/);
        button(root, 'Payment history').props.onClick(); await settle();
        assert.ok(button(root, 'Monthly')); assert.match(text(root), /View by/);
        assert.equal(find(root, el => el.props['aria-controls'] === 'owner-pane-history').props['aria-selected'], true);
        button(root, 'Payment settings').props.onClick(); await settle();
        assert.ok(input(root, 'Payment schedule'));
        assert.equal(input(root, 'Content owner / payee').value, 'Content Owner');
        assert.equal(reads, 1); assert.equal(writes.length, 0);
    } finally { app.unmount(); }
});


test('legacy settlements are payable directly without a pricing approval step', async () => {
    const state = scheduled(); const writes = [];
    state.all_time = [{ ...state.all_time[0], issue_count: 0, legacy_pricing_count: 2 }];
    state.data_issues = [];
    globalThis.__ownerApi = async (path, options) => {
        if (options.method) { writes.push(path); return { data: { id: 'paid-one' } }; }
        return { data: structuredClone(state) };
    };
    const { root, app } = await mount();
    try {
        assert.equal(button(root, 'Review pricing'), undefined);
        assert.doesNotMatch(text(root), /Needs review|Confirm original pricing/);
        assert.equal(find(root, el => el.props['aria-labelledby'] === 'pricing-review-title'), undefined);
        await button(root, 'Mark as paid').props.onClick(); await settle();
        assert.equal(writes.length, 1); assert.match(writes[0], /owner-settlements\/pay$/);
    } finally { app.unmount(); }
});

test('PPV detail uses the same per-purchase cents as owner payments even when customer search changes purchase counts', async () => {
    const originalWindow = globalThis.window;
    globalThis.window = { location: { origin: 'https://example.test' }, dispatchEvent() {} };
    const state = { ...scheduled(), all_time: [{ currency: 'INR', earned_cents: 6, paid_cents: 0, balance_cents: 6,
        purchase_count: 2, issue_count: 0, collected_cents: 10, gst_cents: 0, platform_fee_cents: 0,
        zostream_gross_cents: 4, discount_cents: 0, zostream_cents: 4 }], settlements: [], closed_outstanding: [] };
    globalThis.__ownerApi = async path => {
        if (path.includes('/owner-payments?')) return { data: state };
        if (path.includes('/purchases?')) {
            const filtered = new URL('https://example.test' + path).searchParams.get('user_id');
            return { data: { data: [], current_page: 1, last_page: 1 }, summary: { purchase_count: filtered ? 0 : 2, total_amount: filtered ? 0 : 0.10,
                currency_totals: filtered ? [] : [{ currency: 'INR', purchase_count: 2, total_amount: 0.10 }] } };
        }
        return { data: { item: { id: 'movie-one', num: 10, title: 'Paise rounding', ppv_amount: 0.05 },
            purchase_content_ids: ['movie-one', 10], price_breakdown: { share_enabled: true, share_basis_amount: 0.05,
                base_amount: 0.05, gst_amount: 0, platform_fee_amount: 0, total_collect_amount: 0.05, shareable_collected_amount: 0.05,
                zostream_share_percent: 50, content_owner_share_percent: 50 } } };
    };
    const root = node('root'); const app = renderer.createApp(PpvDetail);
    app.component('RouterLink', { props: ['to'], setup: (props, { slots }) => () => h('a', { href: props.to }, slots.default?.()) });
    app.mount(root); await settle();
    try {
        const shares = () => find(root, el => el.props.class === 'ppv-share-results');
        assert.match(text(shares()), /₹0.06/); assert.match(text(shares()), /₹0.04/);
        find(root, el => el.props.id === 'ppv-user-id').props.onInput({ target: { value: 'viewer' } }); await settle();
        find(root, el => el.tag === 'form' && el.props.class === 'ppv-user-search').props.onSubmit({ preventDefault() {} }); await settle();
        assert.match(text(shares()), /₹0.06/); assert.match(text(shares()), /₹0.04/);
    } finally { app.unmount(); globalThis.window = originalWindow; }
});

test('PPV purchase device filter refreshes page one and details show access, expiry and transaction data', async () => {
    const originalWindow = globalThis.window;
    globalThis.window = { location: { origin: 'https://example.test' }, dispatchEvent() {} };
    const paths = [];
    const rows = ['active', 'expired', 'unknown'].map((status, index) => ({
        id: index + 1, source: 'current', user_id: 'viewer', movie_id: 'movie-one', device_type: 'tv',
        amount: 80, currency: 'INR', transaction_id: `txn-${status}`, status: 'success', payment_gateway: 'razorpay',
        payment_date: '2026-12-09T10:15:00Z',
        user: { username: 'zoviewer', name: 'Zo Viewer', mail: 'viewer@example.test' },
        access: { status, checked_at: new Date().toISOString(), expires_at: status === 'unknown' ? null : new Date(Date.now() + (status === 'active' ? 86400000 : -86400000)).toISOString() },
    }));
    globalThis.__ownerApi = async path => {
        paths.push(path);
        if (path.includes('/owner-payments?')) return { data: scheduled() };
        if (path.includes('/purchases?')) return { data: { data: rows, current_page: 1, last_page: 1, total: 3 }, summary: { purchase_count: 3, total_amount: 240 } };
        return { data: { item: { id: 'movie-one', title: 'PPV movie' }, purchase_content_ids: ['movie-one'] } };
    };
    const root = node('root'); const app = renderer.createApp(PpvDetail);
    app.component('RouterLink', { props: ['to'], setup: (props, { slots }) => () => h('a', { href: props.to }, slots.default?.()) });
    app.mount(root); await settle();
    try {
        const device = find(root, el => el.props.id === 'ppv-device');
        device.props['onUpdate:modelValue']('tv'); await settle();
        device.props.onChange(); await settle();
        const query = new URL('https://example.test' + paths.filter(path => path.includes('/purchases?')).at(-1)).searchParams;
        assert.equal(query.get('device_type'), 'tv'); assert.equal(query.get('page'), '1');
        assert.equal(query.get('content_ids'), 'movie-one');
        const purchaseTime = find(root, el => el.tag === 'time' && el.props.datetime === '2026-12-09T10:15:00.000Z');
        assert.ok(purchaseTime); assert.match(text(purchaseTime), /09 Dec 2026/); assert.match(text(purchaseTime), /3:45 PM IST/);
        for (const [index, label] of ['Rental active · Can still watch', 'Rental expired · Access ended', 'Access could not be confirmed'].entries()) {
            const actions = [];
            const visit = el => { if (el.tag === 'button' && text(el).trim() === 'View details') actions.push(el); el.children.forEach(visit); };
            visit(root); actions[index].props.onClick(); await settle();
            const dialog = find(root, el => el.tag === 'dialog' && el.props.class === 'ppv-purchase-dialog');
            assert.ok(dialog.open); assert.match(text(dialog), new RegExp(label));
            assert.match(text(dialog), /@zoviewer/); assert.match(text(dialog), new RegExp(`txn-${rows[index].access.status}`));
            assert.match(text(dialog), /Access expires/); assert.match(text(dialog), /Time remaining/);
            button(dialog, 'Done').props.onClick(); await settle();
            assert.equal(find(root, el => el.tag === 'dialog' && el.props.class === 'ppv-purchase-dialog'), undefined);
        }
        button(root, 'Clear').props.onClick(); await settle();
        assert.equal(new URL('https://example.test' + paths.filter(path => path.includes('/purchases?')).at(-1)).searchParams.get('device_type'), '');
    } finally { app.unmount(); globalThis.window = originalWindow; }
});
