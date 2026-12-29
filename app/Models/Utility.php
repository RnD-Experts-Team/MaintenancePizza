<?php

namespace App\Models;

use App\Models\Concerns\HasUniqueName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Something a store is supplied with ("Internet"). Its `code` never changes: it
 * is what providers and stores point at, and what paths use.
 */
class Utility extends Model
{
    use HasUniqueName, SoftDeletes;

    protected $fillable = ['code', 'name', 'sort_order', 'created_by'];

    public function getRouteKeyName(): string
    {
        return 'code';
    }

    /** @return HasMany<UtilityProvider, $this> */
    public function providers(): HasMany
    {
        return $this->hasMany(UtilityProvider::class, 'utility', 'code')->orderBy('name_key');
    }
}
