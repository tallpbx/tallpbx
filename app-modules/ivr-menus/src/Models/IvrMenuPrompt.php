<?php

declare(strict_types=1);

namespace Modules\IvrMenus\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Carbon;
use Modules\FileStores\Models\MediaAsset;

/**
 * Owns the managed asset for one immutable private IVR prompt revision.
 *
 * @property string $id
 * @property int $tenant_id
 * @property string|null $ivr_menu_id
 * @property string $slot
 * @property string $state
 * @property Carbon|null $cleanup_at
 * @property-read MediaAsset|null $mediaAsset
 */
class IvrMenuPrompt extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const string Pending = 'pending';

    public const string Active = 'active';

    public const string Retired = 'retired';

    protected $fillable = ['tenant_id', 'ivr_menu_id', 'slot', 'state', 'cleanup_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['cleanup_at' => 'datetime'];
    }

    /** @return MorphOne<MediaAsset, $this> */
    public function mediaAsset(): MorphOne
    {
        return $this->morphOne(MediaAsset::class, 'owner')->withoutGlobalScope('tenant');
    }
}
