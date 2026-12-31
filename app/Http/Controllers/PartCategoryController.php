<?php

namespace App\Http\Controllers;

use App\Http\Requests\PartCategoryRequest;
use App\Models\Part;
use App\Models\PartCategory;
use App\Models\StockBalance;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * GET/POST/PATCH/DELETE /api/part-categories -- what parts are used for, with
 * how many parts and pieces each one holds. A category some part is in
 * (deleted parts included) is refused on delete.
 */
class PartCategoryController extends Controller
{
    /**
     * `uncategorized` counts the parts nobody has put in a category, so the
     * rows and it always add up to the whole storage.
     */
    public function index(): array
    {
        $parts = Part::query()->toBase()
            ->selectRaw('part_category_id, COUNT(*) as parts')
            ->groupBy('part_category_id')
            ->pluck('parts', 'part_category_id');
        $onHand = StockBalance::query()->toBase()
            ->join('parts', 'parts.id', '=', 'stock_balances.part_id')
            ->whereNull('parts.deleted_at')
            ->selectRaw('parts.part_category_id as category_id, SUM(stock_balances.quantity) as quantity')
            ->groupBy('parts.part_category_id')
            ->pluck('quantity', 'category_id');

        // A null group comes back under the key ''.
        $counts = fn (int|string $key) => [
            'parts_count' => (int) ($parts[$key] ?? 0),
            'on_hand' => number_format((float) ($onHand[$key] ?? 0), 2, '.', ''),
        ];

        return [
            'data' => PartCategory::query()->orderBy('name')->get()
                ->map(fn (PartCategory $c) => $this->present($c) + $counts($c->id))->all(),
            'uncategorized' => $counts(''),
        ];
    }

    public function store(PartCategoryRequest $request)
    {
        $category = new PartCategory($request->validated());
        $category->created_by = $request->user()?->id;
        $category->save();

        return response()->json(['data' => $this->present($category)], 201);
    }

    public function update(PartCategoryRequest $request, PartCategory $partCategory): array
    {
        $partCategory->fill($request->validated())->save();

        return ['data' => $this->present($partCategory)];
    }

    public function destroy(PartCategory $partCategory): Response
    {
        $used = $partCategory->parts()->withTrashed()->count();
        if ($used > 0) {
            throw ValidationException::withMessages([
                'part_category' => "{$used} part(s) are in {$partCategory->name}, so it can't be deleted. Rename it instead.",
            ]);
        }

        $partCategory->delete();

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function present(PartCategory $category): array
    {
        return [
            'id' => $category->id,
            'name' => $category->name,
            'name_ar' => $category->name_ar,
        ];
    }
}
