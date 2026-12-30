<?php

use App\Models\ActivityScreenshot;
use App\Models\AttendanceCorrection;
use App\Models\Client;
use App\Models\Conversation;
use App\Models\Device;
use App\Models\Employee;
use App\Models\EmployeeBonus;
use App\Models\EmployeeSalary;
use App\Models\Expense;
use App\Models\File;
use App\Models\FinanceCategory;
use App\Models\Holiday;
use App\Models\Income;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Meeting;
use App\Models\Message;
use App\Models\MessageFolder;
use App\Models\Notification;
use App\Models\PayrollItem;
use App\Models\PayrollPeriod;
use App\Models\Permission;
use App\Models\Project;
use App\Models\ProjectEarningEntry;
use App\Models\RecurringExpense;
use App\Models\RecurringTask;
use App\Models\Tag;
use App\Models\Task;
use App\Models\TaskChecklistItem;
use App\Models\TaskLink;
use App\Models\TimeEntry;
use App\Models\User;
use App\Models\UserProjectPermission;
use App\Services\ConversationService;
use App\Services\GroupService;
use App\Services\MessageService;
use App\Support\FinanceCategoryKind;
use App\Support\RoleName;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Role × route permission matrix
|--------------------------------------------------------------------------
|
| Every registered route must have a row here, or the coverage guard fails.
| Each request is sent without a body, as a guest or as one user per role.
|
| Expected values:
|   200              allowed, the page renders
|   302              allowed, the action ran and redirected (a missing body gives the
|                    validation redirect back, so the request got past every gate)
|   '302 <path>'     redirected to exactly <path>:
|                      guests on protected routes     → '302 /login'
|                      signed-in users on guest pages → '302 /'
|                      `/` and state redirects        → the named target
|   403              refused: wrong surface or missing permission
|   404              allowed, but the placeholder id does not belong to the user
|
| Users: seeded Admin, Employee, Remote Employee and Accountant (Admin and
| Accountant have confirmed 2FA) plus a factory Manager.
|
*/

const MATRIX_ROLES = ['guest', 'ADMIN', 'MANAGER', 'EMPLOYEE', 'REMOTE_EMPLOYEE', 'ACCOUNTANT'];

/**
 * Routes that are not part of the application surface.
 */
const MATRIX_IGNORED_ROUTES = [
    'up',           // framework health check
    '_inertia/*',   // Inertia devtools (local only)
    'storage/*',    // local disk file serving
];

/**
 * Values substituted for route parameters that need no database row.
 */
const MATRIX_PARAMETERS = [
    '{session}' => 'not-a-session-of-this-user',

    // `/admin/reports/{report}` binds a ReportKey, which is an enum and not a row — so the
    // value is a case, and the case is the first of the eight (Part D §15's Task report).
    // A value that is NOT a case is a 404 from the router before any permission is asked,
    // which is asserted in tests/Feature/Reports rather than here: this file's job is which
    // roles reach a route that exists.
    '{report}' => 'task',

    // `/reset-password/{token}` renders the form for any string; the token is checked on POST.
    '{token}' => 'not-a-real-reset-token',
];

/**
 * Every substitution, including the seeded records the parameterised routes point at. The
 * project is one of Tapu's two SEO projects, so a role that may not see it is covered too:
 * Yaseen is on neither, and the Accountant sees no project at all.
 *
 * @return array<string, string>
 */
function matrixParameters(): array
{
    return MATRIX_PARAMETERS + [
        '{client}' => (string) Client::where('name', 'Buffalo Modular Homes')->firstOrFail()->id,
        '{project}' => (string) Project::where('name', 'Buffalo Modular — SEO')->firstOrFail()->id,

        // The task every task row points at unless it overrides it: one of Tapu's SEO tasks, so
        // the roles line up the way the project rows do — Tapu is assigned, Yaseen is not and
        // gets 404, the Accountant has no task routes at all. It is the seeded task carrying a
        // checklist and links, which the child-resource rows need something real to aim at.
        '{task}' => matrixTaskId(MATRIX_TASK),
        // Defaults for the child parameters, overridden per row so that a DELETE consumes a
        // record no other row is pointed at.
        '{item}' => matrixResolve('checklist:List every page with a wrong canonical'),
        '{link}' => matrixResolve('link:https://search.google.com/search-console'),
        '{dependency}' => matrixTaskId('Build the internal link map for the county pages'),

        // Files are not seeded — nothing writes to a disk during `migrate:fresh --seed`, and
        // these rows need rows rather than bytes. The default one is on Tapu's task and
        // uploaded BY Tapu, which is what makes the employee delete row below read the delete
        // rule out loud: the uploader gets 302 and the Manager, who may edit the very same
        // task, gets 403.
        '{file}' => matrixFileId('default'),

        // A notification of Tapu's, so the `…/{notification}/read` row can state the whole
        // privacy rule in one line: an Admin who can see everything else in the agency gets
        // 404 on one line of somebody else's mail.
        '{notification}' => matrixNotificationId(),

        // The retainer template on the same Buffalo project the `{project}` rows point at, so
        // the Recurring rows read against a project the roles already line up on. It is one of
        // RecurringTaskSeeder's three, which is also what keeps the generate row honest: it
        // runs the real engine against a real rule.
        '{recurringTask}' => matrixRecurringTaskId(MATRIX_RECURRING_TEMPLATE),

        // A finished entry of Tapu's, on the same task the task rows point at. Not seeded —
        // `migrate:fresh --seed` starts no timers — so it is made here, the way the file and
        // notification rows make theirs.
        '{timeEntry}' => matrixTimeEntryId(),

        // A timer extension paired by Tapu (Phase 11), made here like the entry above.
        '{device}' => matrixDeviceId(),

        // One of Tapu's screenshots (decision 13-11), with real bytes. The DELETE row has its own.
        '{screenshot}' => matrixScreenshotId('show'),

        // Attendance (Phase 4). Tapu's EMPLOYEE record — not his user — so the
        // `attendance/{employee?}` row states Part C's rule in one line: he reads his own
        // month, an Admin reads everybody's, and for everyone else it is ABSENT rather than
        // refused. `{employee?}` is spelled separately because the shared route's parameter is
        // optional and the uri carries the question mark; strtr matches the longer key first,
        // so the two cannot collide.
        '{employee?}' => matrixEmployeeId('tapu@goodtechies.test'),
        '{employee}' => matrixEmployeeId('tapu@goodtechies.test'),

        // A throwaway employee for the rows that CHANGE somebody's status.
        //
        // The deactivate row really deactivates whoever it is pointed at, and the matrix walks
        // six roles down every row in order. Aimed at the default `{employee}` — Tapu — the
        // ADMIN cell would end Tapu's account, and the REMOTE_EMPLOYEE cell of that row, and
        // of every row after it, would answer `302 /login` instead of 403. The row would stop
        // being about permission and start being about the order the table is written in.
        //
        // So these two point at somebody nobody else's row names (`employee:spare`), and they
        // are kept ADJACENT with deactivate first — the same arrangement the project
        // archive/unarchive pair uses, so reactivate puts back what deactivate took.
        // A real `user_project_permissions` row for the revoke route to consume.
        //
        // `SubstituteBindings` runs before `can:roles.manage`, so an id that does not exist
        // answers 404 to every role and the row tests the router instead of the gate. Nothing
        // seeds this table — `ProjectPolicy` reads it and, until this phase, nothing wrote it —
        // so the row has to be made here.
        '{grant}' => matrixGrantId(),

        // The day the attendance edit row aims at. In the past, because a day that has not
        // happened cannot be recorded — though the row is body-less and stops at the Form
        // Request long before that check.
        '{date}' => '2026-09-14',

        // Holidays (Phase 5). A seeded row, and a fixed-date one — Victory Day is 16 December
        // by statute, so the row it points at does not move when HolidaySeeder's lunar
        // estimates are corrected. The DELETE row overrides this with its own holiday, because
        // it consumes the one it is aimed at.
        '{holiday}' => matrixResolve('holiday:Victory Day'),

        // Leave (Phase 5). The balance row's type is Annual — a CAPPED one, because an uncapped
        // type has no balance for that URL to be about and the row would then be testing the
        // wrong refusal. The `{employee}` beside it is Tapu's, shared with the attendance rows
        // above: an Admin sets somebody else's balance, which is what the endpoint is for.
        //
        // `{leaveRequest}` has no default: every row that uses one overrides it with its own,
        // because two of the three verbs would otherwise decide the row the third is aimed at.
        '{leaveType}' => (string) LeaveType::where('name', 'Annual')->firstOrFail()->id,

        // Messages (Phase 6). The TEAM channel, which is the one conversation every role that
        // can use messaging can read — so the rows read as the capability rule and nothing
        // else, and "somebody else's conversation is 404" is asserted where it belongs, in
        // tests/Feature/Privacy/MessagePrivacyTest.php.
        '{conversation}' => matrixTeamConversationId(),

        // Meetings (Phase 7). The WEEKLY STAND-UP, which is the one meeting every role holding
        // `meetings.use` is actually in — so the `view`-shaped rows read as the capability rule
        // and nothing else. Its organiser is Faruk (MANAGER), which is what makes the
        // organiser-or-Admin rows below say something: ADMIN and MANAGER pass them, EMPLOYEE
        // and REMOTE_EMPLOYEE are refused while still being able to SEE the meeting — a 403,
        // because the act is refused and not the record. "A meeting you are not on is 404" is
        // asserted where it belongs, in tests/Feature/Meetings/MeetingDetailEndpointsTest.php.
        '{meeting}' => (string) Meeting::where('title', 'Weekly team stand-up')->firstOrFail()->id,

        // Finance (Phase 8). September's rows, which are the ones Part D §13's acceptance
        // sentence is about — so a row here that consumed one would move a number the rollup
        // tests assert. See the DELETE note beside the finance rows.
        '{income}' => (string) Income::query()->orderBy('id')->firstOrFail()->id,
        '{expense}' => (string) Expense::query()->orderBy('id')->firstOrFail()->id,
        // A repeating expense made here, because nothing seeds one — and the DELETE row
        // consumes it, so it must not be anything another row or test relies on.
        '{recurringExpense}' => matrixRecurringExpenseId(),
        // A project earning entry on the matrix's project, made here; the DELETE row consumes it.
        '{entry}' => matrixProjectEarningEntryId(),
        // An IN-USE category, deliberately: the delete row against it asserts the refusal
        // rather than consuming the list out from under the two rows above.
        '{category}' => (string) FinanceCategory::query()
            ->whereHas('income')
            ->orderBy('id')
            ->firstOrFail()->id,

        // Payroll (Phase 9). September's period — the month `PayrollSeeder` drafts and
        // `FinanceSeeder` fills, so both halves of the finance/payroll seam point at one month.
        '{period}' => (string) PayrollPeriod::query()->orderBy('month')->firstOrFail()->id,

        // **Yaseen's** payroll item, which makes the payslip rows say two things at once: the
        // EMPLOYEE cell is 200 because it is theirs, and the MANAGER and REMOTE_EMPLOYEE cells
        // are **404** because it is not — absent, not refused (Part B §3 rule 1). ADMIN and
        // ACCOUNTANT hold `payroll.view_others` and see every line.
        '{item}' => (string) PayrollItem::query()
            ->whereHas('employee.user', fn ($query) => $query->where('email', 'yaseen@goodtechies.test'))
            ->orderBy('id')
            ->firstOrFail()->id,

        // The seeded PENDING Performance bonus (PayrollSeeder), so the approve row has
        // something to approve.
        '{bonus}' => (string) EmployeeBonus::query()->where('status', 'pending')->orderBy('id')->firstOrFail()->id,

        // Polish 002: one of Tapu's salary rows, consumed by the ADMIN cell of the delete row.
        '{salary}' => (string) EmployeeSalary::query()
            ->whereHas('employee.user', fn ($query) => $query->where('email', 'tapu@goodtechies.test'))
            ->orderBy('id')
            ->firstOrFail()->id,

        // Tapu's USER (not his employee record, which is `{employee}`), so the direct-message
        // row states two rules in one line: anybody who may use messaging can open a DM with
        // him, and Tapu himself gets 404 — a DM with yourself is not a conversation.
        '{user}' => (string) User::where('email', 'tapu@goodtechies.test')->firstOrFail()->id,
    ];
}

/**
 * An employee record by the user's email, for the attendance rows.
 */
function matrixEmployeeId(string $email): string
{
    return (string) User::where('email', $email)->firstOrFail()->employee->id;
}

/**
 * A stopped time entry belonging to Tapu, created once and remembered.
 *
 * It is Tapu's because Tapu is the only person in the company with a timer, which is exactly
 * what the rows pointing at it are about. The existence check keeps the memo honest across a
 * rolled-back database, as matrixFileId's does.
 */
function matrixTimeEntryId(): string
{
    static $id = null;

    if ($id === null || ! TimeEntry::whereKey($id)->exists()) {
        $tapu = User::where('email', 'tapu@goodtechies.test')->firstOrFail();

        $id = (string) TimeEntry::factory()
            ->forEmployee($tapu->employee)
            ->onTask(Task::where('title', MATRIX_TASK)->firstOrFail())
            ->create()->id;
    }

    return $id;
}

/**
 * A timer extension device belonging to Tapu, created once and remembered (Phase 11).
 */
function matrixDeviceId(): string
{
    static $id = null;

    if ($id === null || ! Device::whereKey($id)->exists()) {
        $tapu = User::where('email', 'tapu@goodtechies.test')->firstOrFail();

        $id = (string) Device::query()->create([
            'user_id' => $tapu->id,
            'kind' => 'extension',
            'name' => 'Chrome on MATRIX-PC',
            'install_uuid' => (string) Str::uuid(),
            'paired_at' => now(),
        ])->id;
    }

    return $id;
}

