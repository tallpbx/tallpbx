<?php

declare(strict_types=1);

namespace Modules\IvrMenus\Database\Factories;

use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\IvrMenus\Models\IvrMenu;

/**
 * Factory for generating IVR menu instances in tests and seeders.
 *
 * @extends Factory<IvrMenu>
 */
class IvrMenuFactory extends Factory
{
    protected $model = IvrMenu::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'name' => fake()->unique()->word().' IVR',
            'extension' => null,
            'greeting' => 'silence_stream://1000',
            'timeout' => 10,
            'inter_digit_timeout' => 3,
            'max_failures' => 3,
            'max_timeouts' => 3,
            'digit_length' => 0,
            'direct_dial' => false,
            'enabled' => true,
        ];
    }

    /**
     * Set the tenant for this IVR menu.
     */
    public function forTenant(int $tenantId): static
    {
        return $this->state(fn (array $attributes) => [
            'tenant_id' => $tenantId,
        ]);
    }
}
