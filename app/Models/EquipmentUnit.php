<?php

namespace App\Models;

use App\Enums\EquipmentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One piece of equipment. `store_id` is where it is now (or was last);
 * `stays` is where it has been. Its `notes` are a text column, so it has
 * attachments (its photos) but not the polymorphic notes.
 */
class EquipmentUnit extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'store_id', 'equipment_type_id', 'name', 'manufacturer', 'model_number', 'serial_number',
        'location_in_store', 'installed_on', 'warranty_until', 'status', 'notes', 'created_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => EquipmentStatus::class,
            'installed_on' => 'date',
            'warranty_until' => 'date',
        ];
    }

    /** @return BelongsTo<EquipmentType, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(EquipmentType::class, 'equipment_type_id')->withTrashed();
    }

    /**
     * The extra fields it has something in, as `pivot->value`.
     *
     * @return BelongsToMany<EquipmentTypeField, $this>
     */
    public function fieldValues(): BelongsToMany
    {
        return $this->belongsToMany(EquipmentTypeField::class, 'equipment_unit_values')->withPivot('value');
    }

    /**
     * Oldest first.
     *
     * @return HasMany<EquipmentStay, $this>
     */
    public function stays(): HasMany
    {
        return $this->hasMany(EquipmentStay::class)->orderBy('id');
    }

    /** @return MorphMany<Attachment, $this> */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }
}
