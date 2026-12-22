// popup.js — the toolbar popup. Talks to the worker only through send().

import { TEXT } from '../ui/text.js';
import { send, every, fmt } from '../ui/client.js';
import { needsPermission, originOf } from '../lib/api.js';
import { stopLine } from '../lib/stopNotice.js';
import { controlsFor, earlyFinishQuestion, earlyReasonError, breakReasons, breakPayload, todayRows, formatHm } from '../lib/mainTimer.js';

const $ = (id) => document.getElementById(id);

let view = null;          // the worker's last view
let reconnect = false;    // a reply said the token is gone
let tasksLoaded = false;  // the task list is fetched once per main-timer stretch
let taskList = [];        // the open tasks last fetched; the project picker filters them
let formFilled = false;   // server/device fields are prefilled once, then left to the person
let earlyAsked = null;    // the early_finish of a 422 early_reason_required, until a start succeeds
let breakOpen = false;    // the break reason form is showing
let busy = false;

// ---------------------------------------------------------------------------
// Text
// ---------------------------------------------------------------------------

function applyText() {
    for (const el of document.querySelectorAll('[data-text]')) {
        el.textContent = TEXT[el.dataset.text];
    }
}

function defaultDeviceName() {
    const brands = navigator.userAgentData?.brands ?? [];
    return brands.some((b) => /edge/i.test(b.brand)) ? TEXT.DEVICE_DEFAULT_EDGE : TEXT.DEVICE_DEFAULT_CHROME;
}

function errorText(reply) {
    if (reply?.data?.message) {
        return reply.data.message;
    }
    switch (reply?.error) {
        case 'invalid_server':
            return TEXT.ERROR_INVALID_SERVER;
        case 'not_paired':
            return TEXT.ERROR_NOT_PAIRED;
        case 'no_timer_entry':
            return TEXT.ERROR_NO_ENTRY;
        default:
            return TEXT.ERROR_GENERIC;
    }
}

function showError(message) {
    $('error').textContent = message ?? '';
    $('error').hidden = !message;
}

// ---------------------------------------------------------------------------
// Replies
// ---------------------------------------------------------------------------

/** Adopt any reply: a bare view, or an API result {ok, status, data, offline?, reconnect?, view?}. */
function handle(reply) {
    if (!reply || typeof reply !== 'object') {
        return reply;
    }
    if (reply.view) {
        view = reply.view;
    } else if ('token' in reply && 'server' in reply) {
        view = reply;
    }
    if (reply.reconnect) {
        reconnect = true;
    }
    if (reply.offline) {
        $('offline').hidden = false;
    } else if (reply.ok === true) {
        $('offline').hidden = true;
    }
    if (view?.token) {
        reconnect = false;
    }
    render();
    return reply;
}

/** Run one command with the controls disabled; show the server's message on failure. */
async function run(cmd, payload) {
    if (busy) {
        return null;
    }
    busy = true;
    setDisabled(true);
    showError('');
    try {
        const reply = await send(cmd, payload);
        if (reply && reply.ok === false && !reply.offline && reply.data?.error !== 'early_reason_required') {
            showError(errorText(reply));
        }
        if (reply && reply.ok === false && !reply.view) {
            handle(await send('getState'));
        }
        return handle(reply);
    } catch {
        showError(TEXT.ERROR_GENERIC);
        return null;
    } finally {
        busy = false;
        setDisabled(false);
    }
}

function setDisabled(on) {
    for (const el of document.querySelectorAll('main button, main input, main select, main textarea')) {
        el.disabled = on;
    }
}

// ---------------------------------------------------------------------------
// Render
// ---------------------------------------------------------------------------

function mode() {
    if (!view) {
        return null;
    }
    if (!view.token) {
        return reconnect || view.device ? 'reconnect' : 'pair';
    }
    const state = view.state?.running?.state;
    return state === 'running' || state === 'paused' ? 'run' : 'idle';
}

