<?php

declare(strict_types=1);

use App\Models\Admin;
use App\Models\Group;
use App\Models\Permission;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ImpersonationService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Modules\FileStores\Enums\MediaAssetStatus;
use Modules\FileStores\Enums\MediaCategory;
use Modules\FileStores\Models\FileStore;
use Modules\FileStores\Models\MediaAsset;
use Modules\FileStores\Services\MediaStorageServiceInterface;

beforeEach(function (): void {
    $this->root = storage_path('framework/testing/media-streams/'.Str::uuid());
    File::ensureDirectoryExists($this->root.'/files');
    $this->tenant = Tenant::factory()->create();
    $this->otherTenant = Tenant::factory()->create();
    $this->store = FileStore::query()->create([
        'name' => 'Private stream storage',
        'provider' => 'local',
        'settings' => ['root' => $this->root],
    ]);
    $this->grantCallRecordingsView = function (User|Admin $actor, ?Tenant $tenant = null): void {
        $permission = Permission::query()->firstOrCreate(
            ['name' => 'call-recordings.view'],
            ['module' => 'call-recordings', 'description' => 'View call recordings'],
        );
        $group = $tenant === null
            ? Group::factory()->system()->create()
            : Group::factory()->forTenant($tenant->id)->create();
        $group->permissions()->attach($permission);
        $actor->groups()->attach($group);
    };
});

afterEach(function (): void {
    File::deleteDirectory($this->root);
});

it('serves an available local asset to an authorized member of its active tenant', function (string $endpoint, bool $impersonating): void {
    $user = User::factory()->create();
    $user->tenants()->attach($this->tenant, ['role' => 'admin', 'primary' => true]);
    ($this->grantCallRecordingsView)($user, $this->tenant);
    File::put($this->root.'/files/call.wav', 'local media');
    $asset = createMediaStreamAsset($this, ['object_key' => 'files/call.wav']);

    if ($impersonating) {
        $admin = grantAdminPermissions(permissions: ['admin.impersonate']);
        $this->actingAs($admin, 'admin')
            ->withSession([ImpersonationService::SESSION_ORIGINAL_ADMIN_ID => $admin->id]);
    }

    $response = $this->actingAs($user, 'web')
        ->withSession(['selected_tenant_id' => (string) $this->tenant->id])
        ->get(route("panel.media-assets.{$endpoint}", $asset));

    $disposition = $endpoint === 'stream' ? 'inline' : 'attachment';
    $response->assertOk()
        ->assertHeader('Content-Type', 'audio/wav')
        ->assertHeader('Content-Disposition', "{$disposition}; filename=call.wav");
    expect($response->streamedContent())->toBe('local media');
})->with(['stream', 'download'])->with(['tenant' => [false], 'impersonating' => [true]]);

it('denies media outside the effective actor’s authorization', function (string $endpoint, bool $impersonating, string $condition, int $status): void {
    File::put($this->root.'/files/call.wav', 'local media');
    $asset = createMediaStreamAsset($this, $condition === 'unassigned asset tenant'
        ? ['tenant_id' => $this->otherTenant->id]
        : []);
    $user = User::factory()->create();
    $user->tenants()->attach($this->tenant, ['role' => 'member', 'primary' => true]);
    $selected = $this->tenant;

    if ($condition !== 'missing permission') {
        ($this->grantCallRecordingsView)($user, $this->tenant);
    }

    if (in_array($condition, ['other assigned tenant', 'disabled selection'], true)) {
        $user->tenants()->attach($this->otherTenant);
        $selected = $this->otherTenant;
        ($this->grantCallRecordingsView)($user, $selected);
    }

    if ($condition === 'disabled selection') {
        $selected->update(['enabled' => false]);
    }

    if ($condition === 'removed membership') {
        $user->tenants()->detach($this->tenant);
    }

    if ($condition === 'no enabled tenant') {
        $this->tenant->update(['enabled' => false]);
        $selected = null;
    }

    if ($impersonating) {
        $admin = grantAdminPermissions(permissions: ['admin.impersonate', 'call-recordings.view']);
        $this->actingAs($admin, 'admin')
            ->withSession([ImpersonationService::SESSION_ORIGINAL_ADMIN_ID => $admin->id]);
    }

    $this->actingAs($user, 'web');
    if ($selected !== null) {
        $this->withSession(['selected_tenant_id' => (string) $selected->id]);
    }

    $this->get(route("panel.media-assets.{$endpoint}", $asset))
        ->assertStatus($status)
        ->assertHeaderMissing('Content-Disposition');
})->with(['stream', 'download'])
    ->with(['tenant' => [false], 'impersonating' => [true]])
    ->with([
        'other assigned tenant' => ['other assigned tenant', 404],
        'unassigned asset tenant' => ['unassigned asset tenant', 404],
        'disabled selection' => ['disabled selection', 403],
        'removed membership' => ['removed membership', 403],
        'no enabled tenant' => ['no enabled tenant', 403],
        'missing permission' => ['missing permission', 403],
    ]);

