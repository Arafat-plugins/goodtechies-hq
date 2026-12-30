<?php

namespace App\Services;

use App\Events\InboxActivity;
use App\Models\Conversation;
use App\Models\MessageFolder;
use App\Models\User;
use App\Support\AuditEvent;
use App\Support\Permission;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Folders for message groups (decision 13-19). The company shares one set of folders; a holder of
 * `messages.manage` — the people who can make groups — makes, renames and deletes them.
 *
 * A folder never widens an audience: a group in one is read by its members and nobody else.
 * Authorization is the caller's (the Form Requests), as in GroupService.
 */
class MessageFolderService
{
    /** How deep folders go inside folders; one at the top of the list is level 1. */
    public const MAX_DEPTH = 5;

    /** The icons a folder may have; the screen draws them (`folders.ts`). Null = a plain folder. */
    public const ICONS = ['folder', 'folder-open', 'briefcase', 'building', 'home', 'hammer', 'wrench', 'truck', 'users', 'star', 'heart', 'flag', 'calendar', 'clipboard', 'dollar', 'megaphone', 'tag', 'zap'];

    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * The folders this person's list draws.
     *
     * A holder of `messages.manage` gets every folder, so an empty one can be filled. Everybody
     * else gets only the folders one of THEIR groups is in, and the folders around those: a
     * folder's name can say what a group they are not in is about, and a record they may not see
     * is absent (Part C).
     *
     * @param  iterable<int, Conversation>  $inbox  the reader's own policy-checked inbox
     * @return list<array{id: int, parent_id: int|null, name: string, icon: string|null, created_at: string|null}>
     */
    public function visibleTo(User $user, iterable $inbox): array
    {
        $manages = $user->hasPermission(Permission::MessagesManage);
        $used = Collection::make($inbox)->pluck('folder_id')->filter()->map(fn ($id): int => (int) $id)->unique();

        if (! $manages && $used->isEmpty()) {
            return [];
        }

        $all = MessageFolder::query()->orderBy('name')->orderBy('id')->get()->keyBy('id');

        if (! $manages) {
            $keep = [];

            foreach ($used as $id) {
                while ($id !== null && ! isset($keep[$id]) && $all->has($id)) {
                    $keep[$id] = true;
                    $id = $all->get($id)->parent_id;
                }
            }

            $all = $all->intersectByKeys($keep);
        }

        return $all->map(fn (MessageFolder $folder): array => self::present($folder))->values()->all();
    }

    public function create(User $actor, string $name, ?string $icon, ?int $parentId): MessageFolder
    {
        return DB::transaction(function () use ($actor, $name, $icon, $parentId): MessageFolder {
            if ($parentId !== null) {
                // Locked, so the folder is still there when the new one goes in it.
                $parent = MessageFolder::query()->whereKey($parentId)->lockForUpdate()->first();

                if ($parent === null) {
                    throw ValidationException::withMessages(['parent_id' => 'Choose one of the folders.']);
                }

                if ($this->depth($parent) >= self::MAX_DEPTH) {
                    throw ValidationException::withMessages(['parent_id' => 'Folders go '.self::MAX_DEPTH.' levels deep at most.']);
                }
            }

            $folder = MessageFolder::create([
                'parent_id' => $parentId,
                'name' => $name,
                'icon' => self::icon($icon),
                'created_by' => $actor->getKey(),
            ]);

            $this->audit->record(AuditEvent::MessageFolderCreated, $folder, null, self::facts($folder), $actor);

            return $folder;
        });
    }

    public function update(User $actor, MessageFolder $folder, string $name, ?string $icon): MessageFolder
    {
        return DB::transaction(function () use ($actor, $folder, $name, $icon): MessageFolder {
            $old = self::facts($folder);

            $folder->fill(['name' => $name, 'icon' => self::icon($icon)])->save();

            if ($folder->wasChanged()) {
                $this->audit->record(AuditEvent::MessageFolderUpdated, $folder, $old, self::facts($folder), $actor);
                $this->ring($actor, $this->groupIdsUnder($folder));
            }

            return $folder;
        });
    }

    /**
     * Delete the folder only. What was in it moves up one level: into the folder around it, or to
     * the top of the list. No group and no message is deleted.
     */
    public function delete(User $actor, MessageFolder $folder): void
    {
        DB::transaction(function () use ($actor, $folder): void {
            MessageFolder::query()->whereKey($folder->getKey())->lockForUpdate()->first();

            $moved = $this->groupIdsUnder($folder);

            MessageFolder::query()->where('parent_id', $folder->getKey())->update(['parent_id' => $folder->parent_id]);
            Conversation::query()->where('folder_id', $folder->getKey())->toBase()->update(['folder_id' => $folder->parent_id]);

            $this->audit->record(AuditEvent::MessageFolderDeleted, $folder, self::facts($folder), null, $actor);

            $folder->delete();

            $this->ring($actor, $moved);
        });
    }

    /**
     * @return array{id: int, parent_id: int|null, name: string, icon: string|null, created_at: string|null}
     */
    public static function present(MessageFolder $folder): array
    {
        return [
            'id' => (int) $folder->getKey(),
            'parent_id' => $folder->parent_id,
            'name' => (string) $folder->name,
            'icon' => $folder->icon,
            // Where an empty folder sits in a list ordered by newest activity.
            'created_at' => $folder->created_at?->toIso8601String(),
        ];
    }

    private function depth(MessageFolder $folder): int
    {
        $parents = MessageFolder::query()->pluck('parent_id', 'id');
        $depth = 1;

        for ($id = $folder->parent_id; $id !== null && $depth <= self::MAX_DEPTH; $id = $parents[$id] ?? null) {
            $depth++;
        }

        return $depth;
    }

    /**
     * Every group in this folder or in a folder inside it.
     *
     * @return list<int>
     */
    private function groupIdsUnder(MessageFolder $folder): array
    {
        $all = MessageFolder::query()->get(['id', 'parent_id'])->groupBy('parent_id');
        $ids = [];
        $next = [(int) $folder->getKey()];

        while ($next !== []) {
            $id = array_pop($next);

            if (! in_array($id, $ids, true)) {
                $ids[] = $id;
                array_push($next, ...$all->get($id, collect())->map(fn (MessageFolder $child): int => (int) $child->getKey())->all());
            }
        }

        return Conversation::query()->whereIn('folder_id', $ids)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    /**
     * Open Messages pages of the groups' members read their list again.
     *
     * @param  list<int>  $groupIds
     */
    private function ring(User $actor, array $groupIds): void
    {
        foreach ($groupIds as $id) {
            InboxActivity::dispatch($id, 0, (int) $actor->getKey());
        }
    }

    /** `folder` is the plain icon, stored as none. */
    private static function icon(?string $icon): ?string
    {
        return $icon === null || $icon === '' || $icon === 'folder' ? null : $icon;
    }

    /**
     * @return array{name: string, icon: string|null, inside: int|null}
     */
    private static function facts(MessageFolder $folder): array
    {
        return ['name' => (string) $folder->name, 'icon' => $folder->icon, 'inside' => $folder->parent_id];
    }
}
