<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A remote person's last working day ended below their target and the reason has not been
 * written yet (decision 13-03). Carries the day, so every client can ask the same question.
 */
class EarlyFinishReasonRequired extends RuntimeException
{
    /**
     * @param  array{date: string, worked_seconds: int, target_seconds: int}  $owed
     */
    public function __construct(public readonly array $owed)
    {
        parent::__construct('Your last working day ended early. Write the reason before you start today.');
    }

    /**
     * The error body the timer API and the widget send (docs/extension-api.md §3).
     *
     * @return array<string, mixed>
     */
    public function body(): array
    {
        return [
            'error' => 'early_reason_required',
            'message' => $this->getMessage(),
            'early_finish' => $this->owed,
        ];
    }
}
