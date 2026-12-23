<?php

namespace App\Http\Requests\Extension;

use App\Http\Requests\Time\StoreTimeEntryRequest;
use App\Http\Requests\Time\TimerRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;

/**
 * "I worked and forgot the timer" from the Windows app (decision 13-05). No task is general work.
 */
class AddTimeRequest extends TimerRequest
{
    /** How far back time can be added from the app; older corrections are an Admin's. */
    public const MAX_DAYS_BACK = 31;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'task_id' => ['nullable', 'integer', 'exists:tasks,id'],
            'started_at' => ['required', 'date', 'after_or_equal:'.Carbon::today()->subDays(self::MAX_DAYS_BACK)->toIso8601String()],
            'ended_at' => ['required', 'date', 'after:started_at'],
            'reason' => ['required', 'string', 'min:3', 'max:'.StoreTimeEntryRequest::MAX_REASON],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'started_at.after_or_equal' => 'Time can be added for the last '.self::MAX_DAYS_BACK.' days.',
            'ended_at.after' => 'The finish time has to be after the start time.',
            'reason.required' => 'Write why the timer was off.',
            'reason.min' => 'Write a few words about why the timer was off.',
        ];
    }

    public function taskId(): ?int
    {
        $id = $this->validated('task_id');

        return $id === null ? null : (int) $id;
    }

    public function startedAt(): Carbon
    {
        return Carbon::parse((string) $this->validated('started_at'))->setTimezone(config('app.timezone'));
    }

    public function endedAt(): Carbon
    {
        return Carbon::parse((string) $this->validated('ended_at'))->setTimezone(config('app.timezone'));
    }

    public function reason(): string
    {
        return (string) $this->text('reason');
    }
}
