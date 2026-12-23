<?php

namespace App\Http\Requests\Extension;

use Illuminate\Foundation\Http\FormRequest;

/**
 * One blurred screenshot. The app shrinks the screen to an eighth, so no picture of a real screen
 * is large: these limits refuse one that was not blurred (a 1920 × 1080 screen is 240 × 135 here,
 * four of them side by side 960 wide).
 */
class StoreScreenshotRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // `remote-timer` on the route; the entry is resolved as the caller's own.
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'time_entry_id' => ['required', 'integer', 'min:1'],
            'image' => ['required', 'file', 'mimetypes:image/jpeg', 'max:200', 'dimensions:min_width=40,min_height=40,max_width=1000,max_height=600'],
        ];
    }
}
