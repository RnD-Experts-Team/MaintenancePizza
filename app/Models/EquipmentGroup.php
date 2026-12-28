<?php

namespace App\Models;

use App\Models\Concerns\HasUniqueName;
use Illuminate\Database\Eloquent\Model;

/** A heading the equipment types are listed under. */
class EquipmentGroup extends Model
{
    use HasUniqueName;

    protected $fillable = ['name', 'sort_order'];
}
