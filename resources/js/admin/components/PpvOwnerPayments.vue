<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { api, apiBlob } from '../lib/api';
import StatusPanel from './StatusPanel.vue';

const props = defineProps({ type: { type: String, required: true }, contentId: { type: [String, Number], required: true } });
const today = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
const group = ref('monthly');
const anchor = ref(today());
const ownerName = ref('');
const cadence = ref('monthly'); const scheduleStart = ref(today()); const paidOn = ref(today());
const paymentRange = ref(null); const paymentChoices = ref([]);
const paidRequests = new Map();
let hydrated = false;
const report = ref(null);
const loading = ref(false); const busy = ref(false); const error = ref(''); const message = ref('');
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
const payable = computed(() => (report.value?.totals || []).filter(t => t.balance_cents > 0));
const currencyBalance = computed(() => paymentChoices.value.find(t => t.currency === payment.value.currency)?.balance_cents || 0);
const closedOutstanding = computed(() => (report.value?.closed_outstanding || []).filter(t => t.balance_cents > 0));
async function load() {
    const version = ++loadVersion;
    report.value = null; error.value = '';
    if (!range.value) { error.value = 'Choose a valid date.'; return; }
    loading.value = true;
    try {
        const query = new URLSearchParams({ ...range.value, group: group.value });
        const response = await api(`${endpoint.value}/owner-payments?${query}`, { cache: 'no-store' });
        if (version === loadVersion) {
            report.value = response.data;
            if (!hydrated) {
                hydrated = true;
                ownerName.value = response.data.schedule?.owner_name || '';
                cadence.value = response.data.schedule?.cadence || 'monthly';
                scheduleStart.value = response.data.schedule?.starts_on || response.data.first_earned_on || today();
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
        if (!report.value?.schedule) body.starts_on = scheduleStart.value;
        const { data } = await api(`${endpoint.value}/owner-schedule`, { method: 'PUT', body });
        ownerName.value = data.owner_name; cadence.value = data.cadence; scheduleStart.value = data.starts_on;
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
        message.value = period ? 'Period marked paid. The total outstanding balance has been updated.' : 'All outstanding periods for this owner and currency are paid.';
        await load();
    } catch (reason) { error.value = reason.message; }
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
    <section class="owner-panel">
        <header class="owner-heading">
            <div><span class="eyebrow">OWNER SETTLEMENTS</span><h2>Content owner payments</h2><p>Track what is owed, record payments and keep a copy of each statement.</p></div>
            <button class="admin-secondary" :disabled="loading || busy" @click="load">Refresh</button>
        </header>
        <details class="schedule-settings" :open="!report?.schedule">
            <summary>{{ report?.schedule ? `${report.schedule.cadence === 'weekly' ? 'Weekly' : 'Monthly'} schedule · ${report.schedule.owner_name}` : 'Set up automatic settlements' }}</summary>
            <form class="schedule-form" @submit.prevent="saveSchedule">
                <label>Content owner / payee<input v-model="ownerName" required maxlength="255" :disabled="busy" placeholder="Owner or company name"></label>
                <label>Payment schedule<select v-model="cadence" :disabled="busy"><option value="weekly">Weekly · Monday to Sunday</option><option value="monthly">Monthly · Calendar month</option></select></label>
                <label>First period containing<input v-model="scheduleStart" type="date" :max="today()" :disabled="busy || !!report?.schedule" required></label>
                <button class="admin-primary" :disabled="busy || loading">{{ report?.schedule ? 'Save schedule' : 'Start automatic records' }}</button>
            </form>
            <p class="invoice-note">Every period is recorded automatically. Completed periods receive an invoice and remain unpaid until a payment is recorded. Schedule changes apply after the current period ends.</p>
        </details>
        <div class="owner-toolbar">
            <div class="period-tabs" aria-label="Settlement period"><button v-for="value in ['weekly','monthly']" :key="value" :aria-pressed="group === value" :disabled="busy" @click="group = value">{{ value === 'weekly' ? 'Weekly' : 'Monthly' }}</button></div>
            <div class="period-picker"><button class="admin-secondary" aria-label="Previous period" :disabled="busy || !range" @click="movePeriod(-1)">←</button><label>Period containing<input v-model="anchor" type="date" :disabled="busy"></label><button class="admin-secondary" aria-label="Next period" :disabled="busy || !range" @click="movePeriod(1)">→</button></div>
            <span v-if="range" class="period-caption">{{ range.start }} — {{ range.end }}<small>India time · Weeks start Monday</small></span>
        </div>
        <StatusPanel tone="error" :message="error" />
        <p v-if="message" class="owner-message" role="status">{{ message }}</p>
        <div v-if="loading" class="admin-loading">Loading owner balances…</div>
        <template v-else-if="report">
            <p v-if="!report.share_configured" class="owner-notice">Some content has no owner share configured. New earnings are recorded only for content with revenue sharing enabled.</p>
            <p v-if="report.undated_count" class="owner-notice">{{ report.undated_count }} sale records have no payment or creation date. They appear in all-time totals but cannot be assigned to a weekly or monthly period.</p>
            <div v-if="!report.totals.length" class="admin-empty">No owner earnings for this period. Choose another period to see earlier balances.</div>
            <article v-for="total in report.totals" :key="total.currency" class="owner-currency">
                <div class="currency-heading"><b>{{ total.currency }}</b><span class="settlement-status" :data-status="total.status">{{ total.status }}</span></div>
                <div class="owner-metrics"><div><small>Owner share · Pek tur</small><strong>{{ money(total.earned_cents, total.currency) }}</strong></div><div><small>Paid · Pek tawh</small><strong>{{ money(total.paid_cents, total.currency) }}</strong></div><div class="balance"><small>{{ total.balance_cents < 0 ? 'Owner credit' : 'Outstanding · La pek tur' }}</small><strong>{{ money(total.balance_cents, total.currency) }}</strong></div></div>
            </article>
            <div class="owner-actions"><label>Payment date<input v-model="paidOn" type="date" :max="today()" :disabled="busy" required></label><button class="admin-primary" :disabled="busy || !payable.length" @click="openPayment()">Partial payment</button></div>
            <p class="invoice-note">Owner earnings use the configured PPV base and owner share when first recorded in this ledger. Earlier balances remain visible below.</p>
            <div class="owner-lifetime"><span>All-time balance, including earlier periods</span><b v-for="total in report.all_time" :key="total.currency">{{ money(total.balance_cents, total.currency) }}</b><b v-if="!report.all_time.length">No earnings yet</b></div>
            <div v-if="closedOutstanding.length" class="outstanding-actions">
                <article v-for="total in closedOutstanding" :key="`${total.owner_name}-${total.currency}`">
                    <div><small>{{ total.owner_name }} · Completed periods</small><strong>{{ money(total.balance_cents, total.currency) }}</strong><span>Outstanding · La pek tur</span></div>
                    <button class="admin-primary" :disabled="busy" @click="markPaid(null, total)">Pay all outstanding</button>
                </article>
            </div>
            <details class="owner-details" open>
                <summary>Automatic settlement records <span>{{ report.settlements?.length || 0 }} periods</span></summary>
                <div v-if="!report.schedule" class="admin-empty">Set the weekly or monthly schedule above to start automatic records.</div>
                <div v-else class="settlement-list">
                    <article v-for="period in report.settlements" :key="period.id" class="settlement-record">
                        <header><div><b>{{ period.starts_on }} — {{ period.ends_on }}</b><small>{{ period.owner_name }} · {{ period.cadence === 'weekly' ? 'Weekly' : 'Monthly' }}</small></div><span class="settlement-status" :data-status="period.status">{{ period.closed_at ? period.status : 'In progress' }}</span></header>
                        <p v-if="!period.closed_at" class="invoice-note">This period is still running. Its amount updates until the period ends; the invoice is then issued automatically.</p>
                        <div v-if="!period.totals.length" class="invoice-note">No owner earnings in this period.</div>
                        <div v-for="total in period.totals" :key="total.currency" class="settlement-line">
                            <div class="settlement-amounts"><span>Owner share <b>{{ money(total.earned_cents,total.currency) }}</b></span><span>Paid <b>{{ money(total.paid_cents,total.currency) }}</b></span><span>Outstanding <b>{{ money(total.balance_cents,total.currency) }}</b></span></div>
                            <span class="settlement-status" :data-status="total.status">{{ total.status }}</span>
                            <div v-if="period.closed_at && total.balance_cents > 0" class="settlement-buttons"><button class="admin-secondary" :disabled="busy" @click="openPayment(period, total)">Partial</button><button class="admin-primary" :disabled="busy" @click="markPaid(period, total)">Mark as paid</button></div>
                            <small v-if="period.closed_at && (period.invoice_totals?.find(row => row.currency === total.currency)?.earned_cents || 0) !== total.earned_cents" class="adjustment-note">Includes a sale or refund adjustment after the original invoice was issued.</small>
                        </div>
                        <footer v-if="period.invoice_id"><small class="invoice-number">{{ period.invoice_number }}</small><button class="admin-secondary" :disabled="busy" @click="downloadSaved({ id: period.invoice_id, number: period.invoice_number })">Invoice PDF ↓</button></footer>
                    </article>
                </div>
            </details>
            <details class="owner-details" open><summary>Payment history <span>Selected period</span></summary><div v-if="!report.payments.length" class="admin-empty">No payments applied to this period.</div><div v-else class="payment-list"><article v-for="row in report.payments" :key="row.id"><div><b>{{ row.owner_name }}</b><small>Paid {{ row.paid_on }} · {{ row.method.toUpperCase() }} · {{ row.reference || 'No reference' }}</small><small>For {{ row.period_start }} — {{ row.period_end }}</small><p v-if="row.note">{{ row.note }}</p></div><div class="payment-value"><strong>{{ money(row.allocated_cents, row.currency) }}</strong><small>Applied to selected period</small><small v-if="Number(row.allocated_cents) !== Number(row.amount_cents)">Full payment {{ money(row.amount_cents,row.currency) }}</small></div></article></div></details>
            <details class="owner-details"><summary>Saved invoices <span>{{ report.invoices.length }}</span></summary><p class="invoice-note">Completed periods receive an invoice automatically. PDFs keep the original invoice and show the latest payments and outstanding balance.</p><div v-if="!report.invoices.length" class="admin-empty">No invoices issued yet.</div><div v-else class="payment-list"><article v-for="row in report.invoices" :key="row.id"><div><b class="invoice-number">{{ row.number }}</b><small>{{ row.owner_name }} · {{ row.start }} — {{ row.end }}</small></div><button class="admin-secondary" :disabled="busy" @click="downloadSaved(row)">PDF ↓</button></article></div></details>
        </template>
        <dialog ref="dialog" class="payment-dialog" aria-labelledby="owner-payment-title" @cancel="busy && $event.preventDefault()" @click="!busy && $event.target === dialog && dialog.close()">
            <form @submit.prevent="savePayment"><header><div><span class="eyebrow">OWNER SETTLEMENT</span><h2 id="owner-payment-title">Record a payment</h2></div><button class="admin-secondary" type="button" aria-label="Close" :disabled="busy" @click="dialog.close()">✕</button></header><p v-if="paymentRange" class="invoice-note">Applies to sales from {{ paymentRange.start }} to {{ paymentRange.end }}. Record a payment after the money has been sent.</p><StatusPanel tone="error" :message="formError" /><fieldset :disabled="busy"><label class="wide">Content owner / payee<input v-model="payment.owner_name" required maxlength="255" autocomplete="organization"></label><label>Payment date<input v-model="payment.paid_on" type="date" :max="today()" required></label><label>Currency<select v-model="payment.currency" required><option v-for="total in paymentChoices" :key="total.currency" :value="total.currency">{{ total.currency }}</option></select></label><label>Amount paid<input v-model="payment.amount" type="number" min="0.01" step="0.01" :max="currencyBalance / 100" required><small>Outstanding {{ money(currencyBalance, payment.currency || 'INR') }}</small></label><label>Payment method<select v-model="payment.method"><option value="bank">Bank transfer</option><option value="upi">UPI</option><option value="cash">Cash</option><option value="other">Other</option></select></label><label class="wide">Reference number<input v-model="payment.reference" maxlength="255" placeholder="Bank / UPI transaction reference"></label><label class="wide">Remark<textarea v-model="payment.note" maxlength="2000" rows="3"></textarea></label></fieldset><footer><button class="admin-secondary" type="button" :disabled="busy" @click="dialog.close()">Cancel</button><button class="admin-primary" :disabled="busy">{{ busy ? 'Saving…' : 'Save payment' }}</button></footer></form>
        </dialog>
    </section>
</template>

<style scoped>
.owner-panel{margin:0 0 18px;border:1px solid var(--a-line);border-radius:16px;background:var(--a-panel);overflow:hidden;color:var(--a-text)}.owner-heading{display:flex;justify-content:space-between;align-items:center;gap:16px;padding:22px}.eyebrow{font-size:10px;letter-spacing:.15em;color:var(--a-cyan);font-weight:750}.owner-heading h2,.payment-dialog h2{font-size:20px;margin:7px 0}.owner-heading p{margin:0;color:var(--a-muted);font-size:12px;line-height:1.6}.owner-toolbar{display:flex;align-items:center;gap:18px;flex-wrap:wrap;padding:16px 22px;border-block:1px solid var(--a-line);background:var(--a-bg)}.period-tabs{display:flex;border:1px solid var(--a-line);border-radius:10px;padding:3px;gap:3px}.period-tabs button{border:0;background:transparent;color:var(--a-muted);padding:9px 14px;border-radius:7px;cursor:pointer}.period-tabs button[aria-pressed=true]{background:var(--a-panel);color:var(--a-cyan);box-shadow:0 1px 5px #0002;font-weight:700}.period-picker{display:flex;align-items:end;gap:7px}.period-picker label{display:grid;gap:5px;color:var(--a-muted);font-size:10px}.period-caption{font-size:12px;font-weight:650}.period-caption small{display:block;color:var(--a-muted);font-size:10px;margin-top:5px}.owner-currency{margin:18px 22px;border:1px solid var(--a-line);border-radius:12px;overflow:hidden}.currency-heading{display:flex;align-items:center;justify-content:space-between;padding:11px 16px;border-bottom:1px solid var(--a-line);font-size:12px}.owner-metrics{display:grid;grid-template-columns:repeat(3,minmax(0,1fr))}.owner-metrics>div{display:grid;gap:10px;padding:20px;border-right:1px solid var(--a-line)}.owner-metrics>div:last-child{border:0}.owner-metrics small{font-size:11px;color:var(--a-muted)}.owner-metrics strong{font-size:22px}.owner-metrics .balance{background:color-mix(in srgb,var(--a-cyan) 6%,transparent)}.balance strong{color:var(--a-cyan)}.settlement-status{display:inline-block;padding:4px 8px;border-radius:6px;background:var(--a-bg);font-size:10px;white-space:nowrap;color:var(--a-muted)}.settlement-status[data-status=Paid]{background:#10b98118;color:#10b981}.settlement-status[data-status='Partially paid']{background:#f59e0b18;color:#d69420}.settlement-status[data-status=Unpaid]{background:#f43f5e12;color:#eb647d}.owner-actions{display:flex;align-items:end;gap:10px;padding:0 22px 20px;flex-wrap:wrap}.owner-actions label{display:grid;gap:7px;font-size:11px;color:var(--a-muted);flex:1;min-width:190px}input,select,textarea{box-sizing:border-box;min-height:38px;padding:9px 11px;border:1px solid var(--a-line);border-radius:8px;background:var(--a-panel);color:var(--a-text);font:inherit;width:100%}.owner-lifetime{display:flex;gap:14px;flex-wrap:wrap;padding:14px 22px;background:var(--a-bg);font-size:12px}.owner-lifetime span{color:var(--a-muted);margin-right:auto}.owner-details{border-top:1px solid var(--a-line)}.owner-details summary{cursor:pointer;padding:17px 22px;font-size:12px;font-weight:700}.owner-details summary span{color:var(--a-muted);font-size:10px;font-weight:400;margin-left:10px}.period-link{border:0;background:transparent;color:var(--a-cyan);font:inherit;cursor:pointer;text-align:left;padding:0}.payment-list{padding:0 22px}.payment-list article{display:flex;justify-content:space-between;gap:16px;padding:15px 0;border-top:1px solid var(--a-line);font-size:12px}.payment-list small{display:block;margin-top:6px;color:var(--a-muted);font-size:11px;line-height:1.5}.payment-list p{color:var(--a-muted);white-space:pre-wrap;overflow-wrap:anywhere}.payment-value{text-align:right;flex-shrink:0}.payment-value strong{color:var(--a-cyan);font-size:16px}.invoice-number{font-size:10px;overflow-wrap:anywhere}.invoice-note,.owner-notice,.owner-message{margin:14px 22px;color:var(--a-muted);font-size:12px;line-height:1.6}.owner-notice{color:#d69420}.owner-message{color:var(--a-cyan)}.payment-dialog{box-sizing:border-box;width:min(580px,calc(100% - 28px));max-height:90dvh;padding:24px;border:1px solid var(--a-line);border-radius:16px;background:var(--a-panel);color:var(--a-text)}.payment-dialog::backdrop{background:#020617b8;backdrop-filter:blur(4px)}.payment-dialog header{display:flex;justify-content:space-between;align-items:center;gap:12px}.payment-dialog .invoice-note{margin:8px 0 18px}.payment-dialog fieldset{display:grid;grid-template-columns:1fr 1fr;gap:16px;border:0;padding:0;margin:0}.payment-dialog label{display:grid;gap:7px;font-size:12px}.payment-dialog label small{color:var(--a-muted);font-size:10px}.wide{grid-column:1/-1}.payment-dialog footer{display:flex;justify-content:flex-end;gap:10px;margin-top:22px}button:disabled{opacity:.5;cursor:not-allowed}@media(max-width:640px){.owner-heading,.owner-toolbar{padding:16px}.owner-currency{margin:16px}.owner-actions{padding:0 16px 16px}.owner-metrics{grid-template-columns:1fr}.owner-metrics>div{grid-template-columns:1fr auto;align-items:center;padding:14px;border-right:0;border-bottom:1px solid var(--a-line)}.owner-metrics strong{font-size:18px}.owner-toolbar{gap:12px}.period-caption{width:100%}.owner-actions label{flex-basis:100%}.payment-list article{flex-direction:column}.payment-value{text-align:left}.payment-dialog fieldset{grid-template-columns:1fr}.wide{grid-column:auto}}
.schedule-settings{border-top:1px solid var(--a-line);background:var(--a-bg)}.schedule-settings summary{padding:16px 22px;cursor:pointer;font-size:12px;font-weight:700}.schedule-form{display:flex;align-items:end;gap:12px;flex-wrap:wrap;padding:0 22px}.schedule-form label{display:grid;gap:7px;flex:1;min-width:170px;color:var(--a-muted);font-size:11px}.schedule-form button{min-height:40px}.outstanding-actions{display:grid;gap:10px;padding:18px 22px}.outstanding-actions article{display:flex;align-items:center;justify-content:space-between;gap:15px;padding:16px;border:1px solid var(--a-line);border-radius:12px;background:var(--a-bg)}.outstanding-actions article>div{display:grid;gap:6px}.outstanding-actions small,.outstanding-actions span{font-size:11px;color:var(--a-muted)}.outstanding-actions strong{font-size:22px;color:var(--a-cyan)}.settlement-list{display:grid;gap:12px;padding:0 22px 20px}.settlement-record{border:1px solid var(--a-line);border-radius:12px;overflow:hidden}.settlement-record>header{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:16px;background:var(--a-bg)}.settlement-record>header b{font-size:13px}.settlement-record>header small{display:block;margin-top:5px;font-size:11px;color:var(--a-muted)}.settlement-line{display:flex;align-items:center;gap:15px;flex-wrap:wrap;padding:16px;border-top:1px solid var(--a-line)}.settlement-amounts{flex:1;display:flex;gap:24px}.settlement-amounts span{display:grid;gap:6px;color:var(--a-muted);font-size:10px}.settlement-amounts b{color:var(--a-text);font-size:14px}.settlement-buttons{display:flex;gap:7px}.settlement-record>footer{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:12px 16px;border-top:1px solid var(--a-line)}.settlement-record footer small{color:var(--a-muted)}.adjustment-note{flex-basis:100%;font-size:11px;color:#d69420}@media(max-width:640px){.schedule-form{padding-inline:16px}.outstanding-actions{padding:16px}.outstanding-actions article{flex-wrap:wrap}.settlement-list{padding:0 16px 16px}.settlement-amounts{gap:12px;flex-basis:100%;justify-content:space-between}.settlement-amounts b{font-size:12px}.settlement-buttons{margin-left:auto}.settlement-record>footer{flex-wrap:wrap}}
</style>
