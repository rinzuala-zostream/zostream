<script setup>
import AdminDate from '../components/AdminDate.vue';
import UserLookup from '../components/UserLookup.vue';
import PpvOwnerPayments from '../components/PpvOwnerPayments.vue';
import PpvPurchaseDialog from '../components/PpvPurchaseDialog.vue';
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import PageHeader from '../components/PageHeader.vue';
import StatusPanel from '../components/StatusPanel.vue';
import { api } from '../lib/api';
import { deviceTypes, deviceTypeLabel } from '../lib/platforms';

const route = useRoute();
const ownerReport = ref(null);
const detail = ref(null); const purchases = ref({ data: [], current_page: 1, last_page: 1, total: 0 });
const purchaseSummary = ref({ purchase_count: 0, total_amount: 0, currency_totals: [] });
const userIdSearch = ref(''); const deviceFilter = ref(''); const selectedPurchase = ref(null);
let purchasesVersion = 0;
const loading = ref(true); const purchaseLoading = ref(false); const error = ref(''); const purchaseError = ref('');
const typeLabel = computed(() => ({ movie: 'Movie', parent: 'Parent movie', season: 'Season', episode: 'Episode' }[route.params.type] || 'PPV item'));
const item = computed(() => detail.value?.item || {});
const publicUrl = computed(() => new URL(`/ppv/${encodeURIComponent(route.params.type)}/${encodeURIComponent(route.params.id)}`, window.location.origin).href);
const linkMessage = ref('');
async function copyPublicUrl() {
    try { await navigator.clipboard.writeText(publicUrl.value); linkMessage.value = 'Public link copied.'; }
    catch { linkMessage.value = `Copy this link: ${publicUrl.value}`; }
}
const money = (value, currency = 'INR') => new Intl.NumberFormat('en-IN', { style: 'currency', currency: currency || 'INR', maximumFractionDigits: 2 }).format(Number(value) || 0);
const totalAmountLabel = computed(() => {
    const totals = purchaseSummary.value.currency_totals || [];
    return totals.length > 1 ? 'Multiple currencies' : money(purchaseSummary.value.total_amount, totals[0]?.currency || 'INR');
});
const allTimeShareTotals = computed(() => (ownerReport.value?.all_time || []).map(row => ({
    currency: row.currency, count: row.purchase_count || 0, issueCount: row.issue_count || 0,
    totalCollected: row.collected_cents / 100,
    shareableCollected: (row.collected_cents - row.gst_cents - row.platform_fee_cents) / 100,
    zoGrossShare: row.zostream_gross_cents / 100, subscriptionDiscount: row.discount_cents / 100,
    priceAdjustment: (row.price_adjustment_cents || 0) / 100, zoShare: row.zostream_cents / 100, ownerShare: row.earned_cents / 100,
})));
async function loadPurchases(page = 1) {
    const version = ++purchasesVersion;
    purchaseLoading.value = true; purchaseError.value = '';
    try {
        const ids = (detail.value?.purchase_content_ids || []).join(',');
        const query = new URLSearchParams({ page: String(page), per_page: '20', content_ids: ids, type: String(route.params.type), id: String(route.params.id), user_id: userIdSearch.value.trim(), device_type: deviceFilter.value });
        const response = await api(`/admin/catalog/ppv/purchases?${query}`, { cache: 'no-store' });
        if (version !== purchasesVersion) return;
        purchases.value = response.data; purchaseSummary.value = response.summary || purchaseSummary.value;
    } catch (reason) { if (version === purchasesVersion) purchaseError.value = reason.message || 'Could not load purchase history.'; }
    finally { if (version === purchasesVersion) purchaseLoading.value = false; }
}
async function load() {
    loading.value = true; error.value = ''; detail.value = null; ownerReport.value = null; selectedPurchase.value = null;
    try { detail.value = (await api(`/admin/catalog/ppv/${route.params.type}/${encodeURIComponent(route.params.id)}`, { cache: 'no-store' })).data; await loadPurchases(1); }
    catch (reason) { error.value = reason.message || 'Could not load PPV item details.'; }
    finally { loading.value = false; }
}
onMounted(load);
watch(() => [route.params.type, route.params.id], load);
</script>

