<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { api, apiBlob } from '../lib/api';
import StatusPanel from './StatusPanel.vue';
import AdminIcon from './AdminIcon.vue';

const emit = defineEmits(['updated']);
const props = defineProps({ type: { type: String, required: true }, contentId: { type: [String, Number], required: true } });
const today = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
const group = ref('monthly');
const activeTab = ref('settlements');
const settingsOpen = ref(false);
const anchor = ref(today());
const ownerName = ref('');
const cadence = ref('monthly'); const paidOn = ref(today());
const paymentRange = ref(null); const paymentChoices = ref([]);
const paidRequests = new Map();
let hydrated = false;
const report = ref(null);
const loading = ref(false); const busy = ref(false); const error = ref(''); const message = ref('');
const pricingDialog = ref(null); const pricingRow = ref(null); const pricingDraft = ref({}); const pricingError = ref('');
const dialog = ref(null); const formError = ref(''); const payment = ref({});
let loadVersion = 0;
const endpoint = computed(() => `/admin/catalog/ppv/${encodeURIComponent(props.type)}/${encodeURIComponent(props.contentId)}`);
const range = computed(() => {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(anchor.value)) return null;
    const start = new Date(`${anchor.value}T00:00:00Z`);
    if (Number.isNaN(start.getTime())) return null;
    let end;
    if (group.value === 'weekly') {
        start.setUTCDate(start.getUTCDate() - ((start.getUTCDay() + 6) % 7));
        end = new Date(start); end.setUTCDate(end.getUTCDate() + 6);
    } else {
        start.setUTCDate(1); end = new Date(Date.UTC(start.getUTCFullYear(), start.getUTCMonth() + 1, 0));
    }
    return { start: start.toISOString().slice(0, 10), end: end.toISOString().slice(0, 10) };
});
const money = (cents, currency) => new Intl.NumberFormat('en-IN', { style: 'currency', currency }).format(Number(cents) / 100);
const payable = computed(() => (report.value?.totals || []).filter(t => t.balance_cents > 0 && !t.review_count));
const reviewRows = computed(() => report.value?.review_rows || []);
const currencyBalance = computed(() => paymentChoices.value.find(t => t.currency === payment.value.currency)?.balance_cents || 0);
const closedOutstanding = computed(() => (report.value?.closed_outstanding || []).filter(t => t.balance_cents > 0));
const dateLabel = (value, options = {}) => value ? new Intl.DateTimeFormat('en-IN', { day: '2-digit', month: 'short', ...options, timeZone: 'UTC' }).format(new Date(`${String(value).slice(0, 10)}T00:00:00Z`)) : '—';
const periodLabel = (period) => period.cadence === 'monthly' && period.starts_on.endsWith('-01')
    ? dateLabel(period.starts_on, { day: undefined, month: 'long', year: 'numeric' })
    : `${dateLabel(period.starts_on)} – ${dateLabel(period.ends_on, { year: 'numeric' })}`;
const scheduleLabel = computed(() => report.value?.schedule?.cadence === 'weekly' ? 'Weekly' : 'Monthly');
const tabs = [{ id: 'settlements', label: 'Settlements' }, { id: 'history', label: 'Payment history' }, { id: 'invoices', label: 'Invoices' }];
function moveTab(event, direction) {
    const index = tabs.findIndex(tab => tab.id === activeTab.value);
    activeTab.value = tabs[(index + direction + tabs.length) % tabs.length].id;
    event.currentTarget.parentElement.querySelector(`#owner-tab-${activeTab.value}`).focus();
}
async function load() {
    const version = ++loadVersion;
    error.value = '';
    if (!range.value) { report.value = null; loading.value = false; error.value = 'Choose a valid date.'; return; }
    loading.value = true;
    try {
        const query = new URLSearchParams({ ...range.value, group: group.value });
        const response = await api(`${endpoint.value}/owner-payments?${query}`, { cache: 'no-store' });
        if (version === loadVersion) {
            report.value = response.data;
            emit('updated', response.data);
            if (!hydrated) {
                hydrated = true;
                settingsOpen.value = !response.data.schedule;
                ownerName.value = response.data.schedule?.owner_name || '';
                cadence.value = response.data.schedule?.cadence || 'monthly';
                if (response.data.schedule) group.value = response.data.schedule.cadence;
            }
        }
    } catch (reason) { if (version === loadVersion) error.value = reason.message; }
    finally { if (version === loadVersion) loading.value = false; }
}
function movePeriod(direction) {
    const date = new Date(`${range.value.start}T00:00:00Z`);
    if (group.value === 'weekly') date.setUTCDate(date.getUTCDate() + 7 * direction);
    else date.setUTCMonth(date.getUTCMonth() + direction);
    anchor.value = date.toISOString().slice(0, 10);
}
async function openPayment(period = null, total = null) {
    formError.value = '';
    paymentRange.value = period ? { start: period.starts_on, end: period.ends_on } : { ...range.value };
    paymentChoices.value = total ? [total] : payable.value;
    payment.value = { request_id: crypto.randomUUID(), owner_name: period?.owner_name || ownerName.value, paid_on: paidOn.value, currency: paymentChoices.value[0]?.currency || 'INR', amount: '', method: 'bank', reference: '', note: '' };
    await nextTick(); dialog.value.showModal();
}
async function savePayment() {
    if (busy.value || !paymentRange.value) return;
    busy.value = true; formError.value = ''; message.value = '';
    try {
        await api(`${endpoint.value}/owner-payments`, { method: 'POST', body: { ...payment.value, ...paymentRange.value } });
        ownerName.value = payment.value.owner_name;
        dialog.value.close(); message.value = 'Payment recorded. The weekly and monthly balances have been updated.';
        await load();
    } catch (reason) { formError.value = reason.message; }
    finally { busy.value = false; }
}
async function saveSchedule() {
    if (busy.value) return;
    busy.value = true; error.value = ''; message.value = '';
    try {
        const body = { cadence: cadence.value, owner_name: ownerName.value };
        const { data } = await api(`${endpoint.value}/owner-schedule`, { method: 'PUT', body });
        ownerName.value = data.owner_name; cadence.value = data.cadence;
        settingsOpen.value = false;
        if (report.value) report.value = { ...report.value, schedule: data };
        if (group.value !== data.cadence) { group.value = data.cadence; await nextTick(); }
        else await load();
        message.value = 'Schedule saved. Settlement periods and completed-period invoices are created automatically.';
    } catch (reason) { error.value = reason.message; }
    finally { busy.value = false; }
}
async function markPaid(period, total) {
    if (busy.value || loading.value) return;
    const body = { mode: period ? 'period' : 'all', currency: total.currency, expected_balance_cents: total.balance_cents, paid_on: paidOn.value };
    if (period) body.period_id = period.id;
    else body.owner_name = total.owner_name;
    const signature = JSON.stringify(body);
    if (!paidRequests.has(signature)) paidRequests.set(signature, crypto.randomUUID());
    busy.value = true; error.value = ''; message.value = '';
    try {
        await api(`${endpoint.value}/owner-settlements/pay`, { method: 'POST', body: { ...body, request_id: paidRequests.get(signature) } });
        paidRequests.delete(signature);
        message.value = period ? 'Period marked paid. The total outstanding balance has been updated.' : (reviewRows.value.length ? 'Verified outstanding periods are paid. Purchases needing pricing review remain pending.' : 'All outstanding periods for this owner and currency are paid.');
        await load();
    } catch (reason) { error.value = reason.message; }
    finally { busy.value = false; }
}
async function openPricingReview(row) {
    pricingRow.value = row; pricingError.value = '';
    pricingDraft.value = { request_id: crypto.randomUUID(), base_amount: '', owner_share_percent: '', gst_amount: '', platform_fee_amount: '', note: '' };
    await nextTick(); pricingDialog.value.showModal();
}
async function savePricingReview() {
    if (busy.value || !pricingRow.value) return;
    busy.value = true; pricingError.value = '';
    try {
        await api(`${endpoint.value}/owner-pricing/${pricingRow.value.id}/review`, { method: 'POST', body: { ...pricingDraft.value } });
        pricingDialog.value.close(); message.value = 'Historical pricing confirmed. Balances and invoices have been updated.';
        await load();
    } catch (reason) { pricingError.value = reason.message; }
    finally { busy.value = false; }
}
async function downloadInvoice(id, number) {
    const blob = await apiBlob(`/admin/catalog/ppv/owner-invoices/${encodeURIComponent(id)}/pdf`);
    const url = URL.createObjectURL(blob); const link = document.createElement('a');
    link.href = url; link.download = `${number}.pdf`; document.body.append(link); link.click(); link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}
