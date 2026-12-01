<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { runRequestBatch } from '../lib/requestBatch';
import { notify } from '../lib/feedback';
import UserLookup from '../components/UserLookup.vue';
import ArtworkUpload from '../components/ArtworkUpload.vue';
import PageHeader from '../components/PageHeader.vue';
import StatusPanel from '../components/StatusPanel.vue';
import SubscriptionCreateForm from '../components/SubscriptionCreateForm.vue';
import { api, queryString } from '../lib/api';
import { normalizeForSubmit, resources } from '../lib/resources';
import { deviceTypes, deviceTypeLabel, optionLabel } from '../lib/platforms';
import { loadSubscriptionPlans } from '../lib/subscription-plans';

const props = defineProps({ embedded: Boolean, resourceKey: String, recordId: [String, Number], formId: String, initialRecord: { type: Object, default: null }, initialLinks: { type: Object, default: null } });
const emit = defineEmits(['saved', 'saving', 'loading', 'ready', 'error']);
const route = useRoute(); const router = useRouter();
const key = computed(() => props.resourceKey || route.params.resource);
const recordId = computed(() => props.recordId ?? route.params.id); const resource = computed(() => resources[key.value]);
const listTarget = computed(() => (['movies', 'seasons', 'episodes'].includes(key.value) || (['users', 'subscriptions'].includes(key.value) && route.query.user))
    ? { path: `/manage/${key.value}`, query: route.query }
    : `/manage/${key.value}`);
const editing = computed(() => recordId.value && recordId.value !== 'new');
const creatingSubscription = computed(() => key.value === 'subscriptions' && !editing.value);
const editingSubscription = computed(() => key.value === 'subscriptions' && editing.value);
const deviceOnly = ref(false);
const selectedDeviceType = ref('');
const visibleFields = computed(() => {
    const fields = resource.value?.fields || [];
    if (!editingSubscription.value) return fields.filter(field => !(key.value === 'legal' && field.name === 'sections'));
    return fields.filter(field => ['user_id', 'plan_id', 'start_at', 'end_at', 'renewed_by', 'is_active'].includes(field.name)
        && !(deviceOnly.value && field.name === 'plan_id'))
        .map(field => field.name === 'user_id' ? { ...field, readOnly: true } : field);
});
const switchingPlan = computed(() => editingSubscription.value && currentRecord.value
    && (deviceOnly.value
        ? selectedDeviceType.value && selectedDeviceType.value !== currentRecord.value.plan?.device_type
        : String(model.plan_id) !== String(currentRecord.value.plan_id)));

const model = reactive({}); const loading = ref(false); const saving = ref(false); const error = ref(''); const notice = ref('');
const relationQuery = ref(''); const relationBusy = ref(false); const relationResults = ref([]); const plans = ref([]);
const existingFeatures = ref([]); const existingOptions = ref([]); let relationTimer; let relationController; let relationVersion = 0;
const legalSections = ref([{ heading: '', body: '' }]);
const files = reactive({});
const seasonEpisodes = ref([]); const episodeIncrease = ref(0);
const currentRecord = ref(null);
const editorReady = computed(() => !loading.value && (!editing.value || currentRecord.value !== null));
const episodePpvOpen = ref(false);
const sectionState = reactive({});
const openMultiSelect = ref('');

const editorSections = computed(() => (resource.value?.sections || []).map(section => ({
    ...section,
    fields: section.fieldNames.map(name => resource.value.fields.find(field => field.name === name)).filter(Boolean),
})));