/** A screenshot of Tapu's per row that needs one, made once and remembered (decision 13-11). */
function matrixScreenshotId(string $key): string
{
    static $ids = [];

    if (! isset($ids[$key]) || ! ActivityScreenshot::whereKey($ids[$key])->exists()) {
        $entry = TimeEntry::query()->findOrFail(matrixTimeEntryId());
        $path = "screenshots/{$entry->employee_id}/matrix-{$key}.jpg";
        Storage::disk('local')->put($path, 'jpeg');

        $ids[$key] = (string) ActivityScreenshot::query()->create([
            'employee_id' => $entry->employee_id,
            'time_entry_id' => $entry->id,
            'slot_at' => now()->startOfHour()->subHours(count($ids)),
            'taken_at' => now(),
            'path' => $path,
            'size_bytes' => 4,
        ])->id;
    }

    return $ids[$key];
}

/** The retainer template the Recurring rows point at. */
const MATRIX_RECURRING_TEMPLATE = 'Buffalo Modular Monthly SEO — {period}';

function matrixRecurringTaskId(string $titleTemplate): string
{
    return (string) RecurringTask::where('title_template', $titleTemplate)->firstOrFail()->id;
}

/** The task the task rows point at by default. */
const MATRIX_TASK = 'Fix the duplicate canonical tags on model pages';

function matrixTaskId(string $title): string
{
    return (string) Task::where('title', $title)->firstOrFail()->id;
}

/**
 * A file row for the file routes to point at, created once per key and remembered.
 *
 * Three of them, because two rows consume the file they are aimed at and one row needs a file
 * that survives every other row: `GET /files/{file}` runs SubstituteBindings before `auth`, so
 * a consumed id would answer 404 to the guest instead of sending them to log in, and the row
 * would stop being about the signature.
 */
function matrixFileId(string $key): string
{
    static $files = [];

    // The existence check keeps the memo honest across a rolled-back database: an id cached
    // from a previous test's transaction is not a row any more, and re-using it would point
    // these rows at nothing.
    if (! isset($files[$key]) || ! File::withTrashed()->whereKey($files[$key])->exists()) {
        $tapu = User::where('email', 'tapu@goodtechies.test')->firstOrFail();

        $files[$key] = (string) File::factory()
            ->forTask(Task::where('title', MATRIX_TASK)->firstOrFail())
            ->uploadedBy($tapu)
            ->create()->id;
    }

    return $files[$key];
}

/**
 * A notification for the notification rows to point at, created once and remembered.
 *
 * Notifications are not seeded — nothing in `migrate:fresh --seed` does anything a person
 * would be notified about — so this makes one, addressed to Tapu. The existence check keeps
 * the memo honest across a rolled-back database, exactly as matrixFileId's does.
 */
/**
 * A message for the edit / delete / react rows (12-79), created once per key and remembered.
 *
 * `team`: Tapu's message in the team channel. `dm`: Tapu's message in his DM with Yaseen — the
 * DELETE row points at it, so Tapu (the author, the last role with the key) is the cell that
 * consumes it, and the ADMIN cell meets a DM they are not in (404).
 */
function matrixMessageId(string $key): string
{
    static $messages = [];

    if (! isset($messages[$key]) || ! Message::query()->whereKey($messages[$key])->exists()) {
        $tapu = User::where('email', 'tapu@goodtechies.test')->firstOrFail();
        $conversations = app(ConversationService::class);

        // Polish 044: an announcement, posted by the Admin (only an Admin posts there).
        if ($key === 'announcement') {
            $messages[$key] = (string) app(MessageService::class)
                ->post(User::where('email', 'shahadat@goodtechies.test')->firstOrFail(), $conversations->announcements(), 'Matrix announcement')->id;

            return $messages[$key];
        }

        $conversation = $key === 'dm'
            ? $conversations->dmBetween($tapu, User::where('email', 'yaseen@goodtechies.test')->firstOrFail())
            : Conversation::query()->where('type', 'team')->firstOrFail();

        $messages[$key] = (string) app(MessageService::class)
            ->post($tapu, $conversation, 'Matrix message ('.$key.')')->id;
    }

    return $messages[$key];
}

/**
 * A message group (12-81) for the group rows: Shahadat's, with Yaseen and Tapu, and a picture.
 *
 * The default disk is faked here, the first time a group row resolves, so the picture is never
 * written into the real storage directory. The MANAGER is not a member: their `avatar` cell is
 * the 404 a non-member gets, while their write cells are the 403 of not holding
 * `messages.manage`.
 */
function matrixGroupId(): string
{
    static $group = null;

    if ($group === null || ! Conversation::query()->whereKey($group)->exists()) {
        Storage::fake(config('filesystems.default'));

        $group = (string) app(GroupService::class)->create(
            User::where('email', 'shahadat@goodtechies.test')->firstOrFail(),
            'Matrix group',
            [
                User::where('email', 'yaseen@goodtechies.test')->firstOrFail()->id,
                User::where('email', 'tapu@goodtechies.test')->firstOrFail()->id,
            ],
            UploadedFile::fake()->image('matrix.png', 40, 40),
        )->id;
    }

    return $group;
}

/**
 * The team channel, created by the Phase 6 backfill migration and therefore always there.
 */
function matrixTeamConversationId(): string
{
    return (string) Conversation::query()->where('type', 'team')->firstOrFail()->id;
}

/**
 * The spare employee the deactivate/reactivate pair points at. See the substitution map.
 */
function matrixSpareEmployeeId(): string
{
    static $id = null;

    if ($id === null || ! Employee::whereKey($id)->exists()) {
        $id = (string) Employee::factory()->forRole(RoleName::EMPLOYEE)->create()->id;
    }

    return $id;
}

/**
 * A project-permission grant for the revoke row to consume, on the same Buffalo project every
 * other project row names, and held by the spare employee rather than by anybody the rest of
 * the table depends on.
 */
function matrixGrantId(): string
{
    static $id = null;

    if ($id === null || ! UserProjectPermission::whereKey($id)->exists()) {
        $employee = Employee::whereKey(matrixSpareEmployeeId())->firstOrFail();

        $id = (string) UserProjectPermission::query()->create([
            'user_id' => $employee->user_id,
            'project_id' => Project::where('name', 'Buffalo Modular — SEO')->firstOrFail()->id,
            'permission_id' => Permission::where('key', 'projects.view_finance')->firstOrFail()->id,
        ])->id;
    }

    return $id;
}

/**
 * A repeating expense, created once and remembered (none is seeded). December, so it is not due
 * in any month the finance tests read.
 */
function matrixRecurringExpenseId(): string
{
    static $id = null;

    if ($id === null || ! RecurringExpense::whereKey($id)->exists()) {
        $id = (string) RecurringExpense::query()->create([
            'category_id' => FinanceCategory::query()
                ->where('kind', FinanceCategoryKind::Expense->value)
                ->orderBy('id')
                ->firstOrFail()->id,
            'amount' => '20.00',
            'frequency' => 'monthly',
            'start_date' => '2026-12-01',
            'next_due_date' => '2026-12-01',
            'occurrences' => 0,
            'active' => true,
            'created_by' => User::where('email', 'shahadat@goodtechies.test')->firstOrFail()->id,
        ])->id;
    }

    return $id;
}

function matrixProjectEarningEntryId(): string
{
    static $id = null;

    if ($id === null || ! ProjectEarningEntry::whereKey($id)->exists()) {
        $id = (string) ProjectEarningEntry::query()->create([
            'project_id' => Project::where('name', 'Buffalo Modular — SEO')->firstOrFail()->id,
            'kind' => 'received',
            'amount' => '100.00',
            'currency' => 'USD',
            'date' => '2026-09-15',
            'recorded_by' => User::where('email', 'shahadat@goodtechies.test')->firstOrFail()->id,
        ])->id;
    }

    return $id;
}

function matrixNotificationId(): string
{
    static $id = null;

    if ($id === null || ! Notification::whereKey($id)->exists()) {
        $tapu = User::where('email', 'tapu@goodtechies.test')->firstOrFail();

        $id = (string) Notification::factory()
            ->forUser($tapu)
            ->about(Task::where('title', MATRIX_TASK)->firstOrFail())
            ->create()->id;
    }

    return $id;
}

/**
 * The dates the leave rows use, one window per row.
 *
 * They are Sundays and Mondays on the seeded Sunday-to-Thursday week — working days, no seeded
 * holiday — and they do not touch each other, because `leave_requests_no_overlap` refuses two
 * pending or approved requests of the same person over overlapping dates. One row approving its
 * request must not make the next row's unfileable.
 *
 * `withdraw` runs on into November for the same reason the other four are a week apart, and it
 * is the one window that frees itself: `withdrawn` is not a holding status, so the exclusion
 * constraint stops covering those two days the moment the row succeeds. It is still given its
 * own window rather than sharing one — a row that only works because another row ran first is a
 * row that fails when the file is filtered.
 *
 * @var array<string, array{0: string, 1: string}>
 */
const MATRIX_LEAVE_WINDOWS = [
    'approve' => ['2026-10-04', '2026-10-05'],
    'reject' => ['2026-10-11', '2026-10-12'],
    'correction' => ['2026-10-18', '2026-10-19'],
    'resubmit' => ['2026-10-25', '2026-10-26'],
    'withdraw' => ['2026-11-01', '2026-11-02'],
];

/**
 * A leave request for the rows that act on one, created once per key and remembered.
 *
 * Leave is not seeded — `LeaveSeeder` writes the six types and an opening balance per person
 * and deliberately creates no requests, so the acceptance walk starts from an empty queue — so
 * these are made here, the way the file, notification and time-entry rows make theirs. The
 * existence check keeps the memo honest across a rolled-back database.
 *
 * They are **Yaseen's**, so every one of them is a request an Admin may rule on and nobody
 * else's surface can reach: that is what the rows are about. The resubmit row's is already in
 * `correction_requested`, which is the one status its endpoint accepts — and it is written with
 * that status in the INSERT, which the model's guard allows (a row that does not exist yet has
 * no status to move away from) and which keeps the matrix from depending on a decision another
 * row happened to make first.
 */
function matrixLeaveRequestId(string $key): string
{
    static $ids = [];

    if (! isset($ids[$key]) || ! LeaveRequest::whereKey($ids[$key])->exists()) {
        $yaseen = User::where('email', 'yaseen@goodtechies.test')->firstOrFail();
        [$from, $to] = MATRIX_LEAVE_WINDOWS[$key] ?? MATRIX_LEAVE_WINDOWS['approve'];

        $factory = LeaveRequest::factory()
            ->forEmployee($yaseen->employee)
            ->ofType(LeaveType::where('name', 'Annual')->firstOrFail())
            ->between($from, $to);

        if ($key === 'resubmit') {
            $factory = $factory->correctionRequested(
                User::where('email', 'shahadat@goodtechies.test')->firstOrFail(),
            );
        }

        $ids[$key] = (string) $factory->create()->id;
    }

    return $ids[$key];
}

/**
 * Resolve a per-row override token to an id.
 *
 * The rows carry tokens rather than ids because permissionMatrix() is also read by the coverage
 * guard, which never touches the database — a row that queried on the way in would make the
 * guard depend on the seed.
 */
function matrixCorrectionId(string $key): string
{
    static $ids = [];

    if (! isset($ids[$key]) || ! AttendanceCorrection::whereKey($ids[$key])->exists()) {
        $yaseen = User::where('email', 'yaseen@goodtechies.test')->firstOrFail();

        $ids[$key] = (string) AttendanceCorrection::query()->create([
            'employee_id' => $yaseen->employee->id,
            'date' => '2026-09-14',
            'current_status' => 'late',
            'reason' => 'Matrix row '.$key,
            'status' => 'pending',
        ])->id;
    }

    return $ids[$key];
}

function matrixResolve(string $token): string
{
    [$kind, $value] = explode(':', $token, 2);

    return match ($kind) {
        'task' => matrixTaskId($value),
        // By title and by URL, not by position in the list: an earlier DELETE row has already
        // removed one of these by the time a later row resolves, and an index would then slide
        // onto the wrong record.
        'checklist' => (string) TaskChecklistItem::query()
            ->where('task_id', matrixTaskId(MATRIX_TASK))
            ->where('title', $value)
            ->firstOrFail()->id,
        'link' => (string) TaskLink::query()
            ->where('task_id', matrixTaskId(MATRIX_TASK))
            ->where('url', $value)
            ->firstOrFail()->id,
        'file' => matrixFileId($value),
        'screenshot' => matrixScreenshotId($value),
        // By name, because the four seeded labels are global and named, and a row that
        // consumes one must not be pointed at whichever id happens to sort first.
        'tag' => (string) Tag::query()->whereNull('project_id')->where('name', $value)->firstOrFail()->id,
        // By name, for the same reason the tags are: the DELETE row consumes the row it points
        // at, and an id that happened to sort first would take a different holiday each time
        // the seeded list changed.
        'holiday' => (string) Holiday::query()->where('name', $value)->firstOrFail()->id,
        // A leave request per row that acts on one. See matrixLeaveRequestId().
        'leave' => matrixLeaveRequestId($value),
        // The throwaway employee the deactivate/reactivate pair acts on, rather than anybody
        // the rest of the table depends on. See the substitution map.
        'employee' => matrixSpareEmployeeId(),
        // A message and the conversation it is in. See matrixMessageId().
        'message' => matrixMessageId($value),
        'message-conversation' => (string) Message::query()->findOrFail(matrixMessageId($value))->conversation_id,
        // A message group (12-81). See matrixGroupId().
        'group' => matrixGroupId(),
        // A folder for message groups (13-19), made again for the row after the DELETE.
        'message-folder' => (string) MessageFolder::query()->firstOrCreate(['name' => 'Matrix folder'])->id,
        // Polish 029: a pending attendance correction of Yaseen's, one per row. See below.
        'correction' => matrixCorrectionId($value),
        default => $value,
    };
}

