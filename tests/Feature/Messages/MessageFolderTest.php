<?php

use App\Events\InboxActivity;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AuditLog;
use App\Models\Conversation;
use App\Models\MessageFolder;
use App\Models\User;
use App\Services\GroupService;
use App\Services\MessageFolderService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;

/*
|--------------------------------------------------------------------------
| Folders for message groups (decision 13-19)
|--------------------------------------------------------------------------
|
| A holder of `messages.manage` makes folders and puts groups in them. A folder grants nothing,
| and its NAME reaches only the people who have a group in it (or who manage folders).
|
| Helpers are global in Pest, so everything here is prefixed FOLDER_.
|
*/

beforeEach(function () {
    $this->seed();

    $this->admin = User::where('email', 'shahadat@goodtechies.test')->firstOrFail();
    $this->manager = User::where('email', 'faruk@goodtechies.test')->firstOrFail();
    $this->tapu = User::where('email', 'tapu@goodtechies.test')->firstOrFail();
    $this->yaseen = User::where('email', 'yaseen@goodtechies.test')->firstOrFail();
    $this->accountant = User::where('email', 'accountant@goodtechies.test')->firstOrFail();
});

function FOLDER_make(object $test, string $name, ?MessageFolder $parent = null): MessageFolder
{
    return app(MessageFolderService::class)->create($test->admin, $name, null, $parent?->id);
}

/**
 * A group of Shahadat's with Yaseen in it, in this folder.
 */
function FOLDER_group(object $test, string $name, ?MessageFolder $folder): Conversation
{
    return app(GroupService::class)->create($test->admin, $name, [$test->yaseen->id], null, $folder?->id);
}

/**
 * The Messages page's props, as a partial Inertia reload of the list and its folders.
 *
 * @return array<string, mixed>
 */
function FOLDER_page(object $test, User $user): array
{
    return $test->actingAs($user)
        ->get('/messages', [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(Request::create('/')),
            'X-Requested-With' => 'XMLHttpRequest',
            'X-Inertia-Partial-Component' => 'Shared/Messages',
            'X-Inertia-Partial-Data' => 'conversations,folders',
        ])
        ->assertOk()
        ->json('props');
}

it('lets an Admin make a folder and put a new group in it, audited', function () {
    $folder = $this->actingAs($this->admin)
        ->postJson('/messages/folders', ['name' => '  Client work  ', 'icon' => 'briefcase'])
        ->assertCreated()
        ->assertJsonPath('folder.name', 'Client work')
        ->assertJsonPath('folder.icon', 'briefcase')
        ->assertJsonPath('folder.parent_id', null)
        ->json('folder');

    $id = $this->actingAs($this->admin)
        ->postJson('/messages/groups', ['name' => 'Website', 'member_ids' => [$this->yaseen->id], 'folder_id' => $folder['id']])
        ->assertCreated()
        ->json('conversation_id');

    $page = FOLDER_page($this, $this->yaseen);

    expect(collect($page['conversations'])->firstWhere('id', $id)['folder_id'])->toBe($folder['id'])
        ->and(collect($page['folders'])->pluck('name')->all())->toBe(['Client work'])
        ->and(AuditLog::where('event', 'message_folder.created')->where('target_id', $folder['id'])->count())->toBe(1);
});

it('refuses folders to everybody without messages.manage', function (string $who) {
    $folder = FOLDER_make($this, 'Client work');
    $user = $this->{$who};

    $this->actingAs($user)->postJson('/messages/folders', ['name' => 'Mine'])->assertForbidden();
    $this->actingAs($user)->patchJson("/messages/folders/{$folder->id}", ['name' => 'Mine'])->assertForbidden();
    $this->actingAs($user)->deleteJson("/messages/folders/{$folder->id}")->assertForbidden();

    expect(MessageFolder::pluck('name')->all())->toBe(['Client work']);
})->with(['tapu', 'yaseen', 'accountant'])->group('permissions');

it('never tells a person the name of a folder none of their groups are in', function () {
    $outer = FOLDER_make($this, 'Clients');
    $inner = FOLDER_make($this, 'Acme', $outer);
    $secret = FOLDER_make($this, 'Salary changes');
    $empty = FOLDER_make($this, 'Empty one');

    FOLDER_group($this, 'Website', $inner);
    app(GroupService::class)->create($this->admin, 'Pay', [$this->tapu->id], null, $secret->id);

    // Yaseen: the folder his group is in and the folder around it. Nothing else, by name or id.
    $page = FOLDER_page($this, $this->yaseen);
    expect(collect($page['folders'])->pluck('id')->sort()->values()->all())->toBe([$outer->id, $inner->id])
        ->and(json_encode($page))->not->toContain('Salary changes')->not->toContain('Empty one');

    expect(collect(FOLDER_page($this, $this->tapu)['folders'])->pluck('name')->all())->toBe(['Salary changes']);

    // Whoever makes the groups sees every folder, or an empty one could never be filled.
    expect(collect(FOLDER_page($this, $this->admin)['folders'])->pluck('id')->sort()->values()->all())
        ->toBe([$outer->id, $inner->id, $secret->id, $empty->id]);
})->group('permissions');

it('takes the folder away from somebody taken out of its only group of theirs', function () {
    $folder = FOLDER_make($this, 'Clients');
    $group = FOLDER_group($this, 'Website', $folder);
    app(GroupService::class)->addMembers($this->admin, $group, [$this->tapu->id]);

    expect(FOLDER_page($this, $this->tapu)['folders'])->toHaveCount(1);

    app(GroupService::class)->removeMember($this->admin, $group, $this->tapu);

    expect(FOLDER_page($this, $this->tapu)['folders'])->toBe([]);
})->group('permissions');

