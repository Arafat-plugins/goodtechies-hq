# Timer extension API — the contract (Phase 11, decision 11-01)

The backend (D2) and the extension (D3/D4) are built to this file, side by side. Where code and
this file disagree, this file wins until a decision changes it. Dates are ISO 8601 with offset;
`minute` values are the minute's start, seconds zeroed (`2026-10-05T09:41:00+06:00`).

## 1. Who, and with what

- **Only remote timer users.** Every route below runs `Gate::allows('track', TimeEntry::class)`
  (`TimeEntryPolicy::track`: `timer.use` **and** `employee.tracking_mode = remote_timer`, active user).
  Anyone else gets `403 role_not_allowed` — pairing included, so an office employee never gets a token.
- **Token.** A Sanctum personal access token named `timer-extension`, abilities exactly
  `timer:read-tasks`, `timer:track`, `timer:heartbeat`, `expires_at` null. One `devices` row per
  pairing (`kind = extension`). Revoked from Profile, by Admin (employee page), and by employee
  deactivation → the token is deleted and `devices.revoked_at` set → the next call is `401 token_invalid`.
- **Inactive users.** `EnsureRemoteTimerUser` also refuses a deactivated user (`403 account_inactive`); the API group carries no session, so the web `active` middleware is not used there.
- **The token opens nothing else.** Web routes use the session guard, so a bearer token is a
  stranger there (redirect to login / 401, never 200). No other `/api/*` route exists; a request to
  `/api/user` or any unlisted path is 404 (test).
- **Server address** is a setting in the extension (default `https://erp.goodtechies.com`;
  `http://127.0.0.1:8000` and `http://localhost:8000` allowed as-is; any other origin asks
  `chrome.permissions.request` at runtime). Requests carry `Authorization: Bearer <token>`,
  `Accept: application/json`, `X-Timer-Client: extension/0.2.0` (the Windows app: `desktop/1.1.0`).

## 2. Routes

| Method, path | Ability | Body | 2xx |
| --- | --- | --- | --- |
| `POST /api/extension/exchange` | none (throttle `5,1` per IP) | `{code, device_name, install_uuid}` | `201 {token, device:{id,name}, user:{name}, server_time, state}` |
| `POST /api/extension/disconnect` | any of the three | — | `204` (token deleted, device revoked) |
| `GET /api/timer/state` | `timer:track` | — | `200 State` |
| `GET /api/timer/tasks` | `timer:read-tasks` | — | `200 {tasks:[{id,title,project}]}` (`BuildsTimerState::timeableTasks`) |
| `GET /api/timer/week?offset=0` | `timer:track` | — | `200 {week:{start,end,offset,total_seconds,target_seconds_per_day,days:[{date,seconds,projects:[{name,seconds}]}],projects:[{name,seconds}]}}` — the caller's own counted hours, Mon–Sun, `offset` −52…0 (clamped); the week chart of the Windows app up to 1.5.0 |
| `GET /api/timer/activity?date=` | `timer:track` | — | `200 {activity:{date,summary,programs,programs_hidden,sites,sites_hidden,deleted}}` — the caller's own day (§11); no `date`: today |
| `POST /api/timer/activity/delete` | `timer:track` | `{date, kind: program\|site, name}` | `200 {activity}` — the day without it (§11) |
| `POST /api/timer/start` | `timer:track` | `{task_id?, client_uuid, started_at?, early_reason?}` | `200 State`. **Main timer (§4a):** with nothing open it starts the day — `task_id` null is general work — after the early-finish check (`422 early_reason_required` until `early_reason` comes); with the main timer going it SWITCHES the time to `task_id`, or back to general work with `task_id` null |
| `POST /api/timer/pause` | `timer:track` | `{time_entry_id, reason?, note?}` | `200 State`. A break: `reason` ∈ `break_reasons[].code`, `note` required for `other` (≤ 200). Optional only for clients before 0.2.0 |
| `POST /api/timer/resume` | `timer:track` | `{time_entry_id}` | `200 State` |
| `POST /api/timer/stop` | `timer:track` | `{time_entry_id}` | `200 State` |
| `POST /api/timer/entries` | `timer:track` | `{started_at, ended_at, reason, task_id?}` | `201 State`. Time worked with the timer off (decision 13-05), at most 31 days back; no task is general work. Always waits for an Admin; in no total until then. `422 time_overlaps` when it covers time already recorded |
| `POST /api/timer/screenshots/notice` | `timer:track` | — | `200 State`. The person confirmed, on this computer, that screenshots are taken (§10) |
| `POST /api/timer/screenshots` | `timer:track`, throttle `20,1` | multipart `time_entry_id`, `image` (JPEG) | `201 {kept:true}`, or `200 {kept:false}` when these 20 minutes already have one (§10) |
| `POST /api/timer/heartbeat` | `timer:heartbeat` | `{time_entry_id, client_uuid, samples:[Sample]}` (1–120 samples) | `200 State + {accepted, repeated, rejected:[{minute, reason}]}` |
| `POST /api/timer/idle-decision` | `timer:track` | `{time_entry_id, idle_from, idle_to, decision}` | `200 State + {decision:{idle_from, decision, discarded_seconds, repeated}}` |

