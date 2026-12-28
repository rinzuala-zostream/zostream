import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createAnalyticsReportLoader } from '../../resources/js/admin/lib/analyticsReportLoader.js';
const tick = () => new Promise(setImmediate);
const deferred = () => { let resolve, reject; const promise = new Promise((a, b) => { resolve = a; reject = b; }); return { promise, resolve, reject }; };
const reply = data => ({ data, meta: {} });

test('independent sections publish fast results before a slow report settles', async () => {
    const slow = deferred();
    const loader = createAnalyticsReportLoader({ request: path => path === '/slow' ? slow.promise : Promise.resolve(reply({ online: 37 })) });
    const summary = loader.load('overview', '/slow');
    await loader.load('presence', '/fast');
    assert.deepEqual(loader.states.presence.data, { online: 37 });
    assert.equal(loader.states.overview.loading, true);
    slow.resolve(reply({ count: 9 })); await summary;
    assert.equal(loader.states.overview.data.count, 9);
    loader.dispose();
});

test('duplicate requests share a flight and revisits reuse a recent report', async () => {
    let calls = 0; let clock = 0; const pending = deferred();
    const loader = createAnalyticsReportLoader({ now: () => clock, request: () => { calls++; return pending.promise; } });
    const first = loader.load('overview', '/same'); const second = loader.load('overview', '/same');
    await tick(); assert.equal(calls, 1);
    pending.resolve(reply({ count: 3 })); await Promise.all([first, second]);
    await loader.load('overview', '/same'); assert.equal(calls, 1);
    clock = 60_001; await loader.load('overview', '/same'); assert.equal(calls, 2);
    await loader.load('overview', '/same', { force: true }); assert.equal(calls, 3);
    loader.dispose();
});

test('superseded filters abort old requests and late results cannot overwrite current data', async () => {
    const old = deferred(); const fresh = deferred(); const signals = [];
    const loader = createAnalyticsReportLoader({ request: (path, options) => { signals.push(options.signal); return path === '/old' ? old.promise : fresh.promise; } });
    const first = loader.load('overview', '/old'); await tick();
    const second = loader.load('overview', '/new'); await tick();
    assert.equal(signals[0].aborted, true);
    fresh.resolve(reply({ filter: 'new' })); await second;
    old.resolve(reply({ filter: 'old' })); await first;
    assert.equal(loader.states.overview.data.filter, 'new');
    assert.equal(loader.states.overview.loading, false);
    loader.dispose();
});

test('a failed refresh retains the successful report and can be retried after synchronous errors', async () => {
    let fail = false;
    const loader = createAnalyticsReportLoader({ request: () => { if (fail) throw new Error('Server busy'); return Promise.resolve(reply({ count: 1 })); } });
    await loader.load('overview', '/same'); fail = true;
    await loader.load('overview', '/same', { force: true });
    assert.equal(loader.states.overview.error, 'Server busy');
    assert.equal(loader.states.overview.data.count, 1);
    fail = false; await loader.load('overview', '/same', { force: true });
    assert.equal(loader.states.overview.error, '');
    loader.dispose();
});

test('an account change and unmount discard late responses', async () => {
    let identity = 'one'; const pending = deferred();
    const loader = createAnalyticsReportLoader({ owner: () => identity, request: () => pending.promise });
    const flight = loader.load('overview', '/same'); await tick(); identity = 'two';
    pending.resolve(reply({ private: 'one' })); await flight;
    assert.equal(loader.states.overview.data, null);
    await loader.load('overview', '/same');
    // The fixture now represents the new account request, not a cached old result.
    assert.equal(loader.states.overview.owner, 'two');
    loader.dispose();
    await loader.load('overview', '/after-unmount');
    assert.equal(loader.states.overview.path, '/same');
});

test('stale snapshots expire locally sooner and never outlive the server freshness bound', async () => {
    let clock = 0; let calls = 0;
    const loader = createAnalyticsReportLoader({ now: () => clock, request: async () => { calls++; return { data: {}, meta: { report_stale: true, report_generated_at: new Date(0).toISOString() } }; } });
    await loader.load('overview', '/same'); clock = 4_000; await loader.load('overview', '/same'); assert.equal(calls, 1);
    clock = 5_001; await loader.load('overview', '/same'); assert.equal(calls, 2);
    clock = 300_001; await loader.load('overview', '/same'); assert.equal(calls, 3);
    loader.dispose();
});


test('an unresponsive request ends loading without an automatic retry loop', async () => {
    let calls = 0; let signal;
    const loader = createAnalyticsReportLoader({ timeoutMs: 10, request: (_, options) => { calls++; signal = options.signal; return new Promise(() => {}); } });
    await loader.load('overview', '/slow');
    assert.equal(loader.states.overview.loading, false);
    assert.match(loader.states.overview.error, /taking too long/);
    assert.equal(signal.aborted, true);
    assert.equal(calls, 1);
    loader.dispose();
});