<template>
    <div class="admin-page">
        <PageHeader eyebrow="Content · PPV" :title="item.title || `${typeLabel} details`" description="PPV item information and paginated purchase history.">
            <RouterLink class="admin-secondary" to="/ppv">Back to PPV</RouterLink>
        </PageHeader>
        <StatusPanel tone="error" :message="error" />
        <div v-if="loading" class="admin-loading">Loading PPV item…</div>
        <template v-else-if="detail">
            <section class="admin-panel" style="padding:16px;margin-bottom:15px">
                <p>Public sales report · Login not required</p>
                <a class="admin-secondary" :href="publicUrl" target="_blank" rel="noopener">Open public page ↗</a>
                <button class="admin-secondary" type="button" @click="copyPublicUrl">Copy public URL</button>
                <p v-if="linkMessage" role="status">{{ linkMessage }}</p>
            </section>
            <section class="ppv-detail-card">
                <div class="ppv-detail-heading"><img v-if="item.poster || item.thumbnail || item.thumbnail_url" :src="item.poster || item.thumbnail || item.thumbnail_url" :alt="item.title || typeLabel"><div><span>{{ typeLabel }} · Pay per view</span><h2>{{ item.title || `${typeLabel} #${item.num || item.id}` }}</h2><p v-if="item.description || item.desc">{{ item.description || item.desc }}</p></div><div class="ppv-total"><small>All purchase total</small><b>{{ totalAmountLabel }}</b><small v-if="purchaseSummary.currency_totals?.length > 1">{{ purchaseSummary.currency_totals.map(row => `${row.currency}: ${money(row.total_amount, row.currency)}`).join(' · ') }}</small></div></div>
                <dl>
                    <div><dt>Content ID</dt><dd>{{ item.num || item.id || '—' }}</dd></div>
                    <div v-if="route.params.type === 'parent'"><dt>PPV seasons</dt><dd>{{ item.ppv_season_count || 0 }}</dd></div>
                    <div v-if="route.params.type === 'parent'"><dt>PPV episodes</dt><dd>{{ item.ppv_episode_count || 0 }}</dd></div>
                    <div v-if="route.params.type === 'season'"><dt>Season</dt><dd>{{ item.season_number || '—' }}</dd></div>
                    <div v-if="route.params.type === 'season'"><dt>PPV episodes</dt><dd>{{ item.ppv_episode_count || 0 }}</dd></div>
                    <div v-if="route.params.type === 'episode'"><dt>Episode</dt><dd>{{ item.episode_number || '—' }}</dd></div>
                    <div v-if="item.genre"><dt>Genre</dt><dd>{{ item.genre }}</dd></div>
                    <div v-if="item.duration"><dt>Duration</dt><dd>{{ item.duration }}</dd></div>
                    <div v-if="item.views !== undefined"><dt>Views</dt><dd>{{ item.views }}</dd></div>
                    <div v-if="route.params.type !== 'parent'" class="ppv-price-detail"><dt>PPV amount</dt><dd>{{ money(item.ppv_amount ?? item.amount) }}</dd></div>
                    <div v-if="route.params.type === 'season'"><dt>Parent movie</dt><dd>{{ item.movie?.title || `Movie #${item.movie_id}` }}</dd></div>
                    <div v-if="route.params.type === 'episode'"><dt>Parent movie</dt><dd>{{ item.season?.movie?.title || `Movie #${item.season?.movie_id}` }}</dd></div>
                    <div v-if="route.params.type === 'episode'"><dt>Parent season</dt><dd>{{ item.season?.title || `Season ${item.season?.season_number || ''}` }}</dd></div>
                    <div><dt>Status</dt><dd>{{ item.status || (item.is_active === false ? 'Inactive' : 'Available') }}</dd></div>
                    <div><dt>Release date</dt><dd><AdminDate :value="item.release_date || item.release_on" :include-time="false" /></dd></div>
                </dl>
            </section>
            <section v-if="detail.price_breakdown" class="admin-table-card ppv-breakdown">
                <header><b>Amount collected and revenue split</b><span>Customer total includes GST and platform fee. Revenue shares use the original PPV base; subscription discounts come out of Zo Stream's share.</span></header>
                <dl class="ppv-breakdown-grid ppv-cost-breakdown">
                    <div><dt>PPV base amount</dt><dd>{{ money(detail.price_breakdown.base_amount) }}</dd></div>
                    <div><dt>{{ detail.price_breakdown.gst_enabled ? `GST added · ${detail.price_breakdown.gst_percent}%` : 'GST (off)' }}</dt><dd>{{ money(detail.price_breakdown.gst_amount) }}</dd></div>
                    <div><dt>{{ detail.price_breakdown.platform_fee_enabled ? 'Platform fee added' : 'Platform fee (off)' }}</dt><dd>{{ money(detail.price_breakdown.platform_fee_amount) }}</dd></div>
                    <div class="ppv-breakdown-total"><dt>Customer pays</dt><dd>{{ money(detail.price_breakdown.total_collect_amount) }}</dd></div>
                </dl>
                <div v-if="detail.price_breakdown.share_enabled || allTimeShareTotals.length" class="ppv-share-breakdown">
                    <div class="ppv-split-source"><span>Collected amount available for sharing</span><b>{{ money(detail.price_breakdown.shareable_collected_amount) }}</b><small>Customer payment {{ money(detail.price_breakdown.total_collect_amount) }} − GST {{ money(detail.price_breakdown.gst_amount) }} − platform fee {{ money(detail.price_breakdown.platform_fee_amount) }}.</small></div>
                    <div class="ppv-all-time-shares">
                        <header><div><b>Recorded purchase share totals</b><small>Uses the same per-purchase shares as owner payments. Older purchases retain the existing pricing basis. Free grants and duplicate transactions are excluded.</small></div></header>
                        <p v-if="!ownerReport" class="ppv-no-share-totals">Loading share totals…</p><p v-else-if="!allTimeShareTotals.length" class="ppv-no-share-totals">No share totals available.</p>
                        <article v-for="shares in allTimeShareTotals" :key="shares.currency" class="ppv-share-card">
                            <h3>{{ shares.currency }} · {{ shares.count }} purchases</h3><p v-if="shares.issueCount">{{ shares.issueCount }} purchases have inconsistent source data and are excluded from these totals.</p>
                            <div class="ppv-share-results">
                                <section><span>Zo Stream share</span><b>{{ money(shares.zoShare, shares.currency) }}</b><small>Base share {{ money(shares.zoGrossShare, shares.currency) }} − subscription discounts {{ money(shares.subscriptionDiscount, shares.currency) }}<template v-if="shares.priceAdjustment"> + recorded price difference {{ money(shares.priceAdjustment, shares.currency) }}</template></small></section>
                                <section><span>Content owner share</span><b>{{ money(shares.ownerShare, shares.currency) }}</b><small>Sum of recorded owner shares, rounded per purchase</small></section>
                            </div>
                            <small class="ppv-share-collected">Collected {{ money(shares.totalCollected, shares.currency) }} · Available for sharing after GST and platform fee {{ money(shares.shareableCollected, shares.currency) }}</small>
                        </article>
                    </div>
                </div>
                <p v-else class="ppv-breakdown-note">Revenue split is not configured for this item.</p>
            </section>
            <PpvOwnerPayments :key="`${route.params.type}-${route.params.id}`" :type="String(route.params.type)" :content-id="String(route.params.id)" @updated="ownerReport = $event" />
            <section v-if="route.params.type === 'parent' && item.seasons?.length" class="admin-table-card ppv-season-episodes"><header><b>PPV season and episode details</b><span>{{ item.seasons.length }} seasons</span></header><div class="ppv-parent-seasons"><article v-for="season in item.seasons" :key="season.id || season.num"><h3>Season {{ season.season_number }} · {{ season.title || `Season ${season.season_number}` }}<small>{{ season.isPayPerView ? `Full season · ${money(season.amount)}` : `${season.ppv_episode_count || 0} PPV episodes` }}</small></h3><p v-if="season.price_breakdown" class="ppv-inline-breakdown">Base {{ money(season.price_breakdown.base_amount) }} · Collected {{ money(season.price_breakdown.total_collect_amount) }} · GST {{ season.price_breakdown.gst_enabled ? `${money(season.price_breakdown.gst_amount)} (${season.price_breakdown.gst_percent}%)` : 'off' }} · Platform fee {{ season.price_breakdown.platform_fee_enabled ? money(season.price_breakdown.platform_fee_amount) : 'off' }}<template v-if="season.price_breakdown.share_enabled"> · Zo Stream {{ season.price_breakdown.zostream_share_percent }}% ({{ money(season.price_breakdown.zostream_share_amount) }}) · Owner {{ season.price_breakdown.content_owner_share_percent }}% ({{ money(season.price_breakdown.content_owner_share_amount) }})</template></p><div v-if="season.episodes?.length" class="admin-table-scroll"><table><thead><tr><th>Episode</th><th>Title</th><th>PPV amount</th></tr></thead><tbody><tr v-for="episode in season.episodes" :key="episode.id || episode.num"><td>{{ episode.episode_number }}</td><td>{{ episode.title || `Episode ${episode.episode_number}` }}<small v-if="episode.price_breakdown" class="ppv-row-breakdown">Base {{ money(episode.price_breakdown.base_amount) }} · Collected {{ money(episode.price_breakdown.total_collect_amount) }} · GST {{ episode.price_breakdown.gst_enabled ? `${money(episode.price_breakdown.gst_amount)} (${episode.price_breakdown.gst_percent}%)` : 'off' }} · Platform fee {{ episode.price_breakdown.platform_fee_enabled ? money(episode.price_breakdown.platform_fee_amount) : 'off' }}<template v-if="episode.price_breakdown.share_enabled"> · Zo Stream {{ episode.price_breakdown.zostream_share_percent }}% ({{ money(episode.price_breakdown.zostream_share_amount) }}) · Owner {{ episode.price_breakdown.content_owner_share_percent }}% ({{ money(episode.price_breakdown.content_owner_share_amount) }})</template></small></td><td>{{ money(episode.amount) }}</td></tr></tbody></table></div><div v-else class="admin-empty">No individually priced PPV episodes.</div></article></div></section>
            <section v-if="route.params.type === 'season' && item.episodes?.length" class="admin-table-card ppv-season-episodes"><header><b>PPV episodes in this season</b><span>{{ item.episodes.length }} episodes</span></header><div class="admin-table-scroll"><table><thead><tr><th>Episode</th><th>Title</th><th>PPV amount</th></tr></thead><tbody><tr v-for="episode in item.episodes" :key="episode.id || episode.num"><td>{{ episode.episode_number }}</td><td>{{ episode.title || `Episode ${episode.episode_number}` }}<small v-if="episode.price_breakdown" class="ppv-row-breakdown">Base {{ money(episode.price_breakdown.base_amount) }} · Collected {{ money(episode.price_breakdown.total_collect_amount) }} · GST {{ episode.price_breakdown.gst_enabled ? `${money(episode.price_breakdown.gst_amount)} (${episode.price_breakdown.gst_percent}%)` : 'off' }} · Platform fee {{ episode.price_breakdown.platform_fee_enabled ? money(episode.price_breakdown.platform_fee_amount) : 'off' }}<template v-if="episode.price_breakdown.share_enabled"> · Zo Stream {{ episode.price_breakdown.zostream_share_percent }}% ({{ money(episode.price_breakdown.zostream_share_amount) }}) · Owner {{ episode.price_breakdown.content_owner_share_percent }}% ({{ money(episode.price_breakdown.content_owner_share_amount) }})</template></small></td><td>{{ money(episode.amount) }}</td></tr></tbody></table></div></section>
            <section class="admin-table-card ppv-detail-purchases">
                <header><div><b>Purchase history</b><small>{{ purchaseSummary.purchase_count || 0 }} purchases · Filtered total: {{ purchaseSummary.currency_totals?.length > 1 ? purchaseSummary.currency_totals.map(row => `${row.currency}: ${money(row.total_amount, row.currency)}`).join(' · ') : money(purchaseSummary.total_amount, purchaseSummary.currency_totals?.[0]?.currency || 'INR') }} · 20 per page</small></div><span>Page {{ purchases.current_page || 1 }} / {{ purchases.last_page || 1 }}</span></header>
                <form class="ppv-user-search" @submit.prevent="loadPurchases(1)"><label for="ppv-user-id">Find user</label><UserLookup id="ppv-user-id" v-model="userIdSearch" /><label for="ppv-device">Device</label><select id="ppv-device" v-model="deviceFilter" @change="loadPurchases(1)"><option value="">All devices</option><option v-for="device in deviceTypes" :key="device.value" :value="device.value">{{ device.label }}</option></select><button class="admin-primary" type="submit">Search</button><button v-if="userIdSearch || deviceFilter" class="admin-secondary" type="button" @click="userIdSearch = ''; deviceFilter = ''; loadPurchases(1)">Clear</button></form>
                <StatusPanel tone="error" :message="purchaseError" />
                <div v-if="purchaseLoading" class="admin-loading">Loading this page…</div>
                <div v-else-if="!purchases.data?.length" class="admin-empty">No completed purchases for this PPV item.</div>
                <div v-else class="admin-table-scroll"><table><thead><tr><th>Date</th><th>User</th><th>Content ID</th><th>Device / gateway</th><th>Amount</th><th>Rental access</th><th>Action</th></tr></thead><tbody><tr v-for="purchase in purchases.data" :key="`${purchase.source || 'payment'}-${purchase.id}`"><td><AdminDate :value="purchase.payment_date || purchase.created_at" /></td><td>{{ purchase.user_id || '—' }}</td><td>{{ purchase.movie_id || '—' }}</td><td>{{ [purchase.device_type ? deviceTypeLabel(purchase.device_type) : null, purchase.payment_gateway].filter(Boolean).join(' · ') || '—' }}</td><td>{{ money(purchase.amount, purchase.currency || 'INR') }}</td><td>{{ ({ active: 'Active', expired: 'Expired', scheduled: 'Not started', unknown: 'Unknown' })[purchase.access?.status] || 'Unknown' }}</td><td><button type="button" class="admin-secondary" :aria-label="`View purchase details for ${purchase.user_id || 'user'}`" @click="selectedPurchase = purchase">View details</button></td></tr></tbody></table></div>
                <footer class="ppv-pagination"><span>{{ purchases.total || 0 }} records</span><div><button class="admin-secondary" :disabled="purchaseLoading || purchases.current_page <= 1" @click="loadPurchases(purchases.current_page - 1)">Previous</button><button class="admin-secondary" :disabled="purchaseLoading || purchases.current_page >= purchases.last_page" @click="loadPurchases(purchases.current_page + 1)">Next</button></div></footer>
            </section>
        </template>
        <PpvPurchaseDialog v-if="selectedPurchase" :purchase="selectedPurchase" :title="item.title" @close="selectedPurchase = null" />
    </div>
