<script setup>
import { computed } from 'vue';
import { adminDateParts } from '../lib/adminDate';
const props = defineProps({ value: [String, Number, Date], includeTime: { type: Boolean, default: undefined } });
const parts = computed(() => adminDateParts(props.value, props.includeTime));
</script>

<template>
    <time v-if="parts.datetime" class="admin-date" :datetime="parts.datetime" :title="[parts.date, parts.time].filter(Boolean).join(' · ')"><span>{{ parts.date }}</span><small v-if="parts.time">{{ parts.time }}</small></time>
    <span v-else class="admin-date-empty">—</span>
</template>

<style scoped>
.admin-date{display:inline-flex;flex-direction:column;gap:4px;white-space:nowrap;font-variant-numeric:tabular-nums;line-height:1.4;text-transform:none;letter-spacing:normal}.admin-date>span{font-size:13px;font-weight:500;color:var(--a-text)}.admin-date>small{display:block;margin:0;font-size:11px;font-weight:400;color:var(--a-muted);line-height:1.4}
</style>
