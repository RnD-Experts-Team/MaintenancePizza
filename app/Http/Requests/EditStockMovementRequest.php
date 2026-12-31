<?php

namespace App\Http\Requests;

use App\Models\StockMovement;
use App\Models\StockMovementLine;
use App\Models\Technician;

/**
 * `POST stock-movements/{stockMovement}/edit`: the same body as create. The
 * movement being edited is undone first, so what it took out of a location
 * counts as there when the new version is checked.
 */
class EditStockMovementRequest extends StoreStockMovementRequest
{
    /** Correcting an entry keeps who did it and when as given. */
    protected function recordingTechnician(): ?Technician
    {
        return null;
    }

    protected function givenBackByEdit(int $partId, int $locationId): string
    {
        $movement = $this->route('stockMovement');
        if (! $movement instanceof StockMovement || $movement->mistaken) {
            return '0';
        }

        return $movement->lines
            ->filter(fn (StockMovementLine $l) => $l->part_id === $partId && $l->storage_location_id === $locationId)
            ->reduce(fn (string $sum, StockMovementLine $l) => bcsub($sum, bcmul((string) $l->quantity, (string) $l->direction, 2), 2), '0');
    }
}
