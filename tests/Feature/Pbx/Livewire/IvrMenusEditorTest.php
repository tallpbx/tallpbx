<?php

declare(strict_types=1);

use App\Jobs\ReloadFreeSwitchXml;
use App\Models\Admin;
use App\Models\Group;
use App\Models\Tenant;
use App\Services\FreeSwitchSoundManager;
use Database\Seeders\AdminSeeder;
use Database\Seeders\LocalMediaFileStoreSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Modules\CallFlows\Models\CallFlow;
use Modules\Extensions\Models\Extension;
use Modules\FeatureCodes\Models\FeatureCode;
use Modules\IvrMenus\Livewire\IvrMenusEdit;
use Modules\IvrMenus\Models\IvrMenu;
use Modules\IvrMenus\Services\IvrPromptService;
use Modules\Recordings\Models\Recording;

beforeEach(function (): void {
    $this->artisan('module:sync --only-local');
    $this->seed(AdminSeeder::class);
    $admin = Admin::factory()->create(['enabled' => true]);
    $admin->groups()->attach(Group::where('name', 'Super Administrators')->sole()->id);
    Livewire::actingAs($admin, 'admin');
    Bus::fake([ReloadFreeSwitchXml::class]);

    $this->tenant = Tenant::factory()->create();
    $this->soundRoot = storage_path('framework/testing/ivr-editor-'.Str::uuid());
    File::ensureDirectoryExists($this->soundRoot.'/sounds');
    File::put($this->soundRoot.'/sounds/welcome.wav', 'welcome test audio');
    $this->mock(FreeSwitchSoundManager::class)->shouldReceive('getSoundsDirectory')->andReturn($this->soundRoot.'/sounds');
});

afterEach(function (): void {
    File::deleteDirectory($this->soundRoot);
});

it('hydrates a legacy menu and preserves its alias and prompts when assigning a number', function (): void {
    $menu = IvrMenu::factory()->forTenant($this->tenant->id)->create([
        'legacy_name' => 'Reception', 'greeting' => 'welcome.wav', 'greet_short' => 'welcome.wav',
    ]);

    Livewire::test(IvrMenusEdit::class, ['menuUuid' => $menu->id])
        ->assertSet('extension', '')
        ->assertSet('interDigitTimeout', 3)
        ->assertSee('welcome.wav')
        ->set('name', 'Front desk')
        ->set('extension', '02601')
        ->set('maxTimeouts', 4)
        ->set('directDial', true)
        ->set('ringback', 'uk-ring')
        ->set('cidPrefix', 'Reception ')
        ->call('save')
        ->assertRedirect(route('panel.ivr-menus.index'));

    expect($menu->refresh())
        ->extension->toBe('02601')
        ->legacy_name->toBe('Reception')
        ->greet_short->toBe('welcome.wav')
        ->max_timeouts->toBe(4)
        ->direct_dial->toBeTrue()
        ->ringback->toBe('uk-ring');
});

it('rejects extension collisions across the owning tenant dialplan', function (): void {
    Extension::factory()->create(['tenant_id' => $this->tenant->id, 'extension_number' => '2500']);
    FeatureCode::factory()->forTenant($this->tenant->id)->create(['code' => '2501']);
    CallFlow::factory()->create(['tenant_id' => $this->tenant->id, 'extension' => '2502']);
    IvrMenu::factory()->forTenant($this->tenant->id)->create(['extension' => '2503']);

    $editor = Livewire::test(IvrMenusEdit::class)
        ->set('tenantId', $this->tenant->id)
        ->set('name', 'New menu')
        ->set('promptSources.greeting', 'sound')
        ->set('promptSounds.greeting', 'welcome.wav');

    foreach (['2500', '2501', '2502', '2503', '*250', ''] as $number) {
        $editor->set('extension', $number)->call('save')->assertHasErrors('extension');
    }

    $this->assertDatabaseMissing('ivr_menus', ['tenant_id' => $this->tenant->id, 'name' => 'New menu']);
});

