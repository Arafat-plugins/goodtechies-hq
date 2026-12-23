<?php

use Database\Seeders\HolidaySeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The gazetted 2027 holidays (decision 13-08), for a site that is already running: a deploy
     * migrates but does not seed. A new, empty database is left to `HolidaySeeder`.
     *
     * A date the Admin has already filled in is left exactly as it is.
     */
    public function up(): void
    {
        if (! DB::table('users')->exists()) {
            return;
        }

        $taken = DB::table('holidays')
            ->whereBetween('date', ['2027-01-01', '2027-12-31'])
            ->pluck('date')
            ->map(fn ($date): string => substr((string) $date, 0, 10))
            ->all();

        $rows = collect(HolidaySeeder::listFor(2027))
            ->reject(fn (array $holiday): bool => in_array($holiday['date'], $taken, true))
            ->map(fn (array $holiday): array => [
                'date' => $holiday['date'],
                'name' => $holiday['name'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        DB::table('holidays')->insert($rows->values()->all());
    }

    public function down(): void
    {
        foreach (HolidaySeeder::listFor(2027) as $holiday) {
            DB::table('holidays')->where('date', $holiday['date'])->where('name', $holiday['name'])->delete();
        }
    }
};