function valueData(response) {
    const value = response?.data ?? response;
    return value?.data ?? value ?? {};
}
function storedDateInputValue(value, includeTime = false) {
    if (value == null || value === '') return '';
    const text = String(value).trim();
    const iso = text.match(/^(\d{4}-\d{2}-\d{2})(?:[T\s](\d{2}:\d{2}(?::\d{2})?))?/);
    if (iso) return includeTime && iso[2] ? `${iso[1]}T${iso[2].slice(0, 5)}` : iso[1];
    const parsed = Date.parse(text);
    if (Number.isNaN(parsed)) return text;
    const date = new Date(parsed);
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    const hours = String(date.getHours()).padStart(2, '0');
    const minutes = String(date.getMinutes()).padStart(2, '0');
    return includeTime ? `${year}-${month}-${day}T${hours}:${minutes}` : `${year}-${month}-${day}`;
}
function setUpload(name, file) {
    if (file) files[name] = file;
    else delete files[name];
}
function init() {
    relationVersion++; clearTimeout(relationTimer); relationController?.abort();
    deviceOnly.value = false; selectedDeviceType.value = '';
    Object.keys(model).forEach(name => delete model[name]); Object.keys(files).forEach(name => delete files[name]);
    resource.value?.fields.forEach(field => { model[field.name] = field.default ?? (field.type === 'checkbox' ? false : ''); });
    if (key.value === 'subscriptions' && !editing.value) model.plan_id = [];
    Object.keys(sectionState).forEach(name => delete sectionState[name]);
    (resource.value?.sections || []).forEach(section => { sectionState[section.id] = Boolean(section.defaultOpen); });
    openMultiSelect.value = '';
    currentRecord.value = null; existingFeatures.value = []; existingOptions.value = []; seasonEpisodes.value = []; episodeIncrease.value = 0; episodePpvOpen.value = false; legalSections.value = [{ heading: '', body: '' }]; relationResults.value = []; relationQuery.value = ''; error.value = ''; notice.value = '';
}
function toggleSection(sectionId) {
    sectionState[sectionId] = !sectionState[sectionId];
}
function fieldVisible(field) {
    return !field.visibleWhen || Boolean(model[field.visibleWhen]);
}
function selectedValues(field) {
    return String(model[field.name] || '').split(',').map(value => value.trim()).filter(Boolean);
}
function isSelected(field, option) {
    return selectedValues(field).some(value => value.toLowerCase() === String(option).toLowerCase());
}
function toggleMultiValue(field, option) {
    const values = selectedValues(field);
    const existingIndex = values.findIndex(value => value.toLowerCase() === String(option).toLowerCase());
    if (existingIndex >= 0) values.splice(existingIndex, 1); else values.push(option);
    model[field.name] = values.join(', ');
}
function fill(record) {
    resource.value.fields.forEach(field => {
        const value = record[field.name];
        if (field.type === 'lines') {
            const rows = key.value === 'polls' ? (record.options || []) : (record.features || []);
            model[field.name] = rows.map(row => typeof row === 'string' ? row : row.option_text || row.feature || '').filter(Boolean).join('\n');
        } else if (field.type === 'json') model[field.name] = JSON.stringify(value || [], null, 2);
        else if (field.type === 'date' && value) model[field.name] = storedDateInputValue(value);
        else if (field.type === 'datetime-local' && value) model[field.name] = storedDateInputValue(value, true);
        else if (value != null) model[field.name] = value;
    });
}
let loadVersion = 0;
async function load() {
    const current = ++loadVersion;
    init(); loading.value = true;
    const kind = key.value; const id = recordId.value; const isEditing = Boolean(editing.value);
    try {
        const planRequest = kind === 'subscriptions' ? loadSubscriptionPlans(api) : Promise.resolve([]);
        if (!isEditing) { const rows = await planRequest; if (current === loadVersion) plans.value = rows; return; }
        let endpoint = `${resource.value.endpoint}/${encodeURIComponent(id)}`;
        if (kind === 'seasons') endpoint = `/catalog/seasons/${encodeURIComponent(id)}`;
        if (kind === 'episodes') endpoint = `/catalog/episodes/${encodeURIComponent(id)}`;
        const seed = kind === 'movies' && String(props.initialRecord?.id) === String(id) ? { ...props.initialRecord } : null;
        let linkRequest = Promise.resolve({});
        if (['movies', 'episodes'].includes(kind)) {
            linkRequest = seed && props.initialLinks !== null
                ? Promise.resolve({ links: props.initialLinks })
                : api(`/admin/catalog/items/${encodeURIComponent(id)}/links?type=${kind === 'movies' ? 'movie' : 'episode'}`).catch(reason => {
                    if (kind === 'movies' && reason.status === 404) return {};
                    throw reason;
                });
        }
        const [response, linkResponse, planRows, featureResponse] = await Promise.all([
            seed || api(endpoint), linkRequest, planRequest,
            kind === 'plans' ? api(`/admin/plans/${encodeURIComponent(id)}/features`) : {},
        ]);
        if (current !== loadVersion) return;
        plans.value = planRows;
        const record = valueData(response); const linkData = valueData(linkResponse);
        if (kind === 'movies') Object.assign(record, linkData.links || {});
        currentRecord.value = record; fill(record);
        if (['movies', 'seasons', 'episodes'].includes(kind)) {
            const base = Number(model.ppv_amount ?? model.amount ?? 0);
            model.ppv_gst_amount = base > 0 ? Number(((Number(model.ppv_gst_amount || 0) / base) * 100).toFixed(2)) : 0;
        }
        if (editingSubscription.value) selectedDeviceType.value = record.plan?.device_type || '';
        if (kind === 'seasons') seasonEpisodes.value = (record.episodes || []).map(episode => ({ id: episode.id, title: episode.title || `Episode ${episode.episode_number}`, isPayPerView: Boolean(episode.isPayPerView), amount: Number(episode.amount || 0), ppv_gst_enabled: Boolean(episode.ppv_gst_enabled), ppv_gst_amount: episode.amount > 0 ? Number(((Number(episode.ppv_gst_amount || 0) / Number(episode.amount)) * 100).toFixed(2)) : 0, ppv_platform_fee_enabled: Boolean(episode.ppv_platform_fee_enabled), ppv_platform_fee_amount: Number(episode.ppv_platform_fee_amount || 0), ppv_share_enabled: Boolean(episode.ppv_share_enabled), ppv_zostream_share_percent: Number(episode.ppv_zostream_share_percent || 0), ppv_owner_share_percent: Number(episode.ppv_owner_share_percent || 0) }));
        if (kind === 'legal') legalSections.value = record.sections?.length ? record.sections.map(section => ({ ...section })) : [{ heading: '', body: '' }];
        if (kind === 'plans') {
            existingFeatures.value = valueData(featureResponse).features || record.features || [];
            model.features = existingFeatures.value.map(row => row.feature).filter(Boolean).join('\n');
            model.ppv_discount = existingFeatures.value[0]?.ppv_discount ?? '';
        }
        if (kind === 'polls') existingOptions.value = record.options || [];
        if (kind === 'episodes') {
            const first = (Array.isArray(linkData) ? linkData : linkData.links || linkData.data || [])[0];
            if (first) { model.url = first.url || ''; model.type = first.type || 'DASH'; model.quality = first.quality || 'HD'; }
            model.movie_id ||= record.season?.movie_id || record.season?.movie?.num || '';
        }
    } catch (reason) { if (current === loadVersion) error.value = reason.message; }
    finally { if (current === loadVersion) loading.value = false; }
}
onBeforeUnmount(() => { loadVersion++; relationVersion++; clearTimeout(relationTimer); relationController?.abort(); });
const relationContext = computed(() => {
    if (!editing.value || !['seasons', 'episodes'].includes(key.value)) return null;
    const record = currentRecord.value || {};
    if (key.value === 'seasons') {
        const movieTitle = record.movie?.title || record.movie_title || (model.movie_id ? `Movie ${model.movie_id}` : 'Unknown movie');
        return {
            eyebrow: 'Currently editing season',
            title: model.title || `Season ${model.season_number || ''}`.trim() || record.id,
            subtitle: movieTitle,
            facts: [
                model.season_number ? `Season ${model.season_number}` : '',
                model.status || '',
                record.id ? `ID ${record.id}` : ''
            ].filter(Boolean)
        };
    }
    const season = record.season || {};
    const movieTitle = season.movie?.title || record.movie_title || (model.movie_id ? `Movie ${model.movie_id}` : '');
    const seasonTitle = season.title || record.season_title || model.season_id || '';
    return {
        eyebrow: 'Currently editing episode',
        title: model.title || `Episode ${model.episode_number || ''}`.trim() || record.id,
        subtitle: [movieTitle, seasonTitle].filter(Boolean).join(' · ') || 'Season not loaded',
        facts: [
            model.episode_number ? `Episode ${model.episode_number}` : '',
            model.status || '',
            record.id ? `ID ${record.id}` : ''
        ].filter(Boolean)
    };
});
const relationSearchLabel = computed(() => {
    if (key.value === 'subscriptions') return 'Find user by username, name, phone, email or UID';
    if (key.value === 'banners') return 'Find a movie or series by title';
    if (editing.value && key.value === 'seasons') return 'Change movie by movie title';
    if (editing.value && key.value === 'episodes') return 'Change season by movie title';
    return 'Find movie / season by movie title';
});
const plansByDevice = computed(() => {
    const groups = {};
    plans.value.forEach(plan => {
        const deviceType = String(plan.device_type || 'other').toLowerCase();
        groups[deviceType] ||= [];
        groups[deviceType].push(plan);
    });
    return Object.entries(groups).sort(([left], [right]) => left.localeCompare(right));
});
const episodePpvSelectedCount = computed(() => seasonEpisodes.value.filter(episode => episode.isPayPerView).length);
const episodePpvTotal = computed(() => seasonEpisodes.value.reduce((total, episode) => total + (episode.isPayPerView ? Number(episode.amount || 0) : 0), 0));
function toggleSubscriptionPlan(planId) {
    const id = String(planId);
    const selected = Array.isArray(model.plan_id) ? model.plan_id.map(String) : [];
    model.plan_id = selected.includes(id)
        ? selected.filter(value => value !== id)
        : [...selected, id];
}
function isSubscriptionPlanSelected(planId) {
    const selected = Array.isArray(model.plan_id) ? model.plan_id.map(String) : [String(model.plan_id || '')];
    return selected.includes(String(planId));
}
function queueRelationSearch() {
    clearTimeout(relationTimer); relationVersion++; relationController?.abort(); relationResults.value = []; relationBusy.value = false;
    relationTimer = setTimeout(searchRelations, 300);
}
async function searchRelations() {
    const query = relationQuery.value.trim(); if (query.length < 2) { relationResults.value = []; return; }
    const current = ++relationVersion; relationController?.abort(); const controller = new AbortController(); relationController = controller;
    relationBusy.value = true; error.value = '';
    let result = [];
    try {
        if (key.value === 'subscriptions') {
            const data = valueData(await api(`/admin/users-search${queryString({ q: query, per_page: 20, lookup: 1 })}`, { signal: controller.signal }));
            result = Array.isArray(data) ? data : data.data || [];
        } else if (key.value === 'banners') {
            const data = valueData(await api(`/admin/catalog/items/search${queryString({ q: query, limit: 20 })}`, { signal: controller.signal }));
            result = Array.isArray(data) ? data : data.data || [];
        } else {
            const movies = valueData(await api(`/admin/catalog/seasons/search${queryString({ q: query, limit: 20 })}`, { signal: controller.signal }));
            result = (Array.isArray(movies) ? movies : []).flatMap(movie => {
                if (key.value === 'seasons') return [{ type: 'movie', id: movie.num || movie.id, label: movie.title }];
                return (movie.seasons || []).map(season => ({ type: 'season', id: season.id, movieId: movie.num || movie.id, label: `${movie.title} · Season ${season.season_number}` }));
            });
        }
        if (current === relationVersion) relationResults.value = result;
    } catch (reason) { if (current === relationVersion && reason.name !== 'AbortError') error.value = reason.message; }
    finally { if (current === relationVersion) relationBusy.value = false; }
}
function selectRelation(item) {
    if (key.value === 'subscriptions') model.user_id = item.uid || item.auth_phone;
    if (key.value === 'seasons') model.movie_id = item.id;
    if (key.value === 'episodes') { model.season_id = item.id; model.movie_id = item.movieId; }
    if (key.value === 'banners') {
        const movieCover = item.cover_img || item.poster || '';
        model.target_id = item.id || item.num;
        model.target_type = item.isSeason ? 'series' : 'movie';
        model.type = 'movie';
        if (movieCover) model.thumbnail_url = movieCover;
        if (item.description) model.description = item.description;
        if (!String(model.title || '').trim()) model.title = item.title || '';
    }
    relationQuery.value = item.label || item.title || item.name || item.uid || item.auth_phone; relationResults.value = [];
}
function relationResultSubtitle(item) {
    if (key.value === 'banners') {
        const kind = item.isSeason ? 'Series' : 'Movie';
        return `${kind} · ${item.genre || item.status || `ID ${item.id || item.num}`}`;
    }

    return item.auth_phone || item.mail || item.id;
}
function splitSeasonAmount() {
    const selected = seasonEpisodes.value.filter(episode => episode.isPayPerView); if (!selected.length) return;
    const base = Number(model.amount || 0) / selected.length; const value = base + (base * Number(episodeIncrease.value || 0) / 100);
    selected.forEach(episode => { episode.amount = Math.round(value * 100) / 100; });
}
function openEpisodePpv() {
    episodePpvOpen.value = true;
}
async function saveEpisodePpv() {
    await save();
    if (!error.value) episodePpvOpen.value = false;
}
async function syncPlanFeatures(planId, names, discount) {
    for (let index = 0; index < names.length; index++) {
        const payload = { feature: names[index], ppv_discount: Number(discount || 0), sort_order: index + 1, is_active: true };
        const current = existingFeatures.value[index];
        if (!current || current.feature !== payload.feature || Number(current.ppv_discount || 0) !== payload.ppv_discount || Number(current.sort_order) !== payload.sort_order || ![true, 1, '1'].includes(current.is_active)) {
            await api(current?.id ? `/admin/plan-features/${current.id}` : `/admin/plans/${planId}/features`, { method: current?.id ? 'PUT' : 'POST', body: payload });
        }
    }
    for (const removed of existingFeatures.value.slice(names.length)) await api(`/admin/plan-features/${removed.id}`, { method: 'DELETE' });
}
async function syncPollOptions(pollId, rows) {
    for (let index = 0; index < rows.length; index++) {
        const payload = { option_text: rows[index].option_text, sort_order: index };
        const current = existingOptions.value[index];
        if (!current || current.option_text !== payload.option_text || Number(current.sort_order) !== index) {
            await api(current?.id ? `/admin/poll-options/${current.id}` : `/admin/polls/${pollId}/options`, { method: current?.id ? 'PUT' : 'POST', body: payload });
        }
    }
    for (const removed of existingOptions.value.slice(rows.length)) await api(`/admin/poll-options/${removed.id}`, { method: 'DELETE' });
}
async function save() {
    if (saving.value || !editorReady.value) return;
    saving.value = true; error.value = ''; notice.value = '';
    try {
        if (key.value === 'seasons' && editing.value && model.isPayPerView) {
        }
        if (key.value === 'legal') model.sections = JSON.stringify(legalSections.value);
        const payload = normalizeForSubmit(key.value, model);
        if (['movies', 'seasons', 'episodes'].includes(key.value)) {
            if (payload.ppv_share_enabled) payload.ppv_owner_share_percent = Math.max(0, 100 - Number(payload.ppv_zostream_share_percent || 0));
            if (payload.ppv_gst_enabled) payload.ppv_gst_amount = Number(((Number(payload[key.value === 'movies' ? 'ppv_amount' : 'amount'] || 0) * Number(payload.ppv_gst_amount || 0)) / 100).toFixed(2));
        }
        if (editingSubscription.value) {
            const editable = new Set(['plan_id', 'start_at', 'end_at', 'is_active', 'renewed_by']);
            Object.keys(payload).forEach(name => { if (!editable.has(name)) delete payload[name]; });
            if (deviceOnly.value) {
                if (!deviceTypes.some(device => device.value === selectedDeviceType.value)) throw new Error('Choose one device type.');
                delete payload.plan_id;
                payload.device_type = selectedDeviceType.value;
            }
            for (const date of ['start_at', 'end_at']) {
                if (payload[date] === storedDateInputValue(currentRecord.value?.[date])) delete payload[date];
            }
        }
        if (key.value === 'legal' && (!payload.sections?.length || payload.sections.some(section => !section.heading?.trim() || !section.body?.trim()))) throw new Error('Every legal section needs a heading and content.');
        if (payload.start_at && payload.end_at && new Date(payload.end_at) < new Date(payload.start_at)) throw new Error('End date cannot be earlier than start date.');
        if (['movies', 'seasons', 'episodes'].includes(key.value) && payload.isPayPerView && payload.ppv_share_enabled) {
            const zoShare = Number(payload.ppv_zostream_share_percent);
            const ownerShare = 100 - zoShare;
            if (!Number.isFinite(zoShare) || !Number.isFinite(ownerShare) || Math.abs(zoShare + ownerShare - 100) > 0.01) {
                throw new Error('Zo Stream and content owner share percentages must total 100%.');
            }
        }
        if (['movies', 'seasons', 'episodes'].includes(key.value) && payload.isPayPerView && payload.ppv_gst_enabled
            && (Number(model.ppv_gst_amount) < 0 || Number(model.ppv_gst_amount) > 100)) throw new Error('GST rate must be between 0% and 100%.');
        let planFeatures = []; let discount = 0;
        if (key.value === 'plans') { planFeatures = payload.features || []; discount = payload.ppv_discount; delete payload.features; delete payload.ppv_discount; }
        const pollOptions = key.value === 'polls' ? payload.options || [] : [];
        if (key.value === 'polls' && pollOptions.length < 2) throw new Error('A poll must have at least 2 options.');
        if (editing.value && key.value === 'polls') delete payload.options;
        if (key.value === 'subscriptions' && !editing.value) {
            const planIds = Array.isArray(model.plan_id) ? model.plan_id : [model.plan_id].filter(Boolean);
            if (!planIds.length) throw new Error('Choose at least one plan.');
            for (const planId of planIds) {
                await api(resource.value.createEndpoint, { method: 'POST', body: { ...payload, plan_id: planId, transaction_id: planIds.length > 1 && payload.transaction_id ? `${payload.transaction_id}-${planId}` : payload.transaction_id } });
            }
            notice.value = `${planIds.length} subscription${planIds.length === 1 ? '' : 's'} created with payment history.`;
            notify(notice.value, 'success');
            if (props.embedded) emit('saved'); else router.push(listTarget.value); return;
        }
        const endpoint = editing.value ? `${resource.value.endpoint}/${encodeURIComponent(recordId.value)}` : (resource.value.createEndpoint || resource.value.endpoint);
        let requestBody = payload; let method = editing.value ? 'PUT' : 'POST';
        if (Object.keys(files).length) {
            requestBody = new FormData();
            Object.entries(payload).forEach(([name, value]) => requestBody.append(name, typeof value === 'boolean' ? (value ? '1' : '0') : typeof value === 'object' ? JSON.stringify(value) : value == null ? '' : String(value)));
            Object.entries(files).forEach(([name, file]) => requestBody.set(name, file));
            if (editing.value) { requestBody.set('_method', 'PUT'); method = 'POST'; }
        }
        const response = await api(endpoint, { method, body: requestBody });
        const saved = valueData(response); const id = recordId.value || saved.id || saved.num;
        if (key.value === 'seasons' && editing.value && payload.isPayPerView) {
            const originalEpisodes = new Map((currentRecord.value.episodes || []).map(episode => [String(episode.id), episode]));
            const changed = seasonEpisodes.value.filter(episode => {
                const original = originalEpisodes.get(String(episode.id));
                return !original || Boolean(original.isPayPerView) !== episode.isPayPerView
                    || (episode.isPayPerView && ['amount', 'ppv_gst_enabled', 'ppv_gst_amount', 'ppv_platform_fee_enabled', 'ppv_platform_fee_amount', 'ppv_share_enabled', 'ppv_zostream_share_percent', 'ppv_owner_share_percent'].some(field => String(original[field] ?? '') !== String(episode[field] ?? '')));
            });
            await runRequestBatch(changed.map(episode => () => api(`/admin/catalog/episodes/${episode.id}`, { method: 'PUT', body: {
                isPayPerView: episode.isPayPerView,
                amount: episode.isPayPerView ? Number(episode.amount || 0) : 0,
                ppv_gst_enabled: episode.isPayPerView && episode.ppv_gst_enabled,
                ppv_gst_amount: episode.isPayPerView && episode.ppv_gst_enabled ? Number(((Number(episode.amount || 0) * Number(episode.ppv_gst_amount || 0)) / 100).toFixed(2)) : 0,
                ppv_platform_fee_enabled: episode.isPayPerView && episode.ppv_platform_fee_enabled,
                ppv_platform_fee_amount: episode.isPayPerView && episode.ppv_platform_fee_enabled ? Number(episode.ppv_platform_fee_amount || 0) : 0,
                ppv_share_enabled: episode.isPayPerView && episode.ppv_share_enabled,
                ppv_zostream_share_percent: episode.isPayPerView && episode.ppv_share_enabled ? Number(episode.ppv_zostream_share_percent || 0) : null,
                ppv_owner_share_percent: episode.isPayPerView && episode.ppv_share_enabled ? Math.max(0, 100 - Number(episode.ppv_zostream_share_percent || 0)) : null,
            } })));
        }
        if (key.value === 'plans') await syncPlanFeatures(id, planFeatures, discount);
        if (key.value === 'polls' && editing.value) await syncPollOptions(id, pollOptions);
        notice.value = `${resource.value.singular} saved successfully.`;
        notify(notice.value, 'success');
        if (props.embedded) emit('saved', saved);
        else if (key.value === 'movies' && !editing.value && saved.id) router.push({ path: '/manage/movies', query: { movie: saved.id } });
        else router.push(listTarget.value);
    } catch (reason) { error.value = reason.message; }
    finally { saving.value = false; }
}
watch(() => [key.value, recordId.value], load);
watch(error, value => { if (value) emit('error', value); }, { flush: 'post' });
watch(editorReady, value => emit('ready', value), { immediate: true, flush: 'sync' });
watch(saving, value => emit('saving', value), { flush: 'sync' });
watch(loading, value => emit('loading', value), { flush: 'sync' });
watch([episodeIncrease, () => model.amount], () => {
    if (episodePpvOpen.value) splitSeasonAmount();
});
onMounted(load);
</script>

