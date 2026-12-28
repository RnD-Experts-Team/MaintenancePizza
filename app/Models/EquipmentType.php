<?php

namespace App\Models;

use App\Models\Concerns\HasUniqueName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A kind of equipment ("Conveyor Pizza Oven"). The catalog issues linked to it
 * are what make a ticket show on a unit of this type.
 */
class EquipmentType extends Model
{
    use HasUniqueName, SoftDeletes;

    protected $fillable = ['code', 'name', 'equipment_group_id', 'sort_order', 'created_by'];

    /** @return BelongsTo<EquipmentGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(EquipmentGroup::class, 'equipment_group_id');
    }

    /**
     * Deleted catalog issues stay linked: their tickets are history.
     *
     * @return BelongsToMany<Issue, $this>
     */
    public function issues(): BelongsToMany
    {
        return $this->belongsToMany(Issue::class, 'equipment_type_issue')->withTrashed()->orderBy('issues.title')->orderBy('issues.id');
    }

    /**
     * Oldest first.
     *
     * @return HasMany<EquipmentTypeField, $this>
     */
    public function fields(): HasMany
    {
        return $this->hasMany(EquipmentTypeField::class)->orderBy('id');
    }

    /** @return HasMany<EquipmentUnit, $this> */
    public function units(): HasMany
    {
        return $this->hasMany(EquipmentUnit::class);
    }
}
