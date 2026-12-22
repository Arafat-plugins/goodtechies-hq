<?php

namespace App\Support;

/**
 * Why a timer was paused (decision 13-03). The first five are what a person picks when they
 * take a break; `Auto` is the system pausing an idle timer and is never offered to a person.
 */
enum BreakReason: string
{
    case Lunch = 'lunch';
    case Prayer = 'prayer';
    case Rest = 'rest';
    case Personal = 'personal';
    case Other = 'other';
    case Auto = 'auto';

    public function label(): string
    {
        return match ($this) {
            self::Lunch => 'Lunch',
            self::Prayer => 'Prayer',
            self::Rest => 'Tea or rest',
            self::Personal => 'Personal',
            self::Other => 'Other',
            self::Auto => 'Paused automatically (idle)',
        };
    }

    /**
     * The choices a person is offered, in order — sent to every client in the timer state so
     * none of them keeps its own list.
     *
     * @return list<array{code: string, label: string, needs_note: bool}>
     */
    public static function choices(): array
    {
        return array_map(
            fn (self $reason): array => ['code' => $reason->value, 'label' => $reason->label(), 'needs_note' => $reason === self::Other],
            [self::Lunch, self::Prayer, self::Rest, self::Personal, self::Other],
        );
    }

    /** @return list<string> */
    public static function pickable(): array
    {
        return array_column(self::choices(), 'code');
    }
}
