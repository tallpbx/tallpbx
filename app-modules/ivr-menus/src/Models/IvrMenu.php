<?php

declare(strict_types=1);

namespace Modules\IvrMenus\Models;

use App\Models\Tenant;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Modules\FileStores\Models\MediaAsset;

/**
 * An IVR (Interactive Voice Response) menu accepts caller keypad
 * input and routes the call based on digit-to-action mappings.
 * Each menu belongs to a tenant and can have multiple options
 * (e.g., "press 1 for Sales, press 2 for Support").
 *
 * @property string $id
 * @property int $tenant_id
 * @property string $name
 * @property string|null $extension
 * @property string|null $legacy_name
 * @property string|null $greeting
 * @property string|null $greet_short
 * @property string|null $invalid_sound
 * @property string|null $exit_sound
 * @property array<string, string>|null $prompt_recordings
 * @property int $timeout
 * @property int $inter_digit_timeout
 * @property int $max_failures
 * @property int $max_timeouts
 * @property int $digit_length
 * @property bool $direct_dial
 * @property string|null $ringback
 * @property string|null $cid_prefix
 * @property string|null $exit_kind
 * @property string|null $exit_data
 * @property string|null $invalid_kind
 * @property string|null $invalid_data
 * @property string|null $timeout_kind
 * @property string|null $timeout_data
 * @property string|null $description
 * @property bool $enabled
 * @property-read Collection<int, IvrMenuOption> $options
 */
class IvrMenu extends Model
{
    /** @use HasFactory<Modules\IvrMenus\Database\Factories\IvrMenuFactory> */
    use BelongsToTenant;

    use HasFactory, HasUuids;

    protected $fillable = [
        'tenant_id',
        'name',
        'extension',
        'greeting',
        'greet_short',
        'invalid_sound',
        'exit_sound',
        'prompt_recordings',
        'timeout',
        'inter_digit_timeout',
        'max_failures',
        'max_timeouts',
        'digit_length',
        'direct_dial',
        'ringback',
        'cid_prefix',
        'exit_kind',
        'exit_data',
        'invalid_kind',
        'invalid_data',
        'timeout_kind',
        'timeout_data',
        'description',
        'enabled',
    ];

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'direct_dial' => 'boolean',
            'prompt_recordings' => 'array',
            'timeout' => 'integer',
            'inter_digit_timeout' => 'integer',
            'max_failures' => 'integer',
            'max_timeouts' => 'integer',
            'digit_length' => 'integer',
        ];
    }

    /**
     * The tenant to which this IVR menu belongs.
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * The digit-to-action options configured for this IVR menu.
     */
    public function options(): HasMany
    {
        return $this->hasMany(IvrMenuOption::class, 'ivr_menu_id');
    }

    /** Fingerprint the saved option values independently of the query order. */
    public function optionsRevision(): string
    {
        $options = $this->options->toBase()->sortBy('id')->map(
            fn (IvrMenuOption $option): array => $option->only([
                'id', 'digit', 'action', 'action_data', 'description', 'order', 'enabled', 'return_to_menu',
            ]),
        )->values();

        return hash('sha256', $options->toJson(JSON_THROW_ON_ERROR));
    }

    /** @return HasMany<IvrMenuPrompt, $this> */
    public function prompts(): HasMany
    {
        return $this->hasMany(IvrMenuPrompt::class, 'ivr_menu_id');
    }

    /** Name used by the FreeSWITCH IVR application and native submenu entries. */
    public function runtimeName(): string
    {
        return 'ivr_'.$this->id;
    }

    /** Stable dialplan entry across menu renames and renumbering. */
    public function entryName(): string
    {
        return 'ivr_entry_'.$this->id;
    }

    /** Return the managed local greeting asset. */
    public function mediaAsset(): MorphOne
    {
        return $this->morphOne(MediaAsset::class, 'owner')->withoutGlobalScope('tenant');
    }
}
