<?php

namespace App\Models;

use App\Models\Concerns\HasUniqueName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A heading the equipment types are listed under. */
class EquipmentGroup extends Model
{
    use HasUniqueName, SoftDeletes;

    protected $fillable = ['name', 'sort_order'];

    /** @return HasMany<EquipmentType, $this> */
    public function types(): HasMany
    {
        return $this->hasMany(EquipmentType::class);
    }
}
