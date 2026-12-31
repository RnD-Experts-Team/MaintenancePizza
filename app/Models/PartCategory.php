<?php

namespace App\Models;

use App\Models\Concerns\HasUniqueName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** What a part is used for ("Ovens", "Lighting"): how the warehouse groups its shelves. */
class PartCategory extends Model
{
    use HasUniqueName;

    protected $fillable = ['name', 'name_ar'];

    /** @return HasMany<Part, $this> */
    public function parts(): HasMany
    {
        return $this->hasMany(Part::class);
    }
}
