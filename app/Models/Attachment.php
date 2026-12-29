<?php

namespace App\Models;

use App\Models\Concerns\HidesReplacedRevisions;
use Database\Factories\AttachmentFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
class Attachment extends Model
{
    /** @use HasFactory<AttachmentFactory> */
    // Soft deletes so a replaced attachment row survives alongside its file,
    // keeping historical revision snapshots resolvable. attachments:prune is
    // the only thing that ever unlinks a file.
    use HasFactory, HidesReplacedRevisions, SoftDeletes;

    protected $casts = ['mistaken' => 'boolean'];

    // created_by is fillable because AttachmentService::store() creates
    // through the relation; without it the author was silently dropped.
    protected $fillable = ['path', 'original_name', 'mime_type', 'size', 'created_by', 'photo_type'];

    /** A new or removed file is a change to whatever holds it. */
    protected $touches = ['attachable'];

    /**
     * Always expose the public URL alongside the stored relative path.
     *
     * @var list<string>
     */
    protected $appends = ['url'];

    /** @return MorphTo<Model, $this> */
    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Public URL derived from the stored path (public disk + storage:link).
     *
     * @return Attribute<string, never>
     */
    protected function url(): Attribute
    {
        return Attribute::get(fn(): string => Storage::disk('public')->url($this->path));
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
