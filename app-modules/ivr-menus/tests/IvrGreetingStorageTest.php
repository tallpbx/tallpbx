<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Services\DialplanContext;
use App\Services\TenantManager;
use App\Services\Xml\DialplanXmlBuilder;
use App\Services\Xml\SofiaConfigXmlBuilder;
use Database\Seeders\LocalMediaFileStoreSeeder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use Modules\FileStores\Enums\MediaAssetStatus;
use Modules\FileStores\Enums\MediaCategory;
use Modules\FileStores\Jobs\DeleteMediaAsset;
use Modules\FileStores\Services\FileStoreServiceInterface;
use Modules\FileStores\Services\MediaStorageServiceInterface;
use Modules\IvrMenus\Jobs\CleanUpIvrMenuPrompt;
use Modules\IvrMenus\Models\IvrMenu;
use Modules\IvrMenus\Models\IvrMenuPrompt;
use Modules\IvrMenus\Services\IvrMenuServiceInterface;
use Modules\IvrMenus\Services\IvrPromptService;
use Modules\Recordings\Models\Recording;

beforeEach(function (): void {
    $this->mediaRoot = storage_path('framework/testing/ivr-greeting-storage');
    config()->set('media-storage.store_root', $this->mediaRoot.'/store');
    File::ensureDirectoryExists($this->mediaRoot);
    app(LocalMediaFileStoreSeeder::class)->run();
    $this->tenant = Tenant::factory()->create();
    app(TenantManager::class)->setTenantId((string) $this->tenant->id);
});

afterEach(function (): void {
    app(TenantManager::class)->clear();
    File::deleteDirectory($this->mediaRoot);
});

it('stores IVR greetings in the local managed store', function (): void {
    $source = tempnam(sys_get_temp_dir(), 'ivr-greeting-');
    file_put_contents($source, 'ivr greeting');
    $owner = IvrMenu::factory()->create(['tenant_id' => $this->tenant->id]);

    $asset = app(MediaStorageServiceInterface::class)->storeLocal($owner, MediaCategory::IvrGreeting, $source, 'greeting.wav', 'audio/wav');

    expect($asset->category)->toBe(MediaCategory::IvrGreeting)
        ->and($owner->mediaAsset->id)->toBe($asset->id)
        ->and(app(MediaStorageServiceInterface::class)->resolveLocalPath($asset->id))->toBeFile();

    unlink($source);
});

it('stores independent prompt revisions and preserves the original bytes until retirement is due', function (): void {
    $menus = app(IvrMenuServiceInterface::class);
    $prompts = app(IvrPromptService::class);
    $menu = $menus->create(['tenant_id' => $this->tenant->id, 'name' => 'Reception'], [], [
        'greeting' => ivrPromptUpload($this->mediaRoot, 'greeting'),
        'invalid' => ivrPromptUpload($this->mediaRoot, 'invalid'),
    ]);
    $invalidAsset = $menu->prompts()->where('slot', 'invalid')->sole()->mediaAsset;
    $oldGreeting = $prompts->resolvePath($menu, 'greeting');
    $invalid = $prompts->resolvePath($menu, 'invalid');
    $upload = ivrPromptUpload($this->mediaRoot, 'replacement');
    $upload['original_filename'] = 'replacement';
    $menu = $menus->update($menu, [], promptUploads: ['greeting' => $upload]);

    $path = $prompts->resolvePath($menu, 'greeting');
    expect(File::get($path))->toBe('replacement')
        ->and(pathinfo($path, PATHINFO_EXTENSION))->toBe('wav')
        ->and(File::get($oldGreeting))->toBe('greeting')
        ->and($prompts->resolvePath($menu, 'invalid'))->toBe($invalid)
        ->and(File::get($invalid))->toBe('invalid')
        ->and($invalidAsset->category)->toBe(MediaCategory::IvrInvalidPrompt);
});