it('requires a playable new greeting and validates each prompt source and fallback', function (): void {
    $foreign = Recording::factory()->create();
    $menu = IvrMenu::factory()->forTenant($this->tenant->id)->create(['enabled' => true]);
    $editor = Livewire::test(IvrMenusEdit::class)
        ->set('tenantId', $this->tenant->id)
        ->set('name', 'New menu')
        ->set('extension', '2610')
        ->call('save')
        ->assertHasErrors('promptSources.greeting')
        ->set('promptSources.greeting', 'sound')
        ->set('promptSounds.greeting', 'missing.wav')
        ->set('promptSources.exit', 'recording')
        ->set('promptRecordings.exit', $foreign->id)
        ->set('fallbacks.invalid.action', 'back')
        ->set('fallbacks.timeout.action', 'external')
        ->set('fallbacks.timeout.action_data', '+not-a-number')
        ->call('save')
        ->assertHasErrors(['promptSounds.greeting', 'promptRecordings.exit', 'fallbacks.invalid.action', 'fallbacks.timeout.action_data']);

    $editor->set('promptSounds.greeting', 'welcome.wav')
        ->set('promptSources.exit', 'keep')
        ->set('fallbacks.invalid.action', 'submenu')
        ->set('fallbacks.invalid.action_data', $menu->id)
        ->set('fallbacks.timeout.action', 'sound')
        ->set('fallbacks.timeout.action_data', 'welcome.wav')
        ->call('save')
        ->assertRedirect(route('panel.ivr-menus.index'));

    expect(IvrMenu::withoutGlobalScope('tenant')->where('tenant_id', $this->tenant->id)->where('extension', '2610')->sole())
        ->invalid_data->toBe($menu->id)
        ->timeout_kind->toBe('sound');
});

it('saves separate host, recording and upload prompts and keeps sources when uploads are omitted', function (): void {
    Storage::fake('public');
    config()->set('media-storage.store_root', $this->soundRoot.'/store');
    app(LocalMediaFileStoreSeeder::class)->run();
    $recording = Recording::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'After-hours recording']);
    Storage::disk('public')->put($recording->file_path, 'recording test audio');
    Recording::factory()->create(['name' => 'Foreign recording']);
    Recording::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Disabled recording', 'enabled' => false]);

    Livewire::test(IvrMenusEdit::class)
        ->set('tenantId', $this->tenant->id)
        ->set('name', 'Multiple sources')
        ->set('extension', '2611')
        ->set('promptSources.greeting', 'sound')
        ->set('promptSounds.greeting', 'welcome.wav')
        ->set('promptSources.short', 'recording')
        ->assertSee('After-hours recording')
        ->assertDontSee('Foreign recording')
        ->assertDontSee('Disabled recording')
        ->set('promptRecordings.short', $recording->id)
        ->set('promptSources.invalid', 'upload')
        ->set('promptUploads.invalid', UploadedFile::fake()->create('invalid.wav', 1, 'audio/wav'))
        ->call('save')
        ->assertRedirect(route('panel.ivr-menus.index'));

    $menu = IvrMenu::withoutGlobalScope('tenant')->where('tenant_id', $this->tenant->id)->where('extension', '2611')->sole();
    $privatePath = app(IvrPromptService::class)->resolvePath($menu, 'invalid');

    Livewire::test(IvrMenusEdit::class, ['menuUuid' => $menu->id])
        ->assertSee('After-hours recording')
        ->assertSee('invalid.wav')
        ->set('promptSources.invalid', 'upload')
        ->set('promptSources.short', 'upload')
        ->call('save')
        ->assertRedirect(route('panel.ivr-menus.index'));

    expect($menu->refresh()->prompt_recordings)->toBe(['short' => $recording->id])
        ->and($privatePath)->toBeFile()
        ->and(app(IvrPromptService::class)->resolvePath($menu, 'invalid'))->toBe($privatePath);

    // An old sound value may still be stored underneath an active upload.
    $menu->update(['invalid_sound' => 'welcome.wav']);
    Livewire::test(IvrMenusEdit::class, ['menuUuid' => $menu->id])
        ->set('promptSources.invalid', 'sound')
        ->set('promptSounds.invalid', 'welcome.wav')
        ->set('promptSources.short', 'clear')
        ->call('save')
        ->assertRedirect(route('panel.ivr-menus.index'));

    expect($menu->refresh()->prompt_recordings)->toBeNull()
        ->and(app(IvrPromptService::class)->resolvePath($menu, 'invalid'))->toBe('welcome.wav')
        ->and($privatePath)->toBeFile();
});
