<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * For records that are only ever edited by replacing them (notes, files): the
 * replaced versions (`mistaken`) are left out of every query by default, the
 * way soft-deleted rows are, so no list, count or "has a file" check can see
 * them. `history()` reads them back on purpose.
 *
 * @mixin Model
 */
trait HidesReplacedRevisions
{
    use Revisable {
        revisionOf as private revisionOfLive;
    }

    public const LIVE_SCOPE = 'live';

    public static function bootHidesReplacedRevisions(): void
    {
        static::addGlobalScope(self::LIVE_SCOPE, fn (Builder $q) => $q->where($q->qualifyColumn('mistaken'), false));
    }

    /** @return BelongsTo<static, $this> */
    public function revisionOf(): BelongsTo
    {
        return $this->revisionOfLive()->withoutGlobalScope(self::LIVE_SCOPE);
    }

    /**
     * The earlier versions, newest first (empty when never edited).
     *
     * @return array<int, static>
     */
    public function history(): array
    {
        $versions = [];
        $seen = [$this->getKey() => true];
        $current = $this;
        while ($current->revision_of_id !== null && ! isset($seen[$current->revision_of_id])) {
            $previous = static::query()->withoutGlobalScope(self::LIVE_SCOPE)->withTrashed()->find($current->revision_of_id);
            if ($previous === null) {
                break;
            }
            $seen[$previous->getKey()] = true;
            $versions[] = $previous;
            $current = $previous;
        }

        return $versions;
    }
}
