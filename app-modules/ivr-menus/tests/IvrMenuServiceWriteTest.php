<?php

declare(strict_types=1);

use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\CallFlows\Models\CallFlow;
use Modules\Emergency\Models\Emergency;
use Modules\Extensions\Models\Extension;
use Modules\FeatureCodes\Models\FeatureCode;
use Modules\IvrMenus\Models\IvrMenu;
use Modules\IvrMenus\Models\IvrMenuOption;
use Modules\IvrMenus\Services\IvrMenuServiceInterface;

it('preserves omitted options, updates unchanged digits in place, and deletes cleared options with model events', function (): void {
    $service = app(IvrMenuServiceInterface::class);
    $tenant = Tenant::factory()->create();
    $menu = $service->create(['tenant_id' => $tenant->id, 'name' => 'Reception'], [
        ['digit' => '01', 'action' => 'playback', 'action_data' => 'silence_stream://1000'],
        ['digit' => '2', 'action' => 'exit'],
    ]);
    $firstId = $menu->options()->where('digit', '01')->sole()->id;

    Event::fake(['eloquent.saved: '.IvrMenuOption::class, 'eloquent.deleted: '.IvrMenuOption::class]);
    $service->update($menu, ['description' => 'Front desk']);
    expect($menu->options()->count())->toBe(2);

    $service->update($menu, [], [
        ['digit' => '01', 'action' => 'playback', 'description' => 'Welcome', 'return_to_menu' => true],
    ]);
    $option = $menu->options()->sole();
    expect($option->id)->toBe($firstId)
        ->and($option->description)->toBe('Welcome')
        ->and($option->return_to_menu)->toBeTrue();

    $service->update($menu, [], []);
    expect($menu->options()->count())->toBe(0);
    Event::assertDispatched('eloquent.saved: '.IvrMenuOption::class, 1);
    Event::assertDispatched('eloquent.deleted: '.IvrMenuOption::class, 2);
});

it('rejects reserved numbers and legacy aliases only within the owning tenant', function (): void {
    $service = app(IvrMenuServiceInterface::class);
    $tenant = Tenant::factory()->create();
    $otherTenant = Tenant::factory()->create();
    Extension::factory()->create(['tenant_id' => $tenant->id, 'extension_number' => '0200', 'enabled' => false]);
    $menu = IvrMenu::factory()->forTenant($tenant->id)->create(['legacy_name' => 'Legacy']);

    expect(fn () => $service->create(['tenant_id' => $tenant->id, 'name' => 'New', 'extension' => '0200']))
        ->toThrow(ValidationException::class, 'extension')
        ->and(fn () => $service->create(['tenant_id' => $tenant->id, 'name' => 'Legacy']))
        ->toThrow(ValidationException::class, 'legacy')
        ->and($service->update($menu, ['name' => 'Legacy'])->name)->toBe('Legacy')
        ->and($service->create(['tenant_id' => $otherTenant->id, 'name' => 'Legacy', 'extension' => '0200'])->extension)->toBe('0200');
});

it('identifies other destinations that already claim an IVR extension', function (): void {
    $service = app(IvrMenuServiceInterface::class);
    $tenant = Tenant::factory()->create();
    FeatureCode::factory()->forTenant($tenant->id)->create(['code' => '7000', 'enabled' => false]);
    CallFlow::factory()->create(['tenant_id' => $tenant->id, 'extension' => '7010', 'enabled' => false]);
    Emergency::factory()->create(['tenant_id' => $tenant->id]);
    IvrMenu::factory()->forTenant($tenant->id)->create(['legacy_name' => '7020']);

    foreach (['7000' => 'feature code', '7010' => 'call flow', '7020' => 'legacy IVR alias', '911' => 'emergency'] as $number => $type) {
        expect(fn () => $service->create(['tenant_id' => $tenant->id, 'name' => 'New', 'extension' => (string) $number]))
            ->toThrow(ValidationException::class, $type);
    }
});

it('reports a duplicate extension caught by the storage constraint during a save', function (): void {
    $tenant = Tenant::factory()->create();
    IvrMenu::creating(function (IvrMenu $menu): void {
        if ($menu->name === 'Concurrent reservation') {
            DB::table('ivr_menus')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $menu->tenant_id,
                'name' => 'Other writer',
                'extension' => $menu->extension,
            ]);
        }
    });

    expect(fn () => app(IvrMenuServiceInterface::class)->create([
        'tenant_id' => $tenant->id,
        'name' => 'Concurrent reservation',
        'extension' => '2600',
    ]))->toThrow(ValidationException::class, 'already assigned');

    expect(DB::table('ivr_menus')->where('tenant_id', $tenant->id)->count())->toBe(0);
});
