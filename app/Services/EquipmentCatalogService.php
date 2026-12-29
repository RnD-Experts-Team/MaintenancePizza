<?php

namespace App\Services;

use App\Models\EquipmentGroup;
use App\Models\EquipmentType;
use App\Models\EquipmentTypeField;
use App\Models\Utility;
use App\Models\UtilityProvider;
use App\Support\NameKey;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The two catalogs behind the store profile (docs/MAINTENANCE.md §8): utilities
 * with their providers, and equipment types by group with the catalog issues
 * that affect them.
 *
 * Nothing here has a restore route, so adding a deleted name brings that one
 * back (the name is still its own).
 */
class EquipmentCatalogService
{
    // ------------------------------------------------------------- Utilities

    /** @return array<int, array<string, mixed>> every utility in order, with its providers */
    public function utilities(): array
    {
        return Utility::query()->with(['providers' => fn ($q) => $q->withCount('stores')])
            ->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn (Utility $u) => $this->presentUtility($u) + [
                'providers' => $u->providers->map(fn (UtilityProvider $p) => [
                    'id' => $p->id, 'name' => $p->name, 'stores_count' => (int) $p->stores_count,
                ])->all(),
            ])
            ->all();
    }

    /**
     * A deleted utility comes back with its providers and what stores had.
     *
     * @return array{utility: string, label: string}
     */
    public function createUtility(string $name): array
    {
        $utility = Utility::onlyTrashed()->where('name_key', NameKey::of($name))->first()
            ?? new Utility(['code' => $this->utilityCode($name), 'created_by' => Auth::id()]);
        $utility->fill(['name' => $name, 'sort_order' => (int) Utility::query()->max('sort_order') + 1]);
        $utility->deleted_at = null;
        $utility->save();

        return $this->presentUtility($utility);
    }

    /** @return array{utility: string, label: string} */
    public function presentUtility(Utility $utility): array
    {
        return ['utility' => $utility->code, 'label' => $utility->name];
    }

    /** From the name; numbered when that is taken or the name has no Latin letters. */
    private function utilityCode(string $name): string
    {
        $code = Str::limit(Str::slug($name, '_'), 20, '');

        return $code !== '' && ! Utility::withTrashed()->where('code', $code)->exists()
            ? $code
            : 'utility_'.((int) Utility::withTrashed()->max('id') + 1);
    }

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
        return ['id' => $provider->id, 'utility' => $provider->utility, 'name' => $provider->name];
    }

    // ---------------------------------------------------------------- Groups

    public function deleteGroup(EquipmentGroup $group): void
    {
        if ($group->types()->exists()) {
            throw ValidationException::withMessages(['group' => 'There are equipment types in this group, so it cannot be deleted.']);
        }

        $group->delete();
    }

    /** The group of this name: the one there is, a deleted one brought back, or a new one. */
    private function groupNamed(string $name): EquipmentGroup
    {
        $group = EquipmentGroup::withTrashed()->where('name_key', NameKey::of($name))->first()
            ?? new EquipmentGroup(['name' => $name]);
        if (! $group->exists || $group->trashed()) {
            $group->sort_order = (int) EquipmentGroup::query()->max('sort_order') + 1;
            $group->deleted_at = null;
            $group->save();
        }

        return $group;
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
            $groupId = $this->groupNamed($data['group_name'])->id;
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