it('rolls back the menu, options and prompt attachment when a save fails after staging', function (): void {
    Bus::fake([CleanUpIvrMenuPrompt::class]);
    $menus = app(IvrMenuServiceInterface::class);
    $prompts = app(IvrPromptService::class);
    $menu = $menus->create(
        ['tenant_id' => $this->tenant->id, 'name' => 'Reception'],
        [['digit' => '1', 'action' => 'playback', 'action_data' => 'original']],
        ['greeting' => ivrPromptUpload($this->mediaRoot, 'original')],
    );
    $original = $menu->prompts()->sole();
    $path = $prompts->resolvePath($menu, 'greeting');
    IvrMenu::saved(function (IvrMenu $menu): void {
        if ($menu->name === 'Replacement') {
            throw new RuntimeException('Menu save failed.');
        }
    });

    expect(fn () => $menus->update(
        $menu,
        ['name' => 'Replacement'],
        [['digit' => '1', 'action' => 'playback', 'action_data' => 'replacement']],
        ['greeting' => ivrPromptUpload($this->mediaRoot, 'abandoned')],
    ))->toThrow(RuntimeException::class, 'Menu save failed.');

    $pending = IvrMenuPrompt::query()->where('tenant_id', $this->tenant->id)->where('state', IvrMenuPrompt::Pending)->sole();
    $asset = $pending->mediaAsset;
    $abandonedPath = app(FileStoreServiceInterface::class)->resolveLocalPath($asset->fileStore, $asset->object_key);

    expect($menu->refresh()->name)->toBe('Reception')
        ->and($menu->options()->sole()->action_data)->toBe('original')
        ->and($menu->prompts()->sole()->id)->toBe($original->id)
        ->and(File::get($path))->toBe('original')
        ->and($asset->status)->toBe(MediaAssetStatus::Pending)
        ->and(File::get($abandonedPath))->toBe('abandoned');

    (new CleanUpIvrMenuPrompt($pending->id, $this->tenant->id))->handle(app(FileStoreServiceInterface::class));
    expect($asset->refresh()->status)->toBe(MediaAssetStatus::Missing)
        ->and(is_file($abandonedPath))->toBeFalse()
        ->and(is_file($path))->toBeTrue();
});

it('retains retired files for the dialplan cache lifetime and retries provider failures', function (): void {
    Bus::fake([CleanUpIvrMenuPrompt::class]);
    config()->set('freeswitch.xml_handler.dialplan_cache_ttl', 60);
    config()->set('freeswitch.xml_handler.dialplan_contributor_cache_ttl', 120);
    $menus = app(IvrMenuServiceInterface::class);
    $menu = $menus->create(
        ['tenant_id' => $this->tenant->id, 'name' => 'Reception'],
        [],
        ['greeting' => ivrPromptUpload($this->mediaRoot, 'retired')],
    );
    $prompt = $menu->prompts()->sole();
    $asset = $prompt->mediaAsset;
    $path = app(IvrPromptService::class)->resolvePath($menu, 'greeting');
    $job = new CleanUpIvrMenuPrompt($prompt->id, $this->tenant->id);
    $fileStores = app(FileStoreServiceInterface::class);

    $menus->delete($menu);
    $this->travel(119)->seconds();
    $job->handle($fileStores);
    expect($prompt->refresh()->state)->toBe(IvrMenuPrompt::Retired)
        ->and(is_file($path))->toBeTrue();

    $this->travel(2)->seconds();
    app(IvrPromptService::class)->reconcile();
    Bus::assertDispatched(CleanUpIvrMenuPrompt::class, fn (CleanUpIvrMenuPrompt $queued): bool => $queued->promptId === $prompt->id);

    $failure = Mockery::mock(FileStoreServiceInterface::class);
    $failure->shouldReceive('fileExists')->once()->andReturnTrue();
    $failure->shouldReceive('deleteFile')->once()->andThrow(new RuntimeException('Storage unavailable.'));
    expect(fn () => $job->handle($failure))->toThrow(RuntimeException::class, 'Storage unavailable.');
    expect($prompt->refresh()->state)->toBe(IvrMenuPrompt::Retired)
        ->and(is_file($path))->toBeTrue();

    $job->handle($fileStores);
    $job->handle($fileStores);
    expect($asset->refresh()->status)->toBe(MediaAssetStatus::Missing)
        ->and(is_file($path))->toBeFalse()
        ->and($prompt->fresh())->toBeNull();
});

