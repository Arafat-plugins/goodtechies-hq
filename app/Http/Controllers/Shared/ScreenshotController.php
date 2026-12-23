<?php

namespace App\Http\Controllers\Shared;

use App\Http\Controllers\Controller;
use App\Models\ActivityScreenshot;
use App\Services\ScreenshotService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * One screenshot's picture (decision 13-11), for its owner and for an Admin. The policy runs on
 * every fetch, and everybody else gets the 404 a picture that does not exist gives.
 */
class ScreenshotController extends Controller
{
    public function __invoke(Request $request, ActivityScreenshot $screenshot, ScreenshotService $screenshots): Response
    {
        abort_unless($request->user()?->can('view', $screenshot) === true, 404);

        $bytes = $screenshots->contents($screenshot);

        abort_if($bytes === null, 404);

        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            // Never kept by a browser or a proxy: a deleted picture must not come back.
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
