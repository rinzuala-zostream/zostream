<script setup>
import { formatAdminDate, parseAdminDate } from '../lib/adminDate';
import { computed, onBeforeUnmount, onMounted, ref, useId } from 'vue';
import { deviceTypeLabel } from '../lib/platforms';

const props = defineProps({ purchase: { type: Object, required: true }, title: String });
const emit = defineEmits(['close']);
const id = useId(); const dialog = ref(null); const previousFocus = document.activeElement;
const now = ref(Date.now()); let timer;
const date = value => value ? formatAdminDate(value) : 'Not recorded';
const expiry = computed(() => props.purchase.access?.expires_at);
const remaining = computed(() => expiry.value ? Math.max(0, Math.ceil((parseAdminDate(expiry.value)?.getTime() - now.value) / 1000)) : null);
const status = computed(() => remaining.value === 0 ? 'expired' : props.purchase.access?.status || 'unknown');
const statusLabel = computed(() => ({ active: 'Rental active · Can still watch', expired: 'Rental expired · Access ended', scheduled: 'Rental has not started', unknown: 'Access could not be confirmed' }[status.value]));
const timeLeft = computed(() => {
    if (remaining.value == null) return 'Unknown';
    if (!remaining.value) return 'No time remaining';
    const days = Math.floor(remaining.value / 86400); const hours = Math.floor(remaining.value % 86400 / 3600); const minutes = Math.floor(remaining.value % 3600 / 60);
    return `${days}d ${hours}h ${minutes}m`;
});
const fields = computed(() => [
    ['Content', props.title], ['Content ID', props.purchase.movie_id],
    ['User name', props.purchase.user?.name], ['Username', props.purchase.user?.username ? `@${props.purchase.user.username}` : null],
    ['User UID', props.purchase.user_id], ['Email', props.purchase.user?.mail],
    ['Phone', props.purchase.user?.auth_phone || props.purchase.user?.call],
    ['Device category', deviceTypeLabel(props.purchase.device_type)],
    ['Payment status', props.purchase.status], ['Gateway', props.purchase.payment_gateway],
    ['Payment method', props.purchase.payment_method], ['Payment type', props.purchase.payment_type],
    ['Transaction ID', props.purchase.transaction_id],
    ['Amount paid', new Intl.NumberFormat('en-IN', { style: 'currency', currency: props.purchase.currency || 'INR' }).format(Number(props.purchase.amount) || 0)],
    ['Purchase date', date(props.purchase.payment_date)], ['Record created', date(props.purchase.created_at)],
    ['Access expires', date(expiry.value)], ['Time remaining', timeLeft.value],
    ['Rental period', props.purchase.rental_period ? `${props.purchase.rental_period} days` : null],
    ['Expiry basis', props.purchase.access?.expiry_basis],
    ['Payment source', props.purchase.source === 'legacy' ? 'Legacy payment' : 'Current payment'], ['Record ID', props.purchase.id],
]);
onMounted(() => { dialog.value.showModal(); timer = setInterval(() => { now.value = Date.now(); }, 1000); });
onBeforeUnmount(() => { clearInterval(timer); dialog.value?.close(); if (previousFocus?.isConnected) previousFocus.focus(); });
</script>

<template>
    <dialog ref="dialog" class="ppv-purchase-dialog" :aria-labelledby="`${id}-title`" @cancel.prevent="emit('close')" @click="$event.target === dialog && emit('close')">
        <header><div><small>PPV PURCHASE</small><h2 :id="`${id}-title`">Payment &amp; access details</h2></div><button type="button" class="admin-secondary" aria-label="Close purchase details" autofocus @click="emit('close')">Close</button></header>
        <section class="purchase-access" :data-status="status" aria-live="polite"><strong>{{ statusLabel }}</strong><p v-if="status === 'active'">{{ timeLeft }} remaining · Valid until {{ date(expiry) }}.</p><p v-else-if="status === 'expired'">Expired on {{ date(expiry) }}. A new rental is needed unless another valid purchase covers this content.</p><p v-else-if="status === 'unknown'">The expiry or rental period is missing. This payment alone cannot confirm viewing access.</p><p v-else>Access starts on the recorded purchase date.</p></section>
        <p class="purchase-note">Rental validity applies to this purchase and its device category. Playback also requires available content and a valid signed-in device. This shows access eligibility, not whether the user has watched the video.</p>
        <dl><div v-for="[label, value] in fields" :key="label"><dt>{{ label }}</dt><dd>{{ value ?? 'Not recorded' }}</dd></div></dl>
        <footer><small>Record checked: {{ date(purchase.access?.checked_at) }}</small><button type="button" class="admin-primary" @click="emit('close')">Done</button></footer>
    </dialog>
</template>

<style scoped>
.ppv-purchase-dialog{width:min(820px,calc(100vw - 32px));max-height:88dvh;overflow:auto;box-sizing:border-box;padding:24px;border:1px solid var(--a-line);border-radius:18px;background:var(--a-panel);color:var(--a-text)}.ppv-purchase-dialog::backdrop{background:rgb(0 0 0 / .65)}header,footer{display:flex;align-items:center;justify-content:space-between;gap:16px}header small{color:var(--a-cyan);letter-spacing:.12em;font-size:11px}h2{margin:7px 0;font-size:21px}.purchase-access{margin-top:20px;padding:16px;border:1px solid var(--a-line);border-radius:12px;background:var(--a-bg)}.purchase-access[data-status=active]{border-color:var(--a-cyan)}.purchase-access[data-status=active] strong{color:var(--a-cyan)}.purchase-access[data-status=expired] strong{color:#fda4af}.purchase-access strong{font-size:17px}.purchase-access p,.purchase-note{font-size:13px;line-height:1.6;color:var(--a-muted)}.purchase-access p{margin:7px 0 0}dl{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px 24px;margin:22px 0}dt{font-size:12px;color:var(--a-muted)}dd{margin:6px 0 0;font-size:14px;font-weight:600;overflow-wrap:anywhere}footer{padding-top:18px;border-top:1px solid var(--a-line)}footer small{color:var(--a-muted);font-size:11px}@media(max-width:600px){.ppv-purchase-dialog{padding:18px}dl{grid-template-columns:1fr}h2{font-size:18px}}
</style>
