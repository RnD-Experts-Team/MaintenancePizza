<?php

namespace App\Models;

use App\Models\Concerns\HasNotesAndAttachments;
use Database\Factories\StoreFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;

class Store extends Model
{
    /** @use HasFactory<StoreFactory> */
    use HasFactory, HasNotesAndAttachments;

    /** The `photo_type` of the attachment that is the store's own photo. */
    public const PHOTO_TYPE = 'store';

    protected $fillable = ['store_number', 'id', 'address'];

    /**
     * Bind {store} route parameters by the business store number, not the id.
     */
    public function getRouteKeyName(): string
    {
        return 'store_number';
    }

    /** @return MorphOne<Attachment, $this> */
    public function photo(): MorphOne
    {
        return $this->morphOne(Attachment::class, 'attachable')->where('photo_type', self::PHOTO_TYPE)->latestOfMany();
    }

    /** @return HasMany<Ticket, $this> */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }
}
