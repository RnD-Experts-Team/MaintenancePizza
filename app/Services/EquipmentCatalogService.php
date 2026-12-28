<?php

namespace App\Services;

use App\Models\EquipmentGroup;
use App\Models\EquipmentType;
use App\Models\EquipmentTypeField;
use App\Models\UtilityProvider;
use App\Support\NameKey;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The two catalogs behind the store profile (docs/MAINTENANCE.md §8): utility
 * providers, and equipment types with the catalog issues that affect them.
 *
 * Neither has a restore route, so adding the name of a deleted provider or
 * type brings that one back (the name is still its own).
 */
class EquipmentCatalogService
{
    // ------------------------------------------------------------- Providers

    /** @return array<int, array<string, mixed>> */
    public function providers(?string $utility): array
    {
        return UtilityProvider::query()
            ->when($utility !== null, fn ($q) => $q->where('utility', $utility))
            ->orderBy('utility')
            ->orderBy('name_key')
            ->get()
            ->map(fn (UtilityProvider $p) => $this->presentProvider($p))
            ->all();
    }

    /** @return array<string, mixed> */
    public function createProvider(string $utility, string $name): array
    {
        $provider = UtilityProvider::onlyTrashed()->where('utility', $utility)->where('name_key', NameKey::of($name))->first()
            ?? new UtilityProvider(['utility' => $utility, 'created_by' => Auth::id()]);
        $provider->name = $name;
        $provider->deleted_at = null;
        $provider->save();

        return $this->presentProvider($provider);
    }

    /** @return array<string, mixed> */
    public function renameProvider(UtilityProvider $provider, string $name): array
    {
        $provider->fill(['name' => $name])->save();

        return $this->presentProvider($provider);
    }

    /** @return array{id: int, utility: string, name: string} */
    public function presentProvider(UtilityProvider $provider): array
    {
        return ['id' => $provider->id, 'utility' => $provider->utility->value, 'name' => $provider->name];
    }

    // ----------------------------------------------------------------- Types

    /**
     * Every type in group then sort order, and the groups.
     *
     * @return array{data: array<int, array<string, mixed>>, groups: array<int, array{id: int, name: string}>}
     */
    public function types(): array
    {
        $groups = EquipmentGroup::query()->orderBy('sort_order')->orderBy('id')->get();
        $position = $groups->pluck('id')->flip();

        $types = EquipmentType::query()->with(['group', 'issues', 'fields'])->withCount('units')->get()
            ->sortBy([
                fn (EquipmentType $a, EquipmentType $b) => $position[$a->equipment_group_id] <=> $position[$b->equipment_group_id],
                fn (EquipmentType $a, EquipmentType $b) => [$a->sort_order, $a->id] <=> [$b->sort_order, $b->id],
            ]);

        return [
            'data' => $types->map(fn (EquipmentType $t) => $this->presentType($t))->values()->all(),
            'groups' => $groups->map(fn (EquipmentGroup $g) => ['id' => $g->id, 'name' => $g->name])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function createType(array $data): array
    {
        $type = DB::transaction(function () use ($data) {
            $type = EquipmentType::onlyTrashed()->where('name_key', NameKey::of($data['name']))->first()
                ?? new EquipmentType(['created_by' => Auth::id()]);
            $type->name = $data['name'];
            $type->deleted_at = null;
            $this->putInGroup($type, $data);
            $type->save();
            $type->issues()->sync($data['issue_ids'] ?? []);
            if (array_key_exists('fields', $data)) {
                $this->setFields($type, $data['fields']);
            }

            return $type;
        });

        return $this->showType($type);
    }

    /**
     * @param  array<string, mixed>  $data  Only the fields being changed.
     * @return array<string, mixed>
     */
    public function updateType(EquipmentType $type, array $data): array
    {
        DB::transaction(function () use ($type, $data) {
            $type->fill(array_intersect_key($data, ['name' => true]));
            $this->putInGroup($type, $data);
            $type->save();
            if (array_key_exists('issue_ids', $data)) {
                $type->issues()->sync($data['issue_ids'] ?? []);
            }
            if (array_key_exists('fields', $data)) {
                $this->setFields($type, $data['fields']);
            }
        });

        return $this->showType($type);
    }

    public function deleteType(EquipmentType $type): void
    {
        if ($type->units()->exists()) {
            throw ValidationException::withMessages(['type' => 'There is equipment of this type, so it cannot be deleted.']);
        }

        $type->delete();
    }

    /** The type's field of this name: the one it has, a removed one brought back, or a new one. */
    public function fieldNamed(EquipmentType $type, string $name): EquipmentTypeField
    {
        $field = $type->fields()->withTrashed()->where('name_key', NameKey::of($name))->reorder()->orderBy('deleted_at')->first()
            ?? $type->fields()->create(['name' => $name, 'created_by' => Auth::id()]);
        if ($field->trashed()) {
            $field->restore();
        }

        return $field;
    }

    /**
     * Replaces the type's fields: one with an id is kept and renamed, one
     * without is added, and any not listed is removed.
     *
     * @param  array<int, array{id?: int|null, name: string}>  $fields
     */
    private function setFields(EquipmentType $type, array $fields): void
    {
        $type->fields()->whereNotIn('id', array_filter(array_column($fields, 'id')))->delete();
        foreach ($fields as $field) {
            isset($field['id'])
                ? $type->fields()->findOrFail($field['id'])->update(['name' => $field['name']])
                : $this->fieldNamed($type, $field['name']);
        }
    }

    /**
     * The group the request names (`group_id`, or `group_name`, which makes the
     * group when there is none of that name). A type that changes group goes to
     * the end of its new one.
     *
     * @param  array<string, mixed>  $data
     */
    private function putInGroup(EquipmentType $type, array $data): void
    {
        $groupId = $data['group_id'] ?? null;

        if ($groupId === null && ($data['group_name'] ?? null) !== null) {
            $groupId = EquipmentGroup::query()->where('name_key', NameKey::of($data['group_name']))->value('id')
                ?? EquipmentGroup::query()->create([
                    'name' => $data['group_name'],
                    'sort_order' => (int) EquipmentGroup::query()->max('sort_order') + 1,
                ])->id;
        }

        if ($groupId === null || (int) $groupId === $type->equipment_group_id) {
            return;
        }

        $type->equipment_group_id = (int) $groupId;
        $type->sort_order = (int) EquipmentType::query()->where('equipment_group_id', $groupId)->max('sort_order') + 1;
    }

    /** @return array<string, mixed> */
    private function showType(EquipmentType $type): array
    {
        return $this->presentType($type->load(['group', 'issues', 'fields'])->loadCount('units'));
    }

    /** @return array<string, mixed> */
    private function presentType(EquipmentType $type): array
    {
        return [
            'id' => $type->id,
            'code' => $type->code,
            'name' => $type->name,
            'group' => ['id' => $type->group->id, 'name' => $type->group->name],
            'issues' => $type->issues->map(fn ($i) => ['id' => $i->id, 'title' => $i->title])->values()->all(),
            'fields' => $type->fields->map(fn (EquipmentTypeField $f) => ['id' => $f->id, 'name' => $f->name])->values()->all(),
            'units_count' => (int) $type->units_count,
        ];
    }
}
