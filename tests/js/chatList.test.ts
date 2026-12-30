// 2026-10-04: the Telegram-style chat list (`chatListEntries`), its row times
// (`formatListTime`) and which conversations get the two-sided layout (`threadLayout`),
// run by Node's own runner.
//
// The process is pinned to Dhaka before anything reads a date, so "today" and "this week" are
// decided in a fixed zone whatever machine runs this.
process.env.TZ = 'Asia/Dhaka';

import assert from 'node:assert/strict';
import { test } from 'node:test';

import {
    type ChatListEntry,
    type ConversationSummary,
    type MessageFolder,
    chatListEntries,
    folderChoices,
    foldersAround,
    formatListTime,
    threadLayout,
} from '../../resources/js/Components/Messages/messages.ts';

function row(partial: Partial<ConversationSummary> & Pick<ConversationSummary, 'id' | 'type' | 'label'>): ConversationSummary {
    return { group: null, unread_count: 0, last_message: null, ...partial };
}

function message(createdAt: string): ConversationSummary['last_message'] {
    return { author: 'Rahim', is_mine: false, excerpt: 'Hello', created_at: createdAt };
}

function chatIds(entries: ChatListEntry[]): (number | 'projects')[] {
    return entries.map((entry) => (entry.kind === 'chat' ? entry.row.id : 'projects'));
}

test('newest activity comes first', () => {
    const entries = chatListEntries([
        row({ id: 1, type: 'dm', label: 'Rahim', last_message: message('2026-10-04T10:00:00+06:00') }),
        row({ id: 2, type: 'team', label: 'Team', last_message: message('2026-10-04T11:00:00+06:00') }),
    ]);

    assert.deepEqual(chatIds(entries), [2, 1]);
});

test('projects collapse into one folder that only holds projects with messages', () => {
    const entries = chatListEntries([
        row({ id: 10, type: 'project', label: 'A', unread_count: 2, last_message: message('2026-10-04T09:00:00+06:00') }),
        row({ id: 11, type: 'project', label: 'B' }),
        row({ id: 12, type: 'project', label: 'C', unread_count: 1, last_message: message('2026-10-04T12:00:00+06:00') }),
        row({ id: 1, type: 'dm', label: 'Rahim', last_message: message('2026-10-04T10:00:00+06:00') }),
    ]);

    assert.deepEqual(chatIds(entries), ['projects', 1]);

    const folder = entries[0];
    assert.equal(folder.kind, 'projects');
    if (folder.kind !== 'projects') {
        return;
    }

    assert.deepEqual(folder.rows.map((r) => r.id), [12, 10]);
    assert.equal(folder.unread, 3);
    assert.equal(folder.latestAt, '2026-10-04T12:00:00+06:00');

    const everywhere = entries.flatMap((entry) => (entry.kind === 'chat' ? [entry.row.id] : entry.rows.map((r) => r.id)));
    assert.ok(!everywhere.includes(11));
});

test('there is no folder when no project has a message', () => {
    const entries = chatListEntries([
        row({ id: 10, type: 'project', label: 'A' }),
        row({ id: 1, type: 'dm', label: 'Rahim', last_message: message('2026-10-04T10:00:00+06:00') }),
    ]);

    assert.deepEqual(chatIds(entries), [1]);
});

test('rows without any message keep their order after the others', () => {
    const entries = chatListEntries([
        row({ id: 3, type: 'group', label: 'Design' }),
        row({ id: 4, type: 'dm', label: 'Karim' }),
        row({ id: 1, type: 'dm', label: 'Rahim', last_message: message('2026-10-04T10:00:00+06:00') }),
    ]);

    assert.deepEqual(chatIds(entries), [1, 3, 4]);
});

test('formatListTime writes the time as Telegram does', () => {
    const now = new Date('2026-10-04T12:00:00+06:00');

    assert.equal(formatListTime('2026-10-04T09:03:00+06:00', now), '9:03 am');
    assert.equal(formatListTime('2026-10-03T09:00:00+06:00', now), 'Sat');
    assert.match(formatListTime('2026-09-20T09:00:00+06:00', now), /^20 Sep/);
    assert.ok(formatListTime('2025-09-20T09:00:00+06:00', now).includes('2025'));
    assert.equal(formatListTime(null, now), '');
});

