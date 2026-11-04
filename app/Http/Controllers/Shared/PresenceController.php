<?php

namespace App\Http\Controllers\Shared;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AttendanceService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * "Last seen" (12-79). The open app pings this; the stored time moves at most every 30 seconds,
 * so a page left open costs one UPDATE per half-minute, not one per ping. Live online/offline is
 * the `online` presence channel; this is what a reader sees once somebody has left it.
 */
class PresenceController extends Controller
{
    public function heartbeat(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        // Client doc 2026-10-05: a page of theirs is alive, so a closed-tab mark is cancelled.
        app(AttendanceService::class)->stillHere($user->employee);

        // `last_alive_at` moves for any open tab, visible or in the background: the silent
        // clock-out reads it. `last_seen_at` ("last seen" in chat) moves only for a visible one.
        $changes = [];

        if ($user->last_alive_at === null || $user->last_alive_at->lt(now()->subSeconds(30))) {
            $changes['last_alive_at'] = now();
        }

        if (! $request->boolean('background')
            && ($user->last_seen_at === null || $user->last_seen_at->lt(now()->subSeconds(30)))) {
            $changes['last_seen_at'] = now();
        }

        if ($changes !== []) {
            $user->forceFill($changes)->saveQuietly();
        }

        return response()->noContent();
    }
}