async function downloadSaved(invoice) {
    busy.value = true; error.value = '';
    try { await downloadInvoice(invoice.id, invoice.number); }
    catch (reason) { error.value = reason.message; }
    finally { busy.value = false; }
}
onMounted(load);
watch(() => [props.type, props.contentId, anchor.value, group.value], () => { message.value = ''; load(); });
</script>

<template>
    <section class="owner-panel" :aria-busy="loading">
        <header class="owner-heading">
            <div class="owner-title">
                <span class="owner-icon"><AdminIcon name="credit-card" /></span>
                <div><span class="eyebrow">PPV SETTLEMENTS</span><h2>Content owner payments</h2><p>Owner share, payments and outstanding balances.</p></div>
            </div>
            <div class="heading-actions">
                <button class="admin-secondary" :disabled="loading || busy" :aria-expanded="settingsOpen" aria-controls="owner-payment-settings" @click="settingsOpen = !settingsOpen"><AdminIcon name="settings" />Payment settings</button>
                <button class="refresh-button" :disabled="loading || busy" @click="load">{{ loading ? 'Updating…' : 'Refresh' }}</button>
            </div>
        </header>

        <div v-if="report?.schedule" class="schedule-summary">
            <div><span class="schedule-dot"></span><strong>{{ report.schedule.owner_name }}</strong><span class="schedule-frequency">{{ scheduleLabel }} schedule</span></div>
            <small>{{ report.schedule.starts_on ? `Records from ${dateLabel(report.schedule.starts_on, { year: 'numeric' })}` : 'Waiting for first purchase' }}</small>
        </div>
        <section v-if="settingsOpen" id="owner-payment-settings" class="schedule-settings" aria-label="Payment settings">
            <div class="settings-heading"><h3>{{ report?.schedule ? 'Payment settings' : 'Set up automatic settlements' }}</h3><p>Choose how often to settle with this content owner.</p></div>
            <form class="schedule-form" @submit.prevent="saveSchedule">
                <label>Content owner / payee<input v-model="ownerName" required maxlength="255" :disabled="busy" placeholder="Owner or company name"></label>
                <label>Payment schedule<select v-model="cadence" :disabled="busy"><option value="weekly">Weekly · Monday to Sunday</option><option value="monthly">Monthly · Calendar month</option></select></label>
                <button class="admin-primary" :disabled="busy || loading">{{ report?.schedule ? 'Save schedule' : 'Start automatic records' }}</button>
            </form>
            <p class="settings-note">Records start from the first successful PPV purchase. Invoices are created when each period ends.</p>
            <p v-if="report?.schedule" class="settings-note">Schedule changes apply after the current period ends.</p>
        </section>

        <div v-if="error || message" class="owner-feedback">
            <StatusPanel tone="error" :message="error" />
            <p v-if="message" class="owner-message" role="status">{{ message }}</p>
        </div>
        <div v-if="loading && !report" class="admin-loading">Loading owner balances…</div>
        <template v-if="report">
            <div v-if="!report.share_configured || report.undated_count" class="owner-notices">
                <p v-if="!report.share_configured">Some content has no owner share configured. Configure revenue sharing to record its earnings.</p>
                <p v-if="report.undated_count">{{ report.undated_count }} sales have no recorded date. They are included in all-time totals but cannot be assigned to a period.</p>
            </div>

            <details v-if="reviewRows.length" class="pricing-reviews" open>
                <summary>{{ reviewRows.length }} purchases need pricing review</summary>
                <p>Original purchase prices are missing or inconsistent. These amounts are excluded from verified share totals. Confirm the original price and share before paying the affected periods.</p>
                <article v-for="row in reviewRows" :key="row.id"><div><b>{{ money(row.collected_cents, row.currency) }} collected</b><small>{{ dateLabel(row.date, { year: 'numeric' }) }} · {{ row.reference || `${row.source} #${row.id}` }}</small></div><button class="admin-secondary" :disabled="busy || loading || row.reason === 'ambiguous_transaction'" @click="openPricingReview(row)">Review pricing</button></article>
            </details>
            <div class="owner-overview">
                <div class="overview-heading"><h3>Payment overview</h3><span>All time · Includes the current period</span></div>
                <article v-for="total in report.all_time" :key="total.currency" class="overview-currency">
                    <span v-if="report.all_time.length > 1" class="currency-label">{{ total.currency }}</span>
                    <div class="overview-metrics">
                        <div><span>{{ total.review_count ? 'Verified owner share' : 'Total owner share' }}</span><strong>{{ money(total.earned_cents, total.currency) }}</strong><small>Pek tur zawng zawng</small></div>
                        <div><span>Total paid</span><strong>{{ money(total.paid_cents, total.currency) }}</strong><small>Pek tawh</small></div>
                        <div class="outstanding-metric"><span>{{ total.review_count ? 'Awaiting pricing review' : (total.balance_cents < 0 ? 'Owner credit' : 'Outstanding') }}</span><strong>{{ total.review_count ? '—' : money(total.balance_cents, total.currency) }}</strong><small>La pek tur</small></div>
                    </div>
                </article>
                <div v-if="!report.all_time.length" class="overview-empty">
                    <AdminIcon name="chart" /><p>{{ report.schedule && !report.schedule.starts_on ? 'Schedule saved. Waiting for the first successful PPV purchase before creating period records and invoices.' : 'Owner balances will appear after the first PPV purchase.' }}</p>
                </div>
            </div>

            <div class="owner-navigation" role="tablist" aria-label="Owner payment records">
                <button v-for="tab in tabs" :id="`owner-tab-${tab.id}`" :key="tab.id" role="tab" :aria-selected="activeTab === tab.id" :aria-controls="`owner-pane-${tab.id}`" :tabindex="activeTab === tab.id ? 0 : -1" @click="activeTab = tab.id" @keydown.right.prevent="moveTab($event, 1)" @keydown.left.prevent="moveTab($event, -1)">{{ tab.label }}</button>
            </div>

            <section v-if="activeTab === 'settlements'" id="owner-pane-settlements" class="owner-pane" role="tabpanel" aria-labelledby="owner-tab-settlements">
                <div class="pane-heading">
                    <div><h3>Settlement periods <span>{{ report.settlements?.length || 0 }}</span></h3><p>Mark a completed period paid after sending the payment.</p></div>
                    <label class="payment-date">Payment date<input v-model="paidOn" type="date" :max="today()" :disabled="busy || loading" required></label>
                </div>
                <div v-if="closedOutstanding.length" class="outstanding-actions">
                    <article v-for="total in closedOutstanding" :key="`${total.owner_name}-${total.currency}`">
                        <div><span class="ready-label">READY TO PAY</span><strong>{{ money(total.balance_cents, total.currency) }}</strong><small>{{ total.owner_name }} · Completed periods</small></div>
                        <button class="admin-primary" :disabled="busy || loading" @click="markPaid(null, total)">Pay all outstanding<AdminIcon name="arrow" class="forward-icon" /></button>
                    </article>
                </div>
                <div v-if="!report.schedule" class="owner-empty"><AdminIcon name="settings" /><h4>Set your payment schedule</h4><p>Choose Weekly or Monthly in Payment settings to start automatic records.</p><button class="admin-secondary" :disabled="busy" @click="settingsOpen = true">Payment settings</button></div>
                <div v-else-if="!report.settlements?.length" class="owner-empty"><AdminIcon name="file" /><h4>No settlement periods yet</h4><p>Records start automatically with the first successful PPV purchase.</p></div>
                <template v-else>
                    <div class="ledger-columns" aria-hidden="true"><span>Period</span><span>Owner share</span><span>Paid</span><span>Outstanding</span><span>Status</span><span>Actions</span></div>
                    <div class="settlement-list">
                        <article v-for="period in report.settlements" :key="period.id" class="settlement-record">
                            <header class="period-identity" :style="{ gridRow: `span ${Math.max(1, period.totals.length)}` }">
                                <b>{{ periodLabel(period) }}</b><small>{{ period.cadence === 'weekly' ? 'Weekly' : 'Monthly' }} · {{ dateLabel(period.starts_on) }} – {{ dateLabel(period.ends_on) }}</small>
                                <small v-if="period.owner_name !== report.schedule.owner_name">{{ period.owner_name }}</small>
                                <button v-if="period.invoice_id" class="invoice-link" :disabled="busy || loading" @click="downloadSaved({ id: period.invoice_id, number: period.invoice_number })"><AdminIcon name="file" />Invoice PDF</button>
                                <small v-else class="live-note">{{ period.review_count ? 'Review pricing to issue invoice' : `Invoice after ${dateLabel(period.ends_on)}` }}</small>
                            </header>
                            <div v-if="!period.totals.length" class="period-empty"><span>No earnings in this period</span><span class="settlement-status" :data-status="period.status">{{ period.review_count ? 'Needs review' : (period.closed_at ? period.status : 'In progress') }}</span></div>
                            <div v-for="total in period.totals" :key="total.currency" class="settlement-line">
                                <div class="period-amount"><small>Owner share</small><b>{{ total.review_count ? 'Awaiting review' : money(total.earned_cents,total.currency) }}</b><span v-if="period.totals.length > 1">{{ total.currency }}</span></div>
                                <div class="period-amount"><small>Paid</small><b>{{ money(total.paid_cents,total.currency) }}</b></div>
                                <div class="period-amount period-balance"><small>Outstanding</small><b>{{ total.review_count ? '—' : money(total.balance_cents,total.currency) }}</b><span v-if="period.closed_at && (period.invoice_totals?.find(row => row.currency === total.currency)?.earned_cents || 0) !== total.earned_cents" class="adjustment-note" title="Includes a sale or refund adjustment after the original invoice was issued.">Adjusted after invoice</span></div>
                                <div class="period-footer">
                                    <div class="period-status"><span class="settlement-status" :data-status="period.review_count ? 'Needs review' : (period.closed_at ? total.status : 'In progress')">{{ period.review_count ? 'Needs review' : (period.closed_at ? total.status : 'In progress') }}</span></div>
                                    <div class="settlement-buttons"><template v-if="period.closed_at && !period.review_count && total.balance_cents > 0"><button class="partial-button" :disabled="busy || loading" @click="openPayment(period, total)">Partial</button><button class="admin-primary" :disabled="busy || loading" @click="markPaid(period, total)">Mark as paid</button></template></div>
                                </div>
                            </div>
                        </article>
                    </div>
                </template>
            </section>

            <section v-if="activeTab === 'history'" id="owner-pane-history" class="owner-pane" role="tabpanel" aria-labelledby="owner-tab-history">
                <div class="pane-heading"><div><h3>Payment history</h3><p>View payments and balances for a week or month.</p></div></div>
                <div class="history-filters">
                    <div class="view-filter"><span>View by</span><div class="period-tabs" aria-label="Report grouping"><button v-for="value in ['weekly','monthly']" :key="value" :aria-pressed="group === value" :disabled="busy" @click="group = value">{{ value === 'weekly' ? 'Weekly' : 'Monthly' }}</button></div></div>
                    <div class="period-picker"><button class="date-step" aria-label="Previous period" :disabled="busy || !range" @click="movePeriod(-1)">←</button><label>Period containing<input v-model="anchor" type="date" :disabled="busy"></label><button class="date-step" aria-label="Next period" :disabled="busy || !range" @click="movePeriod(1)">→</button></div>
                </div>
                <div v-if="range" class="selected-period"><span>Selected period</span><b>{{ dateLabel(range.start, { year: 'numeric' }) }} – {{ dateLabel(range.end, { year: 'numeric' }) }}</b><small>India time</small></div>
                <div v-for="total in report.totals" :key="total.currency" class="history-summary"><div><span>Owner share</span><b>{{ total.review_count ? 'Awaiting review' : money(total.earned_cents,total.currency) }}</b></div><div><span>Paid</span><b>{{ money(total.paid_cents,total.currency) }}</b></div><div><span>Outstanding</span><b>{{ total.review_count ? '—' : money(total.balance_cents,total.currency) }}</b></div></div>
                <div class="history-action"><span>{{ report.payments.length }} payments applied to this period</span><button class="admin-secondary" :disabled="busy || loading || !payable.length" @click="openPayment()">Partial payment</button></div>
                <div v-if="!report.totals.length" class="history-empty">No owner earnings for this period.</div>
                <div v-else-if="!report.payments.length" class="history-empty">No payments applied to this period.</div>
                <div v-else class="payment-list"><article v-for="row in report.payments" :key="row.id"><div class="payment-avatar"><AdminIcon name="credit-card" /></div><div class="payment-description"><b>{{ row.owner_name }}</b><small>{{ dateLabel(row.paid_on, { year: 'numeric' }) }} · {{ row.method.toUpperCase() }}<template v-if="row.reference"> · {{ row.reference }}</template></small><small>For {{ dateLabel(row.period_start) }} – {{ dateLabel(row.period_end, { year: 'numeric' }) }}</small><p v-if="row.note">{{ row.note }}</p></div><div class="payment-value"><strong>{{ money(row.allocated_cents, row.currency) }}</strong><small>Applied to this period</small><small v-if="Number(row.allocated_cents) !== Number(row.amount_cents)">Full payment {{ money(row.amount_cents,row.currency) }}</small></div></article></div>
            </section>

            <section v-if="activeTab === 'invoices'" id="owner-pane-invoices" class="owner-pane" role="tabpanel" aria-labelledby="owner-tab-invoices">
                <div class="pane-heading"><div><h3>Invoices <span>{{ report.invoices.length }}</span></h3><p>Created automatically for completed periods. Each PDF includes the latest payment status.</p></div></div>
                <div v-if="!report.invoices.length" class="owner-empty"><AdminIcon name="file" /><h4>No invoices yet</h4><p>The first invoice will appear when a settlement period ends.</p></div>
                <div v-else class="invoice-list"><article v-for="row in report.invoices" :key="row.id"><span class="document-icon"><AdminIcon name="file" /></span><div class="invoice-description"><b class="invoice-number" :title="row.number">{{ row.number }}</b><small>{{ row.owner_name }} · {{ dateLabel(row.start, { year: 'numeric' }) }} – {{ dateLabel(row.end, { year: 'numeric' }) }}</small></div><button class="admin-secondary" :disabled="busy || loading" @click="downloadSaved(row)"><AdminIcon name="file" />Download PDF</button></article></div>
            </section>
        </template>

        <dialog ref="pricingDialog" class="payment-dialog" aria-labelledby="pricing-review-title" @cancel="busy && $event.preventDefault()">
            <form @submit.prevent="savePricingReview">
                <header><h2 id="pricing-review-title">Confirm original pricing</h2><button class="close-button" type="button" aria-label="Close pricing review" :disabled="busy" @click="pricingDialog.close()"><AdminIcon name="x" /></button></header>
                <p v-if="pricingRow" class="dialog-description">{{ money(pricingRow.collected_cents, pricingRow.currency) }} was collected on {{ dateLabel(pricingRow.date, { year: 'numeric' }) }}. Use the original order or owner agreement to confirm these amounts in {{ pricingRow.currency }}.</p>
                <StatusPanel tone="error" :message="pricingError" />
                <fieldset :disabled="busy">
                    <label>Original PPV base<input v-model="pricingDraft.base_amount" type="number" min="0" step="0.01" required></label>
                    <label>Owner share %<input v-model="pricingDraft.owner_share_percent" type="number" min="0" max="100" step="0.01" required></label>
                    <label>GST amount<input v-model="pricingDraft.gst_amount" type="number" min="0" step="0.01" required></label>
                    <label>Platform fee amount<input v-model="pricingDraft.platform_fee_amount" type="number" min="0" step="0.01" required></label>
                    <label class="wide">Evidence / reason<textarea v-model="pricingDraft.note" maxlength="2000" rows="3" placeholder="Order, invoice or agreement used to confirm the original pricing" required></textarea></label>
                </fieldset>
                <footer><button class="admin-secondary" type="button" :disabled="busy" @click="pricingDialog.close()">Cancel</button><button class="admin-primary" :disabled="busy">{{ busy ? 'Saving…' : 'Confirm pricing' }}</button></footer>
            </form>
        </dialog>
        <dialog ref="dialog" class="payment-dialog" aria-labelledby="owner-payment-title" @cancel="busy && $event.preventDefault()" @click="!busy && $event.target === dialog && dialog.close()">
            <form @submit.prevent="savePayment">
                <header><div><span class="eyebrow">OWNER SETTLEMENT</span><h2 id="owner-payment-title">Partial payment</h2></div><button class="close-button" type="button" aria-label="Close" :disabled="busy" @click="dialog.close()"><AdminIcon name="x" /></button></header>
                <p v-if="paymentRange" class="dialog-description">For sales from {{ dateLabel(paymentRange.start, { year: 'numeric' }) }} to {{ dateLabel(paymentRange.end, { year: 'numeric' }) }}.</p>
                <StatusPanel tone="error" :message="formError" />
                <fieldset :disabled="busy">
                    <label class="wide">Content owner / payee<input v-model="payment.owner_name" required maxlength="255" autocomplete="organization"></label>
                    <label>Payment date<input v-model="payment.paid_on" type="date" :max="today()" required></label>
                    <label>Currency<select v-model="payment.currency" required><option v-for="total in paymentChoices" :key="total.currency" :value="total.currency">{{ total.currency }}</option></select></label>
                    <label>Amount paid<input v-model="payment.amount" type="number" min="0.01" step="0.01" :max="currencyBalance / 100" required><small>Outstanding {{ money(currencyBalance, payment.currency || 'INR') }}</small></label>
                    <label>Payment method<select v-model="payment.method"><option value="bank">Bank transfer</option><option value="upi">UPI</option><option value="cash">Cash</option><option value="other">Other</option></select></label>
                    <label class="wide">Reference number<input v-model="payment.reference" maxlength="255" placeholder="Bank / UPI transaction reference"></label>
                    <label class="wide">Remark <span class="optional">Optional</span><textarea v-model="payment.note" maxlength="2000" rows="3"></textarea></label>
                </fieldset>
                <footer><button class="admin-secondary" type="button" :disabled="busy" @click="dialog.close()">Cancel</button><button class="admin-primary" :disabled="busy">{{ busy ? 'Saving…' : 'Save payment' }}</button></footer>
            </form>
        </dialog>
    </section>
