<?php

namespace Database\Factories;

use App\Models\SiteNotice;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SiteNotice>
 */
class SiteNoticeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'title' => fake()->sentence(3),
            'content' => fake()->sentence(12),
            'display_type' => 'block_top',
            'style' => 'info',
            'is_active' => true,
            'is_dismissible' => true,
            'dismiss_mode' => 'permanent',
            'daily_limit' => null,
            'delay_seconds' => 0,
            'auto_hide_seconds' => 0,
            'priority' => 0,
            'audience_type' => 'all',
            'audience_target_id' => null,
            'page_targeting' => 'all',
            'page_patterns' => null,
            'action_text' => null,
            'action_url' => null,
            'action_new_tab' => false,
            'starts_at' => null,
            'ends_at' => null,
            'dismiss_reset_at' => null,
            'view_count' => 0,
            'dismiss_count' => 0,
        ];
    }
}