<template>
    <div v-if="resource" class="admin-page" :class="{ narrow: !creatingSubscription }">
        <PageHeader v-if="!embedded" :eyebrow="creatingSubscription ? 'Subscriber management' : editing ? 'Edit record' : 'New record'" :title="`${editing ? 'Update' : 'Add'} ${resource.singular}`" :description="creatingSubscription ? 'Set up access, choose plans and record a payment in one place.' : 'Admin3-compatible workflow with validated relationships and nested records.'" :back="listTarget" />
        <StatusPanel tone="success" :message="notice" /><StatusPanel tone="error" :message="error" />
        <div v-if="loading" class="admin-loading">Loading record…</div>
        <SubscriptionCreateForm v-else-if="creatingSubscription" :model="model" :plans="plans" :saving="saving" @save="save" />
        <form v-else-if="!editing || currentRecord" :id="formId" :inert="saving" class="admin-editor admin-panel" @submit.prevent="save">
            <section v-if="editingSubscription" class="admin-current-record-section">
                <h2>{{ switchingPlan ? (deviceOnly ? 'Switch subscription device' : 'Switch subscription plan') : 'Subscription access' }}</h2>
                <p>Switching keeps the existing start and expiry dates unless you edit them below. It does not charge the user or change payment history.</p>
                <p v-if="switchingPlan">Saving stops current subscription playback and resets shared access for the selected device category. When changing categories, old devices lose this subscription binding. The existing owner can use the new category; if no device is registered there, sign in on that device first. Blocked devices stay blocked.</p>
            </section>
            <div v-if="editingSubscription" class="admin-form-grid">
                <label class="check subscription-device-switch"><input v-model="deviceOnly" type="checkbox" role="switch" :aria-checked="deviceOnly"><span>Choose device only</span></label>
                <label v-if="deviceOnly"><span>Device *</span><select v-model="selectedDeviceType" required><option value="">Choose a device…</option><option v-for="device in deviceTypes" :key="device.value" :value="device.value">{{ device.label }}</option></select><small>Choose one device. Start and expiry dates stay the same unless edited below.</small></label>
            </div>
            <section v-if="relationContext" class="admin-current-record-section">
                <article class="admin-current-record">
                    <p>{{ relationContext.eyebrow }}</p>
                    <h2>{{ relationContext.title }}</h2>
                    <span>{{ relationContext.subtitle }}</span>
                    <div><b v-for="fact in relationContext.facts" :key="fact">{{ fact }}</b></div>
                </article>
            </section>
            <section v-if="['subscriptions','seasons','episodes','banners'].includes(key) && !editingSubscription" class="admin-relation-picker">
                <label><span>{{ relationSearchLabel }}</span><input v-model="relationQuery" type="search" :placeholder="relationContext ? 'Search only if you want to change this link…' : 'Type at least 2 characters…'" @input="queueRelationSearch"></label>
                <small v-if="relationBusy">Searching…</small>
                <div v-if="relationResults.length" class="admin-relation-results"><button v-for="item in relationResults" :key="item.id || item.uid || item.num" type="button" @click="selectRelation(item)"><b>{{ item.label || item.title || item.name || item.uid }}</b><span>{{ relationResultSubtitle(item) }}</span></button></div>
            </section>
            <div v-if="editorSections.length" class="admin-editor-sections">
                <section v-for="section in editorSections" :key="section.id" class="admin-editor-section" :class="[{open:sectionState[section.id]}, {'ppv-pricing-section':section.id==='ppv'}]">
                    <button type="button" class="admin-editor-section-toggle" :aria-expanded="sectionState[section.id]" @click="toggleSection(section.id)">
                        <span><small>{{ section.fields.length }} fields</small><b>{{ section.label }}</b></span><i>⌄</i>
                    </button>
                    <div v-show="sectionState[section.id]" class="admin-form-grid admin-section-grid">
                        <p v-if="section.id==='ppv'" class="ppv-pricing-intro">Set the rental price, then add any customer fees or revenue sharing that apply.</p>
                        <div v-for="field in section.fields" v-show="fieldVisible(field)" :key="field.name" class="admin-field" :class="[{wide:field.wide,check:field.type==='checkbox'}, `ppv-field-${field.name}`]">
                            <label v-if="field.type==='checkbox'" class="admin-check-field"><input v-model="model[field.name]" type="checkbox"><span>{{field.label}}<small v-if="field.help">{{ field.help }}</small></span></label>
                            <template v-else><span>{{field.label}} <b v-if="field.required">*</b></span>
                                <textarea v-if="field.type==='textarea'" v-model="model[field.name]" :required="field.required" :placeholder="field.placeholder" />
                                <div v-else-if="field.type==='multiselect'" class="admin-multi-select">
                                    <button type="button" @click="openMultiSelect = openMultiSelect === field.name ? '' : field.name"><span>{{ selectedValues(field).length ? `${selectedValues(field).length} selected` : 'Select genres…' }}</span><i>⌄</i></button>
                                    <div v-if="selectedValues(field).length" class="admin-multi-tags"><button v-for="value in selectedValues(field)" :key="value" type="button" @click="toggleMultiValue(field,value)">{{ value }} ×</button></div>
                                    <div v-if="openMultiSelect === field.name" class="admin-multi-options">
                                        <button v-for="option in field.options" :key="option" type="button" :class="{selected:isSelected(field,option)}" :aria-pressed="isSelected(field,option)" @click="toggleMultiValue(field,option)"><i>{{ isSelected(field,option) ? '✓' : '' }}</i><span>{{ option }}</span></button>
                                    </div>
                                </div>
                                <select v-else-if="field.type==='select'" v-model="model[field.name]" :required="field.required"><option value="">Choose…</option><option v-for="option in field.options" :key="option" :value="option">{{ optionLabel(field, option) }}</option></select>
                                <ArtworkUpload v-else-if="field.upload" v-model="model[field.name]" :field="field" :file="files[field.name]" @file-change="setUpload(field.name, $event)" />
                                <UserLookup v-else-if="field.relation === 'user' && !field.readOnly" v-model="model[field.name]" :required="field.required" :disabled="saving" />
                                <input v-else v-model="model[field.name]" :type="field.type" :readonly="field.readOnly" :required="field.required" :placeholder="field.placeholder" :step="field.type==='number'?'any':undefined" :min="field.min" :max="field.max">
                                <small v-if="field.name==='ppv_zostream_share_percent'" class="ppv-share-hint">Content owner receives the remaining {{ Math.max(0, 100 - Number(model.ppv_zostream_share_percent || 0)) }}%.</small>
                            </template>
                        </div>
                    </div>
                </section>
            </div>
            <div v-else class="admin-form-grid">
                <label v-for="field in visibleFields" v-show="fieldVisible(field)" :key="field.name" :class="{wide:field.wide,check:field.type==='checkbox'}">
                    <template v-if="field.type==='checkbox'"><input v-model="model[field.name]" type="checkbox"><span>{{field.label}}<small v-if="field.help">{{ field.help }}</small></span></template>
                    <template v-else><span>{{field.label}} <b v-if="field.required">*</b></span>
                        <textarea v-if="['textarea','lines','json'].includes(field.type)" v-model="model[field.name]" :required="field.required" :placeholder="field.type==='lines'?'First item\nSecond item':field.placeholder" />
                        <div v-else-if="field.relation === 'plan' && key === 'subscriptions' && !editing" class="admin-plan-picker">
                            <section v-for="[deviceType, devicePlans] in plansByDevice" :key="deviceType">
                                <header>{{ deviceTypeLabel(deviceType) }}</header>
                                <div v-for="plan in devicePlans" :key="plan.id" class="admin-plan-choice" :class="{selected:isSubscriptionPlanSelected(plan.id)}" @click="toggleSubscriptionPlan(plan.id)">
                                    <input :checked="isSubscriptionPlanSelected(plan.id)" type="checkbox" @click.stop @change.stop="toggleSubscriptionPlan(plan.id)">
                                    <span><b>{{ plan.name }}</b><small>₹{{ plan.price }} · {{ plan.duration_days }} days · {{ plan.quality }}</small></span>
                                </div>
                            </section>
                            <small>Select one or more plans. Start/end dates can be left blank to use each plan duration.</small>
                        </div>
                        <select v-else-if="field.relation === 'plan'" v-model="model[field.name]" :required="field.required"><option value="">Choose a plan…</option><optgroup v-for="[deviceType, devicePlans] in plansByDevice" :key="deviceType" :label="deviceTypeLabel(deviceType)"><option v-for="plan in devicePlans" :key="plan.id" :value="plan.id" :disabled="plan.is_active === false && String(plan.id) !== String(currentRecord?.plan_id)">{{ plan.name }} · {{ deviceTypeLabel(plan.device_type) }} · ₹{{ plan.price }}</option></optgroup></select>
                        <select v-else-if="field.type==='select'" v-model="model[field.name]" :required="field.required"><option value="">Choose…</option><option v-for="option in field.options" :key="option" :value="option">{{ optionLabel(field, option) }}</option></select>
                        <ArtworkUpload v-else-if="field.upload" v-model="model[field.name]" :field="field" :file="files[field.name]" @file-change="setUpload(field.name, $event)" />
                        <UserLookup v-else-if="field.relation === 'user' && !field.readOnly" v-model="model[field.name]" :required="field.required" :disabled="saving" />
                        <input v-else v-model="model[field.name]" :type="field.type" :readonly="field.readOnly" :required="field.required" :placeholder="field.placeholder" :step="field.type==='number'?'any':undefined" :min="field.min" :max="field.max">
                    </template>
                </label>
            </div>
            <section v-if="key === 'legal'" class="admin-nested-editor">
                <header><div><p>PAGE CONTENT</p><h2>Sections</h2></div><button type="button" class="admin-secondary" @click="legalSections.push({ heading: '', body: '' })">Add section</button></header>
                <article v-for="(section,index) in legalSections" :key="index"><label>Section heading<input v-model="section.heading" required></label><label>Section content<textarea v-model="section.body" required /></label><button v-if="legalSections.length > 1" type="button" class="admin-danger" @click="legalSections.splice(index,1)">Remove section</button></article>
            </section>
            <section v-if="key === 'seasons' && editing && seasonEpisodes.length" class="admin-season-ppv-panel" :class="{disabled:!model.isPayPerView}">
                <div><p>EPISODE PPV</p><h2>{{ model.isPayPerView ? 'Episode pricing' : 'Episode pricing disabled' }}</h2><span>{{ episodePpvSelectedCount }} selected · Season amount {{ Number(model.amount || 0).toLocaleString() }} · Episode total {{ episodePpvTotal.toLocaleString() }}</span></div>
                <button type="button" class="admin-secondary" :disabled="!model.isPayPerView" @click="openEpisodePpv">View episodes</button>
            </section>
            <footer v-if="!embedded"><RouterLink :to="listTarget" class="admin-secondary">Cancel</RouterLink><button class="admin-primary" :disabled="saving">{{saving?'Saving…':`${editing?'Save changes':'Create'} ${resource.singular}`}}</button></footer>
        </form>
        <button v-if="!loading && editing && !currentRecord" type="button" class="admin-secondary" @click="load">Retry record</button>
        <Teleport to=".admin-root">
            <div v-if="episodePpvOpen" class="admin-episode-ppv-backdrop" @click.self="episodePpvOpen = false">
                <section class="admin-episode-ppv-dialog">
                    <header>
                        <div><p>EPISODE PPV</p><h2>Manage episode prices</h2><span>Season amount {{ Number(model.amount || 0).toLocaleString() }} · {{ episodePpvSelectedCount }} of {{ seasonEpisodes.length }} episodes selected</span></div>
                        <button type="button" class="admin-icon-button" @click="episodePpvOpen = false">×</button>
                    </header>
                    <div class="admin-episode-ppv-tools">
                        <label><span>Increase after split (%)</span><input v-model.number="episodeIncrease" type="number" step="any" min="0"></label>
                        <button type="button" class="admin-primary" :disabled="saving" @click="saveEpisodePpv">{{ saving ? 'Saving…' : 'Save PPV settings' }}</button>
                    </div>
                    <div class="admin-episode-ppv-grid">
                        <article v-for="episode in seasonEpisodes" :key="episode.id" class="admin-episode-ppv-card" :class="{selected:episode.isPayPerView}">
                            <label class="admin-modern-check"><input v-model="episode.isPayPerView" type="checkbox" @change="splitSeasonAmount"><span><b>{{ episode.title }}</b><small>{{ episode.isPayPerView ? 'Pay per view enabled' : 'Included with season' }}</small></span></label>
                            <label class="admin-amount-field"><span>PPV base amount</span><input v-model.number="episode.amount" type="number" step="any" min="0" :disabled="!episode.isPayPerView"></label>
                            <div v-if="episode.isPayPerView" class="admin-episode-ppv-options">
                                <label><input v-model="episode.ppv_gst_enabled" type="checkbox"><span>Add GST</span></label>
                                <label v-if="episode.ppv_gst_enabled" class="admin-amount-field"><span>GST rate (%)</span><input v-model.number="episode.ppv_gst_amount" type="number" step="0.01" min="0" max="100"></label>
                                <label><input v-model="episode.ppv_platform_fee_enabled" type="checkbox"><span>Add platform fee</span></label>
                                <label v-if="episode.ppv_platform_fee_enabled" class="admin-amount-field"><span>Platform fee amount</span><input v-model.number="episode.ppv_platform_fee_amount" type="number" step="0.01" min="0"></label>
                                <label><input v-model="episode.ppv_share_enabled" type="checkbox"><span>Set revenue share</span></label>
                                <div v-if="episode.ppv_share_enabled" class="admin-episode-ppv-share"><label class="admin-amount-field"><span>Zo Stream share (%)</span><input v-model.number="episode.ppv_zostream_share_percent" type="number" step="0.01" min="0" max="100"></label><small>Content owner receives the remaining {{ Math.max(0, 100 - Number(episode.ppv_zostream_share_percent || 0)) }}%. GST and platform fee are excluded.</small></div>
                            </div>
                        </article>
                    </div>
                    <footer><span>{{ error || 'Percentage and episode selection recalculate prices automatically.' }}</span><button type="button" class="admin-secondary" :disabled="saving" @click="episodePpvOpen = false">Close</button></footer>
                </section>
            </div>
        </Teleport>
    </div>
