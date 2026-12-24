<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\BuildsActivityDay;
use App\Http\Controllers\Controller;
use App\Http\Requests\Time\DeleteActivityRequest;
use App\Models\Employee;
use App\Services\ActivityDeletionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * The Windows timer's Activity tab: the caller's own day, the same one "My activity" shows
 * (docs/extension-api.md §11, decision 13-13).
 */
class ActivityController extends Controller
{
    use BuildsActivityDay;

    public function show(Request $request): JsonResponse
    {
        return $this->day($this->employee($request), $this->activityDate($request));
    }

    /** Answers with the day as it now is. Something already gone is no error: the day says so. */
    public function destroy(DeleteActivityRequest $request, ActivityDeletionService $deletions): JsonResponse
    {
        $employee = $this->employee($request);
        $deletions->delete($employee, $request->day(), $request->string('kind')->toString(), $request->string('name')->toString(), $request->user());

        return $this->day($employee, $request->day());
    }

    private function day(Employee $employee, Carbon $date): JsonResponse
    {
        return response()->json(['activity' => Arr::only($this->activityDay($employee, $date), [
            'date', 'summary', 'programs', 'programs_hidden', 'sites', 'sites_hidden', 'deleted',
        ])]);
    }

    private function employee(Request $request): Employee
    {
        $employee = $request->user()?->employee;

        abort_if($employee === null, 403);

        return $employee;
    }
}
