<?php

use App\Http\Controllers\Employee\ActivityController;
use App\Http\Controllers\Employee\DashboardController;
use App\Http\Controllers\Employee\FileController;
use App\Http\Controllers\Employee\MyTaskController;
use App\Http\Controllers\Employee\ProjectController;
use App\Http\Controllers\Employee\ReportController;
use App\Http\Controllers\Employee\ScreenshotController;
use App\Http\Controllers\Employee\TagController;
use App\Http\Controllers\Employee\TaskController;
use App\Http\Controllers\Employee\TaskDiscussionController;
use App\Http\Controllers\Employee\TaskFileController;
use App\Http\Controllers\Employee\TimeController;
use App\Http\Controllers\Employee\TimeEntryController;
use App\Http\Controllers\Employee\TimerController;
use App\Http\Controllers\Employee\TimesheetController;
use Illuminate\Support\Facades\Route;

Route::prefix('employee')
    ->name('employee.')
    // See routes/admin.php for what `throttle:authenticated` is.
    ->middleware(['auth', 'active', 'two-factor', 'surface:employee', 'throttle:authenticated'])
    ->group(function () {
        Route::get('/dashboard', DashboardController::class)->name('dashboard');

        // This person's own plate, in seven buckets on `?bucket=`. Outside the `tasks` prefix
        // so that `my-tasks` can never bind as a task id and so the Tasks row's `activePrefix`
        // does not claim it; see the same route on the Admin surface.
        Route::get('/my-tasks', [MyTaskController::class, 'index'])->name('my-tasks');

        Route::prefix('projects')->name('projects.')->group(function () {
            Route::get('/', [ProjectController::class, 'index'])->name('index');
            Route::get('/{project}', [ProjectController::class, 'show'])->name('show');
        });

        // The list, the detail page, and the writes doing the work involves. The timer arrives
        // in Phase 4.
        //
        // A Manager reaches this surface and not the Admin one, so the moves the plan gives to
        // ADMIN/MANAGER — delete, archive, the review verdicts through the status endpoint —
        // are routed here and refused to an employee by TaskPolicy, not by being absent.
        // Unarchive is Admin-only and therefore Admin-surface only.
        Route::prefix('tasks')->name('tasks.')->group(function () {
            Route::get('/', [TaskController::class, 'index'])->name('index');

            // Routes of their own rather than `?view=` on the index, for the same reasons as
            // on the Admin surface — and declared BEFORE `/{task}`, or `board` binds as a task
            // id. The employee's board and calendar hold the tasks they are assigned to and
            // nothing else; the scoping is Task::visibleTo()'s, not the route's.
            Route::get('/board', [TaskController::class, 'board'])->name('board');
            Route::get('/calendar', [TaskController::class, 'calendar'])->name('calendar');
            // Phase 10. Scoped by Task::visibleTo() like every other view here, so this
            // timeline holds the tasks this person is assigned to and nothing else. Its date
            // handles are inert for an Employee and live for the Manager who shares this
            // surface — TaskService::mayPlan(), the one definition.
            Route::get('/gantt', [TaskController::class, 'gantt'])->name('gantt');

            Route::get('/{task}', [TaskController::class, 'show'])->name('show');
            Route::put('/{task}', [TaskController::class, 'update'])->name('update');
            Route::delete('/{task}', [TaskController::class, 'destroy'])->name('destroy');

            // The same endpoint, the same request and the same service call as the Admin
            // surface's: one status machine, not one per surface.
            Route::post('/{task}/status', [TaskController::class, 'status'])->name('status');
            Route::post('/{task}/reorder', [TaskController::class, 'reorder'])->name('reorder');
            Route::post('/{task}/archive', [TaskController::class, 'archive'])->name('archive');
            Route::post('/{task}/handoff', [TaskController::class, 'handOff'])->name('handoff');

            Route::post('/{task}/checklist', [TaskController::class, 'storeChecklistItem'])->name('checklist.store');
            Route::put('/{task}/checklist/{item}', [TaskController::class, 'updateChecklistItem'])->name('checklist.update');
            Route::delete('/{task}/checklist/{item}', [TaskController::class, 'destroyChecklistItem'])->name('checklist.destroy');

            Route::post('/{task}/links', [TaskController::class, 'storeLink'])->name('links.store');
            Route::delete('/{task}/links/{link}', [TaskController::class, 'destroyLink'])->name('links.destroy');

            // Attachments on a task this employee is assigned to.
            Route::get('/{task}/files', [TaskFileController::class, 'index'])->name('files.index');
            Route::post('/{task}/files', [TaskFileController::class, 'store'])->name('files.store');

            // The discussion of a task this employee is assigned to — and of no other, which
            // is Task::visibleTo()'s doing and not this route's. A task they are not on
            // answers 404, exactly as its attachments and the task itself do.
            Route::get('/{task}/discussion', [TaskDiscussionController::class, 'index'])->name('discussion.index');
            Route::post('/{task}/discussion', [TaskDiscussionController::class, 'store'])
                ->middleware('throttle:posting')
                ->name('discussion.store');
        });

        // The remote timer and this person's own time (master prompt Part D §7, Phase 4).
        //
        // Every one of these is gated by `TimeEntryPolicy::track` — the `timer.use` key AND
        // `tracking_mode = remote_timer` — so an office employee or a Manager reaching this
        // surface gets a 403 from all of them, and sees no timer UI to click in the first
        // place. That is Part C §1's rule for a route a role may not use; it is not about a
        // record, so it is not a 404.
        //
        // Pause, resume and stop carry no id on purpose: an employee has at most one open
        // entry — a partial unique index guarantees it — so "pause my timer" has exactly one
        // referent and the server resolves it. An id here would be a second way to name the
        // same thing, and a chance to name somebody else's.
        Route::prefix('time')->name('time.')->group(function () {
            Route::get('/', [TimeController::class, 'index'])->name('index');
            Route::get('/activity', [ActivityController::class, 'index'])->name('activity');
            Route::delete('/activity/item', [ActivityController::class, 'destroy'])->name('activity.destroy');

            // JSON, polled by the persistent bar beside whatever page the person is on. An
            // Inertia visit would re-render that page every minute.
            Route::get('/current', [TimeController::class, 'current'])->name('current');

            Route::post('/start', [TimerController::class, 'start'])->name('start');
            Route::post('/pause', [TimerController::class, 'pause'])->name('pause');
            Route::post('/resume', [TimerController::class, 'resume'])->name('resume');
            Route::post('/stop', [TimerController::class, 'stop'])->name('stop');

            // The two background calls, both JSON for the same reason `current` is. `heartbeat`
            // is the once-a-minute ping AND the channel the browser learns on that the watchdog
            // stopped its session; `replay` is the buffered batch after an offline spell.
            Route::post('/heartbeat', [TimerController::class, 'heartbeat'])->name('heartbeat');
            Route::post('/replay', [TimerController::class, 'replay'])->name('replay');
            // The last tab's `pagehide` beacon — the remote timer's twin of `task-timer.leaving`.
            Route::post('/leaving', [TimerController::class, 'leaving'])->name('leaving');

            // Added by hand, and corrected by hand. Both need a reason; an edit is audit-logged.
            Route::post('/entries', [TimeEntryController::class, 'store'])->name('entries.store');
            Route::delete('/screenshots/{screenshot}', [ScreenshotController::class, 'destroy'])->whereNumber('screenshot')->name('screenshots.destroy');
            Route::put('/entries/{timeEntry}', [TimeEntryController::class, 'update'])->name('entries.update');
        });

        // The weekly timesheet (Part D §7): the same week the Admin reads, from the other end.
        //
        // It is OUTSIDE the `time` prefix on purpose. `/employee/time/{employee}` would put a
        // second kind of parameter on a prefix whose every other route deliberately carries no
        // id at all — "pause my timer" has exactly one referent — and `timesheet` would bind as
        // one the first time somebody reordered the group.
        //
        // `{employee?}` is Part C's record rule made real on this surface: no parameter means
        // yours, and a parameter is re-resolved through `Employee::attendanceVisibleTo()`, so
        // Tapu asking for a colleague's week gets **404** and never learns whether that id
        // existed. Nobody here holds `attendance.manage_others`, so in practice the only id
        // that answers is their own — coded rather than argued.
        //
        // The 403 is the surface's and the policy's, exactly as on the timer routes above:
        // `TimeEntryPolicy::viewAny` wants `timer.use` AND `tracking_mode = remote_timer`, so
        // an office employee or a Manager who reaches this URL is refused rather than shown an
        // empty grid.
        Route::get('/timesheet/{employee?}', [TimesheetController::class, 'index'])
            ->whereNumber('employee')
            ->name('timesheet');

        // Employee → My Reports (Part D §15, Phase 10; docs/report-contract.md §5).
        //
        // Deliberately **not** `/employee/reports/{report}` and deliberately not the admin
        // catalogue narrowed by a filter: Part D §15 names a different list for this surface —
        // My Tasks / Completed / Pending / Overdue as linked counts, a Time section, and a
        // weekly or monthly summary on `?period=week|month`.
        //
        // No parameter of any kind, because there is no record to name and nobody else to ask
        // about. The counts are `TaskService` with `mine => true`, so "can this show somebody
        // else's numbers" is answered by there being nothing to pass rather than by a scope
        // that has to be got right — which is why there is no `{employee?}` here the way there
        // is on the timesheet above.
        //
        // No `can:` either: the Time section is the only part of it that is a privilege, and
        // it is **absent** for somebody the timer does not track rather than refused (Part C
        // §1). A gate would have had to turn the whole screen into a 403 to hide one block.
        Route::get('/reports', ReportController::class)->name('reports');

        // Tag management, here because this is the surface a MANAGER reaches — the plan gives
        // tag creation to Admin/Manager, and a route only on the Admin shell would have made
        // the second half of that unreachable. An employee is refused by TagPolicy with a 403,
        // the same way archive and delete above refuse them.
        Route::prefix('tags')->name('tags.')->group(function () {
            Route::get('/', [TagController::class, 'index'])->name('index');
            Route::post('/', [TagController::class, 'store'])->name('store');
            Route::put('/{tag}', [TagController::class, 'update'])->name('update');
            Route::delete('/{tag}', [TagController::class, 'destroy'])->name('destroy');
        });

        // One file. Here as well as on the Admin surface because the delete rule is "the
        // uploader or an Admin" and most uploaders are on this surface — an employee has to be
        // able to remove their own wrong screenshot. FilePolicy keeps them to their own uploads
        // on their own tasks; a project or client file is not visible from here at all.
        Route::prefix('files')->name('files.')->group(function () {
            // The history of a file this employee can already see — FilePolicy delegates to the
            // owning record's policy, so that is a task they are assigned to or a project they
            // are a member of. Every version of a chain hangs off that same record, so the
            // chain is exactly as visible as the row they asked about, and a file on somebody
            // else's task is 404 here: versions, count and all.
            Route::get('/{file}/versions', [FileController::class, 'versions'])->name('versions.index');
            Route::post('/{file}/versions', [FileController::class, 'storeVersion'])->name('versions.store');
            Route::delete('/{file}', [FileController::class, 'destroy'])->name('destroy');
        });
    });
