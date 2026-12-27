# ERP speed brief: why it is not as fast as Telegram, and what to do

24 December 2026. Nothing has been changed yet. This is the plan. The CRM has its own brief: `D:\buildingflow-selfhost\v2\docs\speed-brief.md`.

## Choto kore (owner-er jonno)

- Server slow na. Server **dure**: ekta jaoa-asha 0.2 second (ei PC theke mapa).
- Menu-te click korle puro page server theke ashar opekkhay thake, age dekha page holeo.
- Checklist-e tick dile age server ke janay, tarpor tick dekhay. Task-er aro onek kaj erokom.
- Chat ar board-er card tana age thekei Telegram-er moto: sathe sathe dekhay. Baki jaygay oi poddhoti-i lagbe.
- Somadhan 4 dhape, niche ache. Dhap 1 choto ar jhuki kom.

## Measured on the live site (24 December, from the owner's PC in Bangladesh, login page only)

| What | Result |
|---|---|
| Round trip to the server | 202 ms average |
| Login page on an open connection | mostly 243-280 ms, so the server needs roughly 40-80 ms |
| New connection plus first answer | about 0.9-1.1 s |
| First visit until the login form shows | 4.4 s (one run) |
| Second visit | 0.4 s (one run) |
| HTTP/2, gzip, long cache for assets | all on |

Measured on this PC's database: the Tasks list with 78 tasks is 164 KB (11 KB compressed), 15 queries, about 280 ms, most of it building the cards. Production should be faster.

Not measured: live pages behind the login, phones. Times marked "est." come from reading the code.

## Causes, most felt first

1. **Every page visit waits for the full answer** (Laravel + Inertia + Vue). No page uses `prefetch`, `cacheFor` or deferred data. 0.3-0.6 s per menu click (est.).
2. **Task actions wait and then reload the whole page's data.** `resources/js/Components/Tasks/taskDetail.ts` `mutateTask` posts, follows the redirect and takes all props. `TaskChecklistPanel.vue` says itself that ticking has "no local optimistic state". 0.5-1 s per tick (est.).
3. **Opening a task clears the drawer and loads everything**, although the clicked row already has title, status and people. The detail page takes 49 queries.
4. **Timer and clock buttons wait for the server** (`Timer/timer.ts`, `Timer/taskTimer.ts`, `Attendance/ClockWidget.vue`).
5. **The task list comes whole.** `TaskService::grouped()` has no limit and includes finished tasks until they are archived. It gets heavier with every task.
6. **A second opening starts from the network.** The service worker keeps code, not pages or data.
7. **Background refreshes rebuild the whole page.** The shell asks every 30 s even while live push works, and the task pages' data are plain values, so they are computed and thrown away.
8. **One worker for everything.** Live updates and phone pushes share one queue; a slow push service can hold up the chat.
9. **Pictures are sent in full size.** Fonts come from another company's server and block the first paint (`app.blade.php:43`). Charts and the task drawer are not loaded on demand.

## The plan

Targets, measured on the live server from Bangladesh: a click changes the screen within 100 ms; a page seen before opens within 100 ms; a second opening shows content within 1 s.

### Phase 1: quick and low risk
- Sidebar links load ahead on hover or touch and show the last seen page first. Watch out: `app.ts:134-143` cancels some Tasks prefetches on purpose, and opening a chat by its address also saves "last conversation", so leave chats out.
- The task drawer opens from the clicked row and fills in behind; keep the last few tasks in memory.
- Wrap the page data in closures so that a small refresh computes only what it asks for; give the shell its own small address.
- A fast queue and worker of its own for live updates.
- Own copy of the font; charts and drawer on demand.

### Phase 2: clicks answer at once
- Checklist tick, status, people, fields, subtasks, comments, timer and clock: change the screen first, send behind, put it back with the server's message when it refuses. The server answers with that one task, not the whole page.
- Who ticked and when still comes from the server and is filled in a moment later.
- Keep waiting for: money, payroll, approvals, deleting.
- Risk: medium. Timer and clock write working time, so test refused, offline, double click and two open tabs. The existing `client_uuid` protects against a double start.

### Phase 3: smaller lists
- A slim card, finished tasks only on demand, and drawing only the visible rows.
- Small WebP versions of pictures behind the same permission check.

### Phase 4: remember on the device
- Keep the last seen pages per person and role, show at once, refresh behind.
- **Privacy, high risk:** wipe on sign-out, role change and ended session. Never keep finance, payroll or private notes. Needs its own security check.

### Decide by the numbers: a nearer server
The team is in Bangladesh and the server is 202 ms away. A server in Singapore could save roughly 80-150 ms on every request (est.). Measure from the office first. Phases 1 and 2 help more, because then nobody waits for the trip.

## How to check each phase
Production build on the live server; same page, same connection, 5 runs, middle value; before and after in one table in this file. Then "Slow 4G" in the browser: a click must still show something at once.

## Already good, do not redo
Chat sends at once and retries; the board's cards move at once and go back when refused; live push with polling as backup; code files stay on the device after the first visit; layouts stay while pages change; the main indexes exist; opcache and Redis on the server.
