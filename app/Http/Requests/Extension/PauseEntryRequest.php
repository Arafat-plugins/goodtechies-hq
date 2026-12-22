<?php

namespace App\Http\Requests\Extension;

use App\Http\Requests\Time\PausesWithReason;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A break from the timer API (docs/extension-api.md §2, decision 13-03): the entry, and why.
 */
class PauseEntryRequest extends TimerEntryRequest
{
    use PausesWithReason;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [...parent::rules(), ...$this->breakRules()];
    }
}