it('never serves media after an impersonation participant becomes disabled', function (string $endpoint, bool $disableSupervisor): void {
    File::put($this->root.'/files/call.wav', 'local media');
    $admin = grantAdminPermissions(permissions: ['admin.impersonate', 'call-recordings.view']);
    $user = User::factory()->create();
    $user->tenants()->attach($this->tenant);
    ($this->grantCallRecordingsView)($user, $this->tenant);
    ($disableSupervisor ? $admin : $user)->update(['enabled' => false]);
    $asset = createMediaStreamAsset($this);

    $response = $this->actingAs($admin, 'admin')->actingAs($user, 'web')
        ->withSession([
            ImpersonationService::SESSION_ORIGINAL_ADMIN_ID => $admin->id,
            ImpersonationService::SESSION_TARGET_USER_ID => $user->id,
            'selected_tenant_id' => (string) $this->tenant->id,
        ])
        ->get(route("panel.media-assets.{$endpoint}", $asset));

    if ($disableSupervisor) {
        $response->assertRedirect(route('panel.login'));
    } else {
        $response->assertForbidden();
    }
    $response->assertHeaderMissing('Content-Disposition');
})->with(['stream', 'download'])->with(['supervisor' => [true], 'target' => [false]]);

it('serves svg media types as generic binary downloads', function (): void {
    $user = User::factory()->create();
    $user->tenants()->attach($this->tenant, ['role' => 'admin', 'primary' => true]);
    ($this->grantCallRecordingsView)($user, $this->tenant);
    File::put($this->root.'/files/payload.svg', '<svg onload="alert(1)"/>');
    $asset = createMediaStreamAsset($this, [
        'object_key' => 'files/payload.svg',
        'original_filename' => 'payload.svg',
        'mime_type' => 'image/svg+xml',
    ]);

    $response = $this->actingAs($user)
        ->withSession(['selected_tenant_id' => (string) $this->tenant->id])
        ->get(route('panel.media-assets.stream', $asset));

    // SVG documents can execute scripts when served inline, so they must
    // never reach the browser with their own content type.
    $response->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
});

it('serves html media types as generic binary downloads', function (): void {
    $user = User::factory()->create();
    $user->tenants()->attach($this->tenant, ['role' => 'admin', 'primary' => true]);
    ($this->grantCallRecordingsView)($user, $this->tenant);
    File::put($this->root.'/files/page.html', '<script>alert(1)</script>');
    $asset = createMediaStreamAsset($this, [
        'object_key' => 'files/page.html',
        'original_filename' => 'page.html',
        'mime_type' => 'text/html',
    ]);

    $response = $this->actingAs($user)
        ->withSession(['selected_tenant_id' => (string) $this->tenant->id])
        ->get(route('panel.media-assets.stream', $asset));

    $response->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
});

