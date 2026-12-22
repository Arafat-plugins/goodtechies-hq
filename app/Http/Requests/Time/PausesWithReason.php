<?php

namespace App\Http\Requests\Time;

use App\Support\BreakReason;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * A break: why the timer is paused (decision 13-03). Shared by the website widget and the timer
 * API. `reason` is optional only so the Chrome extension before 0.2.0 keeps working — every
 * current client asks for it.
 */
trait PausesWithReason
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function breakRules(): array
    {
        return [
            'reason' => ['nullable', 'string', Rule::in(BreakReason::pickable())],
            'note' => ['nullable', 'string', 'max:200', 'required_if:reason,other'],
        ];
    }

    public function breakReason(): ?BreakReason
    {
        $reason = $this->validated('reason');

        return $reason === null ? null : BreakReason::from((string) $reason);
    }

    public function breakNote(): ?string
    {
        $note = $this->validated('note');

        return $note === null ? null : (string) $note;
    }
}
