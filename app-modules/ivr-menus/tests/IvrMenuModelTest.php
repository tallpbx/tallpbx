<?php

declare(strict_types=1);

use App\Models\Tenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\IvrMenus\Models\IvrMenu;
use Modules\IvrMenus\Models\IvrMenuOption;

it('preserves the names and settings of existing menus and their raw options', function (): void {
    $migration = require __DIR__.'/../database/migrations/2026_12_10_000001_add_ivr_parity_fields.php';
    $tenant = Tenant::factory()->create();
    $menuId = (string) Str::uuid();
    $optionId = (string) Str::uuid();

    $migration->down();

    DB::table('ivr_menus')->insert([
        'id' => $menuId,
        'tenant_id' => $tenant->id,
        'name' => 'Sales (after hours)',
        'greeting' => 'sounds/sales.wav',
        'enabled' => false,
        'timeout' => 15,
        'max_failures' => 2,
        'digit_length' => 4,
    ]);
    DB::table('ivr_menu_options')->insert([
        'id' => $optionId,
        'ivr_menu_id' => $menuId,
        'digit' => '02',
        'action' => 'transfer',
        'action_data' => '2000 XML legacy_context',
        'enabled' => false,
        'order' => 7,
    ]);

    $migration->up();

    $menu = IvrMenu::withoutGlobalScope('tenant')->where('tenant_id', $tenant->id)->findOrFail($menuId);
    $option = $menu->options()->findOrFail($optionId);

    expect($menu->legacy_name)->toBe('Sales (after hours)')
        ->and($menu->name)->toBe('Sales (after hours)')
        ->and($menu->extension)->toBeNull()
        ->and($menu->greeting)->toBe('sounds/sales.wav')
        ->and($menu->enabled)->toBeFalse()
        ->and($menu->timeout)->toBe(15)
        ->and($menu->max_failures)->toBe(2)
        ->and($menu->digit_length)->toBe(4)
        ->and($menu->max_timeouts)->toBe(3)
        ->and($menu->inter_digit_timeout)->toBe(3)
        ->and($menu->direct_dial)->toBeFalse()
        ->and($menu->prompt_recordings)->toBeNull()
        ->and($option->digit)->toBe('02')
        ->and($option->action)->toBe('transfer')
        ->and($option->action_data)->toBe('2000 XML legacy_context')
        ->and($option->order)->toBe(7)
        ->and($option->enabled)->toBeFalse()
        ->and($option->return_to_menu)->toBeFalse()
        ->and($option->description)->toBeNull();
});

it('reserves each numbered extension within its owning tenant', function (): void {
    $tenant = Tenant::factory()->create();
    $otherTenant = Tenant::factory()->create();

    IvrMenu::factory()->forTenant($tenant->id)->create(['extension' => '2600']);
    IvrMenu::factory()->forTenant($otherTenant->id)->create(['extension' => '2600']);
    IvrMenu::factory()->forTenant($tenant->id)->count(2)->create();

    expect(fn () => IvrMenu::factory()->forTenant($tenant->id)->create(['extension' => '2600']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('stores new menu settings and keeps legacy aliases outside mass assignment', function (): void {
    $menu = IvrMenu::factory()->create([
        'extension' => '002600',
        'direct_dial' => true,
        'prompt_recordings' => ['short' => (string) Str::uuid()],
    ]);
    $menu->fill(['legacy_name' => 'Imported Alias'])->save();
    $option = IvrMenuOption::factory()->for($menu, 'ivrMenu')->create(['return_to_menu' => true]);

    expect($menu->refresh()->extension)->toBe('002600')
        ->and($menu->legacy_name)->toBeNull()
        ->and($menu->direct_dial)->toBeTrue()
        ->and($menu->prompt_recordings)->toHaveKey('short')
        ->and($option->refresh()->return_to_menu)->toBeTrue();
});
