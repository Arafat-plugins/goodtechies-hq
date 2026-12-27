<?php

use App\Models\AuditLog;
use App\Models\Task;
use App\Models\User;
use App\Services\ConversationService;
use App\Services\MessageService;
use App\Support\AuditEvent;

/*
| Decision 13-14: comments in a task can be pinned, several at a time, by everybody who may
| comment on it. Nobody off the task can see, pin or unpin one.
*/

beforeEach(function () {
    $this->seed();

    $this->messages = app(MessageService::class);
    $this->admin = User::where('email', 'shahadat@goodtechies.test')->firstOrFail();
    $this->tapu = User::where('email', 'tapu@goodtechies.test')->firstOrFail();
    $this->task = Task::query()->forEmployee($this->tapu->employee)->notArchived()->orderBy('id')->firstOrFail();
    $this->conversation = app(ConversationService::class)->forTask($this->task);
    $this->url = fn ($message) => "/messages/{$this->conversation->id}/messages/{$message->id}/pin";
    $this->thread = fn () => $this->actingAs($this->tapu)
        ->getJson("/employee/tasks/{$this->task->id}/discussion")->assertOk()->json();
});

it('keeps several comments pinned, the latest pin first, for everybody on the task', function () {
    $first = $this->messages->post($this->admin, $this->conversation, 'Use the new logo');
    $second = $this->messages->post($this->tapu, $this->conversation, 'Login is in the vault');

    $this->actingAs($this->tapu)->postJson(($this->url)($second))
        ->assertOk()
        ->assertJsonPath('message.is_pinned', true)
        ->assertJsonPath('message.can_pin', true);
    $this->travel(1)->minutes();
    $this->actingAs($this->admin)->postJson(($this->url)($first))->assertOk();

    $thread = ($this->thread)();

    expect(array_column($thread['pinned'], 'id'))->toBe([$first->id, $second->id])
        ->and($thread['pinned'][0]['excerpt'])->toBe('Use the new logo')
        ->and($thread['pinned'][0]['author']['name'])->toBe($this->admin->name)
        ->and(collect($thread['messages'])->where('is_pinned', true)->pluck('id')->sort()->values()->all())
        ->toBe([$first->id, $second->id])
        ->and(AuditLog::where('event', AuditEvent::MessagePinned->value)->count())->toBe(2);
});

it('lists a pinned comment that is older than the loaded page', function () {
    $old = $this->messages->post($this->admin, $this->conversation, 'The old one');
    $this->messages->pin($this->admin, $old, true);

    foreach (range(1, ConversationService::THREAD_WINDOW + 1) as $n) {
        $this->messages->post($this->admin, $this->conversation, "Later {$n}");
    }

    $thread = ($this->thread)();

    expect(array_column($thread['messages'], 'id'))->not->toContain($old->id)
        ->and(array_column($thread['pinned'], 'id'))->toBe([$old->id]);
});

it('takes one pin off and leaves the others', function () {
    $keep = $this->messages->post($this->admin, $this->conversation, 'Keep');
    $drop = $this->messages->post($this->admin, $this->conversation, 'Drop');
    $this->messages->pin($this->admin, $keep, true);
    $this->messages->pin($this->admin, $drop, true);

    $this->actingAs($this->tapu)->deleteJson(($this->url)($drop))->assertOk()->assertJsonPath('message.is_pinned', false);

    expect(array_column(($this->thread)()['pinned'], 'id'))->toBe([$keep->id]);
});

it('takes the pin off a deleted comment', function () {
    $message = $this->messages->post($this->tapu, $this->conversation, 'Wrong task');
    $this->messages->pin($this->tapu, $message, true);

    $this->actingAs($this->tapu)
        ->deleteJson("/messages/{$this->conversation->id}/messages/{$message->id}")->assertOk();

    expect(($this->thread)()['pinned'])->toBe([])
        ->and($message->fresh()->pinned_at)->toBeNull();

    $this->actingAs($this->tapu)->postJson(($this->url)($message))->assertForbidden();
});

it('does not let anybody off the task pin, unpin or read a pin', function () {
    $outsider = User::query()->whereHas('employee', fn ($query) => $query->whereKeyNot($this->tapu->employee->id))
        ->get()
        ->first(fn (User $user): bool => ! $user->can('view', $this->conversation));
    $message = $this->messages->post($this->admin, $this->conversation, 'Private to the task');
    $this->messages->pin($this->admin, $message, true);

    expect($outsider)->not->toBeNull();

    $this->actingAs($outsider)->postJson(($this->url)($message))->assertNotFound();
    $this->actingAs($outsider)->deleteJson(($this->url)($message))->assertNotFound();
    $this->actingAs($outsider)->getJson("/messages/{$this->conversation->id}")->assertNotFound();

    expect($message->fresh()->pinned_at)->not->toBeNull();
})->group('permissions');

it('keeps the quote on a reply sent from the task', function () {
    $original = $this->messages->post($this->admin, $this->conversation, 'Which colour?');

    $this->actingAs($this->tapu)
        ->post("/employee/tasks/{$this->task->id}/discussion", ['body' => 'Blue', 'reply_to_id' => $original->id])
        ->assertSessionHasNoErrors();

    expect($this->conversation->messages()->reorder('id', 'desc')->first()->reply_to_id)->toBe($original->id);
});
