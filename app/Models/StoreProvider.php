<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Who supplies one utility to one store. */
class StoreProvider extends Model
{
    protected $fillable = ['store_id', 'utility', 'utility_provider_id'];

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