`pause`/`resume`/`stop`/`heartbeat`/`idle-decision` on an entry that is not this user's → `404 entry_not_found`.
On an entry whose state does not allow the action (heartbeat or pause on a stopped entry, resume on a running one) →
`409 entry_not_running` / `409 entry_not_paused`, **with the full `State` in the body**, so the client re-syncs instead of
retrying. `exchange` with an unknown, used or expired code → `422 code_invalid`; with a code whose user may not track →
`403 role_not_allowed` (the code is burned either way).

Pairing code: Profile → "Connect timer extension" (remote users only) → `POST /profile/extension/code` mints an 8-character
code (`A-Z2-9`, no 0/O/1/I), cache key `extension_pair:<code>` → user id, TTL 10 min, deleted on use. `DELETE
/profile/extension/devices/{device}` revokes. Admin: `DELETE /admin/employees/{employee}/extension-devices/{device}`.

## 3. Error envelope

```json
{ "error": "entry_not_running", "message": "This timer is not running any more.", "state": { … } }
```

Codes: `401 token_invalid` · `403 role_not_allowed` · `403 account_inactive` · `403 ability_missing` · `404 entry_not_found` ·
`409 entry_not_running` · `409 entry_not_paused` · `422 validation_failed` (`errors` map, Laravel's) ·
`422 code_invalid` · `429 too_many_requests`. `state` is present on 409 only.

## 4a. The main timer (since 23 Dec 2026, decision 13-03)

A remote person's day is ONE main timer. Every client shows the same four controls:

| Control | Call | What happens |
| --- | --- | --- |
| **Start work** (nothing running) | `start {task_id: null}` | Opens general work. If `state.early_finish` is set, ask *"Your last working day (date) ended at H:MM of H:MM. Why?"* first and send it as `early_reason` (3–500 characters). Without it the server answers `422 {error: "early_reason_required", message, early_finish:{date, worked_seconds, target_seconds}, state}`. |
| **▶ on a task** | `start {task_id}` | From nothing: starts the day on that task (same early-finish rule). While working: the time switches to that task; no gap, hours keep counting. |
| **Stop task** (a task is running) | `start {task_id: null}` | Back to general work. The day goes on. |
| **Break** | `pause {time_entry_id, reason, note?}` | Ask the reason from `state.break_reasons` (Lunch, Prayer, Tea or rest, Personal, Other + note). While paused `state.break` = `{reason, label, note, started_at}`. **Back to work** = `resume`. |
| **End day** | `stop {time_entry_id}` | Ends the main timer. |

`running.task` null means **general work** — show "General work", never "No task". `today.by_task` is the finished
time per task today (`task_id` null = general work); add the running entry's live elapsed to its own row.

## 4. State — what both clients show

The web timer's `TimerState` (`BuildsTimerState`, `TimeEntryResource`) **plus** `activity` and `device`:

```jsonc
{
  "server_time": "2026-10-05T09:41:12+06:00",
  "running": { /* TimeEntryResource: id, client_uuid, task{id,name}, project, started_at, paused_at,
                 paused_seconds, elapsed_seconds, state: running|paused|stopped, … */ } | null,
  // Added 22 Dec 2026 (issue list phase 2). Only while nothing runs: how the last session of the past
  // 12 hours ended. `reason` is its flag sentence, null when the person stopped it; `by_server` is true
  // for the silence / closed-tab stops (`TimerFlag::isServerStop`) — the extension says those out loud.
  "last_stop": null | { "entry_id": 41, "task": "…", "ended_at": "…", "reason": "…" | null, "by_server": true },
  "today": { "date": "2026-10-05", "counted_seconds": 9120, "pending_seconds": 0, "target_seconds": 18000,
             // 23 Dec 2026 (§4a): finished counted time per task today; task_id null = general work.
             "by_task": [ { "task_id": 12, "title": "…", "project": "…", "seconds": 1800 }, { "task_id": null, "title": null, "project": null, "seconds": 1200 } ],
             "break_seconds": 900 },              // finished breaks today, idle pauses left out
  "waiting_seconds": 3600,                        // added by hand, any day, not decided yet
  // 23 Dec 2026 (§4a). `break`: the open break while paused. `break_reasons`: the list to offer.
  // `early_finish`: only while nothing runs — the short day a reason is owed for, so ask before Start work.
  "break": null | { "reason": "lunch" | null, "label": "Lunch", "note": null, "started_at": "…" },
  "break_reasons": [ { "code": "lunch", "label": "Lunch", "needs_note": false }, …, { "code": "other", "label": "Other", "needs_note": true } ],
  "early_finish": null | { "date": "2026-12-22", "worked_seconds": 12300, "target_seconds": 18000 },
  "heartbeat_seconds": 60,
  "heartbeat_timeout_minutes": 5,
  "manual_time_requires_approval": true,
  "activity": {
    "idle_prompt_seconds": 300,          // settings.idle_prompt_seconds
    "idle_pause_minutes": 10,            // settings.idle_pause_minutes — unanswered prompt → server pause at idle start
    "meeting_default_minutes": 60,       // the "I'm in a meeting" button
    "pending_idle": null | { "idle_from": "…", "auto_paused_at": "…" | null },
    "last_sample_minute": "…" | null,
    "last_sample_source": "extension" | "web" | null
  },
  "screenshots": { "enabled": false, "slot_minutes": 20, "notice_seen": false },   // §10
  "device": { "id": 3, "name": "Chrome on DESKTOP-FSIN407", "paired_at": "…" }
}
```

**The one formula**, both clients, recomputed every second on screen and reset by every response:

```
offset   = Date.parse(server_time) − Date.now()                 // at each response
elapsed  = running.elapsed_seconds + (running.state === 'running' ? (Date.now() + offset − Date.parse(server_time)) / 1000 : 0)
left     = max(0, today.target_seconds − (today.counted_seconds + elapsed))      // "left today"
```

No client increments a counter of its own. `elapsed_seconds` is the server's, measured at `server_time`.

## 5. Sample — one minute of activity

```jsonc
{
  "minute": "2026-10-05T09:41:00+06:00",
  "state": "active" | "media" | "call" | "idle",
  "call_source": "detected" | "manual" | null,      // required when state = call
  "sites": [ { "kind": "site", "host": "docs.google.com", "seconds": 48 },
             { "kind": "other_app", "host": "", "seconds": 12 } ]
}
```

Rules the server enforces (`HeartbeatRequest`): `minute` is a whole minute, not in the future (app zone,
`notInTheFuture`), not before `started_at`; ≤ 120 samples; ≤ 20 sites per sample; `seconds` 0–60 each and
**sum ≤ 60**; `kind ∈ {site, other_app, browser_internal, private}`; `host` required and non-empty only for
`site`, otherwise `""`. **Host** is lower-case, `www.` stripped by the client, and must match
`^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?::\d{1,5})?$`
(punycode `xn--` labels pass; non-ASCII is rejected — the client converts). A port is accepted only after
`localhost` or an IPv4 host. Anything with `/`, `?`, `#`, `@`, a space or a scheme is `422 validation_failed`.
A payload containing a key named `url`, `title` or `hostname` anywhere is rejected (test: it never appears
in requests, tables or resources).

Idempotency: `activity_samples` unique on `(time_entry_id, minute_at)`; `activity_sites` unique on
`(time_entry_id, minute_at, kind, host)`. A repeated sample is counted in `repeated`, never stored twice.
**Ownership (decision 11-04):** a sample with `source = extension` overwrites a `web` one for the same minute;
a `web` sample never overwrites an `extension` one. The web timer's own heartbeat (`/employee/time/heartbeat`)
stores `{state: active, source: web}` for its minute only when the minute has no sample yet; it carries no sites.
Nothing is stored for a paused or stopped entry (`409 entry_not_running`).

### 5a. The Windows timer app (since 22 Dec 2026, December issue list phase 4)

`apps/windows-timer/` uses this same API. Pairing sends `client: "desktop"` (the device's `kind` is
`desktop`); heartbeats send `client: "desktop"` and each sample may carry **`programs`**:
`[{ "name": "Microsoft Word", "seconds": 40 }]` — at most 20, `seconds` 0–60, `name` ≤ 80 characters
matching `^[\p{L}\p{N}][\p{L}\p{N} .,&+()'\-_]{0,79}$` (no `\`, `/`, `:` — never a path or a window title). Since
1.7.0 it also fills `sites` (§5, the same rules) for Chrome, Edge and Brave; older copies send `sites: []`. Programs are stored in `activity_programs` (`time_entry_id, minute_at, program` unique),
pruned with the rest. **Ownership:** `desktop` and `extension` both beat `web`; between the two, the busier
state of a minute stands (`call > media > active > idle`), the programs are the
desktop app's, and a minute keeps one `sites` breakdown: the one with more seconds of named websites (decision 13-17). The entry's `activity_source` is the best client seen (`desktop >
extension > web`). The state carries `activity.desktop_alive` (a desktop heartbeat in the last 150 s); the
extension then leaves the idle prompt to the app.

## 6. Idle — who does what

- **Client (extension)** owns the prompt. Pure idle clock: `idleSince = max(lastInputAt, lastExemptAt)` where
  `lastExemptAt` is the last moment a media/call/manual-meeting exemption was true; `promptDue` when the screen is
  not locked and `now − idleSince ≥ idle_prompt_seconds`; while locked, no prompt, shown on unlock; a stretch that
  ends while the person is still away restarts the clock from its end. Buttons post `idle-decision`.
- **Server** owns the auto-pause. `IdleRule::apply(entry, now)` runs on every heartbeat store and from the
  sweep: if the entry is running, the latest `idle_pause_minutes` consecutive stored minutes are `idle`, and no
  decision exists for that stretch → `TimerService::pause(entry, at: idleStart)` and
  `time_entries.idle_pending_from = idleStart`, `idle_auto_paused_at = now`; the state's `activity.pending_idle`
  tells the prompt to become "Timer paused at HH:MM" with Resume / Stop. A missing-heartbeat stretch (sleep,
  browser closed) is the existing watchdog's: `heartbeat_timeout_minutes` → stop at the last heartbeat, unchanged.
- **`idle-decision`** body: `idle_from` (a timestamp ≥ `started_at` — the moment the inactivity began, to the second), `idle_to` (≤ now, ≤ 24 h after `idle_from`),
  `decision ∈ {keep, discard, meeting, stop}`. Idempotent on `(time_entry_id, idle_from)` — table `idle_decisions`;
  a repeat returns the stored row with `repeated: true` and changes nothing. Effects: `keep` → nothing but the
  record; `discard` → `discarded_seconds = idle_to − idle_from` added to `paused_seconds` **and** stored on the row
  and the entry; `meeting` → the samples in `[idle_from, idle_to)` become `call` / `manual`; `stop` →
  `TimerService::stop`. Every decision: `AuditLogger` event `timer.idle_decision`. If the server had already
  auto-paused, the prompt shows only Resume / Stop: `TimerService::resume()` and `stop()` clear `pending_idle`; a `keep`/`discard`/`meeting`
  decision whose `idle_from` equals the auto-pause row's overwrites that row and clears `pending_idle` too.
- **"I'm in a meeting"** (popup button, default 60 min, countdown, cancellable) is client-side: the minutes are
  sent as `state: call, call_source: manual`. The server records them; no extra route.

## 7. Offline

Heartbeats queue in `chrome.storage.local` (`queue: Sample[]` per entry, oldest first, cap 24 h) and replay in
one `heartbeat` call per entry on reconnect; the server's idempotency and ownership rules make a replay safe.
A `409 entry_not_running` drops that entry's queue and the client adopts the returned `state`. The web
timer's existing `/employee/time/replay` is untouched.

**Since 22 Dec 2026 (December issue list, phase 2; extension 0.1.1):**

- The client sends an entry's whole backlog in one tick, a batch of 120 after another (at most 12).
- **Carrying on after silence.** When the batch is for an entry the SERVER stopped for silence or a closed tab
  (`TimerFlag::isServerStop`), and its minutes form a chain — the first within `heartbeat_timeout_minutes` of
  the stop, no two further apart than that — and the employee has started nothing since, the entry is
  re-opened (`TimerService::resumeAfterSilence`), the flag is cleared and the batch is stored as usual: `200`
  with the entry running. A stop the person made, a hole in the minutes (the computer slept) or a newer
  session keeps the stop: `409`.
- **A silence inside a running entry.** When the batch's first minute is `heartbeat_timeout_minutes` or more
  after the entry's last check-in, the entry ends at that check-in, flagged, exactly as the sweep would have
  ended it (`stopIfSilentBefore`): `409`.
- **Check-in time.** A live tick checks in at now; a backlog checks in at the end of its last minute
  (`checkInFor`), so the check-in never claims the outage itself.
- **A closed tab.** Every heartbeat marks the extension alive for 150 s; while it is, closing the last
  goodERP tab does not stop the timer (`stopLeft`). The extension's next heartbeat cancels the mark.

## 8. Retention and rollups

On every `pause` and `stop`, `ActivityRollup::for(entry)` writes `active_minutes`, `media_minutes`,
`call_minutes`, `idle_minutes` from `activity_samples`. `hq:prune-activity` (daily 03:30) deletes
`activity_samples`, `activity_sites` and `activity_deletions` older than `settings.activity_retention_days` (default 90); the rollup
columns stay. `hq:reconcile-activity` from the Phase 11 plan is **not** built: rollups run synchronously.

## 9. Extension state (chrome.storage) — D3 builds to this

```jsonc
// chrome.storage.local
{ "server": "https://erp.goodtechies.com", "token": "…", "device": {…}, "install_uuid": "…",
  "state": State | null, "state_at": 1759640472000,         // last response, for the formula
  "lastInputAt": 1759640400000, "lastExemptAt": 1759640460000, "lockedAt": null,
  "manualMeetingUntil": null | 1759644000000,
  "sites": { "open": { "kind": "site", "host": "docs.google.com", "since": 1759640400000 } | null,
             "closed": [ { "kind": "site", "host": "…", "from": …, "to": … } ] },
  "frames": { "<tabId>": { "<frameId>": { "videoPlaying": false, "streamLive": true } } },
  "queue": { "<time_entry_id>": [ Sample ] },
  "prompt": null | { "idle_from": …, "windowId": 12 | null, "notificationId": "…" | null } }
```

Content scripts post **only** `{type: "gt-media", videoPlaying: boolean, streamLive: boolean}`; the worker
validates the shape (`typeof === 'boolean'`, no other keys) and drops anything else.

## 10. Screenshots (Windows app only, decision 13-11)

Off until an Admin turns on `settings.screenshots_enabled`. The app takes one picture of all screens at a random moment
of every 20 minutes, only while the entry is running, the screen unlocked and no idle question open. It shrinks each
screen to an eighth (more on a scaled display) before anything else: the readable picture is never on disk or sent.

- **The server keeps the rules too:** `409 screenshots_off` · `409 notice_not_seen` · `409 entry_not_running` (break or
  End day) · `404 entry_not_found` · `422` for anything over 1000 × 600, over 200 KB or not a JPEG. `taken_at` is the
  server's clock; one row per person per 20 minutes.
- **Who sees it:** the person and an Admin (`ActivityScreenshotPolicy`); 404 to everybody else, a Manager included.
  `GET /time/screenshots/{id}`, `no-store`, from the private disk.
- **Deleting:** the person only, `DELETE /employee/time/screenshots/{id}`. The picture goes at once with the counted time of
  its 20 minutes (`TimerService::removeStretch`; what is still to come is taken by `hq:timer-watchdog` when they are over).
  The row stays, so an Admin sees it, and it is in the audit log.
- **After 30 days** pictures and rows go (`hq:prune-activity`), and are out of reach from the 30th day itself.

## 11. The Activity day, and deleting from it (decision 13-13)

The same day "My activity" shows (`BuildsActivityDay`), without its sessions. Always the caller's own: whose day it is
comes from the token, never from the request.

- **Delete:** one program, or one website (`kind: site`), from one day. Every row of that name on that day goes, so it is
  gone from the lists and from the day line. The samples and the work time stay.
- **What is left:** `activity_deletions` (day, kind, seconds; never the name), shown as `deleted.programs` and
  `deleted.sites` `{count, seconds, share}` to the person and to an Admin, and `activity.deleted` in the audit log.
- A name that is not in the day (deleted already): `200` with the day as it is, and nothing recorded.
- A minute already stored is never replaced by the same client (§5), so sending it again does not bring the name back.
  Using the program later does show it again, from then on.
- An Admin has no delete. The website's own route is `DELETE /employee/time/activity/item`.
