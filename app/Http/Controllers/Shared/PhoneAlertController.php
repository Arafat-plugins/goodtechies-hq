<?php

namespace App\Http\Controllers\Shared;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PhoneAlertService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET /live/alerts` — what the iPhone app shows on the phone's screen. See PhoneAlertService.
 *
 * `user` is who the answer is for: when somebody else signs in on the phone, the app starts
 * again rather than showing everything they already had.
 */
class PhoneAlertController extends Controller
{
    public function show(Request $request, PhoneAlertService $alerts): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()
            ->json(['user' => (int) $user->getKey(), 'items' => $alerts->for($user)])
            ->header('Cache-Control', 'no-store, private');
    }
}
