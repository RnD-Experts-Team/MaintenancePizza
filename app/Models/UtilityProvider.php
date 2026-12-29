<?php

namespace App\Models;

use App\Models\Concerns\HasUniqueName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A company (or the city) that supplies one utility. */
class UtilityProvider extends Model
{
    use HasUniqueName, SoftDeletes;

    protected $fillable = ['utility', 'name', 'created_by'];

    /** @return HasMany<StoreProvider, $this> */
    public function stores(): HasMany
    {
        return $this->hasMany(StoreProvider::class);
    }
}
