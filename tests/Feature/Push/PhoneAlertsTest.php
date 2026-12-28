<?php

use App\Models\Conversation;
use App\Models\Notification;
use App\Models\Task;
use App\Models\User;
use App\Services\ConversationService;
use App\Services\MessageService;
use App\Services\NotificationService;
use App\Support\ConversationType;
use App\Support\NotificationType;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
|--------------------------------------------------------------------------
| GET /live/alerts — what the iPhone app shows on the phone's screen (13-15)
|--------------------------------------------------------------------------
|
| It carries message text, so what matters most here is whose: the reader's
| own chats and own rows, and nothing they could not open.
*/

beforeEach(function () {
    $this->seed();
    Queue::fake();

    $this->conversations = app(ConversationService::class);
    $this->messages = app(MessageService::class);

    $this->admin = User::where('email', 'shahadat@goodtechies.test')->firstOrFail();
    $this->tapu = User::where('email', 'tapu@goodtechies.test')->firstOrFail();
    $this->yaseen = User::where('email', 'yaseen@goodtechies.test')->firstOrFail();
    $this->accountant = User::where('email', 'accountant@goodtechies.test')->firstOrFail();
    $this->dm = $this->conversations->dmBetween($this->tapu, $this->admin);

    // Everybody starts with nothing waiting.
    Notification::query()->delete();
    DB::table('messages')->update(['created_at' => now()->subDays(3)]);
});

function PA_items(User $user): Collection
{
    return collect(test()->actingAs($user)->getJson('/live/alerts')->assertOk()->json('items'));
}

function PA_comment(User $to, User $by): void
{
    $task = Task::query()->firstOrFail();

    app(NotificationService::class)->notify(NotificationType::TaskCommented, $task, [$to], ['title' => 'Home page banner'], $by);
}

it('gives the reader a new message as the phone shows it, and never the sender', function () {
    $message = $this->messages->post($this->admin, $this->dm, 'Hello Tapu');

    expect(PA_items($this->tapu)->all())->toBe([[
        'key' => 'message-'.$message->id,
        'tag' => 'conversation-'.$this->dm->id,
        'title' => $this->admin->name,
        'body' => 'Hello Tapu',
        'url' => '/messages?conversation='.$this->dm->id,
    ]])->and(PA_items($this->admin))->toBeEmpty();

    $this->actingAs($this->tapu)->getJson('/live/alerts')->assertJsonPath('user', $this->tapu->id);
});

it('never shows a private chat to somebody outside it', function () {
    $this->messages->post($this->admin, $this->dm, 'Between the two of us');

    foreach ([$this->yaseen, $this->accountant] as $outsider) {
        $answer = $this->actingAs($outsider)->getJson('/live/alerts')->assertOk();

        expect($answer->getContent())->not->toContain('Between the two of us');
    }
});

it('never shows a project chat to an employee who is not on the project', function () {
    $channel = Conversation::query()->where('type', ConversationType::Project)->with('project')->get()
        ->first(fn (Conversation $one): bool => $this->tapu->cannot('view', $one));

    expect($channel)->not->toBeNull();

    $this->messages->post($this->admin, $channel, 'Restricted project news');

    expect($this->actingAs($this->tapu)->getJson('/live/alerts')->getContent())->not->toContain('Restricted project news');
});

it('shows one entry per chat, the newest message', function () {
    $this->messages->post($this->admin, $this->dm, 'First');
    $this->messages->post($this->admin, $this->dm, 'Second');

    expect(PA_items($this->tapu)->pluck('body')->all())->toBe(['Second']);
});

it('drops a message once it is read anywhere, and one that was deleted', function () {
    $this->messages->post($this->admin, $this->dm, 'Read me');
    $this->travel(1)->minutes();
    $this->conversations->markRead($this->tapu, $this->dm);

    expect(PA_items($this->tapu))->toBeEmpty();

    // The unread one is deleted, so the newest message left is the one already read.
    $this->travel(1)->minutes();
    $gone = $this->messages->post($this->admin, $this->dm, 'Sent by mistake');
    $this->messages->delete($this->admin, $gone);

    expect(PA_items($this->tapu))->toBeEmpty();
});

it('gives the bell rows of the reader only, and a grouped row that grew is new again', function () {
    PA_comment($this->tapu, $this->admin);

    $first = PA_items($this->tapu);

    expect($first)->toHaveCount(1)
        ->and($first[0]['title'])->toBe('Home page banner')
        ->and($first[0]['url'])->toStartWith('/employee/tasks/')
        ->and(PA_items($this->yaseen))->toBeEmpty();

    PA_comment($this->tapu, $this->admin);

    $second = PA_items($this->tapu);

    expect($second)->toHaveCount(1)
        ->and($second[0]['tag'])->toBe($first[0]['tag'])
        ->and($second[0]['key'])->not->toBe($first[0]['key']);

    Notification::query()->update(['is_read' => true, 'read_at' => now()]);

    expect(PA_items($this->tapu))->toBeEmpty();
});

it('obeys the two switches on the Profile page', function () {
    $this->messages->post($this->admin, $this->dm, 'Hello Tapu');
    PA_comment($this->tapu, $this->admin);

    $this->tapu->forceFill(['push_messages' => false, 'push_alerts' => true])->save();
    expect(PA_items($this->tapu)->pluck('title')->all())->toBe(['Home page banner']);

    $this->tapu->forceFill(['push_messages' => true, 'push_alerts' => false])->save();
    expect(PA_items($this->tapu)->pluck('body')->all())->toBe(['Hello Tapu']);
});

it('leaves out what is older than a day', function () {
    $this->messages->post($this->admin, $this->dm, 'Yesterday');
    PA_comment($this->tapu, $this->admin);
    $this->travel(25)->hours();

    expect(PA_items($this->tapu))->toBeEmpty();
});

it('only reads: the message stays unread and last seen does not move', function () {
    $this->messages->post($this->admin, $this->dm, 'Hello Tapu');
    $this->tapu->forceFill(['last_seen_at' => null])->saveQuietly();

    PA_items($this->tapu);

    expect(PA_items($this->tapu))->toHaveCount(1)
        ->and($this->tapu->fresh()->last_seen_at)->toBeNull();
});

it('is not readable signed out', function () {
    $this->getJson('/live/alerts')->assertUnauthorized();
});