function render() {
    const m = mode();
    $('pair').hidden = m !== 'pair' && m !== 'reconnect';
    $('idle').hidden = m !== 'idle';
    $('run').hidden = m !== 'run';

    if (m === 'pair' || m === 'reconnect') {
        $('pair-heading').textContent = m === 'reconnect' ? TEXT.RECONNECT_HEADING : TEXT.PAIR_HEADING;
        $('reconnect-line').hidden = m !== 'reconnect';
        if (!formFilled) {
            $('server').value = view.server ?? '';
            $('device-name').value = defaultDeviceName();
            formFilled = true;
        }
    }

    // December 2026 issue list, phase 2: after a stop the server made, say why above the picker.
    const line = m === 'idle' ? stopLine(view.state) : null;
    $('stop-line').textContent = line ?? '';
    $('stop-line').hidden = line === null;

    // The main timer (docs/extension-api.md §4a): the task picker switches the running time.
    if (m !== 'run') {
        tasksLoaded = false;
    } else if (!tasksLoaded) {
        tasksLoaded = true;
        loadTasks();
    }

    const controls = m === 'run' || m === 'idle' ? controlsFor(view.state) : null;

    if (m === 'idle') {
        const early = controls.earlyFinish ?? earlyAsked;
        $('early').hidden = early === null;
        $('early-question').textContent = early === null ? '' : earlyFinishQuestion(early);
    } else {
        earlyAsked = null;
    }

    if (m === 'run') {
        const paused = controls.mode === 'break';
        if (paused) {
            breakOpen = false;
        }
        $('task-name').textContent = controls.taskLabel;
        $('break-line').textContent = controls.breakLabel === null ? '' : TEXT.ON_BREAK.replace('LABEL', () => controls.breakLabel);
        $('break-line').hidden = controls.breakLabel === null;
        $('pause').hidden = paused;
        $('resume').hidden = !paused;
        $('break-form').hidden = !breakOpen;
        $('switch-form').hidden = !controls.canSwitch || breakOpen;
        $('stop-task').hidden = !controls.canStopTask;
    } else {
        breakOpen = false;
    }

    const chip = $('status-chip');
    if (m === 'run') {
        const paused = view.state.running.state === 'paused';
        chip.textContent = paused ? TEXT.STATUS_PAUSED : TEXT.STATUS_RUNNING;
        chip.dataset.state = view.state.running.state;
        chip.hidden = false;
    } else {
        chip.hidden = true;
    }

    tick();
}

/** The per-second part: counter, today, left today. */
function tick() {
    if (!view?.token || !view.state) {
        return;
    }
    const state = view.state;
    const now = Date.now();
    const offset = fmt.clockOffset(state.server_time, view.state_at);
    const elapsed = fmt.elapsedSeconds(state, now, offset);
    $('counter').textContent = fmt.formatHms(elapsed);

    const counted = (Number(state.today?.counted_seconds) || 0) + elapsed;
    const target = state.today?.target_seconds;
    const todayText = target === null || target === undefined
        ? `${TEXT.TODAY_LABEL} ${fmt.formatDuration(counted)}`
        : `${TEXT.TODAY_LABEL} ${fmt.formatDuration(counted)} ${TEXT.TODAY_OF} ${fmt.formatDuration(target)}`;
    const left = fmt.leftTodaySeconds(state, now, offset);
    for (const el of document.querySelectorAll('[data-today]')) {
        el.textContent = todayText;
    }
    for (const el of document.querySelectorAll('[data-left]')) {
        el.textContent = left === null ? '' : `${fmt.formatDuration(left)} ${TEXT.LEFT_TODAY}`;
        el.hidden = left === null;
    }

    // Today per task: the server's finished rows plus the running entry's live time on its own row.
    const rows = todayRows(state, elapsed);
    for (const list of document.querySelectorAll('[data-by-task]')) {
        list.replaceChildren(...rows.map((row) => {
            const item = document.createElement('li');
            const label = document.createElement('span');
            label.className = 'label';
            label.textContent = row.label;
            const time = document.createElement('span');
            time.textContent = formatHm(row.seconds);
            item.append(label, time);
            return item;
        }));
    }
}

