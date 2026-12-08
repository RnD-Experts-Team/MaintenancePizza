<?php

namespace App\Models\Concerns;

use App\Models\Attachment;
use App\Models\Note;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A record that is edited by replacing it: the old row is marked mistaken (so
 * every count and sum keeps leaving it out, as for any mistake) and the new
 * row carries `revision_of_id` (the row it replaces) and `edited_by` (who
 * made the edit). Needs both columns and a `mistaken` flag on the table.
 *
 * @mixin Model
 */
trait Revisable
{
    /** @return BelongsTo<static, $this> */
    public function revisionOf(): BelongsTo
    {
        return $this->belongsTo(static::class, 'revision_of_id');
    }

    /**
     * The edit that replaced this row, when it was edited.
     *
     * @return HasOne<static, $this>
     */
    public function replacedBy(): HasOne
    {
        return $this->hasOne(static::class, 'revision_of_id');
    }

    /** @return BelongsTo<User, $this> */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }

    /**
     * The edit itself: a copy of this row with `$changes`, naming this row
     * and who edited it, keeping this row's created_at (when the thing
     * happened, so it keeps its place in timelines); this row is then marked
     * mistaken and its notes and files move to the copy. Call inside the
     * caller's transaction; the caller checks it is not already mistaken.
     *
     * @param  array<string, mixed>  $changes
     */
    public function reviseWith(array $changes, User $by): static
    {
        $revision = $this->replicate(['mistaken', 'revision_of_id', 'edited_by']);
        $revision->forceFill($changes);
        $revision->forceFill(['revision_of_id' => $this->getKey(), 'edited_by' => $by->getKey()]);
        if ($this->usesTimestamps() && $this->created_at !== null) {
            $revision->created_at = $this->created_at;
        }
        $revision->save();

        $this->forceFill(['mistaken' => true])->save();
        $this->moveNotesAndAttachmentsTo($revision);

        return $revision;
    }

    /**
     * Hand this row's notes and files to the row that replaces it: they are
     * about the thing itself, not about the wrong version of it.
     */
    public function moveNotesAndAttachmentsTo(Model $revision): void
    {
        foreach ([Note::class => 'notable', Attachment::class => 'attachable'] as $class => $morph) {
            $class::query()
                ->where("{$morph}_type", $this->getMorphClass())
                ->where("{$morph}_id", $this->getKey())
                ->update(["{$morph}_id" => $revision->getKey()]);
        }
    }

    /**
     * The revision fields every presenter adds.
     *
     * @return array{revision_of_id: int|null, replaced_by_id: int|null, edited_by: array{id: int, name: string}|null}
     */
    public function presentRevision(): array
    {
        $replacedBy = $this->relationLoaded('replacedBy') ? $this->replacedBy : $this->replacedBy()->first(['id']);
        $editor = $this->revision_of_id === null ? null
            : ($this->relationLoaded('editor') ? $this->editor : $this->editor()->first(['id', 'name']));

        return [
            'revision_of_id' => $this->revision_of_id,
            'replaced_by_id' => $replacedBy?->id,
            'edited_by' => $editor ? ['id' => $editor->id, 'name' => $editor->name] : null,
        ];
    }
}
