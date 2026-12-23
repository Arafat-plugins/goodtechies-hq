<?php

namespace Database\Seeders;

use App\Models\Setting;
use App\Support\ProjectServiceBoxes;
use Illuminate\Database\Seeder;

class SettingsSeeder extends Seeder
{
    /**
     * The only settings keys and their defaults. Adding a key requires a recorded decision.
     *
     * @var array<string, mixed>
     */
    public const DEFAULTS = [
        'timezone' => 'Asia/Dhaka',
        'currency' => 'BDT',
        'late_grace_minutes' => 15,
        'half_day_auto' => false,
        'attendance_silence_minutes' => 15,
        'timer_max_session_hours' => 10,
        'heartbeat_timeout_minutes' => 5,
        'manual_time_requires_approval' => true,
        'notification_group_window_minutes' => 2,
        'idle_pause_minutes' => 10,
        'idle_flag_percent' => 25,
        'idle_prompt_seconds' => 300,
        'activity_retention_days' => 90,
        // Decision 13-11: off until the Admin has told the remote staff and turns it on.
        'screenshots_enabled' => false,
        'backup_last_verified_at' => null,
        // Polish 026: the Admin's own names for the project types, keyed by `ProjectType`
        // value (`{"seo": "Search"}`). Empty means every type keeps its built-in name. Edited
        // beside the Type box on the project form, not on Admin → Settings.
        'project_type_labels' => [],
        // Polish 033: the service boxes a client's projects are sorted into on Admin → Projects
        // (`[{"name": "Development", "types": ["website_development", …]}, …]`). Edited from the
        // client page, not on Admin → Settings.
        'project_service_boxes' => ProjectServiceBoxes::DEFAULT,
        // D7: the USD→BDT rate every USD figure in the finance reports is converted at. `auto`
        // refreshes it from the live market rate (hq:refresh-exchange-rate); `manual` keeps the
        // Admin's own figure. Edited on the finance report screen, not on Admin → Settings.
        'usd_bdt_rate' => '122.00',
        'usd_bdt_rate_mode' => 'auto',
        'usd_bdt_rate_updated_at' => null,
    ];

    /**
     * Insert missing keys only, so a re-seed never overwrites a value an admin changed.
     */
    public function run(): void
    {
        foreach (self::DEFAULTS as $key => $value) {
            Setting::firstOrCreate(['key' => $key], ['value' => $value]);
        }
    }
}