it('reconciles pending uploads left behind before the menu transaction started', function (): void {
    Bus::fake([CleanUpIvrMenuPrompt::class]);
    $prompts = app(IvrPromptService::class);
    $pending = $prompts->stage($this->tenant->id, ['short' => ivrPromptUpload($this->mediaRoot, 'interrupted')])['short'];
    $asset = $pending->mediaAsset;
    $fileStores = app(FileStoreServiceInterface::class);
    $path = $fileStores->resolveLocalPath($asset->fileStore, $asset->object_key);

    $prompts->reconcile();
    Bus::assertNotDispatched(CleanUpIvrMenuPrompt::class);

    $this->travel(61)->minutes();
    $prompts->reconcile();
    $prompts->reconcile();
    Bus::assertDispatched(CleanUpIvrMenuPrompt::class, 1);
    (new CleanUpIvrMenuPrompt($pending->id, $this->tenant->id))->handle($fileStores);

    expect($asset->refresh()->status)->toBe(MediaAssetStatus::Missing)
        ->and(is_file($path))->toBeFalse();
});

it('uses a newly selected host sound and retires the previous legacy managed greeting', function (): void {
    Bus::fake([CleanUpIvrMenuPrompt::class]);
    $menu = IvrMenu::factory()->forTenant($this->tenant->id)->create();
    $media = app(MediaStorageServiceInterface::class);
    $upload = ivrPromptUpload($this->mediaRoot, 'legacy');
    $asset = $media->storeLocal($menu, MediaCategory::IvrGreeting, $upload['source_path'], $upload['original_filename'], $upload['mime_type']);
    $menu->update(['greeting' => $media->resolveLocalPath($asset->id)]);

    $updated = app(IvrMenuServiceInterface::class)->update($menu, ['greeting' => 'silence_stream://400']);
    $owner = IvrMenuPrompt::query()->findOrFail($asset->refresh()->owner_id);

    expect($updated->mediaAsset)->toBeNull()
        ->and($owner->state)->toBe(IvrMenuPrompt::Retired)
        ->and($media->resolveLocalPath($asset->id))->toBeFile()
        ->and(app(IvrPromptService::class)->resolvePath($updated, 'greeting'))->toBe('silence_stream://400');
});

it('removes staged bytes when a caller rolls back its enclosing transaction', function (): void {
    $path = null;
    expect(function () use (&$path): void {
        DB::transaction(function () use (&$path): void {
            $menu = app(IvrMenuServiceInterface::class)->create(
                ['tenant_id' => $this->tenant->id, 'name' => 'Rolled back'],
                [],
                ['short' => ivrPromptUpload($this->mediaRoot, 'rolled-back')],
            );
            $path = app(IvrPromptService::class)->resolvePath($menu, 'short');
            expect($path)->toBeFile();

            throw new RuntimeException('Caller rolled back.');
        });
    })->toThrow(RuntimeException::class, 'Caller rolled back.');

    expect($path)->not->toBeNull()->and(is_file($path))->toBeFalse()
        ->and(IvrMenuPrompt::query()->count())->toBe(0);
});

it('shares an enabled same-tenant recording and never falls back when it becomes unavailable', function (): void {
    $menus = app(IvrMenuServiceInterface::class);
    $prompts = app(IvrPromptService::class);
    $media = app(MediaStorageServiceInterface::class);
    $recording = Recording::factory()->create(['tenant_id' => $this->tenant->id, 'enabled' => true]);
    $foreign = Recording::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'enabled' => true]);
    $upload = ivrPromptUpload($this->mediaRoot, 'shared');
    $asset = $media->storeLocal($recording, MediaCategory::Recording, $upload['source_path'], $upload['original_filename'], $upload['mime_type']);
    $path = $media->resolveLocalPath($asset->id);
    $fields = ['tenant_id' => $this->tenant->id, 'greeting' => 'silence_stream://1000'];

    expect(fn () => $menus->create($fields + ['name' => 'Foreign', 'prompt_recordings' => ['greeting' => $foreign->id]]))
        ->toThrow(ValidationException::class);

    $first = $menus->create($fields + ['name' => 'First', 'prompt_recordings' => ['greeting' => $recording->id]]);
    $second = $menus->create($fields + ['name' => 'Second', 'prompt_recordings' => ['greeting' => $recording->id]]);

    expect($prompts->resolvePath($first, 'greeting'))->toBe($path)
        ->and($prompts->resolvePath($second, 'greeting'))->toBe($path)
        ->and($second->prompts()->count())->toBe(0);

    $menus->delete($first);
    expect($asset->refresh()->status)->toBe(MediaAssetStatus::Available)
        ->and($prompts->resolvePath($second, 'greeting'))->toBe($path);

    Bus::fake([DeleteMediaAsset::class]);
    app(TenantManager::class)->clear();
    $this->artisan('media:reconcile --delete-orphans')->assertSuccessful();
    Bus::assertNotDispatched(DeleteMediaAsset::class);
    app(TenantManager::class)->setTenantId((string) $this->tenant->id);

    $recording->update(['enabled' => false]);
    expect($prompts->resolvePath($second, 'greeting'))->toBeNull()
        ->and(fn () => $menus->create($fields + ['name' => 'Disabled', 'prompt_recordings' => ['greeting' => $recording->id]]))
        ->toThrow(ValidationException::class);

    $recording->delete();
    expect($prompts->resolvePath($second, 'greeting'))->toBeNull();
});