</template>

<style scoped>
.ppv-user-search{flex-wrap:wrap}.ppv-user-search select{min-height:38px;max-width:100%;padding:0 10px;border:1px solid var(--a-line);border-radius:9px;background:var(--a-panel);color:var(--a-text);font:inherit;font-size:12px}.ppv-detail-purchases td button{white-space:nowrap}

.ppv-breakdown>header b{font-size:14px}.ppv-breakdown>header span{max-width:760px;line-height:1.5}.ppv-cost-breakdown{grid-template-columns:repeat(4,minmax(0,1fr));align-items:stretch}.ppv-cost-breakdown>div{padding:12px;border:1px solid var(--a-line);border-radius:10px;background:var(--a-bg)}.ppv-cost-breakdown .ppv-breakdown-total{border-color:color-mix(in srgb,var(--a-cyan) 40%,var(--a-line));background:color-mix(in srgb,var(--a-cyan) 7%,var(--a-panel))}.ppv-share-breakdown{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;border-top:1px solid var(--a-line);padding-top:14px}.ppv-split-source{grid-column:1/-1;display:grid;grid-template-columns:1fr auto;gap:4px 12px;padding:13px 14px;border:1px solid color-mix(in srgb,var(--a-cyan) 36%,var(--a-line));border-radius:12px;background:color-mix(in srgb,var(--a-cyan) 6%,var(--a-panel))}.ppv-split-source span{font-size:12px;font-weight:700}.ppv-split-source>b{color:var(--a-cyan);font-size:16px}.ppv-split-source small{grid-column:1/-1;color:var(--a-muted);font-size:10px;line-height:1.5}.ppv-share-card{min-width:0;padding:14px;border:1px solid var(--a-line);border-radius:12px;background:var(--a-bg)}.ppv-share-card>div{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;padding-bottom:10px;border-bottom:1px solid var(--a-line)}.ppv-share-card>div span{font-size:12px;font-weight:700}.ppv-share-card>div b{font-size:16px;white-space:nowrap;color:var(--a-cyan)}.ppv-share-card>small{display:block;margin-top:9px;color:var(--a-muted);font-size:10px}.ppv-share-card>strong{display:block;margin-top:3px;font-size:12px}.ppv-share-card>p{margin:10px 0 0;color:var(--a-muted);font-size:10px;line-height:1.5}.ppv-zostream-share>div b{color:var(--a-cyan)}.ppv-owner-share>div b{color:var(--a-text)}
.ppv-detail-card{margin-bottom:15px;padding:20px;border:1px solid var(--a-line);border-radius:16px;background:var(--a-panel)}.ppv-detail-heading{display:flex;align-items:flex-start;justify-content:space-between;gap:20px;padding-bottom:18px;border-bottom:1px solid var(--a-line)}.ppv-detail-heading img{width:110px;max-height:155px;object-fit:cover;border-radius:10px}.ppv-detail-heading>div:not(.ppv-total){flex:1}.ppv-detail-heading span{color:var(--a-cyan);font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.12em}.ppv-detail-heading h2{margin:6px 0;font:750 24px 'Manrope',sans-serif}.ppv-detail-heading p{max-width:800px;color:var(--a-muted);font-size:12px;line-height:1.7}.ppv-total{display:grid;justify-items:end;gap:4px;white-space:nowrap}.ppv-total small{color:var(--a-muted);font-size:10px}.ppv-total b{color:var(--a-cyan);font:800 23px 'Manrope',sans-serif}.ppv-price-detail dd{color:var(--a-cyan);font-size:15px;font-weight:800}.ppv-breakdown{margin-bottom:15px;padding:16px}.ppv-breakdown>header{display:flex;flex-direction:column;gap:5px;padding-bottom:12px;border-bottom:1px solid var(--a-line)}.ppv-breakdown>header span,.ppv-breakdown-note{color:var(--a-muted);font-size:11px}.ppv-breakdown-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;padding:14px 0}.ppv-breakdown-grid dt{color:var(--a-muted);font-size:10px}.ppv-breakdown-grid dd{margin:4px 0 0;font-size:14px;font-weight:750}.ppv-breakdown-total dd{color:var(--a-cyan)}.ppv-share-split{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;border-top:1px solid var(--a-line);padding-top:12px}.ppv-share-split>div{display:flex;justify-content:space-between;gap:10px;font-size:12px}.ppv-share-split>div span{color:var(--a-muted)}.ppv-share-split>div b{white-space:nowrap}.ppv-share-split small{grid-column:1/-1;color:var(--a-muted);font-size:10px}.ppv-inline-breakdown,.ppv-row-breakdown{display:block;margin-top:5px;color:var(--a-muted);font-size:10px;line-height:1.6}.ppv-detail-card dl{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:15px 20px;margin:18px 0 0}.ppv-detail-card dl>div{min-width:0}.ppv-detail-card dt{color:var(--a-muted);font-size:10px}.ppv-detail-card dd{margin:5px 0 0;font-size:12px;font-weight:650;overflow-wrap:anywhere}.ppv-season-episodes{margin-bottom:15px}.ppv-season-episodes>header{display:flex;justify-content:space-between;padding:14px 16px;border-bottom:1px solid var(--a-line)}.ppv-season-episodes>header span{color:var(--a-muted);font-size:10px}.ppv-parent-seasons{padding:4px 16px}.ppv-parent-seasons article{padding:12px 0;border-bottom:1px solid var(--a-line)}.ppv-parent-seasons article:last-child{border-bottom:0}.ppv-parent-seasons h3{font-size:13px}.ppv-parent-seasons h3 small{display:block;margin-top:4px;color:var(--a-muted);font-size:10px;font-weight:400}.ppv-detail-purchases>header{display:flex;justify-content:space-between;padding:14px 16px;border-bottom:1px solid var(--a-line)}.ppv-detail-purchases>header>div{display:grid;gap:5px}.ppv-detail-purchases header small,.ppv-detail-purchases header>span{color:var(--a-muted);font-size:10px}.ppv-user-search{display:flex;align-items:center;gap:8px;padding:12px 15px;border-bottom:1px solid var(--a-line)}.ppv-user-search label{color:var(--a-muted);font-size:10px;white-space:nowrap}.ppv-user-search input{width:min(340px,45vw);min-height:38px;padding:0 11px;border:1px solid var(--a-line);border-radius:9px;background:var(--a-panel);color:var(--a-text);font-size:12px}.ppv-user-search>.user-lookup{flex:1;min-width:180px;max-width:420px}.ppv-user-search button{min-height:36px;padding:0 13px}.ppv-pagination{display:flex;align-items:center;justify-content:space-between;padding:12px 15px;border-top:1px solid var(--a-line);color:var(--a-muted);font-size:11px}.ppv-pagination>div{display:flex;gap:8px}.ppv-pagination button:disabled{opacity:.45;cursor:not-allowed}@media(max-width:700px){.ppv-breakdown-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.ppv-share-split{grid-template-columns:1fr}.ppv-detail-card dl{grid-template-columns:repeat(2,minmax(0,1fr))}.ppv-detail-heading{display:grid}.ppv-total{justify-items:start}.ppv-detail-heading img{width:90px}.ppv-user-search{flex-wrap:wrap}.ppv-user-search label{width:100%}.ppv-user-search input{width:100%;flex:1}}
.ppv-breakdown>header b{font-size:16px;color:var(--a-text)}.ppv-breakdown>header span{max-width:760px;line-height:1.6;color:color-mix(in srgb,var(--a-text) 78%,var(--a-muted));font-size:13px}.ppv-cost-breakdown dt{font-size:12px;color:color-mix(in srgb,var(--a-text) 76%,var(--a-muted))}.ppv-cost-breakdown dd{font-size:17px;color:var(--a-text)}.ppv-cost-breakdown .ppv-breakdown-total dd{color:var(--a-cyan)}.ppv-split-source span{font-size:14px;color:var(--a-text)}.ppv-split-source>b{font-size:20px}.ppv-split-source small{font-size:12px;color:color-mix(in srgb,var(--a-text) 72%,var(--a-muted))}.ppv-all-time-shares{grid-column:1/-1;display:grid;gap:10px}.ppv-all-time-shares>header{padding:0 0 8px;border-bottom:1px solid var(--a-line)}.ppv-all-time-shares>header>div{display:grid;gap:5px}.ppv-all-time-shares>header b{font-size:15px;color:var(--a-text)}.ppv-all-time-shares>header small,.ppv-no-share-totals,.ppv-share-collected{color:color-mix(in srgb,var(--a-text) 74%,var(--a-muted));font-size:12px;line-height:1.5}.ppv-share-card h3{margin:0 0 10px;font-size:13px;color:color-mix(in srgb,var(--a-text) 82%,var(--a-muted))}.ppv-share-results{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.ppv-share-results section{display:grid;gap:6px;padding:12px;border:1px solid var(--a-line);border-radius:9px}.ppv-share-results section span{font-size:12px;color:color-mix(in srgb,var(--a-text) 82%,var(--a-muted))}.ppv-share-results section b{font-size:20px;color:var(--a-text)}.ppv-share-results section small{font-size:11px;color:color-mix(in srgb,var(--a-text) 72%,var(--a-muted));line-height:1.5}.ppv-share-results section:first-child b{color:var(--a-cyan)}.ppv-share-collected{display:block;margin-top:10px;line-height:1.5}
@media(max-width:700px){.ppv-cost-breakdown{grid-template-columns:repeat(2,minmax(0,1fr))}.ppv-share-breakdown{grid-template-columns:1fr}.ppv-share-results{grid-template-columns:1fr}}
</style>