</template>

<style scoped>
.ppv-pricing-intro { grid-column: 1 / -1; margin: 0; color: var(--a-muted); font-size: 12px; line-height: 1.5; }
:deep(.ppv-pricing-section .admin-section-grid) { gap: 12px; }
:deep(.ppv-pricing-section .admin-field) { min-width: 0; padding: 14px; border: 1px solid var(--a-line); border-radius: 12px; background: color-mix(in srgb, var(--a-bg) 68%, var(--a-panel)); }
:deep(.ppv-pricing-section .admin-field.check) { display: flex; align-items: center; min-height: 62px; }
:deep(.ppv-pricing-section .admin-field.check .admin-check-field) { width: 100%; gap: 11px; }
:deep(.ppv-pricing-section .admin-field.check .admin-check-field span) { font-weight: 650; }
:deep(.ppv-pricing-section .ppv-field-isPayPerView) { border-color: color-mix(in srgb, var(--a-cyan) 42%, var(--a-line)); background: color-mix(in srgb, var(--a-cyan) 7%, var(--a-panel)); }
:deep(.ppv-pricing-section .ppv-field-ppv_gst_enabled), :deep(.ppv-pricing-section .ppv-field-ppv_platform_fee_enabled), :deep(.ppv-pricing-section .ppv-field-ppv_share_enabled) { grid-column: 1 / -1; }
:deep(.ppv-pricing-section .admin-field:not(.check) > span) { color: var(--a-muted); font-size: 11px; }
:deep(.ppv-pricing-section .admin-field input:not([type=checkbox])) { font-variant-numeric: tabular-nums; }
.ppv-share-hint { color: var(--a-muted); font-size: 11px; line-height: 1.4; }
@media (max-width: 620px) {
    :deep(.ppv-pricing-section .admin-section-grid) { grid-template-columns: 1fr; }
    :deep(.ppv-pricing-section .ppv-field-ppv_gst_enabled), :deep(.ppv-pricing-section .ppv-field-ppv_platform_fee_enabled), :deep(.ppv-pricing-section .ppv-field-ppv_share_enabled) { grid-column: auto; }
}
.subscription-device-switch input {
    appearance: none;
    width: 40px;
    min-width: 40px;
    height: 24px;
    padding: 3px;
    border: 1px solid var(--a-line);
    border-radius: 999px;
    background: var(--a-soft);
    cursor: pointer;
}
.subscription-device-switch input::before {
    content: '';
    display: block;
    width: 16px;
    height: 16px;
    border-radius: 50%;
    background: var(--a-muted);
    transition: transform .15s;
}
.subscription-device-switch input:checked { background: var(--a-cyan); }
.subscription-device-switch input:checked::before { transform: translateX(16px); background: #fff; }
.subscription-device-switch input:focus-visible { outline: 2px solid var(--a-cyan); outline-offset: 3px; }
</style>
