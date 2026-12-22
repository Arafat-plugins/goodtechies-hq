// Decision 13-03 (docs/extension-api.md §4a): the main timer's pure helpers — the general-work
// label, the early-finish question and its 3–500 rule, the break dialog's answer, and the rule
// that a general-work entry is never buffered for the replay (which needs a task).
process.env.TZ = 'Asia/Dhaka';

import assert from 'node:assert/strict';
import { test } from 'node:test';

import {
    BREAK_NOTE_MAX,
    breakChoice,
    breakLine,
    DEFAULT_BREAK_REASONS,
    EARLY_REASON_MAX,
    earlyFinishQuestion,
    earlyReasonValid,
    entryTaskName,
    formatHourMinute,
    formatWorkDay,
    GENERAL_WORK_LABEL,
    replayTaskId,
} from '../../resources/js/Components/Timer/mainTimer.ts';

test('a null task reads as general work, never "No task"', () => {
    assert.equal(entryTaskName(null), 'General work');
    assert.equal(entryTaskName(undefined), GENERAL_WORK_LABEL);
    assert.equal(entryTaskName({ name: 'Homepage copy' }), 'Homepage copy');
});

test('hours and minutes read H:MM', () => {
    assert.equal(formatHourMinute(0), '0:00');
    assert.equal(formatHourMinute(12300), '3:25');
    assert.equal(formatHourMinute(18000), '5:00');
    assert.equal(formatHourMinute(59), '0:00');
    assert.equal(formatHourMinute(-5), '0:00');
    assert.equal(formatHourMinute(null), '0:00');
    assert.equal(formatHourMinute(36 * 3600 + 7 * 60), '36:07');
});

test('a work day is formatted from its parts, never shifted a day by the zone', () => {
    const saved = process.env.TZ;

    // West of Greenwich `new Date('2026-12-22')` is the 21st; the parts are not.
    process.env.TZ = 'America/New_York';
    assert.equal(formatWorkDay('2026-12-22'), 'Tue 22 Dec');
    process.env.TZ = saved;
    assert.equal(formatWorkDay('2026-12-22'), 'Tue 22 Dec');
    assert.equal(formatWorkDay('not a date'), 'not a date');
});

test('the early-finish question carries the day and both figures', () => {
    assert.equal(
        earlyFinishQuestion({ date: '2026-12-22', worked_seconds: 12300, target_seconds: 18000 }),
        'Your last working day (Tue 22 Dec) ended at 3:25 of 5:00. Why?',
    );
    assert.equal(earlyFinishQuestion(null), 'Your last working day ended early. Why?');
});

test('an early-finish reason is 3 to 500 characters once trimmed', () => {
    assert.equal(earlyReasonValid(''), false);
    assert.equal(earlyReasonValid('  ab  '), false);
    assert.equal(earlyReasonValid('abc'), true);
    assert.equal(earlyReasonValid(' Power cut in the area. '), true);
    assert.equal(earlyReasonValid('x'.repeat(EARLY_REASON_MAX)), true);
    assert.equal(earlyReasonValid('x'.repeat(EARLY_REASON_MAX + 1)), false);
});

test('a break needs a listed reason, and Other needs a note of at most 200', () => {
    const reasons = DEFAULT_BREAK_REASONS;

    assert.deepEqual(breakChoice(reasons, 'lunch', ''), { reason: 'lunch', note: null });
    assert.deepEqual(breakChoice(reasons, 'prayer', '  Jummah  '), { reason: 'prayer', note: 'Jummah' });
    assert.equal(breakChoice(reasons, null, ''), null);
    assert.equal(breakChoice(reasons, 'auto', ''), null);
    assert.equal(breakChoice(reasons, 'other', '   '), null);
    assert.deepEqual(breakChoice(reasons, 'other', 'Doctor'), { reason: 'other', note: 'Doctor' });
    assert.equal(breakChoice(reasons, 'other', 'x'.repeat(BREAK_NOTE_MAX + 1)), null);
    assert.deepEqual(breakChoice(reasons, 'other', 'x'.repeat(BREAK_NOTE_MAX)), { reason: 'other', note: 'x'.repeat(BREAK_NOTE_MAX) });
});

test('the server list wins over the fallback when it is given', () => {
    const server = [{ code: 'rest', label: 'Tea or rest', needs_note: false }];

    assert.deepEqual(breakChoice(server, 'rest', ''), { reason: 'rest', note: null });
    assert.equal(breakChoice(server, 'lunch', ''), null);
});

test('the break line names the reason', () => {
    assert.equal(breakLine({ reason: 'lunch', label: 'Lunch', note: null, started_at: '2026-12-23T13:00:00+06:00' }), 'On a break: Lunch');
    assert.equal(breakLine(null), 'On a break');
});

test('a general-work entry is not replayed; a task entry is', () => {
    assert.equal(replayTaskId({ task: null, started_at: '2026-12-23T09:00:00+06:00' }), null);
    assert.equal(replayTaskId({ task: { id: 12 }, started_at: null }), null);
    assert.equal(replayTaskId({ task: { id: 12 }, started_at: '2026-12-23T09:00:00+06:00' }), 12);
});
