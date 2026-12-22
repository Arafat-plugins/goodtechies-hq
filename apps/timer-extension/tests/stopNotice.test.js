import { test } from 'node:test';
import assert from 'node:assert/strict';
import { stopNotice, stopLine } from '../src/lib/stopNotice.js';

const running = { running: { id: 7, state: 'running' }, heartbeat_timeout_minutes: 5 };
const stopped = (over = {}) => ({
    running: null,
    heartbeat_timeout_minutes: 5,
    last_stop: { entry_id: 7, task: 'Woodford keyword check', ended_at: '2026-12-22T15:12:00+06:00', reason: 'Stopped automatically: …', by_server: true, ...over },
});

test('a stop the server made, right after running, is announced with the task', () => {
    const notice = stopNotice(running, stopped());
    assert.ok(notice);
    assert.equal(notice.title, 'Your goodERP timer stopped');
    assert.match(notice.message, /^Woodford keyword check stopped at /);
    assert.match(notice.message, /for 5 minutes/);
});

test('a stop the person pressed says nothing', () => {
    assert.equal(stopNotice(running, stopped({ by_server: false, reason: null })), null);
});

test('nothing is said when the timer was not running before', () => {
    assert.equal(stopNotice({ running: null }, stopped()), null);
    assert.equal(stopNotice({ running: { id: 7, state: 'paused' } }, stopped()), null);
    assert.equal(stopNotice(null, stopped()), null);
});

test('nothing is said about a different session', () => {
    assert.equal(stopNotice(running, stopped({ entry_id: 8 })), null);
});

test('nothing is said while something runs', () => {
    assert.equal(stopNotice(running, { ...stopped(), running: { id: 9, state: 'running' } }), null);
});

test('a task name that looks like a placeholder is left as it is', () => {
    const notice = stopNotice(running, stopped({ task: 'Fix HH:MM and N_MINUTES' }));
    assert.match(notice.message, /^Fix HH:MM and N_MINUTES stopped at /);
});

test('the popup line appears only after a stop the server made', () => {
    assert.match(stopLine(stopped()), /^Your last timer stopped by itself at .+ for 5 minutes\.$/);
    assert.equal(stopLine(stopped({ by_server: false })), null);
    assert.equal(stopLine({ running: { id: 1, state: 'running' } }), null);
    assert.equal(stopLine(undefined), null);
});

test('a general-work entry (no task) the server stopped is announced without a task name', () => {
    const notice = stopNotice(running, stopped({ task: null }));
    assert.match(notice.message, /^Your timer stopped at /);
});
