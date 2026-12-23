<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The days the client does not close for, and the ones that fall on a Friday or Saturday,
     * which are the weekly days off anyway (decision 13-12). Exact rows of our own lists: one the
     * Admin has renamed, moved or added is not touched, and neither is a day already past.
     */
    private const REMOVED = [
        ['2026-12-25', 'Christmas Day'],
        ['2027-03-05', 'Jumatul Bidha'],
        ['2027-03-12', 'Eid ul-Fitr holiday'],
        ['2027-03-26', 'Independence and National Day'],
        ['2027-05-01', 'May Day'],
        ['2027-05-15', 'Eid ul-Adha holiday'],
        ['2027-05-20', 'Buddha Purnima'],
        ['2027-08-25', 'Janmashtami'],
        ['2027-10-09', 'Durga Puja (Nabami)'],
        ['2027-10-10', 'Durga Puja (Bijoya Dashami)'],
        ['2027-11-07', 'National Revolution and Solidarity Day'],
        ['2027-12-25', 'Christmas Day'],
    ];

    public function up(): void
    {
        foreach (self::REMOVED as [$date, $name]) {
            DB::table('holidays')->where('date', $date)->where('name', $name)->delete();
        }
    }

    public function down(): void
    {
        if (! DB::table('users')->exists()) {
            return;
        }

        foreach (self::REMOVED as [$date, $name]) {
            DB::table('holidays')->insertOrIgnore(['date' => $date, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
};
