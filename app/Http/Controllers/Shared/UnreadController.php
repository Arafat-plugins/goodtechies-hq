<?php

namespace App\Http\Controllers\Shared;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ConversationService;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The two unread counts, and nothing else — for a goodERP tab that is in the BACKGROUND
 * (December 2026 issue list, phase 1: *"notification othoba message sending sound … onno tab
 * thakle ashena … facebook er moto real time vabe ashte hobe"*).
 *
 * A hidden tab used to stop every read and catch up when it came back, so the chime played when
 * somebody returned to the tab rather than when the message arrived. A background tab now asks
 * this instead: the same two numbers the shell and the bell show (`ConversationService::
 * unreadCounts()` over the reader's own policy-checked inbox, and `NotificationService::
 * unreadCount()`), as plain JSON. It reads; it never marks anything read, never moves
 * `last_seen_at`, and carries no message text — so a tab nobody is looking at cannot tell
 * anybody that a message was seen.
 */
class UnreadController extends Controller
{
    public function __construct(
        private readonly ConversationService $conversations,
        private readonly NotificationService $notifications,
    ) {}

    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $inbox = $this->conversations->inboxFor($user);
        $unread = $inbox->isEmpty() ? [] : $this->conversations->unreadCounts($user, $inbox);

        return response()->json([
            'unreadMessages' => array_sum($unread),
            'unreadByConversation' => (object) array_filter($unread, fn (int $count): bool => $count > 0),
            'unreadNotifications' => $this->notifications->unreadCount($user),
        ]);
    }
}
