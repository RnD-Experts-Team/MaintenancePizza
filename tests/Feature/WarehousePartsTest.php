<?php

namespace Tests\Feature;

use App\Models\Part;
use App\Models\PartCategory;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\StorageLocation;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/** How the warehouse finds a part, and loading its own list (docs/MAINTENANCE.md §1 "Parts"). */
class WarehousePartsTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private StorageLocation $location;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->fakeAuthServer();
        $this->location = StorageLocation::factory()->create(['name' => 'Warehouse']);
    }

    public function test_a_part_is_added_with_its_shelf_and_count_in_one_go(): void
    {
        $ovens = PartCategory::query()->create(['name' => 'Ovens', 'name_ar' => 'أفران']);
        $level = $this->location->placeLevels()->forceCreate(['name' => 'Shelf']);
        $shelf = $level->placeValues()->forceCreate(['value' => '5B']);

        $id = $this->postJson('/api/parts', [
            'name' => 'Igniter', 'name_ar' => 'مشعل', 'code' => '0188', 'part_category_id' => $ovens->id, 'condition' => 'used',
            'opening' => ['storage_location_id' => $this->location->id, 'quantity' => 3, 'place_value_ids' => [$shelf->id]],
        ], $this->headers())
            ->assertCreated()
            ->assertJsonPath('data.category.name_ar', 'أفران')
            ->assertJsonPath('data.condition', 'used')
            ->json('data.id');

        $this->getJson('/api/stock-balances?group_by=part', $this->headers())
            ->assertJsonPath('data.0.part.code', '0188')
            ->assertJsonPath('data.0.quantity', '3.00')
            ->assertJsonPath('data.0.locations.0.place.0.value', '5B');
        $this->assertSame('3.00', Part::query()->findOrFail($id)->onHand());

        // The next one is numbered after it; a number is used once.
        $this->postJson('/api/parts', ['name' => 'Belt'], $this->headers())->assertCreated()->assertJsonPath('data.code', '0189');
        $this->postJson('/api/parts', ['name' => 'Fan', 'code' => '0188'], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    public function test_a_refused_shelf_leaves_no_part_behind(): void
    {
        $elsewhere = StorageLocation::factory()->create()->placeLevels()->forceCreate(['name' => 'Shelf'])->placeValues()->forceCreate(['value' => '1A']);

        $this->postJson('/api/parts', [
            'name' => 'Igniter', 'opening' => ['storage_location_id' => $this->location->id, 'quantity' => 3, 'place_value_ids' => [$elsewhere->id]],
        ], $this->headers())->assertUnprocessable();

        $this->assertSame(0, Part::query()->count());
        $this->assertSame(0, StockMovement::query()->count());
    }

    public function test_parts_are_not_numbered_until_one_is(): void
    {
        $this->postJson('/api/parts', ['name' => 'Belt'], $this->headers())->assertCreated()->assertJsonPath('data.code', null);
    }

    public function test_categories_add_up_and_filter_the_stock(): void
    {
        $ovens = PartCategory::query()->create(['name' => 'Ovens']);
        $in = Part::factory()->create(['part_category_id' => $ovens->id]);
        $out = Part::factory()->create();
        app(StockService::class)->recordOpening($in->id, $this->location->id, '4');
        app(StockService::class)->recordOpening($out->id, $this->location->id, '6');

        $this->getJson('/api/part-categories', $this->headers())->assertOk()
            ->assertJsonPath('data.0.parts_count', 1)->assertJsonPath('data.0.on_hand', '4.00')
            ->assertJsonPath('uncategorized', ['parts_count' => 1, 'on_hand' => '6.00']);

        $ids = fn (string $query) => array_column($this->getJson("/api/stock-balances?{$query}", $this->headers())->assertOk()->json('data'), 'part_id');
        $this->assertSame([$in->id], $ids("group_by=part&part_category_ids[]={$ovens->id}"));
        $this->assertSame([$out->id], $ids('group_by=part&part_category_ids[]=none'));
        $this->assertSame([$in->id], $ids("part_category_ids[]={$ovens->id}"));

        $this->deleteJson("/api/part-categories/{$ovens->id}", [], $this->headers())->assertUnprocessable();
        $this->patchJson("/api/part-categories/{$ovens->id}", ['name' => 'Pizza ovens'], $this->headers())->assertJsonPath('data.name', 'Pizza ovens');
        $in->update(['part_category_id' => null]);
        $this->deleteJson("/api/part-categories/{$ovens->id}", [], $this->headers())->assertNoContent();
    }

    public function test_the_search_finds_the_number_and_the_arabic_name(): void
    {
        $part = Part::factory()->create(['code' => '0188', 'name_ar' => 'مفصلة باب']);
        Part::factory()->create();

        foreach (['0188', 'مفصلة'] as $search) {
            $this->getJson('/api/parts?search='.urlencode($search), $this->headers())->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $part->id);
        }
    }

    public function test_the_warehouse_list_is_loaded_once(): void
    {
        $user = User::factory()->create();
        $known = Part::factory()->create(['name' => 'Door gasket', 'brand' => 'Cres Cor']);
        $folder = $this->plan([
            $this->row('0001', 'Igniter', ['quantity' => 3, 'shelf' => '5B', 'photos' => ['0001-1.jpg'], 'notes' => ['Condition: good']]),
            $this->row('0002', 'door  gasket', ['quantity' => 2, 'shelf' => '5B']),
            $this->row('0003', 'Fan', ['quantity' => 0]),
        ]);
        $run = fn (array $more = []) => $this->artisan('maintenance:import-warehouse', ['folder' => $folder, '--user' => $user->id, '--location' => 'Warehouse'] + $more)->assertSuccessful()->run();

        $run(['--dry-run' => true]);
        $this->assertSame(1, Part::query()->count());
        $this->assertSame([], Storage::disk('public')->allFiles());

        $run();
        $run();

        $igniter = Part::query()->where('code', '0001')->firstOrFail();
        $this->assertSame(3, Part::query()->count());
        $this->assertSame('3.00', $igniter->onHand());
        $this->assertSame('Condition: good', $igniter->notes()->sole()->body);
        $this->assertSame(1, $igniter->attachments()->count());
        $this->assertSame('5B', StockBalance::query()->where('part_id', $igniter->id)->sole()->places()->sole()->placeValue->value);

        // Known by name: it takes the number, keeps what it had, and is counted once.
        $this->assertSame(['0002', 'Cres Cor', '2.00'], [$known->fresh()->code, $known->fresh()->brand, $known->onHand()]);
        $this->assertSame(2, StockMovement::query()->count());

        File::deleteDirectory($folder);
    }

    /** @return array<string, mixed> */
    private function row(string $code, string $name, array $with): array
    {
        return $with + ['code' => $code, 'name' => $name, 'name_ar' => null, 'category' => 'Ovens', 'category_ar' => null, 'condition' => 'new', 'model' => null, 'description' => null, 'quantity' => 0, 'shelf' => null, 'notes' => [], 'photos' => []];
    }

    /** @param  list<array<string, mixed>>  $parts */
    private function plan(array $parts): string
    {
        $folder = sys_get_temp_dir().'/warehouse-'.uniqid();
        File::makeDirectory("{$folder}/photos", recursive: true);
        File::put("{$folder}/plan.json", json_encode(['parts' => $parts]));
        File::put("{$folder}/photos/0001-1.jpg", UploadedFile::fake()->image('p.jpg')->getContent());

        return $folder;
    }
}
