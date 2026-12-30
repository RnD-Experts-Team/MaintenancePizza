<?php

namespace App\Http\Controllers;

use App\Http\Requests\EquipmentIssuesRequest;
use App\Http\Requests\EquipmentUnitRequest;
use App\Http\Requests\MoveEquipmentRequest;
use App\Http\Requests\ReplaceEquipmentRequest;
use App\Http\Requests\SetStoreProviderRequest;
use App\Http\Requests\StoreDetailsRequest;
use App\Http\Requests\StoreEquipmentPhotoRequest;
use App\Models\Attachment;
use App\Models\EquipmentUnit;
use App\Models\Store;
use App\Models\Utility;
use App\Services\StoreEquipmentService;
use App\Services\StoreProfileService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** One store's providers and equipment (docs/MAINTENANCE.md §8). */
class StoreProfileController extends Controller
{
    public function __construct(
        private StoreProfileService $profiles,
        private StoreEquipmentService $equipment,
    ) {}

    public function profile(Store $store): array
    {
        return $this->profiles->profile($store);
    }

    public function updateStore(StoreDetailsRequest $request, Store $store): array
    {
        $this->profiles->updateStore($store, $request->safe()->only('address'), $request->file('photo'), $request->boolean('remove_photo'));

        return ['data' => $this->profiles->store($store)];
    }

    public function setProvider(SetStoreProviderRequest $request, Store $store, Utility $utility): array
    {
        $id = $request->validated('utility_provider_id');
        $this->equipment->setProvider($store, $utility->code, $id === null ? null : (int) $id);

        return ['data' => collect($this->profiles->providers($store))->firstWhere('utility', $utility->code)];
    }

    public function unitsStore(EquipmentUnitRequest $request, Store $store): JsonResponse
    {
        $unit = $this->equipment->create($store, $request->validated());

        return response()->json(['data' => $this->profiles->unit($store, $unit)], 201);
    }

    public function unitsShow(Store $store, EquipmentUnit $unit): array
    {
        return $this->profiles->unit($store, $unit);
    }

    public function unitsUpdate(EquipmentUnitRequest $request, Store $store, EquipmentUnit $unit): array
    {
        $this->equipment->update($store, $unit, $request->validated());

        return ['data' => $this->profiles->unit($store, $unit)];
    }

    public function move(MoveEquipmentRequest $request, Store $store, EquipmentUnit $unit): array
    {
        $to = Store::query()->where('store_number', $request->validated('store'))->firstOrFail();
        $this->equipment->move($store, $unit, $to, $request->validated('date'));

        return ['data' => $this->profiles->unit($store, $unit)];
    }

    public function replace(ReplaceEquipmentRequest $request, Store $store, EquipmentUnit $unit): array
    {
        $this->equipment->replace($store, $unit, $request->validated('date'));

        return ['data' => $this->profiles->unit($store, $unit)];
    }

    public function unitsDestroy(Store $store, EquipmentUnit $unit): Response
    {
        $this->equipment->delete($store, $unit);

        return response()->noContent();
    }

    public function photosStore(StoreEquipmentPhotoRequest $request, Store $store, EquipmentUnit $unit): JsonResponse
    {
        $created = $this->equipment->addPhotos($store, $unit, $request->validated('photo_type'), (array) $request->file('files', []));

        return response()->json(['data' => array_map(fn (Attachment $a) => $this->profiles->presentPhoto($a), $created)], 201);
    }

    public function photosDestroy(Store $store, EquipmentUnit $unit, Attachment $attachment): Response
    {
        $this->equipment->removePhoto($store, $unit, $attachment);

        return response()->noContent();
    }

    public function issues(EquipmentIssuesRequest $request, Store $store, EquipmentUnit $unit): LengthAwarePaginator
    {
        return $this->profiles->issues($store, $unit, $request->boolean('open_only'), (int) ($request->validated('per_page') ?? 10));
    }

    public function costs(Store $store, EquipmentUnit $unit): array
    {
        return $this->profiles->costs($store, $unit);
    }
}