it('serves an archived asset to an authorized administrator and closes its stream', function (string $endpoint): void {
    $admin = Admin::factory()->create();
    ($this->grantCallRecordingsView)($admin);
    $asset = createMediaStreamAsset($this, ['file_store_id' => FileStore::query()->create([
        'name' => 'Remote stream storage',
        'provider' => 's3',
        'settings' => ['bucket' => 'media-archive', 'region' => 'us-east-1'],
    ])->id]);
    $stream = fopen('php://temp', 'w+');
    fwrite($stream, 'remote media');
    rewind($stream);
    $storage = Mockery::mock(MediaStorageServiceInterface::class);
    $storage->shouldReceive('openReadStream')->once()->with($asset->id)->andReturn($stream);
    app()->instance(MediaStorageServiceInterface::class, $storage);

    $response = $this->actingAs($admin, 'admin')
        ->get(route("panel.media-assets.{$endpoint}", $asset));

    $disposition = $endpoint === 'stream' ? 'inline' : 'attachment';
    $response->assertOk()
        ->assertHeader('Content-Disposition', "{$disposition}; filename=call.wav");
    expect($response->streamedContent())->toBe('remote media')
        ->and(is_resource($stream))->toBeFalse();
})->with(['stream', 'download']);

it('returns not found when a tenant user requests another tenant’s asset', function (): void {
    $user = User::factory()->create();
    $user->tenants()->attach($this->otherTenant, ['role' => 'admin', 'primary' => true]);
    ($this->grantCallRecordingsView)($user, $this->otherTenant);
    $asset = createMediaStreamAsset($this);

    $this->actingAs($user)
        ->withSession(['selected_tenant_id' => (string) $this->otherTenant->id])
        ->get(route('panel.media-assets.stream', $asset))
        ->assertNotFound();
});

it('requires the category view permission for administrators', function (string $endpoint): void {
    $asset = createMediaStreamAsset($this);

    $this->actingAs(Admin::factory()->create(), 'admin')
        ->get(route("panel.media-assets.{$endpoint}", $asset))
        ->assertForbidden()
        ->assertHeaderMissing('Content-Disposition');
})->with(['stream', 'download']);

it('returns not found for unavailable assets', function (): void {
    $admin = Admin::factory()->create();
    ($this->grantCallRecordingsView)($admin);
    $asset = createMediaStreamAsset($this, ['status' => MediaAssetStatus::Pending]);

    $this->actingAs($admin, 'admin')
        ->get(route('panel.media-assets.stream', $asset))
        ->assertNotFound();
});

it('uses a safe filename in download headers', function (): void {
    $admin = Admin::factory()->create();
    ($this->grantCallRecordingsView)($admin);
    File::put($this->root.'/files/call.wav', 'local media');
    $asset = createMediaStreamAsset($this, ['object_key' => 'files/call.wav', 'original_filename' => "call\r\nX-Injected: yes.wav"]);

    $response = $this->actingAs($admin, 'admin')
        ->get(route('panel.media-assets.download', $asset));

    $response->assertOk();
    expect($response->headers->get('Content-Disposition'))
        ->toBe('attachment; filename=callX-Injectedyes.wav')
        ->not->toContain("\r")
        ->not->toContain("\n");
});

/**
 * Create an available media asset owned by the primary test tenant.
 *
 * @param  array<string, mixed>  $attributes
 */
function createMediaStreamAsset(object $test, array $attributes = []): MediaAsset
{
    return MediaAsset::query()->create([
        'tenant_id' => $test->tenant->id,
        'file_store_id' => $test->store->id,
        'owner_type' => 'call-recording',
        'owner_id' => fake()->uuid(),
        'category' => MediaCategory::CallRecording,
        'status' => MediaAssetStatus::Available,
        'object_key' => 'files/call.wav',
        'original_filename' => 'call.wav',
        'mime_type' => 'audio/wav',
        'byte_size' => 11,
        'sha256' => hash('sha256', 'local media'),
        ...$attributes,
    ]);
}
