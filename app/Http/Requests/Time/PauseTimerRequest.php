<?php

namespace App\Http\Requests\Time;

use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The website's Break button (decision 13-03): why the timer is paused.
 */
class PauseTimerRequest extends TimerRequest
{
    use PausesWithReason;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return $this->breakRules();
    }
}
