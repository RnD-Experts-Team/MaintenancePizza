<?php

namespace App\Http\Controllers;

use App\Http\Requests\EquipmentGroupRequest;
use App\Http\Requests\EquipmentTypeRequest;
use App\Http\Requests\UtilityProviderRequest;
use App\Http\Requests\UtilityRequest;
use App\Models\EquipmentGroup;
use App\Models\EquipmentType;
use App\Models\Utility;
use App\Models\UtilityProvider;
use App\Services\EquipmentCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Utilities, their providers, equipment groups and types (docs/MAINTENANCE.md §8). */
class EquipmentCatalogController extends Controller
{
    public function __construct(private EquipmentCatalogService $catalog) {}

    public function utilitiesIndex(): array
    {
        return $this->catalog->utilities();
    }

    public function utilitiesStore(UtilityRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->catalog->createUtility($request->validated('name'))], 201);
    }

    public function utilitiesUpdate(UtilityRequest $request, Utility $utility): array
    {
        $utility->update(['name' => $request->validated('name')]);

        return ['data' => $this->catalog->presentUtility($utility)];
    }

    public function utilitiesDestroy(Utility $utility): Response
    {
        $utility->delete();

        return response()->noContent();
    }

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

    public function groupsUpdate(EquipmentGroupRequest $request, EquipmentGroup $group): array
    {
        $group->update(['name' => $request->validated('name')]);

        return ['data' => ['id' => $group->id, 'name' => $group->name]];
    }

    public function groupsDestroy(EquipmentGroup $group): Response
    {
        $this->catalog->deleteGroup($group);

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
