<?php

namespace App\Http\Controllers\Shared;

use App\Http\Controllers\Controller;
use App\Http\Requests\Messages\MessageFolderRequest;
use App\Models\MessageFolder;
use App\Models\User;
use App\Services\MessageFolderService;
use Illuminate\Http\JsonResponse;

/**
 * Folders for message groups (decision 13-19). 403 for anybody without `messages.manage`, from
 * the Form Request. The list itself is the Messages page's `folders` prop.
 */
class MessageFolderController extends Controller
{
    public function __construct(
        private readonly MessageFolderService $folders,
    ) {}

    public function store(MessageFolderRequest $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $folder = $this->folders->create($actor, $request->name(), $request->icon(), $request->parentId());

        return response()->json(['folder' => MessageFolderService::present($folder)], 201);
    }

    public function update(MessageFolderRequest $request, MessageFolder $folder): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $folder = $this->folders->update($actor, $folder, $request->name(), $request->icon());

        return response()->json(['folder' => MessageFolderService::present($folder)]);
    }

    public function destroy(MessageFolderRequest $request, MessageFolder $folder): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $this->folders->delete($actor, $folder);

        return response()->json(['deleted' => true]);
    }
}
