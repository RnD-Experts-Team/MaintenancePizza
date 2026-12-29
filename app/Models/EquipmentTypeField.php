<?php

namespace App\Models;

use App\Models\Concerns\HasUniqueName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An extra field every unit of one equipment type has ("Voltage"). Removing it
 * hides what the units have in it; adding the name again brings that back.
 */
class EquipmentTypeField extends Model
{
    use HasUniqueName, SoftDeletes;

    protected $fillable = ['equipment_type_id', 'name', 'created_by'];
}