/**
 * @return list<array{0: string, 1: string, 2: array<string, int|string>, 3?: array<string, string>}>
 */
function permissionMatrix(): array
{
    $guestOnly = ['guest' => 302, 'ADMIN' => '302 /', 'MANAGER' => '302 /', 'EMPLOYEE' => '302 /', 'REMOTE_EMPLOYEE' => '302 /', 'ACCOUNTANT' => '302 /'];
    $everyone = fn (int|string $status): array => ['guest' => '302 /login', 'ADMIN' => $status, 'MANAGER' => $status, 'EMPLOYEE' => $status, 'REMOTE_EMPLOYEE' => $status, 'ACCOUNTANT' => $status];
    $admin = ['guest' => '302 /login', 'ADMIN' => 200, 'MANAGER' => 403, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => 403];
    $adminAction = ['guest' => '302 /login', 'ADMIN' => 302, 'MANAGER' => 403, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => 403];
    $employee = ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 200, 'EMPLOYEE' => 200, 'REMOTE_EMPLOYEE' => 200, 'ACCOUNTANT' => 403];
    $accountant = ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 403, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => 200];
    // Everybody with a mailbox, which is everybody who holds a permission some notification
    // type requires — see NotificationPolicy.
    //
    // **In Phases 2–4 that was everybody but the Accountant; from Phase 5 it is everybody.**
    // Nothing was carved out for them: `leave.approved` / `.rejected` / `.correction_requested`
    // require `leave.apply`, which Part C §1 gives to every role, so the catalogue now contains
    // a type they can receive and `NotificationPolicy::viewAny` stops refusing them. Their
    // mailbox holds exactly those rows and no task ones, because the task types still require
    // `tasks.view` and they still hold none. Decision 2-42's follow-up — "the Accountant costs
    // one 403 /notifications/recent per page load" — closes by itself here.
    $notifications = fn (int $status): array => ['guest' => '302 /login', 'ADMIN' => $status, 'MANAGER' => $status, 'EMPLOYEE' => $status, 'REMOTE_EMPLOYEE' => $status, 'ACCOUNTANT' => $status];

    // Everybody who may use messaging, which is everybody but the ACCOUNTANT — and not
    // because anybody named them. `messages.use` is Phase 6's one new permission key
    // (Part C §1 has no messaging row at all; Phase 6's security paragraph says only that the
    // Accountant has no messaging access by default), the route group is gated on it, and the
    // matrix seed gives it to the other four roles. A future role that should have team chat
    // gets these cells by holding the key, with no edit here.
    $messaging = fn (int $status): array => ['guest' => '302 /login', 'ADMIN' => $status, 'MANAGER' => $status, 'EMPLOYEE' => $status, 'REMOTE_EMPLOYEE' => $status, 'ACCOUNTANT' => 403];
    // Message-group writes (12-81): `messages.manage`, the ADMIN's alone.
    $groupWrite = fn (int $status): array => ['guest' => '302 /login', 'ADMIN' => $status, 'MANAGER' => 403, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => 403];

    // Meetings (Phase 7). `meetings.use` goes to the same four roles and the Accountant holds
    // none — Part D §12's *"the Accountant has no meetings"*, said as a capability.
    $meetings = fn (int $status): array => ['guest' => '302 /login', 'ADMIN' => $status, 'MANAGER' => $status, 'EMPLOYEE' => $status, 'REMOTE_EMPLOYEE' => $status, 'ACCOUNTANT' => 403];

    // Finance (Phase 8). Shared screens, not one copy per shell: whose money it is belongs to
    // the agency and not to the shell somebody is looking at — the same reasoning that put
    // Messages, Leave and Meetings in `routes/shared.php`. `finance.view` is held by the ADMIN
    // and the ACCOUNTANT and by nobody else, which is the phase's own security line:
    // *"Employees/Remote get 403 on every finance route."* The MANAGER is in that sentence too.
    $finance = fn (int $status): array => ['guest' => '302 /login', 'ADMIN' => $status, 'MANAGER' => 403, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => $status];

    // Payroll (Phase 9). The workbench is `payroll.draft`, which ADMIN and ACCOUNTANT hold and
    // nobody else does — the phase's own line, *"Employees/Remote get 403"*, with the MANAGER in
    // it too. Salary settings and every Admin-side transition are `payroll.approve`, ADMIN only:
    // Part D §14 puts *"salary settings per employee"* under Admin → Payroll, and *"Accountant
    // cannot approve/lock"* is that same key refusing them.
    $payroll = fn (int $status): array => ['guest' => '302 /login', 'ADMIN' => $status, 'MANAGER' => 403, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => $status];
    $payrollAdmin = fn (int $status): array => ['guest' => '302 /login', 'ADMIN' => $status, 'MANAGER' => 403, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => 403];

    // **My Payslip is every role's**, including the Accountant's — Part C §1 gives *view own
    // payslip* to all five and the Accountant reads theirs in their own shell.
    $payslip = fn (int $status): array => ['guest' => '302 /login', 'ADMIN' => $status, 'MANAGER' => $status, 'EMPLOYEE' => $status, 'REMOTE_EMPLOYEE' => $status, 'ACCOUNTANT' => $status];

    // The category LIST is the Accountant's to read and the Admin's to change — Part D calls it
    // *Admin-editable* and decision 8-12 spells out why that is `settings.manage` rather than
    // `finance.manage`: giving the Accountant the key would hand them a power Part D reserves,
    // and a `finance.manage_categories` key is what Part C §1 forbids in as many words.
    $financeAdmin = fn (int $status): array => ['guest' => '302 /login', 'ADMIN' => $status, 'MANAGER' => 403, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => 403];

    // **The MANAGER cell is 404 on every row that names a meeting, and that is the point of
    // these rows rather than a gap in them.** `matrixUsers()` builds the MANAGER from a factory
    // rather than from the seed, so they are on no meeting at all — and a meeting you are not
    // on is ABSENT, not refused, even to somebody holding the key and outranking half the
    // people in it. A 403 there would tell them a meeting with that id exists and that they
    // were not invited, which is exactly the sentence Part C forbids.
    $meetingSeen = fn (int $status): array => ['guest' => '302 /login', 'ADMIN' => $status, 'MANAGER' => 404, 'EMPLOYEE' => $status, 'REMOTE_EMPLOYEE' => $status, 'ACCOUNTANT' => 403];

    // *"The organiser or any Admin"* — asked against the stand-up, which Yaseen and Tapu are in
    // and neither organises. So they see it perfectly well and are refused the ACT: **403, not
    // 404**, because the record is not hidden from them.
    $meetingOwner = fn (int $status): array => ['guest' => '302 /login', 'ADMIN' => $status, 'MANAGER' => 404, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => 403];

    // The write rows whose Form Request has a REQUIRED field. A body-less request fails
    // validation and redirects **before** the controller resolves the meeting, so these rows
    // prove the route gate — `meetings.use`, and the Accountant's 403 — and nothing finer.
    // That is a weaker claim than the rows above and it is made deliberately: who may act on a
    // meeting is asserted directly, with real bodies, in tests/Feature/Meetings/. The
    // alternative — moving the policy into `authorize()` — was considered and rejected, because
    // a Form Request cannot do the `Meeting::visibleTo()` lookup whose 404 IS the privacy rule,
    // and there is no oracle here to fix: an invisible meeting and a badly-formed body both
    // answer 302, and once the body is valid they answer 404 and 403 correctly.
    $meetingValidated = fn (int $status): array => ['guest' => '302 /login', 'ADMIN' => $status, 'MANAGER' => $status, 'EMPLOYEE' => $status, 'REMOTE_EMPLOYEE' => $status, 'ACCOUNTANT' => 403];

    // A DELETE row destroys the record it points at, and route-model binding runs before the
    // surface middleware — so every cell after the one that is allowed sees 404 where it would
    // otherwise have seen 403. The surface guard on these routes is asserted directly instead,
    // in tests/Feature/Admin/TaskWriteEndpointsTest.php.
    // Phase 4's timer: Tapu and nobody else. See the block of rows this pair labels.
    $timer = ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 403, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 200, 'ACCOUNTANT' => 403];
    $timerAction = ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 403, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 403];
    // Phase 11's timer extension API: JSON throughout, 401 for a guest, 403 `role_not_allowed`
    // for everybody who is not a remote timer user. Body-less writes stop at validation (422).
    $api = ['guest' => 401, 'ADMIN' => 403, 'MANAGER' => 403, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 200, 'ACCOUNTANT' => 403];
    $apiAction = ['guest' => 401, 'ADMIN' => 403, 'MANAGER' => 403, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 422, 'ACCOUNTANT' => 403];

    $consumed = ['guest' => '302 /login', 'ADMIN' => 302, 'MANAGER' => 404, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 404, 'ACCOUNTANT' => 404];
    $consumedByManager = ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 302, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 404, 'ACCOUNTANT' => 404];

    return [
        // method, uri, expected status per role
        ['GET', '/', ['guest' => '302 /login', 'ADMIN' => '302 /attendance', 'MANAGER' => '302 /attendance', 'EMPLOYEE' => '302 /attendance', 'REMOTE_EMPLOYEE' => '302 /attendance', 'ACCOUNTANT' => '302 /accountant/dashboard']],

        // Auth (guest only)
        ['GET', 'login', ['guest' => 200] + $guestOnly],
        ['POST', 'login', $guestOnly],
        ['GET', 'two-factor/challenge', ['guest' => '302 /login'] + $guestOnly],
        ['POST', 'two-factor/challenge', $guestOnly],
        ['GET', 'forgot-password', ['guest' => 200] + $guestOnly],
        ['POST', 'forgot-password', $guestOnly],
        ['GET', 'reset-password/{token}', ['guest' => 200] + $guestOnly],
        ['POST', 'reset-password', $guestOnly],

        // Auth (signed in)
        ['POST', 'logout', $everyone('302 /login')],
        ['GET', 'two-factor/enrol', ['guest' => '302 /login', 'ADMIN' => '302 /', 'MANAGER' => 200, 'EMPLOYEE' => 200, 'REMOTE_EMPLOYEE' => 200, 'ACCOUNTANT' => '302 /']],
        ['POST', 'two-factor/enrol', $everyone(302)],
        ['GET', 'two-factor/recovery-codes', $everyone('302 /')],

        // Admin surface
        ['GET', 'admin/dashboard', $admin],
        ['GET', 'admin/settings', $admin],
        // Writing them. Body-less, so the Form Request refuses before the policy is reached —
        // the row shows who gets as far as validating, which is the question this table answers.
        // `SettingsService::set()` is the only writer and it checks `settings.manage` itself, so
        // there are two refusals stacked here and they agree.
        ['PUT', 'admin/settings', $adminAction],
        // Polish 026: renaming the project types. Body-less, so the Form Request refuses.
        ['PUT', 'admin/project-types', $adminAction],
        ['PUT', 'admin/project-service-boxes', $adminAction],
        // Polish 030: Google Calendar for Meet links. Connect without a configured client sends
        // the Admin back to Settings (302); the callback without a state does the same; disconnect
        // with nothing connected still answers with a redirect.
        ['GET', 'admin/google/connect', $adminAction],
        ['GET', 'admin/google/callback', $adminAction],
        ['POST', 'admin/google/disconnect', $adminAction],

        // Admin → Notifications defaults (Phase 12). `notification_preferences` decides whether
        // the engine writes a row at all, so this is a configuration screen and wears
        // `settings.manage` rather than a permission of its own — Part C §1's permission list is
        // closed and a new key would have needed a recorded decision.
        ['GET', 'admin/notifications', $admin],
        ['PUT', 'admin/notifications', $adminAction],

        // Admin → Audit Log (Phase 12). **Read-only, and there is no write row here because
        // there is no write ROUTE** — `audit_logs` is append-only enforced by PostgreSQL grants
        // (Part B §3 rule 3), which `tests/Feature/Database/AuditLogAppendOnlyTest.php` proves
        // by running raw UPDATE / DELETE / TRUNCATE as `hq_app` and expecting 42501.
        //
        // The Accountant cell is the one worth reading: they hold `payroll.view_others` and can
        // open a payslip, and they are still 403 here. The log is a different question from the
        // data it describes.
        ['GET', 'admin/audit-log', $admin],
        // The old address of an Admin's own plate. It is a redirect now: My Tasks is the
        // `?scope=mine` of the Tasks List, so the Admin's cell is a 302 to exactly there (with the Open bucket the old page showed). The
        // Accountant holds no tasks.* permission, so `viewAny` still refuses them first.
        ['GET', 'admin/my-tasks', [...$admin, 'ADMIN' => '302 /admin/tasks?scope=mine&bucket=open']],

        // Admin surface — clients. A body-less mutating call stops at the validation
        // redirect, which is proof enough that it got past every gate.
        ['GET', 'admin/clients', $admin],
        ['GET', 'admin/clients/create', $admin],
        ['POST', 'admin/clients', $adminAction],
        ['GET', 'admin/clients/{client}', $admin],
        ['GET', 'admin/clients/{client}/edit', $admin],
        ['PUT', 'admin/clients/{client}', $adminAction],
        ['POST', 'admin/clients/{client}/deactivate', $adminAction],
        // The client Files tab (spec §28). A body-less POST stops at the validation redirect,
        // which is proof it got past every gate.
        ['GET', 'admin/clients/{client}/files', $admin],
        ['POST', 'admin/clients/{client}/files', $adminAction],

        // Admin surface — projects. archive and unarchive sit next to each other on purpose:
        // the Admin cell of the first is undone by the Admin cell of the second.
        ['GET', 'admin/projects', $admin],
        // Polish 031: the sidebar's Projects dropdown data (JSON).
        ['GET', 'admin/projects/tree', $admin],
        ['GET', 'admin/projects/create', $admin],
        ['POST', 'admin/projects', $adminAction],
        ['GET', 'admin/projects/{project}', $admin],
        ['GET', 'admin/projects/{project}/edit', $admin],
        ['PUT', 'admin/projects/{project}', $adminAction],
        ['PUT', 'admin/projects/{project}/finance', $adminAction],
        // Project earnings entries: body-less writes stop at the validation redirect.
        ['POST', 'admin/projects/{project}/earnings', $adminAction],
        ['PUT', 'admin/projects/{project}/earnings/{entry}', $adminAction],
        // The ADMIN cell deletes the entry, so every cell after it meets a row that is gone: 404.
        ['DELETE', 'admin/projects/{project}/earnings/{entry}', ['guest' => '302 /login', 'ADMIN' => 302, 'MANAGER' => 404, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 404, 'ACCOUNTANT' => 404]],
        ['PUT', 'admin/projects/{project}/members', $adminAction],
        ['POST', 'admin/projects/{project}/status', $adminAction],
        ['POST', 'admin/projects/{project}/archive', $adminAction],
        ['POST', 'admin/projects/{project}/unarchive', $adminAction],
        // Body-less, so it stops at the validation redirect and deletes nothing.
        ['DELETE', 'admin/projects/{project}', $adminAction],
        // The project Files tab (spec §7), the same FileService as the client tab above.
        ['GET', 'admin/projects/{project}/files', $admin],
        ['POST', 'admin/projects/{project}/files', $adminAction],
        ['GET', 'admin/projects/{project}/internal-files', $admin],
        ['POST', 'admin/projects/{project}/internal-files', $adminAction],

        // Admin surface — the project detail page's Recurring tab (Phase 3). A retainer template
        // is an Admin object: the plan scopes these screens to this surface, and
        // RecurringTaskPolicy refuses a Manager for the same reason even though a Manager may
        // perfectly well edit the tasks the template will produce.
        //
        // Every cell here is 403 and not 404, and that is the whole shape of the rule on this
        // surface: an Admin sees every project, so there is no template that is
        // visible-to-one-Admin-and-not-another for a 404 to be about, and everybody else is
        // refused by `surface:admin` before a record is looked up at all. The 404 that DOES
        // exist — a template on a project outside the requester's scope, and an unknown id — is
        // asserted directly in tests/Feature/Admin/RecurringTaskEndpointsTest.php, where a
        // request can be made for an id that is not there.
        ['GET', 'admin/projects/{project}/recurring', $admin],
        // Body-less, so an Admin stops at the validation redirect, which is proof it got past
        // every gate.
        ['POST', 'admin/projects/{project}/recurring', $adminAction],
        // A GET with a Form Request in front of it: no rule in the query string is a
        // validation redirect, which is proof enough it got past every gate.
        ['GET', 'admin/projects/{project}/recurring/preview', $adminAction],
        // The three per-template routes. `generate` carries no Form Request, so the Admin cell
        // really does run the engine against the seeded Buffalo retainer — which is the point:
        // the button is the engine's forced entry point, not a second creation path, and a row
        // that only ever reached a validator would not have shown that.
        ['PUT', 'admin/recurring-tasks/{recurringTask}', $adminAction],
        ['POST', 'admin/recurring-tasks/{recurringTask}/generate', $adminAction],
        ['GET', 'admin/recurring-tasks/{recurringTask}/log', $admin],

        // Admin surface — tasks. A status moves through `…/status` and nowhere else: there is
        // no second endpoint here for the board drag to use, which is the point.
        ['GET', 'admin/tasks', $admin],
        // The Board and the Calendar are routes, not a `?view=` on the index — which is what
        // gives each of them a row of its own here instead of a surface hiding behind another
        // route's cells. The Accountant holds no tasks.* permission, so viewAny refuses them
        // even before the surface middleware would.
        ['GET', 'admin/tasks/board', $admin],
        ['GET', 'admin/tasks/calendar', $admin],
        // Phase 10's fourth view. Same cells as the other three: a view is a real address and
        // not a capability of its own — what differs between them is geometry, not access.
        ['GET', 'admin/tasks/gantt', $admin],
        ['POST', 'admin/tasks', $adminAction],
        ['GET', 'admin/tasks/{task}', $admin],
        ['PUT', 'admin/tasks/{task}', $adminAction],
        ['POST', 'admin/tasks/{task}/status', $adminAction],
        ['POST', 'admin/tasks/{task}/reorder', $adminAction],
        ['PUT', 'admin/tasks/{task}/assignees', $adminAction],
        ['POST', 'admin/tasks/{task}/handoff', $adminAction],
        // Flow F2: a subtask under the matrix's task. Admin only on this surface; the Manager is
        // on the employee surface, which has no create route (decision 12-71).
        ['POST', 'admin/tasks/{task}/subtasks', $adminAction],
        ['POST', 'admin/tasks/{task}/checklist', $adminAction],
        ['PUT', 'admin/tasks/{task}/checklist/{item}', $adminAction, ['{item}' => 'checklist:List every page with a wrong canonical']],
        ['DELETE', 'admin/tasks/{task}/checklist/{item}', $consumed, ['{item}' => 'checklist:Point each model page at itself']],
        ['POST', 'admin/tasks/{task}/links', $adminAction],
        ['DELETE', 'admin/tasks/{task}/links/{link}', $consumed, ['{link}' => 'link:https://search.google.com/search-console']],
        ['POST', 'admin/tasks/{task}/dependencies', $adminAction],
        // Detaching a dependency that is not there is a no-op, which is all this row needs to
        // show it got past the gates — so it consumes nothing and keeps its 403s.
        ['DELETE', 'admin/tasks/{task}/dependencies/{dependency}', $adminAction, ['{dependency}' => 'task:Build the internal link map for the county pages']],
        // Adjacent on purpose, like the project pair above: the Admin cell of the first is
        // undone by the Admin cell of the second, so the rows after these see a live task.
        ['POST', 'admin/tasks/{task}/archive', $adminAction],
        ['POST', 'admin/tasks/{task}/unarchive', $adminAction],
        // Attachments on a task.
        ['GET', 'admin/tasks/{task}/files', $admin],
        ['POST', 'admin/tasks/{task}/files', $adminAction],
        // Soft delete, on its own task, needed by no row after it.
        ['DELETE', 'admin/tasks/{task}', $consumed, ['{task}' => 'task:Write the 404 and maintenance pages']],

        // Admin surface — the task discussion. The GET has no Form Request in front of it, so
        // an Admin gets the thread; the POST has one, so a body-less call stops at the
        // validation redirect, which is proof it got past every gate.
        ['GET', 'admin/tasks/{task}/discussion', $admin],
        ['POST', 'admin/tasks/{task}/discussion', $adminAction],

        // Admin surface — tag management. Creating, renaming and removing a label is
        // Admin/Manager; a Manager reaches it on the Employee surface, below.
        ['GET', 'admin/tags', $admin],
        ['POST', 'admin/tags', $adminAction],
        // `update` sends no body here, so it stops at validation for everybody who reaches the
        // surface rather than at the policy. The policy's answer is asserted directly in
        // tests/Feature/Admin/TagEndpointsTest.php.
        ['PUT', 'admin/tags/{tag}', $adminAction, ['{tag}' => 'tag:Development']],
        // Its own tag, because it destroys the one it points at — and a global one, so no
        // other row's picker loses an option it was counting on.
        ['DELETE', 'admin/tags/{tag}', $consumed, ['{tag}' => 'tag:Maintenance']],

        // Admin surface — Workforce → Attendance and Work Schedule (Phase 4).
        //
        // Every cell here is 403 and not 404, and that is the shape of the rule on this
        // surface: reading the agency's morning and rewriting somebody's pay record are Admin
        // acts, so everybody else is stopped by `surface:admin` before a record is looked up.
        // The 404 that DOES exist — an employee outside the requester's scope, and an unknown
        // id — is asserted directly in tests/Feature/Attendance/AttendanceEndpointsTest.php,
        // and its *employee-facing* half is the `attendance/{employee?}` row below.
        //
        // The month grid of one employee is not here because it is not an Admin route: it is
        // the shared `GET /attendance/{employee}`, one screen for the person and the Admin.
        ['GET', 'admin/attendance', $admin],
        // Body-less, so an Admin stops at the Form Request's missing `status` and `note` —
        // which is proof it got past every gate, and proof the reason is required.
        ['PUT', 'admin/attendance/{employee}/{date}', $adminAction],
        ['GET', 'admin/schedules', $admin],
        ['PUT', 'admin/schedules/{employee}', $adminAction],

        // Admin surface — Workforce → Leave → Holidays (Phase 5). The company calendar.
        //
        // **Every cell here is 403 and not one is 404**, and unlike the Recurring block above
        // that is not a fact about this surface — it is a fact about the record. A holiday has
        // no employee, no project and no scope: it is the same fact for everybody signed in, so
        // there is no holiday that is present for one reader and absent for another and Part C's
        // absence rule has nothing to be about. The only 404 these routes can produce is an id
        // that is not in the table, which is route-model binding and is asserted directly in
        // tests/Feature/Workforce/HolidayEndpointsTest.php.
        //
        // Two gates agree on the 403s: `surface:admin` stops the other shells, and
        // `can:settings.manage` sits behind it — so widening the surface one day would not
        // quietly hand somebody the power to shut the agency for a day. The MANAGER cell is the
        // one worth reading twice: a Manager may approve their own team's leave, and still may
        // not put a day on the company calendar (HolidayPolicy says why).
        ['GET', 'admin/holidays', $admin],
        // Body-less, so an Admin stops at the Form Request's missing `date` and `name` — proof
        // it got past every gate.
        ['POST', 'admin/holidays', $adminAction],
        // Same, and it points at a seeded fixed-date holiday, so it consumes nothing and the
        // DELETE row below still has its own to take.
        ['PUT', 'admin/holidays/{holiday}', $adminAction],
        // Its own holiday, because it destroys the one it is pointed at. Christmas Day is
        // seeded, fixed by statute, and nothing else in the matrix points at it.
        ['DELETE', 'admin/holidays/{holiday}', $consumed, ['{holiday}' => 'holiday:Christmas Day']],

        // Admin surface — Workforce → Leave (Phase 5): the queue, the calendar and the
        // balances grid.
        //
        // **Every cell but the Admin's is 403**, and that is the shape of the rule on this
        // surface: reading the agency's leave, ruling on it and setting somebody's days are
        // Admin acts, so `surface:admin` stops the other shells before a record is looked up
        // and `LeaveRequestPolicy::review` / `::decide` / `::manageBalances` sit behind it —
        // widening the surface one day would not quietly hand somebody the power to approve
        // leave. The MANAGER cell is the one worth reading twice: a Manager holds
        // `leave.approve` and would rule on their own team, and they still get 403 here,
        // because this queue is on the Admin shell and a Manager lands on the Employee one
        // (decision 0-5).
        //
        // The **404** half — a request or an employee outside the requester's scope — cannot be
        // shown here, because an Admin sees every request and everybody else is refused by the
        // surface first. It is asserted directly in tests/Feature/Leave/LeaveEndpointsTest.php,
        // the same way decision 3-8 handles it for a recurring template.
        ['GET', 'admin/leave', $admin],
        ['GET', 'admin/leave/calendar', $admin],
        ['GET', 'admin/leave/balances', $admin],
        // Body-less, so an Admin stops at the Form Request's missing `balance_days` and
        // `reason` — proof it got past every gate, and proof the reason is required.
        ['PUT', 'admin/leave/balances/{employee}/{leaveType}', $adminAction],

        // The three verbs, each pointed at its OWN request, because two of them would otherwise
        // decide the row the third is aimed at — and because the requests may not overlap each
        // other's dates (`leave_requests_no_overlap`), so they are three separate windows.
        //
        // `approve` carries no required body, so the Admin cell really does approve: it spends
        // two days of Yaseen's Annual balance, writes the Leave attendance rows and fires the
        // notification. That is the point — the row proves the whole side effect runs through
        // this endpoint, not just that a validator was reached. `reject` and `correction`
        // require a reason, so their Admin cells stop at the validation redirect, which is
        // equally proof they got past every gate and proof a refusal cannot be made silently.
        ['POST', 'admin/leave/{leaveRequest}/approve', $adminAction, ['{leaveRequest}' => 'leave:approve']],
        ['POST', 'admin/leave/{leaveRequest}/reject', $adminAction, ['{leaveRequest}' => 'leave:reject']],
        ['POST', 'admin/leave/{leaveRequest}/correction', $adminAction, ['{leaveRequest}' => 'leave:correction']],

        // Admin surface — Workforce → Time (Phase 4): the approval queue, and hours today and
        // this week. Decision 4-16's answer.
        //
        // Every cell but the Admin's is 403, from two gates that agree: `surface:admin` stops
        // the other shells before anything is resolved, and `TimeEntryPolicy::review` /
        // `::approve` sit behind it, so widening the surface one day would not quietly hand
        // somebody the power to sign off other people's hours. Tapu's 403 is the one worth
        // reading twice — the entry these rows point at is HIS, and he still may not rule on
        // it, which is the self-approval rule the policy states and
        // tests/Feature/Admin/TimeApprovalTest.php asserts directly.
        //
        // The 404 half — an entry id that does not exist, or one outside the requester's scope
        // — is asserted in that same file, because every role that could show it here is
        // refused by the surface first.
        ['GET', 'admin/time', $admin],
        ['GET', 'admin/time/activity/{employee?}', $admin],
        // These two run in order against ONE entry, and that is deliberate rather than
        // incidental: the Admin's approve lands (302), and the Admin's reject then arrives
        // body-less and stops at the Form Request's missing `reason` — also 302, and proof both
        // that it got past every gate and that a refusal cannot be made without a sentence.
        ['POST', 'admin/time/entries/{timeEntry}/approve', $adminAction],
        ['POST', 'admin/time/entries/{timeEntry}/reject', $adminAction],

        // Admin surface — Workforce → Timesheet and Workload (Phase 4).
        //
        // Both are reads and both are 403 for everybody but the Admin, and for two different
        // reasons that happen to agree: `surface:admin` stops the other roles before anything
        // is looked up, and the Timesheet carries `can:attendance.manage_others` behind that,
        // so widening the surface one day would not quietly open somebody's hours.
        //
        // The Timesheet row points at Tapu's employee record, which is the whole point of the
        // parameter: the Admin reads somebody else's week. The 404 half — an id outside the
        // requester's scope, and an employee asking for a colleague's — is asserted directly
        // in tests/Feature/Workforce/TimesheetTest.php, because every role that could show it
        // here is refused by the surface first.
        ['GET', 'admin/timesheet/{employee?}', $admin],
        // No parameter at all: the agency's own counts, so there is no record to be absent and
        // no 404 to have. An employee the viewer may not see is missing from the list.
        ['GET', 'admin/workload', $admin],

        // Admin surface — Reports (Phase 10). Both rows are $admin for the ordinary reason:
        // `surface:admin` refuses the other four roles before a report is named, which is why
        // the Accountant is 403 here and does their finance reporting on /finance/report.
        //
        // The row that MATTERS for this phase is not visible in this table, because this table
        // can only show the surface. Neither route carries a `can:` — a report requires the
        // permission of the data it reads, so which key applies depends on which report was
        // asked for, and a single middleware key could only be the wrong one for fifteen of
        // the sixteen. That per-report refusal, and the catalogue listing exactly the cards
        // whose key the viewer holds, are asserted in tests/Feature/Reports/ReportCatalogueTest.
        ['GET', 'admin/reports', $admin],
        ['GET', 'admin/reports/{report}', $admin],

        // Admin surface — Employees / Users & Roles (Phase 12). Part D §2 calls them one screen
        // family, and these nine rows are that family's whole surface.
        //
        // All nine carry `can:roles.manage` behind `surface:admin`, so there are two refusals
        // stacked and they happen to agree today: the four non-Admin roles are stopped by the
        // surface before the permission is asked. That matters the day a MANAGER is given the
        // employee shell — the permission is what would still refuse them, not the shell.
        //
        // **Nothing here deletes.** An employee leaves by becoming inactive and their record is
        // kept forever (Part B §3 rule 11), so there is no DELETE row for a person — only for a
        // project-permission grant, which is a grant and not a human being.
        ['GET', 'admin/employees', $admin],
        ['GET', 'admin/employees/{employee}', $admin],
        // Body-less, so the Form Request refuses before the policy is reached — the row shows
        // who gets as far as validating, which is the question this table can answer.
        ['POST', 'admin/employees', $adminAction],
        ['PUT', 'admin/employees/{employee}/role', $adminAction],
        ['PUT', 'admin/employees/{employee}/tracking-mode', $adminAction],

        // These two CHANGE somebody's status, so they point at `{spareEmployee}` and are kept
        // adjacent with deactivate first — see the substitution map for what aiming them at
        // Tapu would have done to every row below them.
        ['POST', 'admin/employees/{employee}/deactivate', $adminAction, ['{employee}' => 'employee:spare']],
        ['POST', 'admin/employees/{employee}/reactivate', $adminAction, ['{employee}' => 'employee:spare']],

        // Re-issuing a password. Pointed at the spare for the same reason the two above are:
        // the ADMIN cell really mints a new one and ends that person's sessions, and aimed at
        // Tapu it would have signed him out of the rows below.
        ['POST', 'admin/employees/{employee}/reset-password', $adminAction, ['{employee}' => 'employee:spare']],

        // Project-level grants. The POST is body-less and stops at validation; the DELETE is
        // pointed at a real grant and consumes it, which is why it is `$consumed` and why the
        // substitution map has to create one — nothing seeds that table.
        ['POST', 'admin/employees/{employee}/permissions', $adminAction, ['{employee}' => 'employee:spare']],
        ['DELETE', 'admin/employees/{employee}/permissions/{grant}', $consumed, ['{employee}' => 'employee:spare']],

        // Admin surface — one file. The history GET has no Form Request in front of it, so it
        // reads the visibility rule out loud: an Admin sees the chain of a file on any task,
        // and everybody else is stopped by the surface before the question arises. It consumes
        // nothing, so it can point at the same default file the two rows below do.
        ['GET', 'admin/files/{file}/versions', $admin],
        // `versions` takes a body, so nobody who reaches the surface
        // gets past the Form Request without one and the row consumes nothing.
        ['POST', 'admin/files/{file}/versions', $adminAction],
        // Its own file, because it destroys the one it is pointed at.
        ['DELETE', 'admin/files/{file}', $consumed, ['{file}' => 'file:admin-delete']],

        // Employee surface
        ['GET', 'employee/dashboard', $employee],
        // The same old address on this surface, now a 302 to `/employee/tasks?scope=mine` for
        // everyone who may reach the surface, and still a 403 for everyone who may not.
        ['GET', 'employee/my-tasks', [...$employee, 'MANAGER' => '302 /employee/tasks?scope=mine&bucket=open', 'EMPLOYEE' => '302 /employee/tasks?scope=mine&bucket=open', 'REMOTE_EMPLOYEE' => '302 /employee/tasks?scope=mine&bucket=open']],
        ['GET', 'employee/projects', $employee],
        // Tapu (REMOTE_EMPLOYEE) is on this project and Yaseen (EMPLOYEE) is not: a project
        // an employee is not on is missing, not forbidden.
        ['GET', 'employee/projects/{project}', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 200, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 200, 'ACCOUNTANT' => 403]],
        // The task list is a list: every role that may reach the surface gets a 200 and sees
        // its own rows. Which rows those are is Task::visibleTo()'s business, tested in
        // tests/Feature/Privacy/TaskPrivacyTest.php, not a status code here.
        ['GET', 'employee/tasks', $employee],
        // Same for the employee pair. Yaseen is assigned nothing on the seed, so his board is
        // eight empty columns and his calendar an empty month — a 200 either way, because an
        // empty view is not a refusal.
        ['GET', 'employee/tasks/board', $employee],
        ['GET', 'employee/tasks/calendar', $employee],
        ['GET', 'employee/tasks/gantt', $employee],

        // Employee surface — one task. The Manager lives on THIS surface, so the moves the plan
        // gives to ADMIN/MANAGER are routed here too and refused to an employee by TaskPolicy.
        //
        // Two things shape the cells below:
        //   - a task an employee is not assigned to is ABSENT: Yaseen gets 404, not 403;
        //   - a Form Request runs before the controller, so on a row whose body is required
        //     everybody who reaches the surface stops at the same validation redirect —
        //     including Yaseen, who would otherwise have got a 404 one line later.
        ['GET', 'employee/tasks/{task}', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 200, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 200, 'ACCOUNTANT' => 403]],
        ['PUT', 'employee/tasks/{task}', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 302, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 403]],
        // `status` is required, so nobody gets past validation without a body.
        ['POST', 'employee/tasks/{task}/status', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 302, 'EMPLOYEE' => 302, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 403]],
        ['POST', 'employee/tasks/{task}/reorder', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 302, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 403]],
        ['POST', 'employee/tasks/{task}/handoff', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 302, 'EMPLOYEE' => 302, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 403]],
        ['POST', 'employee/tasks/{task}/checklist', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 302, 'EMPLOYEE' => 302, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 403]],
        ['PUT', 'employee/tasks/{task}/checklist/{item}', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 302, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 403], ['{item}' => 'checklist:Re-crawl and confirm the canonicals resolved']],
        ['DELETE', 'employee/tasks/{task}/checklist/{item}', $consumedByManager, ['{item}' => 'checklist:Ask Google to re-index the eight pages']],
        ['POST', 'employee/tasks/{task}/links', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 302, 'EMPLOYEE' => 302, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 403]],
        ['DELETE', 'employee/tasks/{task}/links/{link}', $consumedByManager, ['{link}' => 'link:https://buffalomodular.com/sitemap.xml']],
        // Archive is ADMIN/MANAGER: an assignee reaches the task and is still refused, which is
        // a 403 about their role and not a 404 about the record.
        ['POST', 'employee/tasks/{task}/archive', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 302, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => 403]],
        // Attachments. The GET has no Form Request in front of it, so Yaseen's 404 survives to
        // be seen; the POST has one, so everybody who reaches the surface stops at the same
        // validation redirect.
        ['GET', 'employee/tasks/{task}/files', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 200, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 200, 'ACCOUNTANT' => 403]],
        ['POST', 'employee/tasks/{task}/files', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 302, 'EMPLOYEE' => 302, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 403]],
        // The discussion. The GET has no Form Request, so Yaseen's 404 survives to be seen —
        // which is the whole privacy rule for this slice, read straight off a row: an employee
        // sees the discussion only of tasks they are assigned to, and one they are not on is
        // ABSENT rather than refused. The POST has a Form Request (a message needs a body or a
        // file), so everybody who reaches the surface stops at the same validation redirect.
        ['GET', 'employee/tasks/{task}/discussion', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 200, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 200, 'ACCOUNTANT' => 403]],
        ['POST', 'employee/tasks/{task}/discussion', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 302, 'EMPLOYEE' => 302, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 403]],

        // Delete is ADMIN/MANAGER too, and a Manager can only reach it here. Its own task.
        ['DELETE', 'employee/tasks/{task}', $consumedByManager, ['{task}' => 'task:Refresh the agency case-study deck']],

        // Employee surface — the remote timer and the Time page (Phase 4).
        //
        // One cell shape runs through all ten rows and it is the phase's whole privacy rule:
        // **only a REMOTE_EMPLOYEE may time, and every office role gets 403.** Not a 404, and
        // not a disabled button — `TimeEntryPolicy::track` asks for the `timer.use` key AND
        // `tracking_mode = remote_timer`, and a route a role may not use is Part C §1's 403.
        //
        //   ADMIN / ACCOUNTANT  403 — stopped by `surface:employee` before the policy is asked
        //   MANAGER / EMPLOYEE  403 — on the surface, refused by the policy: no timer.use key,
        //                             and office_attendance rather than remote_timer
        //   REMOTE_EMPLOYEE     200 / 302 — Tapu, the one person in the company with a timer
        //
        // The refusal lands BEFORE validation on every row that has a Form Request, because
        // `authorize()` runs first — see `TimerRequest`. Without that these rows would read 302
        // for everybody on the surface and the 403 the plan asks for would be untested.
        //
        // The 404 half of the rule — another employee's entry — cannot be shown here, because
        // the matrix's entry belongs to Tapu and every other role is refused before the lookup.
        // It is asserted directly in tests/Feature/Employee/TimeEndpointsTest.php.
        ['GET', 'employee/time', $timer],
        ['GET', 'employee/time/activity', $timer],
        // JSON, and 200 for Tapu whether or not a timer is going: "nothing is running" is an
        // answer, not an error.
        ['GET', 'employee/time/current', $timer],
        // `task_id` and `client_uuid` are required, so Tapu stops at the validation redirect —
        // which is proof it got past the gate that refused everybody else.
        ['POST', 'employee/time/start', $timerAction],
        // No body at all on these three: Tapu reaches the controller, has no timer going, and
        // is told so in a flash. A 302 either way, and the row is about the gate.
        ['POST', 'employee/time/pause', $timerAction],
        ['POST', 'employee/time/resume', $timerAction],
        ['POST', 'employee/time/stop', $timerAction],
        // A ping for a session that is not there is not an error — it is how the browser finds
        // out the watchdog stopped it. 200 with `running: null`.
        ['POST', 'employee/time/heartbeat', $timer],
        ['POST', 'employee/time/replay', $timerAction],
        ['POST', 'employee/time/leaving', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 403, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 204, 'ACCOUNTANT' => 403]],
        ['POST', 'employee/time/entries', $timerAction],
        // Tapu's own entry. Every field is required, so his cell is the validation redirect and
        // the other cells are the gate.
        ['PUT', 'employee/time/entries/{timeEntry}', $timerAction],

        // The timer extension (Phase 11, docs/extension-api.md §2). The exchange has no auth —
        // the code is the credential — so a body-less request is 422 for everybody. The matrix
        // signs in through the session guard, which Sanctum accepts as a transient token: so
        // Tapu reaches every route, and `disconnect` answers 404 because a transient token is
        // no paired device. Real bearer tokens are exercised in tests/Feature/Extension/.
        ['POST', 'api/extension/exchange', ['guest' => 422, 'ADMIN' => 422, 'MANAGER' => 422, 'EMPLOYEE' => 422, 'REMOTE_EMPLOYEE' => 422, 'ACCOUNTANT' => 422]],
        ['POST', 'api/extension/disconnect', ['REMOTE_EMPLOYEE' => 404] + $api],
        ['GET', 'api/timer/state', $api],
        ['GET', 'api/timer/tasks', $api],
        // The Windows app's week chart: the caller's own hours only (tests/Feature/Extension/TimerWeekTest.php).
        ['GET', 'api/timer/week', $api],
        ['POST', 'api/timer/start', $apiAction],
        ['POST', 'api/timer/pause', $apiAction],
        ['POST', 'api/timer/resume', $apiAction],
        ['POST', 'api/timer/stop', $apiAction],
        ['POST', 'api/timer/entries', $apiAction],
        // The Windows app's Activity tab (decision 13-13): the caller's own day only.
        ['GET', 'api/timer/activity', $api],
        ['POST', 'api/timer/activity/delete', $apiAction],
        ['DELETE', 'employee/time/activity/item', $timerAction],
        // Screenshots (decision 13-11). The notice is about one paired computer, and the matrix's
        // session is none: 404, as `disconnect` answers.
        ['POST', 'api/timer/screenshots/notice', ['REMOTE_EMPLOYEE' => 404] + $api],
        ['POST', 'api/timer/screenshots', $apiAction],
        // The picture: the person and the Admin. A Manager may review hours, and not this.
        ['GET', 'time/screenshots/{screenshot}', ['guest' => '302 /login', 'ADMIN' => 200, 'MANAGER' => 404, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 200, 'ACCOUNTANT' => 404]],
        ['DELETE', 'employee/time/screenshots/{screenshot}', $timerAction, ['{screenshot}' => 'screenshot:delete']],
        ['POST', 'api/timer/heartbeat', $apiAction],
        ['POST', 'api/timer/idle-decision', $apiAction],
        // Pairing from Profile: remote timer users only. The device is Tapu's, so it is absent
        // (404) to everybody else; the Admin's own route disconnects it from the employee page.
        ['POST', 'profile/extension/code', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 403, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 200, 'ACCOUNTANT' => 403]],
        ['DELETE', 'profile/extension/devices/{device}', ['guest' => '302 /login', 'ADMIN' => 404, 'MANAGER' => 404, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 404]],
        ['DELETE', 'admin/employees/{employee}/extension-devices/{device}', $adminAction],

        // Employee surface — the weekly timesheet (Phase 4). The same cell shape as the ten
        // timer rows above, and for the same reason: `TimeEntryPolicy::viewAny` wants
        // `timer.use` AND `tracking_mode = remote_timer`, so only Tapu has a week here and
        // every office role is refused about WHO THEY ARE — a 403, not an empty grid.
        //
        // The parameter is Tapu's own employee record, so this row is "he reads his own week".
        // The other half of Part C's rule, a colleague's week answering 404 rather than 403,
        // cannot be shown here — every role that would ask is stopped by the policy first — so
        // it is asserted directly in tests/Feature/Workforce/TimesheetTest.php.
        ['GET', 'employee/timesheet/{employee?}', $timer],

        // Employee surface — My Reports (Phase 10). The one row in this file that is 200 for
        // all three employee-surface roles and 403 for the Admin, which looks backwards until
        // you read it as a surface: this is the EMPLOYEE shell, an Admin's own plate is
        // /admin/my-tasks, and `surface:employee` is what says so.
        //
        // There is no `can:` on it and no parameter of any kind. The Time block is the only
        // privileged part, and for somebody the timer does not track it is ABSENT from the
        // payload rather than refused (Part C §1) — a gate would have had to turn the whole
        // screen into a 403 to hide one block. That absence is asserted, both ways round, in
        // tests/Feature/Reports/EmployeeReportsTest.php.
        ['GET', 'employee/reports', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 200, 'EMPLOYEE' => 200, 'REMOTE_EMPLOYEE' => 200, 'ACCOUNTANT' => 403]],

        // Employee surface — tag management, which is here because this is where a MANAGER is.
        // The GET and the DELETE carry no body, so both read the policy out loud: the Manager
        // manages tags and an employee does not, as a 403 about their role rather than a 404
        // about a record they can perfectly well see the name of.
        ['GET', 'employee/tags', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 200, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => 403]],
        ['POST', 'employee/tags', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 302, 'EMPLOYEE' => 302, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 403]],
        // Every field on the update is optional, so an empty body passes validation and the
        // request reaches the policy — which is why this row shows the refusal that the POST
        // above hides behind its Form Request.
        ['PUT', 'employee/tags/{tag}', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 302, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => 403], ['{tag}' => 'tag:Branding']],
        // Its own tag: the Manager cell consumes it, so every cell after sees 404.
        ['DELETE', 'employee/tags/{tag}', $consumedByManager, ['{tag}' => 'tag:SEO']],

        // Employee surface — one file. The history GET carries no body, so Yaseen's 404
        // survives to be seen and the row states the privacy rule the endpoint exists to keep:
        // the file is on Tapu's task, so the Manager and Tapu read its chain and Yaseen — who
        // is not on that task — is told it is ABSENT, not refused. Its version count is behind
        // the same 404. It must stay ABOVE the DELETE row, which consumes this file.
        ['GET', 'employee/files/{file}/versions', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 200, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 200, 'ACCOUNTANT' => 403]],
        // A body is required, so this stops at validation for
        // everybody on the surface and consumes nothing.
        ['POST', 'employee/files/{file}/versions', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 302, 'EMPLOYEE' => 302, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 403]],
        // The delete rule, read straight off the row. The file is on Tapu's task and Tapu
        // uploaded it, so:
        //   MANAGER          403 — sees the task, may edit it, and it is not their upload
        //   EMPLOYEE         404 — Yaseen is not on the task, so the file is absent, not refused
        //   REMOTE_EMPLOYEE  302 — Tapu is the uploader, and this is the cell that consumes it
        //   ACCOUNTANT       404 — the file is gone by the time the last cell runs
        ['DELETE', 'employee/files/{file}', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 403, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 404]],

        // Finance (Phase 8). Ten ledger routes and two reporting ones, all shared and all behind
        // `can:finance.view`.
        //
        // **No DELETE row points at a seeded record.** The cells are walked role by role against
        // one row, so an allowed DELETE would consume it and every cell after would refuse for
        // the wrong reason — the hazard the DELETE note above describes. The ACCOUNTANT cell is
        // the one that would fire first here, and deleting September's income underneath the
        // rollup tests is not a thing to do for a coverage row. Each destroy is asserted
        // directly, with its audit row, in tests/Feature/Finance/.
        ['GET', 'finance', $finance(200)],
        ['GET', 'finance/report', $finance(200)],
        // D7: the USD→BDT rate, behind `can:finance.manage` (ADMIN and ACCOUNTANT hold it).
        ['PUT', 'finance/exchange-rate', $finance(302)],
        ['GET', 'finance/income', $finance(200)],
        ['GET', 'finance/income/create', $finance(200)],
        ['GET', 'finance/income/{income}/edit', $finance(200)],
        ['GET', 'finance/expenses', $finance(200)],
        ['GET', 'finance/expenses/create', $finance(200)],
        ['GET', 'finance/expenses/{expense}/edit', $finance(200)],
        ['GET', 'finance/categories', $finance(200)],
        // Body-less, so they stop at the validation redirect — proof they got past the gate.
        ['POST', 'finance/income', $finance(302)],
        ['POST', 'finance/expenses', $finance(302)],
        ['PUT', 'finance/income/{income}', $finance(302)],
        ['PUT', 'finance/expenses/{expense}', $finance(302)],
        ['POST', 'finance/recurring-expenses', $finance(302)],
        ['PUT', 'finance/recurring-expenses/{recurringExpense}', $finance(302)],
        // The matrix's template is not due yet, so Record and Skip answer with an error flash
        // and record nothing — proof they got past the gate.
        ['POST', 'finance/recurring-expenses/{recurringExpense}/record', $finance(302)],
        ['POST', 'finance/recurring-expenses/{recurringExpense}/skip', $finance(302)],
        // The two category writes are body-less, so they stop at the validation redirect and
        // the ACCOUNTANT cell reads 302 — **which is not the claim that they may write the
        // list.** `FinanceCategoryPolicy` refuses them and the controller asks it per act; that
        // refusal is asserted with a real body in FinanceCategoryEndpointsTest. The route
        // deliberately carries no second `can:settings.manage` middleware, because a rule
        // spelled in two places is a rule that can be changed in one of them (8-12, and 7-28's
        // shape).
        ['POST', 'finance/categories', $finance(302)],
        ['PUT', 'finance/categories/{category}', $finance(302)],
        // The destroys CONSUME. The ADMIN cell deletes the row and every cell after it meets a
        // row that is gone — **404, not 403**, because route-model binding runs before the
        // gate, which is the behaviour `$consumed` above already documents for the DELETE rows.
        // A hard delete leaves nothing to find (8-5), so these cells cannot say anything about
        // the key; that is asserted directly, on a live row, in tests/Feature/Finance/.
        ['DELETE', 'finance/income/{income}', ['guest' => '302 /login', 'ADMIN' => 302, 'MANAGER' => 404, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 404, 'ACCOUNTANT' => 404]],
        ['DELETE', 'finance/expenses/{expense}', ['guest' => '302 /login', 'ADMIN' => 302, 'MANAGER' => 404, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 404, 'ACCOUNTANT' => 404]],
        // The repeating expense the matrix made for itself: the ADMIN cell consumes it, so the
        // cells after it are 404 for the same reason as the two rows above.
        ['DELETE', 'finance/recurring-expenses/{recurringExpense}', ['guest' => '302 /login', 'ADMIN' => 302, 'MANAGER' => 404, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 404, 'ACCOUNTANT' => 404]],
        // A category that is IN USE cannot be deleted at all — `ON DELETE RESTRICT`, which is
        // why this row is safe to walk: nothing consumes anything. The ADMIN's 302 is the
        // refusal arriving as a flash rather than a 500, which is the behaviour worth pinning.
        ['DELETE', 'finance/categories/{category}', $financeAdmin(302)],

        // Payroll (Phase 9). **These rows walk September through its own state machine**, in
        // file order, because the cells are walked against one period and a transition is not a
        // read. That is deliberate rather than tolerated: the walk is the acceptance sentence
        // (*"September payroll runs through all states"*) said as a permission test. Every
        // transition's allowed/forbidden matrix per role **per state** is asserted properly in
        // tests/Feature/Payroll/PayrollEndpointsTest.php; these rows prove the gate.
        ['GET', 'payroll', $payroll(200)],
        ['GET', 'payroll/{period}', $payroll(200)],
        ['PUT', 'payroll/{period}/month', $payroll(302)],
        ['PUT', 'payroll/{period}/items/{item}', $payroll(302)],
        ['POST', 'payroll/{period}/calculate', $payroll(302)],

        ['GET', 'payslip', $payslip(200)],
        ['GET', 'payslip/{item}', ['guest' => '302 /login', 'ADMIN' => 200, 'MANAGER' => 404, 'EMPLOYEE' => 200, 'REMOTE_EMPLOYEE' => 404, 'ACCOUNTANT' => 200]],
        ['GET', 'payslip/{item}/pdf', ['guest' => '302 /login', 'ADMIN' => 200, 'MANAGER' => 404, 'EMPLOYEE' => 200, 'REMOTE_EMPLOYEE' => 404, 'ACCOUNTANT' => 200]],

        ['GET', 'salaries', $payrollAdmin(200)],
        ['PUT', 'salaries/{employee}', $payrollAdmin(302)],
        ['DELETE', 'salaries/rows/{salary}', $payrollAdmin(302)],

        // The Admin side. Each consumes the state it arrives in, so the ACCOUNTANT cell that
        // follows the ADMIN one is refused for two reasons at once — no key, and the wrong
        // state — which is why none of these rows is the place to read the rule.
        ['POST', 'payroll/{period}/review', $payrollAdmin(302)],
        ['POST', 'payroll/{period}/approve', $payrollAdmin(302)],
        ['POST', 'payroll/{period}/lock', $payrollAdmin(302)],
        // **The one row whose ACCOUNTANT cell is 302, and it is not a claim that they may
        // reverse a lock.** `ReverseLockRequest` requires a reason, so a body-less request
        // fails validation and redirects before the policy is asked — they pass the group's
        // `payroll.draft` gate and never reach `payroll.approve`. The other three roles are
        // 403 from the gate itself, which runs first. Their real refusal, with a real reason in
        // the body, is asserted in PayrollEndpointsTest. Third time this shape has come up:
        // decisions 7-28 and 8-28.
        ['POST', 'payroll/{period}/reverse-lock', $payroll(302)],
        ['POST', 'payroll/{period}/paid', $payrollAdmin(302)],
        // Last: September already has a period, so this is the refusal path rather than a
        // creation — and putting it here keeps it from making a second period the rows above
        // would then be ambiguous about.
        ['POST', 'payroll', $payroll(302)],

        // Bonuses. The same `payroll.draft` gate: ADMIN and ACCOUNTANT list, create, edit and
        // cancel (an empty body is a 302 back with errors). Approving is `payroll.approve`,
        // so the ACCOUNTANT is 403 there; the ADMIN approves the seeded pending bonus.
        ['GET', 'payroll/bonuses', $payroll(200)],
        ['POST', 'payroll/bonuses', $payroll(302)],
        ['PUT', 'payroll/bonuses/{bonus}', $payroll(302)],
        ['POST', 'payroll/bonuses/{bonus}/approve', $payrollAdmin(302)],
        ['POST', 'payroll/bonuses/{bonus}/paid', $payrollAdmin(302)],
        ['POST', 'payroll/bonuses/{bonus}/cancel', $payroll(302)],

        // Accountant surface
        ['GET', 'accountant/dashboard', $accountant],
        // **The finance-only project window** (Phase 8, Part D §13). The sharpest privacy
        // boundary in the application, and this row states both halves of it:
        //
        //   ACCOUNTANT  200 — the matrix says ❌ projects and ❌ clients but 🟡 *project
        //                     finance, read-only*, and this endpoint is that yellow cell. It
        //                     carries four keys — id, name, domain, finance — and no client, no
        //                     contact, no task, no note. The key set itself is pinned in
        //                     tests/Feature/Finance/AccountantProjectEndpointTest.php with a
        //                     recursive forbidden-key walk; a row here could only ever count.
        //   ADMIN       403 — `surface:accountant`. Not a statement that an Admin may not see
        //                     project money: they see it on the ordinary project routes, with
        //                     the client attached, because they may have the client too.
        //   the rest    403 — they hold no `projects.view_finance`.
        //
        // The Accountant's 403 on every ORDINARY project route is unchanged and still asserted
        // by Phase 1's own test — this endpoint is a second door, not a wider one.
        ['GET', 'accountant/projects', $accountant],

        // Global search (Phase 10). **`$everyone(200)` is the whole point of this row**: every
        // signed-in role may look, because what differs is *what they find* and not whether
        // they may ask. The Accountant gets a 200 carrying finance records and no task, no
        // message and no client — a capability falling out of the keys they hold rather than a
        // shell refusing them at the door. The scoping itself cannot be stated in a matrix
        // cell; it is asserted in tests/Feature/Search/SearchScopingTest.php, including that a
        // term matching only a restricted record answers `total: 0` rather than a refusal.
        ['GET', 'search', $everyone(200)],
        // December 2026 issue list: the holiday calendar, read-only, for every role. An Admin is
        // sent to the screen that can edit it.
        ['GET', 'holidays', ['guest' => '302 /login', 'ADMIN' => '302 /admin/holidays', 'MANAGER' => 200, 'EMPLOYEE' => 200, 'REMOTE_EMPLOYEE' => 200, 'ACCOUNTANT' => 200]],
        // December 2026 issue list: the background tab's unread counts. Every role reads its own.
        ['GET', 'live/unread', $everyone(200)],
        // The iPhone app's notifications (13-15). Every role reads its own.
        ['GET', 'live/alerts', $everyone(200)],
        // The presence heartbeat (12-79): every signed-in person has a last-seen time.
        ['POST', 'presence/heartbeat', $everyone(204)],

        // Shared profile
        ['GET', 'profile', $everyone(200)],
        ['PUT', 'profile', $everyone(302)],
        ['PUT', 'profile/password', $everyone(302)],
        ['DELETE', 'profile/two-factor', $everyone(302)],
        ['POST', 'profile/two-factor/recovery-codes', $everyone(302)],
        ['DELETE', 'profile/sessions/{session}', $everyone(404)],
        // Push notifications on this device: everyone signed in; an empty request fails validation.
        ['POST', 'push/subscriptions', $everyone(302)],
        ['DELETE', 'push/subscriptions', $everyone(302)],
        ['PUT', 'profile/push', $everyone(302)],
        // 2026-10-05: Light / Dark / System on the person's own account; no id in the URL.
        ['PUT', 'profile/theme', $everyone(302)],

        // Shared — somebody's attendance, and the clock (Phase 4). No surface, like the bell
        // and the file download below: clocking in is a fact about the person and not about
        // the shell, and Part D §8's office employees include BOTH Admins.
        //
        // This row is the one that states Part C's record rule out loud. It points at TAPU's
        // employee record, so:
        //   ADMIN             200 — an Admin sees everybody's month
        //   MANAGER           404 — the factory Manager has nobody on their team, so Tapu's
        //                           attendance is ABSENT to them, not refused
        //   EMPLOYEE          404 — Yaseen asking for a colleague's month is told it is not
        //                           there, and never learns whether the id exists
        //   REMOTE_EMPLOYEE   200 — it is Tapu's own
        //   ACCOUNTANT        404 — holds `attendance.view_own` and nothing else, so their own
        //                           month is all there is, and this is not it
        ['GET', 'attendance/{employee?}', ['guest' => '302 /login', 'ADMIN' => 200, 'MANAGER' => 404, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 200, 'ACCOUNTANT' => 404]],
        // The clock. 403 for the two roles the office clock does not track — Tapu, whose work
        // is the timer's, and the Accountant, whose work is tracked by neither — and that is
        // `AttendanceRecordPolicy::clock` reading `tracking_mode`, never a role name. Everybody
        // else gets a 302: a refusal from the day's own state (already clocked in, not a
        // working day) is a flash on the page they came from, not a status code, because the
        // person holding the phone at the door needs a sentence.
        ['POST', 'attendance/clock-in', ['guest' => '302 /login', 'ADMIN' => 302, 'MANAGER' => 302, 'EMPLOYEE' => 302, 'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => 403]],
        ['POST', 'attendance/clock-out', ['guest' => '302 /login', 'ADMIN' => 302, 'MANAGER' => 302, 'EMPLOYEE' => 302, 'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => 403]],
        // The last tab's pagehide beacon: marks only, for the same people who clock (client doc 2026-10-05).
        ['POST', 'attendance/leaving', ['guest' => '302 /login', 'ADMIN' => 204, 'MANAGER' => 204, 'EMPLOYEE' => 204, 'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => 403]],
        // Polish 029: asking for a day to be corrected. Body-less, so everybody signed in stops at
        // the Form Request; who may ask is `AttendanceRecordPolicy::requestCorrection` (the
        // people who clock), asserted in AttendanceCorrectionTest.
        ['POST', 'attendance/corrections', $everyone(302)],
        // Answering one — Yaseen's. ADMIN decides (302). The others never reach the decision:
        // the request is ABSENT to whoever cannot see Yaseen's attendance (404), and Yaseen
        // himself sees it but may not correct his own day (403).
        ['POST', 'attendance/corrections/{correction}/approve', ['guest' => '302 /login', 'ADMIN' => 302, 'MANAGER' => 404, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 404, 'ACCOUNTANT' => 404], ['{correction}' => 'correction:approve']],
        ['POST', 'attendance/corrections/{correction}/reject', ['guest' => '302 /login', 'ADMIN' => 302, 'MANAGER' => 404, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 404, 'ACCOUNTANT' => 404], ['{correction}' => 'correction:reject']],

        // Shared — the task timer for everyone who works tasks (flow F3, decision 12-73). No
        // surface, like the clock: an Admin and Yaseen press the same ▶. `{task}` is another of
        // Tapu's SEO tasks — the default one has been archived by the employee archive row above
        // by the time this runs, and an archived task has no ▶ — so the start row states all
        // three refusals in one line:
        //   ADMIN / MANAGER 302 — they SEE every task and may time any of them, assigned or
        //                         not, under their own record (`TimeEntryPolicy::trackTask`,
        //                         brief 021): the 422 `clock_in` question or a started timer
        //   EMPLOYEE        404 — Yaseen may not see Tapu's task, so it is absent
        //   REMOTE_EMPLOYEE 302 — his own task; ▶ starts the timer he already had
        //   ACCOUNTANT      403 — holds no `tasks.view`: may not run a task timer at all
        // Pause / resume / stop / heartbeat act on "my open entry" and take no id: 302 (a flash
        // when nothing is open) or 200 for everyone who may time, 403 for the Accountant.
        ['POST', 'tasks/{task}/timer', ['guest' => '302 /login', 'ADMIN' => 302, 'MANAGER' => 302, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 403], ['{task}' => 'task:Optimize Home Model pages']],
        ['POST', 'task-timer/pause', ['guest' => '302 /login', 'ADMIN' => 302, 'MANAGER' => 302, 'EMPLOYEE' => 302, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 403]],
        ['POST', 'task-timer/resume', ['guest' => '302 /login', 'ADMIN' => 302, 'MANAGER' => 302, 'EMPLOYEE' => 302, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 403]],
        ['POST', 'task-timer/stop', ['guest' => '302 /login', 'ADMIN' => 302, 'MANAGER' => 302, 'EMPLOYEE' => 302, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 403]],
        ['POST', 'task-timer/heartbeat', ['guest' => '302 /login', 'ADMIN' => 200, 'MANAGER' => 200, 'EMPLOYEE' => 200, 'REMOTE_EMPLOYEE' => 200, 'ACCOUNTANT' => 403]],
        // The last tab's `pagehide` beacon: a mark only, answered 204.
        ['POST', 'task-timer/leaving', ['guest' => '302 /login', 'ADMIN' => 204, 'MANAGER' => 204, 'EMPLOYEE' => 204, 'REMOTE_EMPLOYEE' => 204, 'ACCOUNTANT' => 403]],

        // Shared — My Leave, and applying for it (Phase 5). No surface, like the clock above
        // and the bell below: applying for leave is a fact about the person and not about the
        // shell they are looking at, and Part C §1 gives that cell to **every** role.
        //
        // **The ACCOUNTANT cell is a 200, and it is the whole point of these three rows.** It
        // is the first thing the Accountant surface does beyond finance — Part C §1 says so
        // under its own matrix — and this is where it is proved rather than argued. They reach
        // the same route an Admin does and the page picks `AccountantLayout` from their surface.
        ['GET', 'leave', $everyone(200)],
        // Body-less, so everybody stops at the Form Request's missing type, dates and reason:
        // proof they all got past the gate, and proof a request cannot be filed with nothing in
        // it. That the refusals for overlap and balance are flashes rather than status codes is
        // asserted in tests/Feature/Leave/LeaveEndpointsTest.php.
        ['POST', 'leave', $everyone(302)],
        // Resubmitting after a correction. `ApplyLeaveRequest` runs before the controller, so a
        // body-less PUT stops at validation for everybody — including the roles that would have
        // got a 404 one line later. The 404 for somebody else's request, and the refusal to
        // resubmit one that was not sent back, are asserted directly in that same file.
        ['PUT', 'leave/{leaveRequest}', $everyone(302), ['{leaveRequest}' => 'leave:resubmit']],
        // Taking your own request back (decision 5-19). **The only 403 on a shared `leave/*`
        // route**, and the only row in this file where an ADMIN is refused a leave request they
        // are looking at — which is the whole reason it is written down.
        //
        // The request is Yaseen's, so the cells are three different answers to three different
        // questions:
        //
        //   EMPLOYEE          302 — it is his. `LeaveService::withdraw()` ran and flashed
        //   ADMIN             403 — the queue shows him this request and `visibleTo()` resolves
        //                           it, so the id is NOT absent to an Admin; the policy then
        //                           says no, because withdrawing is the applicant's act and an
        //                           Admin who wants it gone REJECTS it, under their own name.
        //                           Hiding it as a 404 would be a lie about a record they can
        //                           read on the next screen
        //   MANAGER           404 — Yaseen is not in their managed scope, so the row never
        //   REMOTE_EMPLOYEE   404   resolves for them at all, and Part C's rule stands: a record
        //   ACCOUNTANT        404   you may not see is absent, never refused
        ['POST', 'leave/{leaveRequest}/withdraw', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 404, 'EMPLOYEE' => 302, 'REMOTE_EMPLOYEE' => 404, 'ACCOUNTANT' => 404], ['{leaveRequest}' => 'leave:withdraw']],

        // Shared — the bell and the Notification Center. No surface, like the file download
        // above: a person's own mail is a fact about the person, not about the shell they are
        // looking at, so all four roles that have a mailbox reach the same four routes.
        //
        // The ACCOUNTANT cell is 403 on every one of them, and it is not a rule about
        // Accountants. `can:viewAny` asks whether this person could receive any kind of
        // notification at all, and every Phase 2 notification type requires `tasks.view`;
        // they hold no tasks.* key, exactly as they hold none in the task rows above.
        // Messages (Phase 6, master prompt Part D §10). One row per messaging route, and every
        // one of them says the same thing about the Accountant: **403, on every route, because
        // they hold no `messages.use`.** That is the spec's "Accountant has no messaging
        // routes" — a permission on the route group, never a role named anywhere. It is the
        // same shape `can:viewAny` gave the notification rows in Phases 2–4.
        //
        // `{conversation}` is the team channel, which everybody else can read, so these rows
        // are about the capability. Who can read a PROJECT channel or somebody else's DM is a
        // 404-shaped question and is asserted in tests/Feature/Privacy/MessagePrivacyTest.php.
        ['GET', 'messages', $messaging(200)],
        ['GET', 'messages/{conversation}', $messaging(200)],
        // Search with no term at all is a 200 with an empty result list, which is the point of
        // the row: it proves the gate, not the query. WHAT a search may find is the
        // 404-shaped question above, asserted in tests/Feature/Messages/MessageSearchTest.php
        // against a channel the searcher is not on.
        ['GET', 'messages/search', $messaging(200)],
        // The context panel reads the same conversation these rows already read, so it refuses
        // in the same two ways: 403 without the key, 404 for a room they may not enter.
        ['GET', 'messages/{conversation}/context', $messaging(200)],
        // Body-less, so it stops at the validation redirect — which is proof it got past every
        // gate. Whether an ordinary member may post in the ANNOUNCEMENTS channel is a policy
        // question, not a route one, and MessageEndpointsTest asserts it directly.
        ['POST', 'messages/{conversation}', $messaging(302)],
        ['POST', 'messages/{conversation}/read', $messaging(302)],
        // Edit, delete-for-everyone and react (12-79). Body-less PATCH and reaction POST stop at
        // the validation redirect — proof they got past the gate. The DELETE points at Tapu's
        // message in his DM with Yaseen: the ADMIN and MANAGER are not in it (404), Yaseen is in
        // it but did not write it and a DM is never `messages.manage` ground (403), and Tapu,
        // the author, deletes it (200).
        ['PATCH', 'messages/{conversation}/messages/{message}', $messaging(302), ['{message}' => 'message:team']],
        ['DELETE', 'messages/{conversation}/messages/{message}', [
            'guest' => '302 /login', 'ADMIN' => 404, 'MANAGER' => 404, 'EMPLOYEE' => 403,
            'REMOTE_EMPLOYEE' => 200, 'ACCOUNTANT' => 403,
        ], ['{conversation}' => 'message-conversation:dm', '{message}' => 'message:dm']],
        ['POST', 'messages/{conversation}/messages/{message}/reactions', $messaging(302), ['{message}' => 'message:team']],
        // Polish 044: pin / unpin an announcement — whoever may post in the announcements
        // channel (the ADMIN); everybody else who can read it gets 403.
        ['POST', 'messages/{conversation}/messages/{message}/pin', [
            'guest' => '302 /login', 'ADMIN' => 200, 'MANAGER' => 403, 'EMPLOYEE' => 403,
            'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => 403,
        ], ['{conversation}' => 'message-conversation:announcement', '{message}' => 'message:announcement']],
        ['DELETE', 'messages/{conversation}/messages/{message}/pin', [
            'guest' => '302 /login', 'ADMIN' => 200, 'MANAGER' => 403, 'EMPLOYEE' => 403,
            'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => 403,
        ], ['{conversation}' => 'message-conversation:announcement', '{message}' => 'message:announcement']],
        // Opening a DM with Tapu. Everybody who may use messaging gets one — and Tapu gets
        // **404**, because a DM with yourself is not a conversation and the endpoint says so
        // the way this application says no to a record: by failing to find it.
        ['POST', 'messages/direct/{user}', [
            'guest' => '302 /login', 'ADMIN' => 302, 'MANAGER' => 302, 'EMPLOYEE' => 302,
            'REMOTE_EMPLOYEE' => 404, 'ACCOUNTANT' => 403,
        ]],
        // Message groups (12-81). Writes need `messages.manage`, which only the ADMIN holds:
        // everybody else is 403 before the group is looked at. Body-less create and add stop
        // at the validation redirect (proof they got past the gate); a body-less update is a
        // no-op 200. The picture is for members (ADMIN, Yaseen, Tapu): the MANAGER is not one,
        // and gets the 404 a non-member gets. The DELETE removes Tapu from the group, so it is
        // the last of these rows.
        ['POST', 'messages/groups', $adminAction],
        ['POST', 'messages/groups/{conversation}', $groupWrite(200), ['{conversation}' => 'group:matrix']],
        ['POST', 'messages/groups/{conversation}/members', $groupWrite(302), ['{conversation}' => 'group:matrix']],
        ['GET', 'messages/groups/{conversation}/avatar', [
            'guest' => '302 /login', 'ADMIN' => 200, 'MANAGER' => 404, 'EMPLOYEE' => 200,
            'REMOTE_EMPLOYEE' => 200, 'ACCOUNTANT' => 403,
        ], ['{conversation}' => 'group:matrix']],
        ['DELETE', 'messages/groups/{conversation}/members/{user}', $groupWrite(200), ['{conversation}' => 'group:matrix']],
        // Client doc 2026-10-05: deleting the whole group, ADMIN only like every group write.
        // The ADMIN cell runs first and CONSUMES the group, so every cell after it finds no
        // group to bind (404); the 403 a member without `messages.manage` gets while the group
        // exists is asserted in tests/Feature/Messages/GroupTest.php.
        ['DELETE', 'messages/groups/{conversation}', [
            'guest' => '302 /login', 'ADMIN' => 200, 'MANAGER' => 404, 'EMPLOYEE' => 404,
            'REMOTE_EMPLOYEE' => 404, 'ACCOUNTANT' => 404,
        ], ['{conversation}' => 'group:matrix']],
        // Folders for the groups (13-19): `messages.manage`, like the groups. The 302 is the
        // missing name; the ADMIN cell of the DELETE consumes the folder, as above, and the 403s
        // while it exists are in tests/Feature/Messages/MessageFolderTest.php.
        ['POST', 'messages/folders', $adminAction],
        ['PATCH', 'messages/folders/{folder}', $groupWrite(302), ['{folder}' => 'message-folder:matrix']],
        ['DELETE', 'messages/folders/{folder}', [
            'guest' => '302 /login', 'ADMIN' => 200, 'MANAGER' => 404, 'EMPLOYEE' => 404,
            'REMOTE_EMPLOYEE' => 404, 'ACCOUNTANT' => 404,
        ], ['{folder}' => 'message-folder:matrix']],

        // Meetings (Phase 7). Shared, like Messages and Leave, and gated on `meetings.use`, so
        // *"the Accountant has no meetings"* is a capability refusing them rather than a role
        // named in a policy. Every `{meeting}` here is the weekly stand-up.
        ['GET', 'meetings', $meetings(200)],
        ['GET', 'meetings/create', $meetings(200)],
        // Body-less, so it stops at the validation redirect — proof it got past the gate.
        ['POST', 'meetings', $meetings(302)],
        ['GET', 'meetings/{meeting}', $meetingSeen(200)],
        ['GET', 'meetings/{meeting}/edit', $meetingOwner(200)],
        // Its two fields are nullable, so a body-less request VALIDATES and reaches the
        // controller — which is why this row says something the two below it cannot.
        ['PUT', 'meetings/{meeting}/notes', $meetingOwner(302)],
        ['PUT', 'meetings/{meeting}', $meetingValidated(302)],
        ['POST', 'meetings/{meeting}/rsvp', $meetingValidated(302)],
        // Polish 030: Join's beacon marks you Going — the people in the stand-up, 204.
        ['POST', 'meetings/{meeting}/join', $meetingSeen(204)],
        ['POST', 'meetings/{meeting}/action-items', $meetingValidated(302)],
        // **Last of the meeting rows, because it consumes the record it points at.** The cells
        // are walked role by role against one meeting, so the ADMIN cell cancels the stand-up
        // and every cell after it meets a meeting that is already cancelled — MANAGER still
        // cannot see it (404), and the two who can are refused the act on a cancelled meeting
        // (403). That is the same hazard the DELETE note above describes, and the same shape
        // `$consumed` has; it is spelled out rather than shared because the reason the later
        // cells refuse is different — the meeting is still there, it is just over.
        ['POST', 'meetings/{meeting}/cancel', ['guest' => '302 /login', 'ADMIN' => 302, 'MANAGER' => 404, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => 403]],

        ['GET', 'notifications', $notifications(200)],
        ['GET', 'notifications/recent', $notifications(200)],
        ['POST', 'notifications/read-all', $notifications(302)],
        // The one row that states the other half of the rule. The notification belongs to
        // Tapu, so:
        //   ADMIN / MANAGER / EMPLOYEE  404 — somebody else's mail is ABSENT, not refused,
        //                                     even to an Admin who can see the whole agency
        //   REMOTE_EMPLOYEE             302 — it is Tapu's, and marking it read is idempotent
        //   ACCOUNTANT                  404 — since Phase 5 they have a mailbox of their own
        //                                     (leave), so they reach the route and are told the
        //                                     row is ABSENT rather than refused at the gate.
        //                                     The cell moved from 403 to 404 and that is the
        //                                     privacy rule getting *stronger*: they now learn
        //                                     nothing about whether the id exists, which is
        //                                     exactly what the three cells above it say.
        ['POST', 'notifications/{notification}/read', ['guest' => '302 /login', 'ADMIN' => 404, 'MANAGER' => 404, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 404]],
        // Polish 012: deleting follows the same rule — Tapu's row is absent to everybody else.
        ['DELETE', 'notifications/read', $notifications(302)],
        ['DELETE', 'notifications/{notification}', ['guest' => '302 /login', 'ADMIN' => 404, 'MANAGER' => 404, 'EMPLOYEE' => 404, 'REMOTE_EMPLOYEE' => 302, 'ACCOUNTANT' => 404]],

        // The Team directory (Phase 6). Shared, like the Messages page it sits next to, and
        // gated by the same `messages.use` — so "the Accountant has no messaging routes" is one
        // key refusing them here exactly as it refuses them there, with no role named. The
        // MANAGER cell is 200 and not 403: they hold the key, and the row would otherwise be a
        // role test wearing a permission's clothes.
        ['GET', 'team', ['guest' => '302 /login', 'ADMIN' => 200, 'MANAGER' => 200, 'EMPLOYEE' => 200, 'REMOTE_EMPLOYEE' => 200, 'ACCOUNTANT' => 403]],

        // Broadcast authorisation (Phase 6). Laravel's own route, registered by
        // `withBroadcasting()` in bootstrap/app.php with this application's full signed-in
        // middleware stack — `web`, `auth`, `active`, `two-factor` — because a socket is a
        // second door into the same rooms.
        //
        // **These cells do not test channel authorisation, and cannot.** `phpunit.xml` pins
        // `BROADCAST_CONNECTION=null`, and Laravel's `null` and `log` broadcasters both
        // override `auth()` with an empty body: they authorise nothing and answer an empty 200
        // to anybody signed in, whatever channel is named. The rows record that truthfully.
        // The real answers — 403 for a non-member on each of the three channels — are asserted
        // in tests/Feature/Realtime/BroadcastAuthTest.php, which configures the `reverb`
        // connection first and says why in its header.
        //
        // What these rows DO assert is the door: a guest is sent to the login page and never
        // reaches the controller, which is the thing that would be a hole.
        ['GET', 'broadcasting/auth', $everyone(200)],
        ['POST', 'broadcasting/auth', $everyone(200)],

        // Downloading a file: one route, no surface, its own file so that no earlier row has
        // consumed it. The matrix sends no signature, and that is what this row asserts — every
        // signed-in role is refused, whatever they could otherwise see, because the link has to
        // be minted by FileService. Who may use a VALID link is a policy question and is
        // answered in tests/Feature/Privacy/FilePrivacyTest.php, where an employee holding a
        // perfectly good link to a task they are not on gets a 404.
        ['GET', 'files/{file}', ['guest' => '302 /login', 'ADMIN' => 403, 'MANAGER' => 403, 'EMPLOYEE' => 403, 'REMOTE_EMPLOYEE' => 403, 'ACCOUNTANT' => 403], ['{file}' => 'file:download']],
    ];
}

/**
 * @return array<string, User|null>
 */
function matrixUsers(): array
{
    $seeded = fn (string $email): User => User::where('email', $email)->firstOrFail();

    return [
        'guest' => null,
        'ADMIN' => $seeded('shahadat@goodtechies.test'),
        'MANAGER' => Employee::factory()->forRole(RoleName::MANAGER)->create()->user,
        'EMPLOYEE' => $seeded('yaseen@goodtechies.test'),
        'REMOTE_EMPLOYEE' => $seeded('tapu@goodtechies.test'),
        'ACCOUNTANT' => $seeded('accountant@goodtechies.test'),
    ];
}

function matrixKey(string $method, string $uri): string
{
    return strtoupper($method).' '.(trim($uri, '/') === '' ? '/' : trim($uri, '/'));
}

it('enforces the role × route matrix', function () {
    $this->seed();
    $users = matrixUsers();
    $parameters = matrixParameters();
    $mismatches = [];

    foreach (permissionMatrix() as $row) {
        [$method, $uri, $expectations] = $row;
        // A fourth element overrides a parameter for this row only. A route appears in the
        // matrix exactly once, so a destructive row needs its own record to consume rather
        // than the one every other row of the same route is pointed at.
        $overrides = array_map(matrixResolve(...), $row[3] ?? []);

        expect(array_keys($expectations))->toEqualCanonicalizing(MATRIX_ROLES);

        $path = '/'.ltrim(strtr($uri, $overrides + $parameters), '/');

        foreach (MATRIX_ROLES as $role) {
            // Every cell starts from a clean guard, session and rate limiter
            // (the login and two-factor limiters would otherwise count all six cells).
            $this->app['auth']->forgetGuards();
            // The first `auth:sanctum` cell makes sanctum the default guard for the rest of the test.
            $this->app['auth']->shouldUse('web');
            $this->flushSession();
            Cache::flush();

            if ($users[$role] !== null) {
                $this->actingAs($users[$role]->fresh());
            }

            $response = $this->call($method, $path);

            [$status, $location] = array_pad(explode(' ', (string) $expectations[$role], 2), 2, null);
            $actual = $response->getStatusCode();
            $actualLocation = $response->headers->get('Location');

            if ($actual !== (int) $status || ($location !== null && $actualLocation !== url($location))) {
                $mismatches[] = sprintf(
                    '%s %s as %s: expected %s, got %d%s',
                    $method,
                    $path,
                    $role,
                    $expectations[$role],
                    $actual,
                    $actualLocation !== null ? " → {$actualLocation}" : '',
                );
            }
        }
    }

    expect($mismatches)->toBe([]);
})->group('phase0', 'permissions');

it('has a matrix row for every registered route', function () {
    $registered = collect(Route::getRoutes()->getRoutes())
        ->reject(fn (RoutingRoute $route): bool => Str::is(MATRIX_IGNORED_ROUTES, $route->uri()))
        ->flatMap(fn (RoutingRoute $route): array => array_map(
            fn (string $method): string => matrixKey($method, $route->uri()),
            array_diff($route->methods(), ['HEAD']),
        ))
        ->unique()
        ->sort()
        ->values()
        ->all();

    $covered = collect(permissionMatrix())
        ->map(fn (array $row): string => matrixKey($row[0], $row[1]))
        ->sort()
        ->values()
        ->all();

    expect(array_values(array_diff($registered, $covered)))->toBe([], 'Routes missing from the permission matrix')
        ->and(array_values(array_diff($covered, $registered)))->toBe([], 'Matrix rows without a registered route')
        ->and(count($covered))->toBe(count(array_unique($covered)), 'Duplicate matrix rows');
})->group('phase0', 'permissions');