async function loadTasks() {
    const reply = await send('getTasks').catch(() => null);
    handle(reply);
    const tasks = reply?.ok ? (reply.data?.tasks ?? []) : [];

    // Project names A–Z ignoring case; tasks without a project ('' key) come last.
    const keys = new Set(tasks.map((task) => task.project ?? ''));
    const projects = [...keys]
        .filter((key) => key !== '')
        .sort((a, b) => a.localeCompare(b, undefined, { sensitivity: 'base' }));
    if (keys.has('')) {
        projects.push('');
    }
    let chosen = projects[0];
    try {
        const stored = await chrome.storage.local.get('popup_project');
        if (projects.includes(stored?.popup_project)) {
            chosen = stored.popup_project;
        }
    } catch {
        // Not remembered: the first project stays chosen.
    }

    taskList = tasks;
    const picker = $('project');
    picker.replaceChildren();
    for (const key of projects) {
        picker.add(new Option(key === '' ? TEXT.NO_PROJECT : key, key));
    }
    if (projects.length) {
        picker.value = chosen;
        fillTasksFor(chosen);
    } else {
        $('task').replaceChildren();
    }
    $('no-tasks').hidden = !reply?.ok || tasks.length > 0;
    if (reply && reply.ok === false && !reply.offline) {
        showError(errorText(reply));
    }
}

/** Offer one project's tasks ('' = no project); a project with a single task has it preselected. */
function fillTasksFor(projectKey) {
    const select = $('task');
    select.replaceChildren();
    const placeholder = new Option(TEXT.TASK_PLACEHOLDER, '');
    placeholder.disabled = true;
    placeholder.selected = true;
    select.add(placeholder);
    const matching = taskList.filter((task) => (task.project ?? '') === projectKey);
    for (const task of matching) {
        select.add(new Option(task.title, String(task.id)));
    }
    if (matching.length === 1) {
        select.value = String(matching[0].id);
    }
}

// ---------------------------------------------------------------------------
// Actions
// ---------------------------------------------------------------------------

async function onConnect(event) {
    event.preventDefault();
    const server = $('server').value.trim();
    const code = $('code').value.replace(/\s+/g, '').toUpperCase();
    const deviceName = $('device-name').value.trim() || defaultDeviceName();
    $('code').value = code;
    if (code.length !== 8) {
        showError(TEXT.CODE_TOO_SHORT);
        $('code').focus();
        return;
    }
    const payload = { server, code, device_name: deviceName };
    $('connect').textContent = TEXT.CONNECTING;
    try {
        // Ask for a non-manifest server's permission here, in the click, before any
        // await on the worker: Chrome only grants it during the user gesture.
        let missing = false;
        try {
            missing = needsPermission(server);
        } catch {
            missing = false; // not a valid address: the worker answers invalid_server
        }
        if (missing) {
            const granted = await chrome.permissions.request({ origins: [originOf(server) + '/*'] });
            if (!granted) {
                showError(TEXT.PERMISSION_DENIED);
                return;
            }
        }
        let reply = await send('pair', payload);
        if (reply?.needsPermission) {
            const granted = await chrome.permissions.request({ origins: [reply.needsPermission] });
            if (!granted) {
                showError(TEXT.PERMISSION_DENIED);
                return;
            }
            reply = await run('pair', payload);
        } else {
            if (reply && reply.ok === false && !reply.offline) {
                showError(errorText(reply));
            }
            handle(reply);
        }
        if (reply?.ok) {
            $('code').value = '';
            showError('');
        }
    } catch {
        showError(TEXT.ERROR_GENERIC);
    } finally {
        $('connect').textContent = TEXT.CONNECT;
    }
}

