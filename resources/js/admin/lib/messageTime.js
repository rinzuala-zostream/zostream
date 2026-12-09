import { ADMIN_TIME_ZONE, adminDateParts, parseAdminDate } from './adminDate.js';
const dayFormatter = new Intl.DateTimeFormat('en-IN', { timeZone: ADMIN_TIME_ZONE, day: 'numeric', month: 'short' });
const dateFormatter = new Intl.DateTimeFormat('en-IN', { timeZone: ADMIN_TIME_ZONE, day: 'numeric', month: 'short', year: 'numeric' });
const dayKey = new Intl.DateTimeFormat('en-CA', { timeZone: ADMIN_TIME_ZONE, year: 'numeric', month: '2-digit', day: '2-digit' });

function sameDay(left, right) {
    return dayKey.format(left) === dayKey.format(right);
}

export function formatMessageTime(value) {
    if (!value) return '';
    const messageDate = parseAdminDate(value);
    if (!messageDate) return '';

    const today = new Date();
    const yesterday = new Date(today.getTime() - 86400000);
    const time = adminDateParts(messageDate, true).time;

    if (sameDay(messageDate, today)) return `Today · ${time}`;
    if (sameDay(messageDate, yesterday)) return `Yesterday · ${time}`;
    if (dayKey.format(messageDate).slice(0, 4) === dayKey.format(today).slice(0, 4)) return `${dayFormatter.format(messageDate)} · ${time}`;
    return `${dateFormatter.format(messageDate)} · ${time}`;
}
