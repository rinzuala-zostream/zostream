export const ADMIN_TIME_ZONE = 'Asia/Kolkata';
const dateFormatter = new Intl.DateTimeFormat('en-IN', { timeZone: ADMIN_TIME_ZONE, day: '2-digit', month: 'short', year: 'numeric' });
const timeFormatter = new Intl.DateTimeFormat('en-IN', { timeZone: ADMIN_TIME_ZONE, hour: 'numeric', minute: '2-digit', hour12: true });

// Offset-free SQL timestamps use the application's timezone. ISO offsets are preserved.
export function parseAdminDate(value) {
    if (value == null || value === '') return null;
    if (value instanceof Date) return Number.isNaN(value.getTime()) ? null : new Date(value);
    if (typeof value === 'number') {
        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? null : date;
    }
    const text = String(value).trim();
    const parts = text.match(/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})?)?$/i);
    let date;
    if (parts) {
        const [, year, month, day, hour = '00', minute = '00', second = '00', fraction = '', zone = '+05:30'] = parts;
        const calendar = new Date(Date.UTC(Number(year), Number(month) - 1, Number(day)));
        if (calendar.getUTCFullYear() !== Number(year) || calendar.getUTCMonth() !== Number(month) - 1 || calendar.getUTCDate() !== Number(day)
            || Number(hour) > 23 || Number(minute) > 59 || Number(second) > 59) return null;
        date = new Date(`${year}-${month}-${day}T${hour}:${minute}:${second}${fraction.slice(0, 4)}${zone}`);
    } else {
        // Legacy user dates, for example "Dec 9, 2026 03:45:00 PM".
        if (!/[a-z]{3}/i.test(text) || !/\d{4}/.test(text)) return null;
        const hasZone = /(?:Z|[+-]\d{2}:?\d{2}|GMT|UTC)\s*$/i.test(text);
        date = new Date(hasZone ? text : `${text} GMT+0530`);
    }
    return Number.isNaN(date.getTime()) ? null : date;
}

export function adminDateParts(value, includeTime = undefined) {
    const date = parseAdminDate(value);
    if (!date) return { date: '—', time: '', datetime: undefined };
    const hasTime = value instanceof Date || typeof value === 'number' || /\d{1,2}:\d{2}/.test(String(value));
    return {
        date: dateFormatter.format(date),
        time: (includeTime ?? hasTime) ? `${timeFormatter.format(date).replace(/am|pm/gi, value => value.toUpperCase())} IST` : '',
        datetime: /^\d{4}-\d{2}-\d{2}$/.test(String(value)) ? String(value) : date.toISOString(),
    };
}

export function formatAdminDate(value, includeTime = undefined) {
    const parts = adminDateParts(value, includeTime);
    return parts.time ? `${parts.date} · ${parts.time}` : parts.date;
}
