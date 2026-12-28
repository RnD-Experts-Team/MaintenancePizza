<?php

namespace App\Models;

use App\Enums\Utility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Who supplies one utility to one store. */
class StoreProvider extends Model
{
    protected $fillable = ['store_id', 'utility', 'utility_provider_id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['utility' => Utility::class];
    }

    /**
     * A deleted provider still names the stores that use it.
     *
     * @return BelongsTo<UtilityProvider, $this>
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(UtilityProvider::class, 'utility_provider_id')->withTrashed();
    }
}
