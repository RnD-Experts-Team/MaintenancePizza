<?php

namespace App\Services;

use App\Models\Attachment;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves uploaded files (sent multipart alongside their parent record) to the
 * public disk and records them as polymorphic Attachment rows. Replaces the
 * former HandlesAttachments trait.
 */
class AttachmentService
{
    /**
     * Before / after photos of a job have no column of their own: they are
     * ordinary attachments whose original_name starts with one of these, and
     * present() reads the prefix back as `kind`.
     */
    public const BEFORE_PREFIX = 'Before - ';

    public const AFTER_PREFIX = 'After - ';

    /**
     * @param  Model  $owner  A model exposing an `attachments()` morphMany relation.
     * @param  array<int, UploadedFile>  $files
     * @param  string|null  $namePrefix  put in front of each original name
     *                                   (BEFORE_PREFIX / AFTER_PREFIX)
     * @param  string|null  $photoType  what an equipment photo shows
     * @return array<int, Attachment> The attachments that were created.
     */
    public function store(Model $owner, array $files, ?string $namePrefix = null, ?string $photoType = null): array
    {
        $created = [];

        foreach ($files as $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }

            $path = $file->store('attachments', 'public');

            $created[] = $owner->attachments()->create([
                'path' => $path,
                'original_name' => mb_substr(($namePrefix ?? '').$file->getClientOriginalName(), 0, 255),
                'mime_type' => $file->getClientMimeType(),
                'size' => $file->getSize(),
                'created_by' => Auth::id(),
                'photo_type' => $photoType,
            ]);
        }

        return $created;
    }

    /**
     * Present a model's loaded `attachments` relation, or null when not loaded.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public function presentMany(Model $owner): ?array
    {
        if (! $owner->relationLoaded('attachments')) {
            return null;
        }

        return $owner->attachments->map(fn (Attachment $a) => $this->present($a))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function present(Attachment $attachment): array
    {
        return [
            'id' => $attachment->id,
            'path' => $attachment->path,
            // Frontend uses this directly; derived from the public disk.
            'url' => $attachment->url,
            'original_name' => $attachment->original_name,
            // before | after for a job's photos (see BEFORE_PREFIX), else null.
            'kind' => $this->kindOf($attachment->original_name),
            'mime_type' => $attachment->mime_type,
            'size' => $attachment->size,
            'created_by' => $attachment->created_by,
            'creator' => $attachment->relationLoaded('creator') && $attachment->creator
                ? ['id' => $attachment->creator->id, 'name' => $attachment->creator->name, 'email' => $attachment->creator->email]
                : null,
            'created_at' => $attachment->created_at,
            ...$this->presentRevision($attachment),
        ];
    }

    /**
     * Replace a file: the old one is marked mistaken (kept as history and left
     * out of every list, count and "has an invoice" check) and the new upload
     * takes its place on the same record, naming the file it replaces and who
     * replaced it. A job photo stays a before / after photo.
     */
    public function replace(Attachment $attachment, UploadedFile $file, User $by): Attachment
    {
        if ($attachment->mistaken) {
            throw ValidationException::withMessages(['status' => 'This file was already replaced.']);
        }

        $revision = DB::transaction(function () use ($attachment, $file, $by) {
            $prefix = match ($this->kindOf($attachment->original_name)) {
                'before' => self::BEFORE_PREFIX,
                'after' => self::AFTER_PREFIX,
                default => '',
            };
            $revision = new Attachment([
                'path' => $file->store('attachments', 'public'),
                'original_name' => mb_substr($prefix.$file->getClientOriginalName(), 0, 255),
                'mime_type' => $file->getClientMimeType(),
                'size' => $file->getSize(),
                'created_by' => $by->id,
                'photo_type' => $attachment->photo_type,
            ]);
            $revision->attachable_type = $attachment->attachable_type;
            $revision->attachable_id = $attachment->attachable_id;
            $revision->revision_of_id = $attachment->id;
            $revision->edited_by = $by->id;
            $revision->save();

            $attachment->mistaken = true;
            $attachment->save();

            return $revision;
        });

        return $revision->load('creator');
    }

    /**
     * A replaced file: who replaced it and the files it replaced, newest
     * first. Nothing for a file never replaced.
     *
     * @return array{edited_by: array{id: int, name: string}|null, history: array<int, array<string, mixed>>}
     */
    private function presentRevision(Attachment $attachment): array
    {
        if ($attachment->revision_of_id === null) {
            return ['edited_by' => null, 'history' => []];
        }

        $history = $attachment->history();
        $names = User::query()->whereIn('id', array_filter([$attachment->edited_by, ...array_map(fn (Attachment $a) => $a->created_by, $history)]))->pluck('name', 'id');
        $person = fn (?int $id) => $id !== null && $names->has($id) ? ['id' => $id, 'name' => $names[$id]] : null;

        return [
            'edited_by' => $person($attachment->edited_by),
            'history' => array_map(fn (Attachment $a) => [
                'id' => $a->id,
                'url' => $a->url,
                'original_name' => $a->original_name,
                'mime_type' => $a->mime_type,
                'uploaded_by' => $person($a->created_by),
                'replaced_at' => $a->updated_at,
            ], $history),
        ];
    }

    /**
     * before | after when the name carries that prefix, otherwise null.
     */
    public function kindOf(?string $originalName): ?string
    {
        return match (true) {
            $originalName !== null && str_starts_with($originalName, self::BEFORE_PREFIX) => 'before',
            $originalName !== null && str_starts_with($originalName, self::AFTER_PREFIX) => 'after',
            default => null,
        };
    }
}
