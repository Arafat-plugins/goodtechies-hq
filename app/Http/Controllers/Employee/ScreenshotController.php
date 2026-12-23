<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Models\ActivityScreenshot;
use App\Models\TimeEntry;
use App\Services\ScreenshotService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * My activity → delete one of my own screenshots, with its work time (decision 13-11).
 */
class ScreenshotController extends Controller
{
    public function destroy(Request $request, ActivityScreenshot $screenshot, ScreenshotService $screenshots): RedirectResponse
    {
        Gate::authorize('viewAny', TimeEntry::class);

        abort_unless($request->user()->can('delete', $screenshot) && ! $screenshot->isExpired(), 404);

        $minutes = intdiv($screenshots->delete($screenshot, $request->user()), 60);

        return back()->with('success', "Screenshot deleted, with {$minutes} min of work time.");
    }
}
