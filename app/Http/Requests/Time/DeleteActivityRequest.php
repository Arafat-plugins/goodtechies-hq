<?php

namespace App\Http\Requests\Time;

use App\Models\ActivityDeletion;
use App\Models\TimeEntry;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * One program or website of one of the person's own days. Whose day it is comes from the sign-in,
 * never from the request.
 */
class DeleteActivityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', TimeEntry::class) === true && $this->user()->employee !== null;
    }

    /**
     * @return array<string, list<ValidationRule|string>>
     */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'kind' => ['required', 'string', Rule::in([ActivityDeletion::PROGRAM, ActivityDeletion::SITE])],
            'name' => ['required', 'string', 'max:253'],
        ];
    }

    public function day(): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $this->string('date')->toString())->startOfDay();
    }
}
