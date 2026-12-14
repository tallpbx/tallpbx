<?php

declare(strict_types=1);

/**
 * Pest 4 browser journey for the IVR menu editor.
 *
 * Validates that an administrator can create a menu with a host sound,
 * assign a number to an upgraded (legacy) menu, and delete a menu through
 * the shared confirmation modal. The Livewire feature tests cover the same
 * behaviors in-process; this test proves the rendered panel wiring.
 */

namespace Tests\Browser;

use App\Models\Tenant;
use App\Services\FreeSwitchSoundManager;
use Modules\IvrMenus\Models\IvrMenu;

beforeEach(function (): void {
    $this->setUpSmokeAdmin();
});

it('creates, renumbers and deletes IVR menus through the panel', function (): void {
    $fixture = base_path('tests/Fixtures/audio/ivr-test-prompt.wav');
    expect(is_file($fixture))->toBeTrue();

    $soundRoot = app(FreeSwitchSoundManager::class)->getSoundsDirectory();
    $relative = 'tests/ivr-test-prompt.wav';
    $soundPath = $soundRoot.'/'.$relative;
    if (! is_dir(dirname($soundPath)) && ! @mkdir(dirname($soundPath), 0775, true) && ! is_dir(dirname($soundPath))) {
        $this->markTestSkipped('The FreeSWITCH sounds directory is not writable for the test fixture.');
    }
    if (! is_writable(dirname($soundPath)) || ! @copy($fixture, $soundPath)) {
        $this->markTestSkipped('The FreeSWITCH sounds directory is not writable for the test fixture.');
    }
    register_shutdown_function(function () use ($soundPath): void {
        @unlink($soundPath);
        @rmdir(dirname($soundPath));
    });

    $this->loginAs($this->admin, 'admin');

    $tenant = Tenant::factory()->create();
    $sound = '$${sounds_dir}/'.$relative;

    browserStep('IVR browser: create page');
    $page = visit('/panel/ivr-menus/create');
    browserStep('IVR browser: create page loaded');
    $page->assertPathIs('/panel/ivr-menus/create')
        ->assertSee('Create IVR Menu')
        ->assertPresent('#prompt-source-greeting');
    browserStep('IVR browser: create page asserted');
    $page->select('#tenantId', (string) $tenant->id);
    browserStep('IVR browser: tenant selected');
    $page->fill('#name', 'Browser reception')
        ->fill('#extension', '2699');
    browserStep('IVR browser: identity filled');
    $page->select('#prompt-source-greeting', 'sound');
    browserStep('IVR browser: source selected');
    $page->fill('#prompt-sound-greeting', $sound);
    browserStep('IVR browser: sound filled');
    $page->click('button[wire\:click="addOption"]');
    browserStep('IVR browser: option added');
    $page->fill('input[id^="ivr-digit-"]', '1')
        ->select('select[id^="options."][id$="-action"]', 'exit');
    browserStep('IVR browser: option filled');
    $page->click('button:has-text("Create IVR Menu")');
    browserStep('IVR browser: submitted');
    $page->assertPathIs('/panel/ivr-menus')
        ->assertSee('Browser reception')
        ->assertSee('2699');

    browserStep('IVR browser: create saved');
    $menu = IvrMenu::withoutGlobalScope('tenant')->where('name', 'Browser reception')->sole();

    expect($menu->extension)->toBe('2699')
        ->and($menu->options()->count())->toBe(1);

    $legacy = IvrMenu::factory()->forTenant($tenant->id)->create([
        'name' => 'Legacy reception',
        'legacy_name' => 'Legacy reception',
        'extension' => null,
        'greeting' => $sound,
    ]);

    browserStep('IVR browser: legacy list state');
    visit('/panel/ivr-menus')
        ->assertSee('Legacy reception')
        ->assertSee('Awaiting extension');

    browserStep('IVR browser: legacy edit page');
    visit('/panel/ivr-menus/'.$legacy->id.'/edit')
        ->assertValue('#extension', '')
        ->assertPresent('#prompt-source-greeting')
        ->assertPresent('#prompt-source-short')
        ->assertPresent('#prompt-source-invalid')
        ->assertPresent('#prompt-source-exit')
        ->fill('#extension', '2701')
        ->click('button:has-text("Save")')
        ->assertPathIs('/panel/ivr-menus')
        ->assertSee('2701');

    browserStep('IVR browser: legacy renumbered');
    expect($legacy->refresh()->extension)->toBe('2701')
        ->and($legacy->legacy_name)->toBe('Legacy reception');

    browserStep('IVR browser: delete menu');
    visit('/panel/ivr-menus')
        ->click('button[wire\:click="confirmMenuDeletion(\''.$menu->id.'\')"]')
        ->click('button.btn-error')
        ->assertDontSee('Browser reception');

    expect(IvrMenu::withoutGlobalScope('tenant')->find($menu->id))->toBeNull();
});
