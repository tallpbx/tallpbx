<?php

declare(strict_types=1);

namespace Modules\CallCenters\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A call center queue that rings its assigned agents by strategy.
 */
class Queue extends Model
{
    use BelongsToTenant;
    use HasFactory;
    use HasUuids;

    protected $table = 'call_center_queues';

    protected $fillable = ['tenant_id', 'name', 'strategy', 'timeout', 'music_on_hold', 'enabled'];

    /** Exact name registered with FreeSWITCH mod_callcenter. */
    public function runtimeName(): string
    {
        return 'queue_'.$this->id.'@default';
    }

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return ['timeout' => 'integer', 'enabled' => 'boolean'];
    }
}
