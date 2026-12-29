<?php

namespace App\Services;

use App\Enums\EquipmentStatus;
use App\Models\Attachment;
use App\Models\EquipmentStay;
use App\Models\EquipmentUnit;
use App\Models\Store;
use App\Models\StoreProvider;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changing what a store has (docs/MAINTENANCE.md §8): its providers, its
 * equipment units, their stays and photos. A unit is changed only at the
 * store it is at now (`store_id`); anywhere else it is a 404.
 */
class StoreEquipmentService
{
    public function __construct(
        private AttachmentService $attachments,
        private EquipmentCatalogService $catalog,
    ) {}

    public function setProvider(Store $store, string $utility, ?int $providerId): void
    {
        if ($providerId === null) {
            StoreProvider::query()->where('store_id', $store->id)->where('utility', $utility)->delete();

            return;
        }

        StoreProvider::query()->updateOrCreate(
            ['store_id' => $store->id, 'utility' => $utility],
            ['utility_provider_id' => $providerId],
        );
    }

    /** A unit at another store does not exist on this store's URLs. */
    public function assertAt(Store $store, EquipmentUnit $unit): void
    {
        abort_unless($unit->store_id === $store->id, 404);
    }

    /**
     * A new unit opens its first stay, from the day it was installed.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(Store $store, array $data): EquipmentUnit
    {
        return DB::transaction(function () use ($store, $data) {
            $unit = EquipmentUnit::query()->create(
                ['store_id' => $store->id, 'created_by' => Auth::id(), 'status' => $data['status'] ?? EquipmentStatus::Active->value] + $data
            );
            $this->openStay($unit, $store->id, $unit->installed_on?->toDateString());
            $this->setDetails($unit, $data['details'] ?? []);

            return $unit;
        });
    }

    /**
     * Changing the installation date moves the start of the first stay with it.
     *
     * @param  array<string, mixed>  $data  Only the fields being changed.
     */
    public function update(Store $store, EquipmentUnit $unit, array $data): void
    {
        $this->assertAt($store, $unit);

        $reopen = false;
        if (array_key_exists('status', $data) && $data['status'] === null) {
            unset($data['status']);
        }
        if (isset($data['status'])) {
            $wasReplaced = $unit->status === EquipmentStatus::Replaced;
            $isReplaced = $data['status'] === EquipmentStatus::Replaced->value;
            if ($isReplaced && ! $wasReplaced) {
                throw ValidationException::withMessages(['status' => 'Use "Replace" to mark a unit replaced.']);
            }
            $reopen = $wasReplaced && ! $isReplaced;
        }

        DB::transaction(function () use ($unit, $data, $reopen) {
            if ($reopen) {
                // Marked replaced by mistake: it never left.
                $unit->stays()->get()->last()->update(['to_date' => null]);
            }
            $unit->fill($data);
            $installedChanged = $unit->isDirty('installed_on');
            $unit->save();
            $this->setDetails($unit, $data['details'] ?? []);

            if ($installedChanged) {
                /** @var EquipmentStay $first */
                $first = $unit->stays()->first();
                $from = $unit->installed_on?->toDateString();
                if ($from !== null && $first->to_date !== null && $from > $first->to_date->toDateString()) {
                    throw ValidationException::withMessages(['installed_on' => 'It left its first store on '.$first->to_date->toDateString().', so it was installed before that.']);
                }
                $first->update(['from_date' => $from]);
            }
        });
    }

    /** End the stay here and start one at the other store, both on this date. */
    public function move(Store $store, EquipmentUnit $unit, Store $to, string $date): void
    {
        DB::transaction(function () use ($store, $unit, $to, $date) {
            $this->endStay($store, $unit, $date);
            $unit->update(['store_id' => $to->id]);
            $this->openStay($unit, $to->id, $date);
        });
    }

    /** End the stay here: the unit is gone, and a new one takes its issues from then. */
    public function replace(Store $store, EquipmentUnit $unit, string $date): void
    {
        DB::transaction(function () use ($store, $unit, $date) {
            $this->endStay($store, $unit, $date);
            $unit->update(['status' => EquipmentStatus::Replaced]);
        });
    }

    /** Entered by mistake: it and its history leave every read. */
    public function delete(Store $store, EquipmentUnit $unit): void
    {
        $this->assertAt($store, $unit);
        $unit->delete();
    }

    /**
     * @param  array<int, UploadedFile>  $files
     * @return array<int, Attachment>
     */
    public function addPhotos(Store $store, EquipmentUnit $unit, string $photoType, array $files): array
    {
        $this->assertAt($store, $unit);

        return $this->attachments->store($unit, $files, photoType: $photoType);
    }

    public function removePhoto(Store $store, EquipmentUnit $unit, Attachment $photo): void
    {
        $this->assertAt($store, $unit);
        abort_unless($photo->attachable_type === $unit->getMorphClass() && (int) $photo->attachable_id === $unit->id, 404);

        $photo->delete();
    }

    /**
     * What the unit has in its type's extra fields. A name the type does not
     * have yet becomes a field of every unit of that type. An empty value clears.
     *
     * @param  array<int, array{field_id?: int|null, name?: string|null, value?: string|null}>  $details
     */
    private function setDetails(EquipmentUnit $unit, array $details): void
    {
        $type = $unit->type()->firstOrFail();
        foreach ($details as $detail) {
            $id = $detail['field_id'] ?? $this->catalog->fieldNamed($type, $detail['name'])->id;
            ($detail['value'] ?? null) === null
                ? $unit->fieldValues()->detach($id)
                : $unit->fieldValues()->syncWithoutDetaching([$id => ['value' => $detail['value']]]);
        }
    }

    private function openStay(EquipmentUnit $unit, int $storeId, ?string $from): void
    {
        $unit->stays()->create(['store_id' => $storeId, 'from_date' => $from, 'created_by' => Auth::id()]);
    }

    private function endStay(Store $store, EquipmentUnit $unit, string $date): void
    {
        $this->assertAt($store, $unit);

        /** @var EquipmentStay|null $stay */
        $stay = $unit->stays()->whereNull('to_date')->first();
        if ($stay === null) {
            throw ValidationException::withMessages(['status' => 'This unit was already replaced.']);
        }
        if ($stay->from_date !== null && $date < $stay->from_date->toDateString()) {
            throw ValidationException::withMessages(['date' => 'It has been here since '.$stay->from_date->toDateString().'.']);
        }

        $stay->update(['to_date' => $date]);
    }
}
