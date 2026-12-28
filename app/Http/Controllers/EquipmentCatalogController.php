<?php

namespace App\Http\Controllers;

use App\Http\Requests\EquipmentTypeRequest;
use App\Http\Requests\UtilityProviderRequest;
use App\Models\EquipmentType;
use App\Models\UtilityProvider;
use App\Services\EquipmentCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Utility providers and equipment types (docs/MAINTENANCE.md §8). */
class EquipmentCatalogController extends Controller
{
    public function __construct(private EquipmentCatalogService $catalog) {}

    public function providersIndex(Request $request): array
    {
        $utility = $request->query('utility');

        return $this->catalog->providers(is_string($utility) ? $utility : null);
    }

    public function providersStore(UtilityProviderRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->catalog->createProvider($request->validated('utility'), $request->validated('name'))], 201);
    }

    public function providersUpdate(UtilityProviderRequest $request, UtilityProvider $provider): array
    {
        return ['data' => $this->catalog->renameProvider($provider, $request->validated('name'))];
    }

    public function providersDestroy(UtilityProvider $provider): Response
    {
        $provider->delete();

        return response()->noContent();
    }

    public function typesIndex(): array
    {
        return $this->catalog->types();
    }

    public function typesStore(EquipmentTypeRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->catalog->createType($request->validated())], 201);
    }

    public function typesUpdate(EquipmentTypeRequest $request, EquipmentType $type): array
    {
        return ['data' => $this->catalog->updateType($type, $request->validated())];
    }

    public function typesDestroy(EquipmentType $type): Response
    {
        $this->catalog->deleteType($type);

        return response()->noContent();
    }
}