/** Start work: general work, with the early-finish reason when one is owed. */
async function onStart(event) {
    event.preventDefault();
    const payload = { task_id: null };
    if (!$('early').hidden) {
        const reason = $('early-reason').value.trim();
        const problem = earlyReasonError(reason);
        if (problem) {
            showError(problem);
            $('early-reason').focus();
            return;
        }
        payload.early_reason = reason;
    }
    const reply = await run('start', payload);
    if (reply?.data?.error === 'early_reason_required') {
        // The server owes us the question: ask it, then the person presses Start work again.
        earlyAsked = reply.data.early_finish ?? reply.data.state?.early_finish ?? null;
        render();
        $('early-reason').focus();
    } else if (reply?.ok) {
        earlyAsked = null;
        $('early-reason').value = '';
    }
}

/** The task picker switches the main timer's time to the chosen task. */
async function onSwitch(event) {
    event.preventDefault();
    const taskId = Number($('task').value);
    if (!taskId) {
        $('task').focus();
        return;
    }
    const reply = await run('start', { task_id: taskId });
    if (reply?.ok) {
        fillTasksFor($('project').value);
    }
}

/** Break: ask the reason first; a server that offers no reasons gets a plain pause. */
function onBreak() {
    const reasons = breakReasons(view?.state);
    if (reasons.length === 0) {
        run('pause');
        return;
    }
    const select = $('break-reason');
    select.replaceChildren();
    const placeholder = new Option(TEXT.BREAK_REASON_PLACEHOLDER, '');
    placeholder.disabled = true;
    placeholder.selected = true;
    select.add(placeholder);
    for (const reason of reasons) {
        select.add(new Option(reason.label, reason.code));
    }
    $('break-note').value = '';
    $('break-note-field').hidden = true;
    breakOpen = true;
    render();
    select.focus();
}

function onBreakReasonChange() {
    const reason = breakReasons(view?.state).find((r) => r.code === $('break-reason').value);
    $('break-note-field').hidden = reason?.needs_note !== true;
}

async function onBreakSubmit(event) {
    event.preventDefault();
    const result = breakPayload(breakReasons(view?.state), $('break-reason').value, $('break-note').value);
    if (result.error) {
        showError(result.error);
        ($('break-note-field').hidden ? $('break-reason') : $('break-note')).focus();
        return;
    }
    const reply = await run('pause', result.payload);
    if (reply?.ok) {
        breakOpen = false;
        render();
    }
}

function onBreakCancel() {
    breakOpen = false;
    showError('');
    render();
}

async function onProjectChange(event) {
    fillTasksFor(event.target.value);
    try {
        await chrome.storage.local.set({ popup_project: event.target.value });
    } catch {
        // Not remembered: the first project is chosen next time.
    }
}

// ---------------------------------------------------------------------------
// Start
// ---------------------------------------------------------------------------

async function init() {
    applyText();

    $('code').addEventListener('input', (event) => {
        const el = event.target;
        el.value = el.value.replace(/\s+/g, '').toUpperCase();
    });
    $('pair-form').addEventListener('submit', onConnect);
    $('start-form').addEventListener('submit', onStart);
    $('switch-form').addEventListener('submit', onSwitch);
    $('project').addEventListener('change', onProjectChange);
    $('pause').addEventListener('click', onBreak);
    $('break-reason').addEventListener('change', onBreakReasonChange);
    $('break-form').addEventListener('submit', onBreakSubmit);
    $('break-cancel').addEventListener('click', onBreakCancel);
    $('stop-task').addEventListener('click', () => run('start', { task_id: null }));
    $('resume').addEventListener('click', () => run('resume'));
    $('stop').addEventListener('click', () => run('stop'));
    for (const list of document.querySelectorAll('[data-by-task]')) {
        list.setAttribute('aria-label', TEXT.TODAY_BY_TASK);
    }

    const syncing = send('sync');
    handle(await send('getState'));
    every(1000, tick);
    every(5000, () => send('sync').then(handle, () => {}));
    handle(await syncing.catch(() => null));
}

init();
