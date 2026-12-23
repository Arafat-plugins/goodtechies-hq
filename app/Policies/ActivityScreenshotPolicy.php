<?php

namespace App\Policies;

use App\Models\ActivityScreenshot;
use App\Models\Employee;
use App\Models\User;
use App\Support\Permission;

/**
 * Who may see a screenshot (decision 13-11): the person it is of, and an Admin. Nobody else.
 *
 * `attendance.manage_others` alone is not enough: a Manager holds it. `audit.view`, the key to the
 * records kept about people, is the Admin's. A refusal is a 404 at the controllers, never a 403
 * that would confirm the picture exists.
 */
class ActivityScreenshotPolicy extends Policy
{
    /** The pictures of one person's day. */
    public function viewOf(User $user, Employee $employee): bool
    {
        return $this->isOwn($user, (int) $employee->getKey())
            || ($this->allows($user, Permission::AttendanceManageOthers) && $this->allows($user, Permission::AuditView));
    }

    public function view(User $user, ActivityScreenshot $screenshot): bool
    {
        return $screenshot->employee !== null && $this->viewOf($user, $screenshot->employee);
    }

    /** Only the person themself. An Admin sees that it was deleted, and cannot delete one. */
    public function delete(User $user, ActivityScreenshot $screenshot): bool
    {
        return $this->isOwn($user, (int) $screenshot->employee_id);
    }

    private function isOwn(User $user, int $employeeId): bool
    {
        return $user->isActive() && $user->employee !== null && (int) $user->employee->getKey() === $employeeId;
    }
}
