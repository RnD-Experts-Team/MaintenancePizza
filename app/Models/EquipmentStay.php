<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One period a unit spent at a store. Null from = since before we recorded it,
 * null to = still there. Both ends are included.
 */
class EquipmentStay extends Model
{
    protected $fillable = ['equipment_unit_id', 'store_id', 'from_date', 'to_date', 'created_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'from_date' => 'date',
            'to_date' => 'date',
        ];
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** Whether something that happened on this day (Y-m-d) happened during the stay. */
    public function covers(string $day): bool
    {
        return ($this->from_date === null || $this->from_date->toDateString() <= $day)
            && ($this->to_date === null || $day <= $this->to_date->toDateString());
    }
}
