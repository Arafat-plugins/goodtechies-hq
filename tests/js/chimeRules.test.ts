import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { Chime } from '../../resources/js/lib/chimeRules.ts';
import { CHIME_QUIET_MS, CHIME_SAME_ARRIVAL_MS, chimeHeld, SHARED_SAME_COUNT_MS } from '../../resources/js/lib/chimeRules.ts';

const T = 1_000_000;
const message = (at: number, count = 1): Chime => ({ at, source: 'messages', count });
const task = (at: number, count = 1): Chime => ({ at, source: 'bell', count, aboutMessage: false });
const messageRow = (at: number, count = 1): Chime => ({ at, source: 'bell', count, aboutMessage: true });
const unknownBell = (at: number, count = 1): Chime => ({ at, source: 'bell', count });

test('the first chime is never held', () => {
    assert.equal(chimeHeld(task(T), null), false);
});

test('a task notification rings even right after a message (the client, 23 Dec 2026)', () => {
    assert.equal(chimeHeld(task(T + 1_000), message(T)), false);
    assert.equal(chimeHeld(task(T + 20_000), message(T)), false);
});

test('a message rings right after a task notification', () => {
    assert.equal(chimeHeld(message(T + 5_000), task(T)), false);
});

test('one DM rings once, whichever half is read first', () => {
    assert.equal(chimeHeld(message(T + 500), messageRow(T)), true);
    assert.equal(chimeHeld(messageRow(T + 500), message(T)), true);
    assert.equal(chimeHeld(message(T + CHIME_SAME_ARRIVAL_MS), messageRow(T)), false);
});

test('a bell count read without its rows keeps the careful rule', () => {
    assert.equal(chimeHeld(unknownBell(T + 5_000), message(T)), true);
    assert.equal(chimeHeld(message(T + 5_000), unknownBell(T)), true);
});

test('the same kind rings at most once per quiet window', () => {
    assert.equal(chimeHeld(task(T + CHIME_QUIET_MS - 1, 2), task(T, 1)), true);
    assert.equal(chimeHeld(task(T + CHIME_QUIET_MS, 2), task(T, 1)), false);
});

test('a second tab reaching the same count stays quiet', () => {
    assert.equal(chimeHeld(task(T + 60_000, 3), task(T, 3)), true);
    assert.equal(chimeHeld(task(T + SHARED_SAME_COUNT_MS, 3), task(T, 3)), false);
});
