<?php

use App\Models\User;
use App\Services\ConversationService;
use App\Services\MessageService;
use App\Services\NotificationService;
use Illuminate\Support\Facades\Storage;

/*
|--------------------------------------------------------------------------
| GET /live/unread — the background tab's two counts
|--------------------------------------------------------------------------
|
| December 2026 issue list, phase 1: a goodERP tab in the background keeps
| its chime and its "(3) goodERP" title moving. It asks for the two counts
| the shell and the bell already show — and it must only READ: a tab nobody
| is looking at may not mark a message read or move "last seen".
|
*/

const BG_UNREAD_BODY = 'Arrived while you were in another tab.';

beforeEach(function (): void {
    $this->seed();
    Storage::fake(config('filesystems.default'));

    $this->admin = User::where('email', 'shahadat@goodtechies.test')->firstOrFail();
    $this->yaseen = User::where('email', 'yaseen@goodtechies.test')->firstOrFail();
    $this->accountant = User::where('email', 'accountant@goodtechies.test')->firstOrFail();
});

it('counts a new DM for its reader, and the same number the shell would show', function (): void {
    $dm = app(ConversationService::class)->dmBetween($this->admin, $this->yaseen);

    $before = $this->actingAs($this->yaseen)->getJson('/live/unread')->assertOk()->json('unreadMessages');

    app(MessageService::class)->post($this->admin, $dm, BG_UNREAD_BODY);

    $this->actingAs($this->yaseen)
        ->getJson('/live/unread')
        ->assertOk()
        ->assertJsonPath('unreadMessages', $before + 1)
        ->assertJsonPath('unreadByConversation.'.$dm->getKey(), 1)
        ->assertJsonPath('unreadNotifications', app(NotificationService::class)->unreadCount($this->yaseen));
});

it('reads only: the message stays unread and last seen does not move', function (): void {
    $dm = app(ConversationService::class)->dmBetween($this->admin, $this->yaseen);
    app(MessageService::class)->post($this->admin, $dm, BG_UNREAD_BODY);

    $this->yaseen->forceFill(['last_seen_at' => null])->saveQuietly();

    $this->actingAs($this->yaseen)->getJson('/live/unread')->assertJsonPath('unreadByConversation.'.$dm->getKey(), 1);
    $this->actingAs($this->yaseen)->getJson('/live/unread')->assertJsonPath('unreadByConversation.'.$dm->getKey(), 1);

    expect($this->yaseen->fresh()->last_seen_at)->toBeNull();
});

it('carries counts only — never a message body', function (): void {
    $dm = app(ConversationService::class)->dmBetween($this->admin, $this->yaseen);
    app(MessageService::class)->post($this->admin, $dm, BG_UNREAD_BODY);

    $response = $this->actingAs($this->yaseen)->getJson('/live/unread');

    expect(array_keys($response->json()))->toBe(['unreadMessages', 'unreadByConversation', 'unreadNotifications'])
        ->and($response->getContent())->not->toContain(BG_UNREAD_BODY);
});

it('gives the Accountant, who has no inbox, zero messages', function (): void {
    $this->actingAs($this->accountant)
        ->getJson('/live/unread')
        ->assertOk()
        ->assertJsonPath('unreadMessages', 0);
});

it('is not readable signed out', function (): void {
    $this->getJson('/live/unread')->assertUnauthorized();
});
