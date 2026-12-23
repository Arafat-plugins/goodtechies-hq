<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The client, 23 Dec 2026: idle time counts from five minutes, not two (decision 13-09). The
     * server's own pause moves from five idle minutes to ten, so it does not come at the same
     * moment as the question. A value an Admin has chosen on the Settings screen stays.
     */
    private const CHANGES = ['idle_prompt_seconds' => [120, 300], 'idle_pause_minutes' => [5, 10]];

    public function up(): void
    {
        foreach (self::CHANGES as $key => [$old, $new]) {
            $this->move($key, $old, $new);
        }
    }

    public function down(): void
    {
        foreach (self::CHANGES as $key => [$old, $new]) {
            $this->move($key, $new, $old);
        }
    }

    private function move(string $key, int $from, int $to): void
    {
        $row = DB::table('settings')->where('key', $key)->first();

        if ($row !== null && (int) json_decode((string) $row->value) === $from) {
            DB::table('settings')->where('key', $key)->update(['value' => json_encode($to), 'updated_at' => now()]);
        }
    }
};