it('invalidates cached native IVR entry XML after the selected recording is disabled', function (): void {
    config()->set('freeswitch.xml_handler.dialplan_cache_store', 'array');
    config()->set('freeswitch.xml_handler.dialplan_cache_ttl', 120);
    config()->set('freeswitch.xml_handler.dialplan_contributor_cache_ttl', 120);
    $recording = Recording::factory()->create(['tenant_id' => $this->tenant->id, 'enabled' => true]);
    $upload = ivrPromptUpload($this->mediaRoot, 'route-recording');
    app(MediaStorageServiceInterface::class)->storeLocal(
        $recording, MediaCategory::Recording, $upload['source_path'], $upload['original_filename'], $upload['mime_type'],
    );
    $menu = app(IvrMenuServiceInterface::class)->create(
        ['tenant_id' => $this->tenant->id, 'name' => 'Recordings', 'greeting' => 'silence_stream://250'],
        [['digit' => '1', 'action' => 'playback', 'action_data' => $recording->id, 'return_to_menu' => true]],
    );
    $context = app(DialplanContext::class)->internal((string) $this->tenant->id);
    $dialplan = app(DialplanXmlBuilder::class);
    expect($dialplan->buildCachedDialplanXml($context, $menu->name, ''))
        ->toContain('application="ivr" data="'.$menu->runtimeName().'"');
    expect(app(SofiaConfigXmlBuilder::class)->buildIvrConfigurationXml($this->tenant->id, $menu->runtimeName()))
        ->toContain('action="menu-play-sound"');

    $recording->update(['enabled' => false]);

    expect($dialplan->buildCachedDialplanXml($context, $menu->name, ''))
        ->not->toContain('application="ivr"')
        ->toContain('application="playback" data="silence_stream://250"');
});

it('retires legacy greeting media superseded before the native reader was enabled', function (): void {
    Bus::fake([CleanUpIvrMenuPrompt::class]);
    $menus = app(IvrMenuServiceInterface::class);
    $menu = $menus->create(
        ['tenant_id' => $this->tenant->id, 'name' => 'Existing'],
        [],
        ['greeting' => ivrPromptUpload($this->mediaRoot, 'new-greeting')],
    );
    $upload = ivrPromptUpload($this->mediaRoot, 'superseded');
    $media = app(MediaStorageServiceInterface::class);
    $asset = $media->storeLocal($menu, MediaCategory::IvrGreeting, $upload['source_path'], $upload['original_filename'], $upload['mime_type']);
    $oldPath = $media->resolveLocalPath($asset->id);
    $menu->update(['greeting' => $oldPath]);

    app(IvrPromptService::class)->reconcile();

    expect($menu->refresh()->greeting)->toBeNull()
        ->and($menu->mediaAsset)->toBeNull()
        ->and($asset->refresh()->status)->toBe(MediaAssetStatus::Available)
        ->and(is_file($oldPath))->toBeTrue()
        ->and(File::get(app(IvrPromptService::class)->resolvePath($menu, 'greeting')))->toBe('new-greeting');
});

/** @return array{source_path: string, original_filename: string, mime_type: string} */
function ivrPromptUpload(string $root, string $name): array
{
    $path = $root.'/'.$name.'.wav';
    File::put($path, $name);

    return ['source_path' => $path, 'original_filename' => $name.'.wav', 'mime_type' => 'audio/wav'];
}