it('does not open a group to anybody by putting it in a folder', function () {
    $folder = FOLDER_make($this, 'Clients');
    $group = FOLDER_group($this, 'Website', $folder);
    app(GroupService::class)->create($this->admin, 'Other', [$this->tapu->id], null, $folder->id);

    $this->actingAs($this->tapu)->getJson("/messages/{$group->id}")->assertNotFound();
    expect(collect(FOLDER_page($this, $this->tapu)['conversations'])->pluck('id'))->not->toContain($group->id);
})->group('permissions');

it('moves a group into a folder, leaves it there on a rename, and takes it out again', function () {
    $folder = FOLDER_make($this, 'Clients');
    $group = FOLDER_group($this, 'Website', null);
    $url = "/messages/groups/{$group->id}";

    $this->actingAs($this->admin)->postJson($url, ['name' => 'Website', 'folder_id' => $folder->id])->assertOk()->assertJsonPath('group.folder_id', $folder->id);
    $this->actingAs($this->admin)->postJson($url, ['name' => 'Site'])->assertOk()->assertJsonPath('group.folder_id', $folder->id);
    $this->actingAs($this->admin)->post($url, ['name' => 'Site', 'folder_id' => ''], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('group.folder_id', null);
    $this->actingAs($this->admin)->postJson($url, ['folder_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('folder_id');
    $this->actingAs($this->yaseen)->postJson($url, ['folder_id' => $folder->id])->assertForbidden();

    expect($group->refresh()->folder_id)->toBeNull();
});

it('keeps folders inside folders, five levels at most', function () {
    $at = null;

    foreach (range(1, MessageFolderService::MAX_DEPTH) as $level) {
        $at = $this->actingAs($this->admin)
            ->postJson('/messages/folders', ['name' => "Level {$level}", 'parent_id' => $at])
            ->assertCreated()
            ->json('folder.id');
    }

    $this->actingAs($this->admin)->postJson('/messages/folders', ['name' => 'Too deep', 'parent_id' => $at])->assertUnprocessable()->assertJsonValidationErrors('parent_id');
    $this->actingAs($this->admin)->postJson('/messages/folders', ['name' => 'Nowhere', 'parent_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('parent_id');
    // Where a folder sits is not changed by editing it, so it can never end up inside itself.
    $this->actingAs($this->admin)->patchJson("/messages/folders/{$at}", ['name' => 'Moved', 'parent_id' => $at])->assertUnprocessable();

    expect(MessageFolder::count())->toBe(MessageFolderService::MAX_DEPTH);
});

it('deletes only the folder: what was in it moves up a level', function () {
    $outer = FOLDER_make($this, 'Clients');
    $middle = FOLDER_make($this, 'Acme', $outer);
    $leaf = FOLDER_make($this, 'Old', $middle);
    $group = FOLDER_group($this, 'Website', $middle);

    $this->actingAs($this->admin)->deleteJson("/messages/folders/{$middle->id}")->assertOk();

    expect($group->refresh()->folder_id)->toBe($outer->id)
        ->and($leaf->refresh()->parent_id)->toBe($outer->id)
        ->and(AuditLog::where('event', 'message_folder.deleted')->count())->toBe(1);

    $this->actingAs($this->admin)->deleteJson("/messages/folders/{$outer->id}")->assertOk();

    expect($group->refresh()->folder_id)->toBeNull()
        ->and($leaf->refresh()->parent_id)->toBeNull();
});

it('renames a folder, and refuses an empty name or an unknown icon', function () {
    $folder = FOLDER_make($this, 'Clients');
    $url = "/messages/folders/{$folder->id}";

    $this->actingAs($this->admin)->patchJson($url, ['name' => 'Customers', 'icon' => 'star'])->assertOk()->assertJsonPath('folder.icon', 'star');
    $this->actingAs($this->admin)->patchJson($url, ['name' => 'Customers', 'icon' => 'folder'])->assertOk()->assertJsonPath('folder.icon', null);
    $this->actingAs($this->admin)->patchJson($url, ['name' => '   '])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->actingAs($this->admin)->patchJson($url, ['name' => 'X', 'icon' => 'rocket'])->assertUnprocessable()->assertJsonValidationErrors('icon');

    // Saving it unchanged is not a change.
    $this->actingAs($this->admin)->patchJson($url, ['name' => 'Customers'])->assertOk();
    expect(AuditLog::where('event', 'message_folder.updated')->count())->toBe(2);
});

it('rings the members of the groups a folder change touches', function () {
    $outer = FOLDER_make($this, 'Clients');
    $group = FOLDER_group($this, 'Website', FOLDER_make($this, 'Acme', $outer));
    FOLDER_group($this, 'Elsewhere', null);

    Event::fake([InboxActivity::class]);

    app(MessageFolderService::class)->update($this->admin, $outer, 'Customers', null);

    Event::assertDispatchedTimes(InboxActivity::class, 1);
    Event::assertDispatched(fn (InboxActivity $event): bool => $event->conversationId === $group->id
        && collect($event->broadcastOn())->map->name->all() === ['private-notifications.'.$this->yaseen->id]);
});

it('lets only a group sit in a folder', function () {
    $folder = FOLDER_make($this, 'Clients');
    $team = Conversation::where('type', 'team')->firstOrFail();

    expect(fn () => $team->forceFill(['folder_id' => $folder->id])->save())->toThrow(QueryException::class);
});
