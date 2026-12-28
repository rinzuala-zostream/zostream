import { reactive } from 'vue';

// Scoped to one mounted analytics page: no customer data survives a sign-out.
export function createAnalyticsReportLoader({ request, owner = () => '', now = Date.now, timeoutMs = 90_000 }) {
    const states = reactive({});
    const flights = new Map();
    const cache = new Map();
    let mounted = true;
    function stateFor(name) {
        if (!states[name]) states[name] = { data: null, meta: {}, loading: false, error: '', path: '', owner: null, version: 0 };
        return states[name];
    }

    function load(name, path, { force = false, withMeta = true } = {}) {
        if (!mounted) return Promise.resolve();
        const state = stateFor(name);
        const identity = owner();
        const key = JSON.stringify([identity, path, withMeta]);
        if (flights.get(name)?.key === key) return flights.get(name).promise;
        flights.get(name)?.controller.abort();
        const version = ++state.version;
        if (state.path !== path || state.owner !== identity) { state.data = null; state.meta = {}; }
        state.path = path; state.owner = identity;
        state.error = '';
        const saved = cache.get(key);
        const age = saved ? now() - saved.savedAt : Infinity;
        const maxAge = saved?.meta?.report_stale ? 5_000 : 60_000;
        const generatedAt = Date.parse(saved?.meta?.report_generated_at || '');
        if (!force && saved && age < maxAge && (!Number.isFinite(generatedAt) || now() - generatedAt < 300_000)) {
            state.data = saved.data; state.meta = saved.meta; state.loading = false;
            return Promise.resolve(state.data);
        }
        state.loading = true;
        const controller = new AbortController();
        const flight = { key, controller };
        const current = () => mounted && state.version === version && owner() === identity;
        flight.promise = (async () => {
            try {
                // Install the flight before calling even a synchronous test/transport.
                await Promise.resolve();
                if (!current() || controller.signal.aborted) return;
                const cancelled = new Promise((_, reject) => {
                    flight.onAbort = () => reject(flight.timedOut
                        ? Object.assign(new Error('This report is taking too long. Please try again.'), { name: 'TimeoutError' })
                        : new DOMException('Request cancelled', 'AbortError'));
                    controller.signal.addEventListener('abort', flight.onAbort, { once: true });
                    flight.timer = setTimeout(() => { flight.timedOut = true; controller.abort(); }, timeoutMs);
                });
                const response = await Promise.race([request(path, { cache: 'no-store', signal: controller.signal, withMeta }), cancelled]);
                if (!current()) return;
                if (withMeta && response?.data == null) throw new Error('This report returned an incomplete response. Please try again.');
                const data = withMeta ? response.data : response;
                const meta = withMeta ? response.meta || {} : {};
                state.data = data; state.meta = meta;
                cache.delete(key);
                cache.set(key, { data, meta, savedAt: now() });
                if (cache.size > 24) cache.delete(cache.keys().next().value);
                return data;
            } catch (error) {
                if (current() && error.name !== 'AbortError') {
                    state.error = error.message;
                    if (error.code === 'REPORT_REFRESHING' || error.status === 429) {
                        state.error += ` Try again in ${Number(error.retryAfter) || 5} seconds.`;
                    }
                }
            } finally {
                clearTimeout(flight.timer);
                if (flight.onAbort) controller.signal.removeEventListener('abort', flight.onAbort);
                if (current()) state.loading = false;
                if (flights.get(name) === flight) flights.delete(name);
            }
        })();
        flights.set(name, flight);
        return flight.promise;
    }
    function dispose() {
        mounted = false;
        for (const flight of flights.values()) flight.controller.abort();
        flights.clear(); cache.clear();
    }
    return { states, stateFor, load, dispose };
}
