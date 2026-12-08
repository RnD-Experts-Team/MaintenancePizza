<?php

namespace App\Models;

use App\Models\Concerns\HasNotesAndAttachments;
use Database\Factories\IssueFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Issue extends Model
{
    /** @use HasFactory<IssueFactory> */
    use HasFactory, HasNotesAndAttachments, SoftDeletes;

    protected $fillable = ['title', 'description'];

    /** @return HasMany<TicketIssue, $this> */
    public function ticketIssues(): HasMany
    {
        return $this->hasMany(TicketIssue::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * What a store should try before opening a ticket for this issue: one
     * guide per specific problem ("Won't heat", "Door won't close"). A guide
     * can be shared with other issues.
     *
     * @return BelongsToMany<TroubleshootingGuide, $this>
     */
    public function troubleshootingGuides(): BelongsToMany
    {
        return $this->belongsToMany(TroubleshootingGuide::class)->withTimestamps()
            ->orderBy('troubleshooting_guides.title')->orderBy('troubleshooting_guides.id');
    }
}
