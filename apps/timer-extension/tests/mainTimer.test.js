import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    controlsFor,
    taskLabel,
    formatHm,
    formatDay,
    earlyFinishQuestion,
    earlyReasonError,
    breakReasons,
    breakPayload,
    todayRows,
} from '../src/lib/mainTimer.js';
import { badgeFor } from '../src/lib/badge.js';

const REASONS = [
    { code: 'lunch', label: 'Lunch', needs_note: false },
    { code: 'prayer', label: 'Prayer', needs_note: false },
    { code: 'tea', label: 'Tea or rest', needs_note: false },
    { code: 'personal', label: 'Personal', needs_note: false },
    { code: 'other', label: 'Other', needs_note: true },
];
const entry = (over = {}) => ({ id: 41, task: { id: 7, name: 'Homepage' }, elapsed_seconds: 600, state: 'running', ...over });

test('nothing running: Start work, with the early finish when one is owed', () => {
    assert.equal(controlsFor({ running: null }).mode, 'start');
    assert.equal(controlsFor(null).mode, 'start');
    assert.equal(controlsFor({ running: null }).earlyFinish, null);
    const early = { date: '2026-12-22', worked_seconds: 12300, target_seconds: 18000 };
    assert.deepEqual(controlsFor({ running: null, early_finish: early }).earlyFinish, early);
    assert.equal(controlsFor({ running: null, early_finish: { worked_seconds: 1 } }).earlyFinish, null);
    assert.equal(controlsFor({ running: entry({ state: 'stopped' }) }).mode, 'start');
});

test('running on a task: switch and Stop task are offered', () => {
    const c = controlsFor({ running: entry() });
    assert.equal(c.mode, 'working');
    assert.equal(c.taskLabel, 'Homepage');
    assert.equal(c.canSwitch, true);
    assert.equal(c.canStopTask, true);
});

test('running general work: "General work", never "No task", and no Stop task', () => {
    const c = controlsFor({ running: entry({ task: null }) });
    assert.equal(c.mode, 'working');
    assert.equal(c.taskLabel, 'General work');
    assert.equal(c.canStopTask, false);
    assert.equal(taskLabel({ task: null }), 'General work');
    assert.equal(taskLabel(undefined), 'General work');
});

test('paused: on a break with its label; no switching', () => {
    const c = controlsFor({ running: entry({ state: 'paused' }), break: { reason: 'lunch', label: 'Lunch', note: null, started_at: '…' } });
    assert.equal(c.mode, 'break');
    assert.equal(c.breakLabel, 'Lunch');
    assert.equal(c.canSwitch, false);
    assert.equal(controlsFor({ running: entry({ state: 'paused' }), break: null }).breakLabel, null);
});

test('H:MM and the day are formatted for the early-finish question', () => {
    assert.equal(formatHm(12300), '3:25');
    assert.equal(formatHm(18000), '5:00');
    assert.equal(formatHm(-5), '0:00');
    assert.equal(formatHm(undefined), '0:00');
    assert.equal(formatDay('2026-12-22'), 'Tue 22 Dec');
    assert.equal(formatDay('nonsense'), 'nonsense');
    assert.equal(
        earlyFinishQuestion({ date: '2026-12-22', worked_seconds: 12300, target_seconds: 18000 }),
        'Your last working day (Tue 22 Dec) ended at 3:25 of 5:00. Why?',
    );
});

test('the early-finish reason is 3 to 500 characters, trimmed', () => {
    assert.equal(earlyReasonError('ok'), 'Please write at least 3 characters.');
    assert.equal(earlyReasonError('   ab  '), 'Please write at least 3 characters.');
    assert.equal(earlyReasonError(undefined), 'Please write at least 3 characters.');
    assert.equal(earlyReasonError('Doctor'), null);
    assert.equal(earlyReasonError('x'.repeat(500)), null);
    assert.equal(earlyReasonError('x'.repeat(501)), 'Please keep it to 500 characters.');
});

test('a break needs a reason from the list; Other needs a note of at most 200', () => {
    assert.deepEqual(breakPayload(REASONS, 'lunch', 'ignored'), { payload: { reason: 'lunch' } });
    assert.deepEqual(breakPayload(REASONS, '', ''), { error: 'Choose a reason for the break.' });
    assert.deepEqual(breakPayload(REASONS, 'nap', ''), { error: 'Choose a reason for the break.' });
    assert.deepEqual(breakPayload(REASONS, 'other', '  '), { error: 'Please add a short note.' });
    assert.deepEqual(breakPayload(REASONS, 'other', ' Bank '), { payload: { reason: 'other', note: 'Bank' } });
    assert.deepEqual(breakPayload(REASONS, 'other', 'x'.repeat(201)), { error: 'Please keep the note to 200 characters.' });
});

test('break reasons come from the State; malformed ones are left out', () => {
    assert.deepEqual(breakReasons({ break_reasons: REASONS }), REASONS);
    assert.deepEqual(breakReasons({ break_reasons: [null, { code: '', label: 'x' }, { code: 'a' }] }), []);
    assert.deepEqual(breakReasons({}), []);
    assert.deepEqual(breakReasons(null), []);
});

test('today per task adds the running entry to its own row', () => {
    const state = {
        running: entry(),
        today: { by_task: [
            { task_id: 7, title: 'Homepage', project: 'Woodford', seconds: 1800 },
            { task_id: null, title: null, project: null, seconds: 1200 },
            { task_id: 9, title: 'Empty', project: null, seconds: 0 },
        ] },
    };
    assert.deepEqual(todayRows(state, 600), [
        { taskId: 7, label: 'Homepage', seconds: 2400 },
        { taskId: null, label: 'General work', seconds: 1200 },
    ]);
});

test('today per task: a running general-work entry with no row yet gets its own', () => {
    const state = { running: entry({ task: null }), today: { by_task: [{ task_id: 7, title: 'Homepage', seconds: 60 }] } };
    assert.deepEqual(todayRows(state, 0), [
        { taskId: 7, label: 'Homepage', seconds: 60 },
        { taskId: null, label: 'General work', seconds: 0 },
    ]);
    assert.deepEqual(todayRows({ running: null, today: {} }, 0), []);
    assert.deepEqual(todayRows(null, 0), []);
});

test('the badge copes with a general-work entry', () => {
    const now = Date.parse('2026-12-23T10:00:00Z');
    const state = { server_time: new Date(now).toISOString(), running: entry({ task: null, elapsed_seconds: 3720 }) };
    assert.equal(badgeFor(state, now, 0).text, '1:02');
});
