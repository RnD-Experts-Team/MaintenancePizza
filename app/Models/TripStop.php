<?php

namespace App\Models;

use App\Models\Concerns\HasNotesAndAttachments;
use App\Models\Concerns\Revisable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One store on a trip (or a storage location, or an `other_store` written in words): when he got
 * there and left, the odometer on arrival, and the ticket issues he is there
 * for (`trip_stop_issues`). Status: planned | arrived | done | not_done.
 */
class TripStop extends Model
{
    use HasNotesAndAttachments, Revisable;

    protected $fillable = [
        'trip_id',
        'store_id',
        'other_store',
        'storage_location_id',
        'status',
        'arrived_at',
        'left_at',
        'arrival_odometer',
        'not_done_reason',
        'sort_order',
        'mistaken',
        'revision_of_id',
        'edited_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'arrived_at' => 'datetime',
            'left_at' => 'datetime',
            'arrival_odometer' => 'integer',
            'sort_order' => 'integer',
            'mistaken' => 'boolean',
        ];
    }

    /** @return BelongsTo<Trip, $this> */
    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * The storage location it is at, when not at a store. Soft-deleted
     * locations still name their old tickets.
     *
     * @return BelongsTo<StorageLocation, $this>
     */
    public function storageLocation(): BelongsTo
    {
        return $this->belongsTo(StorageLocation::class)->withTrashed();
    }

    /**
     * Where it is, as people read it: the store number, the storage
     * location's name, or the place written in words.
     */
    public function placeLabel(): ?string
    {
        return $this->store?->store_number ?? $this->storageLocation?->name ?? $this->other_store;
    }

    /** @return HasMany<TripStopIssue, $this> */
    public function stopIssues(): HasMany
    {
        return $this->hasMany(TripStopIssue::class);
    }

    /** @return BelongsToMany<TicketIssue, $this> */
    public function ticketIssues(): BelongsToMany
    {
        return $this->belongsToMany(TicketIssue::class, 'trip_stop_issues')
            ->withPivot(['id', 'purpose', 'task_status', 'done_at', 'not_done_reason'])
            ->withTimestamps();
    }

    /** @return HasMany<TechnicianPurchase, $this> */
    public function purchases(): HasMany
    {
        return $this->hasMany(TechnicianPurchase::class);
    }
}