</template>

<style scoped>
.owner-panel {
    --owner-positive: #46bca0;
    margin-bottom: 20px;
    overflow: hidden;
    border: 1px solid var(--a-line);
    border-radius: 18px;
    background: var(--a-panel);
    color: var(--a-text);
}
.owner-panel button { cursor: pointer; }
.owner-panel button:disabled { opacity: .5; cursor: not-allowed; }
.owner-panel button:focus-visible, .owner-panel input:focus-visible, .owner-panel select:focus-visible, .owner-panel textarea:focus-visible {
    outline: 2px solid var(--a-cyan); outline-offset: 3px;
}
.owner-panel svg, .payment-dialog svg { width: 17px; height: 17px; flex: none; }
.owner-panel .admin-primary, .owner-panel .admin-secondary { min-height: 38px; padding: 0 14px; font-size: 12px; border-radius: 9px; white-space: nowrap; }
.owner-panel .admin-primary { box-shadow: none; }
.owner-heading { display: flex; align-items: center; justify-content: space-between; gap: 20px; padding: 24px; }
.owner-title { display: flex; align-items: center; gap: 14px; }
.owner-icon { display: grid; place-items: center; width: 46px; height: 46px; border: 1px solid var(--a-line); border-radius: 13px; color: var(--a-cyan); background: color-mix(in srgb, var(--a-cyan) 7%, transparent); }
.owner-icon svg { width: 22px; height: 22px; }
.eyebrow { color: var(--a-muted); font-size: 10px; font-weight: 750; letter-spacing: .12em; }
.owner-heading h2 { margin: 5px 0; font-size: 21px; letter-spacing: -.5px; }
.owner-heading p { margin: 0; color: var(--a-muted); font-size: 12px; line-height: 1.5; }
.heading-actions { display: flex; align-items: center; gap: 16px; }
.refresh-button, .partial-button, .invoice-link { border: 0; background: transparent; color: var(--a-muted); padding: 7px 0; font: inherit; font-size: 12px; }
.refresh-button:hover, .partial-button:hover { color: var(--a-text); }
.schedule-summary { display: flex; align-items: center; justify-content: space-between; gap: 14px; padding: 14px 24px; border-block: 1px solid var(--a-line); background: var(--a-bg); }
.schedule-summary > div { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.schedule-dot { width: 7px; height: 7px; background: var(--owner-positive); border-radius: 50%; }
.schedule-summary strong { font-size: 13px; }
.schedule-frequency { padding-left: 10px; border-left: 1px solid var(--a-line); font-size: 12px; color: var(--a-muted); }
.schedule-summary > small { font-size: 11px; color: var(--a-muted); }
.schedule-settings { padding: 20px 24px; border-bottom: 1px solid var(--a-line); background: var(--a-bg); }
.settings-heading h3 { margin: 0; font-size: 14px; }
.settings-heading p, .settings-note { margin: 5px 0 0; font-size: 12px; line-height: 1.6; color: var(--a-muted); }
.schedule-form { display: grid; grid-template-columns: minmax(180px,1.4fr) minmax(180px,1fr) auto; align-items: end; gap: 14px; margin: 16px 0 12px; }
.schedule-form label, .payment-date, .period-picker label, .payment-dialog label { display: grid; gap: 7px; font-size: 11px; font-weight: 600; color: var(--a-muted); }
.owner-panel input, .owner-panel select, .owner-panel textarea {
    box-sizing: border-box; width: 100%; min-height: 39px; padding: 9px 11px; border: 1px solid var(--a-line); border-radius: 8px; background: var(--a-panel); color: var(--a-text); font: inherit; font-size: 12px;
}
.owner-feedback { padding: 16px 24px 0; }
.owner-feedback :deep(.admin-status) { margin: 0 0 12px; }
.owner-message { margin: 0 0 14px; color: var(--owner-positive); font-size: 12px; line-height: 1.6; }
.owner-notices { margin: 18px 24px 0; border-left: 2px solid #ca9c4a; padding-left: 12px; color: #ca9c4a; font-size: 12px; line-height: 1.6; }
.owner-notices p { margin: 5px 0; }
.pricing-reviews { margin: 18px 24px 0; padding: 16px; border: 1px solid #ca9c4a55; border-radius: 12px; }
.pricing-reviews summary { cursor: pointer; color: #ca9c4a; font-size: 13px; font-weight: 650; }
.pricing-reviews > p { color: var(--a-muted); font-size: 12px; line-height: 1.6; }
.pricing-reviews article { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 10px 0; border-top: 1px solid var(--a-line); }
.pricing-reviews b { font-size: 12px; }
.pricing-reviews small { display: block; color: var(--a-muted); font-size: 11px; margin-top: 5px; }
.settlement-status[data-status="Needs review"] { color: #ca9c4a; background: #ca9c4a12; }
.owner-overview { padding: 22px 24px; }
.overview-heading { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 14px; }
.overview-heading h3 { margin: 0; font-size: 13px; font-weight: 650; }
.overview-heading > span { color: var(--a-muted); font-size: 11px; }
.overview-currency + .overview-currency { margin-top: 14px; }
.currency-label { display: block; margin-bottom: 8px; color: var(--a-muted); font-size: 11px; font-weight: 650; }
.overview-metrics { display: grid; grid-template-columns: repeat(3,minmax(0,1fr)); gap: 12px; }
.overview-metrics > div { display: grid; gap: 8px; padding: 18px 20px; border: 1px solid var(--a-line); border-radius: 12px; background: var(--a-bg); }
.overview-metrics > div > span { color: var(--a-muted); font-size: 12px; }
.overview-metrics strong { font-size: clamp(20px,2.2vw,28px); letter-spacing: -.8px; font-variant-numeric: tabular-nums; line-height: 1.3; overflow-wrap: anywhere; }
.overview-metrics small { color: var(--a-muted); font-size: 11px; }
.overview-metrics .outstanding-metric { border-color: color-mix(in srgb,var(--a-cyan) 35%,var(--a-line)); background: color-mix(in srgb,var(--a-cyan) 5%,var(--a-bg)); }
.outstanding-metric strong { color: var(--a-cyan); }
.overview-empty { display: flex; align-items: center; gap: 12px; padding: 18px; border: 1px dashed var(--a-line); border-radius: 12px; }
.overview-empty svg { color: var(--a-muted); }
.overview-empty p { color: var(--a-muted); font-size: 12px; line-height: 1.7; margin: 0; }
.owner-navigation { display: flex; gap: 24px; padding: 0 24px; border-bottom: 1px solid var(--a-line); }
.owner-navigation button { position: relative; padding: 14px 0; border: 0; background: transparent; color: var(--a-muted); font: inherit; font-size: 13px; font-weight: 650; }
.owner-navigation button[aria-selected=true] { color: var(--a-text); }
.owner-navigation button[aria-selected=true]::after { content: ''; position: absolute; height: 2px; background: var(--a-cyan); left: 0; right: 0; bottom: -1px; }
.owner-pane { padding: 22px 24px 24px; }
.pane-heading { display: flex; align-items: center; justify-content: space-between; gap: 20px; margin-bottom: 18px; }
.pane-heading h3 { display: flex; align-items: center; gap: 8px; margin: 0; font-size: 15px; }
.pane-heading h3 > span { display: inline-grid; min-width: 23px; min-height: 21px; place-items: center; padding: 0 5px; border: 1px solid var(--a-line); border-radius: 6px; color: var(--a-muted); font-size: 10px; }
.pane-heading p { margin: 6px 0 0; color: var(--a-muted); font-size: 12px; line-height: 1.6; }
.payment-date { flex: none; width: 160px; }
.outstanding-actions { display: grid; gap: 10px; margin-bottom: 20px; }
.outstanding-actions article { display: flex; align-items: center; justify-content: space-between; gap: 18px; padding: 16px 18px; border: 1px solid var(--a-line); border-radius: 12px; background: var(--a-bg); }
.outstanding-actions article > div { display: grid; grid-template-columns: auto auto; align-items: center; gap: 5px 12px; }
.ready-label { color: var(--a-muted); font-size: 9px; font-weight: 750; letter-spacing: .1em; }
.outstanding-actions strong { font-size: 21px; letter-spacing: -.5px; color: var(--a-cyan); font-variant-numeric: tabular-nums; }
.outstanding-actions small { grid-column: 1/-1; font-size: 11px; color: var(--a-muted); }
.forward-icon { transform: rotate(180deg); }
.ledger-columns, .settlement-record { display: grid; grid-template-columns: minmax(165px,1.2fr) repeat(3,minmax(85px,.8fr)) minmax(95px,.8fr) minmax(160px,1.2fr); align-items: center; }
.ledger-columns { gap: 0; padding: 0 14px 11px; font-size: 10px; color: var(--a-muted); }
.ledger-columns > span:last-child { text-align: right; }
.settlement-list { max-height: 630px; overflow: auto; border: 1px solid var(--a-line); border-radius: 12px; }
.settlement-record { padding: 0 14px; border-bottom: 1px solid var(--a-line); }
.settlement-record:last-child { border-bottom: 0; }
.period-identity { display: grid; align-content: center; justify-items: start; gap: 5px; padding: 18px 12px 18px 0; min-width: 0; }
.period-identity b { font-size: 13px; line-height: 1.5; }
.period-identity small { color: var(--a-muted); font-size: 11px; line-height: 1.5; }
.invoice-link { display: inline-flex; align-items: center; gap: 5px; color: var(--a-cyan); font-size: 10px; padding: 2px 0; }
.invoice-link svg { width: 13px; height: 13px; }
.settlement-line { display: contents; }
.period-amount { padding: 16px 9px 16px 0; min-width: 0; font-variant-numeric: tabular-nums; }
.period-amount b { font-size: 13px; overflow-wrap: anywhere; }
.period-amount > small { display: none; }
.period-amount > span { display: block; margin-top: 5px; color: var(--a-muted); font-size: 10px; }
.period-balance b { color: var(--a-text); }
.period-amount .adjustment-note { color: #ca9c4a; white-space: normal; line-height: 1.5; }
.settlement-status { display: inline-flex; align-items: center; gap: 5px; padding: 5px 8px; border-radius: 6px; font-size: 10px; font-weight: 600; color: var(--a-muted); background: var(--a-bg); white-space: nowrap; }
.settlement-status::before { content: ''; width: 5px; height: 5px; border-radius: 50%; background: currentColor; }
.settlement-status[data-status=Paid] { color: var(--owner-positive); background: color-mix(in srgb,var(--owner-positive) 10%,transparent); }
.settlement-status[data-status=Unpaid], .settlement-status[data-status='Partially paid'] { color: #cc9d54; background: #cc9d5412; }
.settlement-status[data-status='In progress'] { color: var(--a-muted); border: 1px solid var(--a-line); }
.settlement-status[data-status=Credit] { color: var(--a-cyan); background: color-mix(in srgb,var(--a-cyan) 10%,transparent); }
.period-footer { grid-column: 5/-1; display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
.settlement-buttons { display: flex; align-items: center; justify-content: flex-end; gap: 11px; padding: 12px 0; }
.settlement-buttons .admin-primary { min-height: 33px; padding: 0 10px; font-size: 11px; }
.partial-button { font-size: 11px; }
.period-empty { grid-column: 2/-1; display: flex; align-items: center; justify-content: space-between; gap: 12px; color: var(--a-muted); font-size: 11px; }
.owner-empty { display: grid; justify-items: center; padding: 30px 20px; border: 1px dashed var(--a-line); border-radius: 12px; text-align: center; }
.owner-empty > svg { width: 25px; height: 25px; color: var(--a-muted); margin-bottom: 12px; }
.owner-empty h4 { margin: 0; font-size: 14px; }
.owner-empty p { margin: 7px 0 16px; max-width: 390px; color: var(--a-muted); font-size: 12px; line-height: 1.7; }
.history-filters { display: flex; align-items: end; justify-content: space-between; gap: 16px; padding: 16px; border: 1px solid var(--a-line); border-radius: 12px; background: var(--a-bg); }
.view-filter { display: grid; gap: 8px; }
.view-filter > span { color: var(--a-muted); font-size: 11px; font-weight: 600; }
.period-tabs { display: flex; padding: 3px; gap: 3px; border: 1px solid var(--a-line); border-radius: 8px; }
.period-tabs button { border: 0; background: transparent; color: var(--a-muted); padding: 7px 13px; font: inherit; font-size: 12px; border-radius: 5px; }
.period-tabs button[aria-pressed=true] { background: var(--a-panel); color: var(--a-text); box-shadow: 0 1px 4px #0001; }
.period-picker { display: flex; align-items: end; gap: 8px; }
.date-step { width: 36px; height: 39px; border: 1px solid var(--a-line); border-radius: 8px; background: var(--a-panel); color: var(--a-text); }
.period-picker label { width: 160px; }
.selected-period { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-top: 18px; font-size: 12px; }
.selected-period > span, .selected-period small { color: var(--a-muted); font-size: 11px; }
.selected-period > small { margin-left: auto; }
.history-summary { display: grid; grid-template-columns: repeat(3,minmax(0,1fr)); gap: 16px; margin-top: 14px; padding: 16px; border: 1px solid var(--a-line); border-radius: 10px; }
.history-summary > div { display: grid; gap: 6px; }
.history-summary span { color: var(--a-muted); font-size: 11px; }
.history-summary b { font-size: 15px; font-variant-numeric: tabular-nums; }
.history-action { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-top: 18px; font-size: 11px; color: var(--a-muted); }
.history-empty { padding: 35px 15px; text-align: center; color: var(--a-muted); font-size: 12px; }
.payment-list article, .invoice-list article { display: flex; align-items: center; gap: 14px; padding: 18px 0; border-bottom: 1px solid var(--a-line); min-width: 0; }
.payment-list article:last-child, .invoice-list article:last-child { border-bottom: 0; }
.payment-avatar, .document-icon { display: grid; place-items: center; width: 37px; height: 40px; flex: none; border: 1px solid var(--a-line); background: var(--a-bg); border-radius: 9px; color: var(--a-muted); }
.payment-description, .invoice-description { flex: 1; min-width: 0; }
.payment-description b, .invoice-description b { display: block; font-size: 12px; }
.payment-description small, .invoice-description small { display: block; margin-top: 5px; color: var(--a-muted); font-size: 11px; line-height: 1.5; }
.payment-description p { white-space: pre-wrap; overflow-wrap: anywhere; color: var(--a-muted); font-size: 11px; }
.payment-value { text-align: right; font-variant-numeric: tabular-nums; }
.payment-value strong { font-size: 16px; color: var(--a-text); white-space: nowrap; }
.payment-value small { display: block; margin-top: 5px; font-size: 10px; color: var(--a-muted); }
.invoice-number { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.payment-dialog { box-sizing: border-box; width: min(560px,calc(100% - 28px)); max-height: 90dvh; padding: 24px; border: 1px solid var(--a-line); border-radius: 16px; background: var(--a-panel); color: var(--a-text); }
.payment-dialog::backdrop { background: #020617b8; backdrop-filter: blur(4px); }
.payment-dialog header { display: flex; justify-content: space-between; align-items: center; gap: 12px; }
.payment-dialog h2 { margin: 6px 0; font-size: 22px; letter-spacing: -.5px; }
.close-button { display: grid; place-items: center; width: 34px; height: 34px; border: 1px solid var(--a-line); border-radius: 8px; background: transparent; color: var(--a-muted); }
.dialog-description { margin: 10px 0 20px; color: var(--a-muted); font-size: 12px; line-height: 1.6; }
.payment-dialog fieldset { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; border: 0; margin: 0; padding: 0; }
.payment-dialog label small { font-size: 10px; font-weight: 400; }
.payment-dialog .wide { grid-column: 1/-1; }
.optional { color: var(--a-muted); font-size: 10px; font-weight: 400; }
.payment-dialog footer { display: flex; justify-content: flex-end; gap: 10px; margin-top: 24px; padding-top: 18px; border-top: 1px solid var(--a-line); }
@media(max-width: 1080px) {
    .ledger-columns { display: none; }
    .settlement-list { display: grid; gap: 12px; max-height: none; overflow: visible; border: 0; border-radius: 0; }
    .settlement-record { display: block; padding: 0; border: 1px solid var(--a-line); border-radius: 12px; overflow: hidden; }
    .settlement-record:last-child { border-bottom: 1px solid var(--a-line); }
    .period-identity { display: flex; align-items: center; flex-wrap: wrap; gap: 6px 12px; padding: 14px 16px; border-bottom: 1px solid var(--a-line); background: var(--a-bg); }
    .period-identity b { font-size: 13px; }
    .period-identity .invoice-link, .period-identity .live-note { margin-left: auto; }
    .settlement-line { display: grid; grid-template-columns: repeat(3,minmax(0,1fr)); gap: 14px 10px; align-items: center; padding: 16px; }
    .settlement-line + .settlement-line { border-top: 1px solid var(--a-line); }
    .period-amount { padding: 0; }
    .period-amount > small { display: block; margin-bottom: 6px; color: var(--a-muted); font-size: 10px; }
    .period-amount b { font-size: 14px; }
    .period-footer { grid-column: 1/-1; }
    .settlement-buttons { padding: 0; margin-left: auto; }
    .period-empty { padding: 16px; }
}
@media(max-width: 680px) {
    .owner-heading { align-items: start; flex-direction: column; padding: 20px; gap: 18px; }
    .owner-title { gap: 12px; }
    .owner-icon { width: 39px; height: 42px; }
    .owner-heading h2 { font-size: 19px; }
    .heading-actions { width: 100%; justify-content: space-between; }
    .schedule-summary { padding: 14px 20px; align-items: start; flex-direction: column; gap: 8px; }
    .schedule-settings { padding: 18px 20px; }
    .schedule-form { grid-template-columns: 1fr; gap: 12px; }
    .owner-feedback { padding-inline: 20px; }
    .owner-overview { padding: 20px; }
    .overview-heading { align-items: start; flex-direction: column; gap: 6px; }
    .overview-metrics { grid-template-columns: 1fr; gap: 9px; }
    .overview-metrics > div { grid-template-columns: 1fr auto; align-items: center; gap: 5px 12px; padding: 14px 16px; }
    .overview-metrics strong { font-size: 23px; grid-column: 2; grid-row: 1/3; }
    .overview-metrics small { grid-column: 1; }
    .owner-navigation { gap: 22px; padding-inline: 20px; overflow-x: auto; white-space: nowrap; }
    .owner-pane { padding: 20px; }
    .pane-heading { align-items: start; flex-direction: column; gap: 14px; }
    .payment-date { width: 100%; grid-template-columns: 1fr auto; align-items: center; }
    .payment-date input { width: 155px; }
    .outstanding-actions article { flex-direction: column; align-items: stretch; gap: 14px; }
    .outstanding-actions article > div { grid-template-columns: 1fr auto; }
    .outstanding-actions .admin-primary { justify-content: space-between; }
    .period-identity { align-items: start; gap: 5px 8px; }
    .period-identity > small:not(.live-note) { flex-basis: 100%; order: 3; }
    .period-identity .invoice-link { padding: 2px 0; }
    .period-amount b { font-size: 12px; white-space: normal; overflow-wrap: anywhere; }
    .history-filters { align-items: stretch; flex-direction: column; }
    .period-tabs button { flex: 1; }
    .period-picker { justify-content: space-between; }
    .period-picker label { flex: 1; width: auto; }
    .history-summary { gap: 10px; padding: 13px; }
    .history-summary b { font-size: 12px; overflow-wrap: anywhere; }
    .payment-list article { flex-wrap: wrap; }
    .payment-value { margin-left: 51px; text-align: left; }
    .invoice-list article { flex-wrap: wrap; gap: 12px; }
    .invoice-description { flex-basis: calc(100% - 55px); }
    .invoice-list .admin-secondary { margin-left: 51px; }
    .payment-dialog { padding: 20px; }
    .payment-dialog fieldset { grid-template-columns: 1fr; gap: 14px; }
    .payment-dialog .wide { grid-column: auto; }
}
</style>
