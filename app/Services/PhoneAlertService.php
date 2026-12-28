<?php

namespace App\Services;

use App\Listeners\MessagePusher;
use App\Models\Notification;
use App\Models\User;
use App\Support\PushCategory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What the goodERP iPhone app shows on the phone's screen (13-15, 28 Dec 2026).
 *
 * Apple gives push only to apps signed with a paid developer account, and this app is installed
 * with a free Apple ID. So nothing can be sent TO it: the app asks, and shows what is new as the
 * phone's own notifications. This is the answer to that question.
 *
 * It words nothing and permits nothing itself. A chat message is `MessagePusher::pushFor()` and a
 * bell row is `NotificationService::pushFor()` — the same arrays Android and the browsers are
 * sent — over the reader's own policy-checked inbox and own rows, behind the same two switches
 * (Profile → Messages, Alerts). Only what is still unread, so something read on the computer is
 * gone from here. It only reads: nothing is marked read and "last seen" does not move.
 */
class PhoneAlertService
{
    /** Older than this is not news any more. */
    private const HOURS = 24;

    /** The most one answer carries, newest first. */
    private const LIMIT = 20;

    public function __construct(
        private readonly ConversationService $conversations,
        private readonly NotificationService $notifications,
        private readonly MessagePusher $messages,
        private readonly PushService $push,
    ) {}

    /**
     * `key` names one arrival, so the app shows it once; `tag` names what it is about, so a newer
     * message in the same chat replaces the older notification.
     *
     * @return list<array{key: string, tag: string, title: string, body: string, url: string}>
     */
    public function for(User $user): array
    {
        return collect([...$this->chats($user), ...$this->bell($user)])
            ->sortByDesc('at')
            ->take(self::LIMIT)
            ->map(fn (array $item): array => [
                'key' => $item['key'],
                'tag' => $item['push']['tag'],
                'title' => $item['push']['title'],
                'body' => $item['push']['body'],
                'url' => $item['push']['url'],
            ])
            ->values()
            ->all();
    }

    /**
     * The newest message of each chat with something unread in it.
     *
     * @return list<array{key: string, at: int, push: array<string, string>}>
     */
    private function chats(User $user): array
    {
        if (! $this->push->wants($user, PushCategory::Messages)) {
            return [];
        }

        $inbox = $this->conversations->inboxFor($user);
        $unread = array_filter($this->conversations->unreadCounts($user, $inbox));
        $waiting = $inbox->filter(fn ($conversation): bool => isset($unread[(int) $conversation->getKey()]))->keyBy('id');
        $readAt = DB::table('conversation_members')
            ->where('user_id', $user->getKey())
            ->whereIn('conversation_id', $waiting->keys())
            ->pluck('last_read_at', 'conversation_id');
        $items = [];

        foreach ($this->conversations->latestMessages($waiting) as $message) {
            $read = $readAt[$message->conversation_id] ?? null;

            // The newest message can be one already read: the unread one after it was deleted.
            if ((int) $message->author_id === (int) $user->getKey() || $message->author === null
                || ($read !== null && $message->created_at->lte(Carbon::parse($read)))
                || $message->created_at->lt(now()->subHours(self::HOURS))) {
                continue;
            }

            $items[] = [
                'key' => 'message-'.$message->getKey(),
                'at' => $message->created_at->getTimestamp(),
                'push' => $this->messages->pushFor($message, $waiting[$message->conversation_id], $message->author, $user),
            ];
        }

        return $items;
    }

    /**
     * @return list<array{key: string, at: int, push: array<string, string>}>
     */
    private function bell(User $user): array
    {
        if (! $this->push->wants($user, PushCategory::Alerts)) {
            return [];
        }

        return Notification::query()
            ->forUser($user)
            ->unread()
            ->stillOpen()
            ->forBell()
            ->where('updated_at', '>=', now()->subHours(self::HOURS))
            ->orderByDesc('updated_at')
            ->limit(self::LIMIT)
            ->get()
            ->map(function (Notification $row) use ($user): ?array {
                $push = $this->notifications->pushFor($user, $row);

                return $push === null ? null : [
                    // A grouped row that grew ("3 new comments") is news again.
                    'key' => 'alert-'.$row->getKey().'-'.$row->count,
                    'at' => $row->updated_at->getTimestamp(),
                    'push' => $push,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }
}
