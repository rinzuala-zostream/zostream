import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { adminDateParts, formatAdminDate, parseAdminDate } from '../../resources/js/admin/lib/adminDate.js';
import { formatMessageTime } from '../../resources/js/admin/lib/messageTime.js';

test('ISO offsets and SQL timestamps display the same India time', () => {
    const expected = '09 Dec 2026 · 3:45 PM IST';
    for (const value of ['2026-12-09T10:15:00Z', '2026-12-09T15:45:00+05:30', '2026-12-09 15:45:00', '2026-12-09T10:15:00.123456Z', 'Dec 9, 2026 03:45:00 PM']) {
        assert.equal(formatAdminDate(value), expected, value);
    }
});

test('midnight and timezone changes retain the actual calendar day and time', () => {
    assert.equal(formatAdminDate('2026-12-09T20:00:00Z'), '10 Dec 2026 · 1:30 AM IST');
    assert.equal(formatAdminDate('2026-12-09 00:00:00'), '09 Dec 2026 · 12:00 AM IST');
    assert.equal(formatAdminDate('2026-12-09T15:45:00-08:00'), '10 Dec 2026 · 5:15 AM IST');
});

test('calendar dates omit invented time and explicit date-only formatting remains available', () => {
    assert.deepEqual(adminDateParts('2026-12-09'), { date: '09 Dec 2026', time: '', datetime: '2026-12-09' });
    assert.equal(formatAdminDate('2026-12-09T10:15:00Z', false), '09 Dec 2026');
    assert.equal(adminDateParts('2026-12-09T10:15:00Z').datetime, '2026-12-09T10:15:00.000Z');
});

test('missing, malformed and impossible dates are safe placeholders', () => {
    for (const value of [null, undefined, '', ' ', 'invalid', '0000-00-00', '2026-02-30', '2026-13-01', '2026-12-09 25:00:00', new Date(NaN)]) {
        assert.equal(formatAdminDate(value), '—');
        assert.equal(parseAdminDate(value), null);
    }
    assert.equal(formatAdminDate('2024-02-29'), '29 Feb 2024');
});

test('admin dates and message times are independent of browser timezone', () => {
    const moduleUrl = new URL('../../resources/js/admin/lib/adminDate.js', import.meta.url).href;
    const messageUrl = new URL('../../resources/js/admin/lib/messageTime.js', import.meta.url).href;
    const source = `import { formatAdminDate } from ${JSON.stringify(moduleUrl)}; import { formatMessageTime } from ${JSON.stringify(messageUrl)}; console.log(JSON.stringify([formatAdminDate('2026-12-09'),formatAdminDate('2026-12-09 15:45:00'),formatAdminDate('2026-12-09T10:15:00Z'),formatMessageTime('2020-12-09T10:15:00Z')]));`;
    const outputs = ['UTC', 'America/Los_Angeles', 'Asia/Kolkata'].map(TZ => execFileSync(process.execPath, ['--input-type=module', '-e', source], { env: { ...process.env, TZ }, encoding: 'utf8' }));
    assert.equal(outputs[0], outputs[1]); assert.equal(outputs[1], outputs[2]);
    assert.match(formatMessageTime('2020-12-09T10:15:00Z'), /9 Dec 2020 · 3:45 PM IST/);
});
