<?php

declare(strict_types=1);

namespace Modules\IvrMenus\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\IvrMenus\Models\IvrMenu;
use Modules\IvrMenus\Models\IvrMenuOption;

/**
 * Factory for generating IVR menu option instances in tests and seeders.
 *
 * @extends Factory<IvrMenuOption>
 */
class IvrMenuOptionFactory extends Factory
{
    protected $model = IvrMenuOption::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ivr_menu_id' => IvrMenu::factory(),
            'digit' => '1',
            'action' => 'playback',
            'action_data' => 'silence_stream://1000',
            'order' => 0,
            'return_to_menu' => false,
            'enabled' => true,
        ];
    }
}
