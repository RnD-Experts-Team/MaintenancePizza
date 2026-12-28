<?php

namespace App\Models;

use App\Enums\Utility;
use App\Models\Concerns\HasUniqueName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A company (or the city) that supplies one utility. */
class UtilityProvider extends Model
{
    use HasUniqueName, SoftDeletes;

    protected $fillable = ['utility', 'name', 'created_by'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['utility' => Utility::class];
    }
}