test('every conversation, a task discussion included, is drawn two-sided', () => {
    assert.equal(threadLayout('task'), 'sided');
    assert.equal(threadLayout('team'), 'sided');
    assert.equal(threadLayout('dm'), 'sided');
});

/* ------------------------------------------------------------ folders for groups (13-19) */

function folder(id: number, name: string, parentId: number | null = null, createdAt = '2026-01-01T00:00:00+06:00'): MessageFolder {
    return { id, parent_id: parentId, name, icon: null, created_at: createdAt };
}

function names(entries: ChatListEntry[]): unknown[] {
    return entries.map((entry) =>
        entry.kind === 'folder' ? [entry.folder.name, names(entry.entries)] : entry.kind === 'chat' ? entry.row.label : 'Projects',
    );
}

test('groups leave the main list for their folder, folders inside folders included', () => {
    const entries = chatListEntries(
        [
            row({ id: 1, type: 'dm', label: 'Rahim', last_message: message('2026-10-04T10:00:00+06:00') }),
            row({ id: 2, type: 'group', label: 'Website', folder_id: 6, unread_count: 2, last_message: message('2026-10-04T12:00:00+06:00') }),
            row({ id: 3, type: 'group', label: 'Office', folder_id: 5, unread_count: 1, last_message: message('2026-10-04T09:00:00+06:00') }),
            row({ id: 4, type: 'group', label: 'Loose', last_message: message('2026-10-04T11:00:00+06:00') }),
        ],
        [folder(5, 'Clients'), folder(6, 'Acme', 5)],
    );

    // The folder sits where its newest message, two levels down, puts it.
    assert.deepEqual(names(entries), [['Clients', [['Acme', ['Website']], 'Office']], 'Loose', 'Rahim']);

    const clients = entries[0];
    assert.ok(clients.kind === 'folder');
    assert.equal(clients.unread, 3);
    assert.equal(clients.latestAt, '2026-10-04T12:00:00+06:00');
    assert.deepEqual(clients.rows.map((r) => r.id), [2, 3]);
});

test('no conversation is lost or shown twice, whatever the folders say', () => {
    const rows = [
        row({ id: 1, type: 'group', label: 'In a folder not sent', folder_id: 99 }),
        row({ id: 2, type: 'group', label: 'In a folder whose parent was not sent', folder_id: 7 }),
        row({ id: 3, type: 'dm', label: 'Rahim', folder_id: 7 }),
    ];
    const entries = chatListEntries(rows, [folder(7, 'Orphan', 98)]);
    const shown = entries.flatMap((entry) => (entry.kind === 'chat' ? [entry.row.id] : entry.rows.map((r) => r.id)));

    assert.deepEqual([...shown].sort(), [1, 2, 3]);
    assert.ok(entries.some((entry) => entry.kind === 'chat' && entry.row.id === 1));
    assert.ok(entries.some((entry) => entry.kind === 'chat' && entry.row.id === 3));
});

test('a folder with no message sits where the day it was made puts it', () => {
    const entries = chatListEntries(
        [row({ id: 1, type: 'dm', label: 'Rahim', last_message: message('2026-10-04T10:00:00+06:00') })],
        [folder(5, 'Old', null, '2026-10-01T10:00:00+06:00'), folder(6, 'New', null, '2026-10-05T10:00:00+06:00')],
    );

    assert.deepEqual(names(entries), [['New', []], 'Rahim', ['Old', []]]);
});

test('the folders around a chat, and the choices of a picker', () => {
    const folders = [folder(6, 'Acme', 5), folder(5, 'Clients'), folder(7, 'Office')];

    assert.deepEqual(foldersAround(row({ id: 1, type: 'group', label: 'x', folder_id: 6 }), folders), [6, 5]);
    assert.deepEqual(foldersAround(row({ id: 1, type: 'group', label: 'x' }), folders), []);
    assert.deepEqual(foldersAround(undefined, folders), []);
    assert.deepEqual(folderChoices(folders), [
        { id: 5, label: 'Clients', level: 1 },
        { id: 6, label: 'Clients / Acme', level: 2 },
        { id: 7, label: 'Office', level: 1 },
    ]);
});
