<?php

namespace Tests\Feature;

use App\Enums\StockMovementType;
use App\Models\Part;
use App\Models\PartUnit;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\StorageLocation;
use App\Models\Technician;
use App\Models\TicketIssue;
use App\Models\User;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/** Our technicians record stock signed in: always as themselves, always as of now (docs/MAINTENANCE.md §5). */
class TechnicianStockTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private User $user;

    private Technician $sam;

    private Technician $other;

    private Part $part;

    private StorageLocation $shelf;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-02 08:00:00');
        $this->user = $this->fakeAuthServer();
        $this->sam = Technician::factory()->create(['name' => 'Sam Rivera']);
        $this->sam->forceFill(['user_id' => $this->user->id])->save();
        $this->other = Technician::factory()->create(['name' => 'Omar']);
        $this->part = Part::factory()->create();
        $this->shelf = StorageLocation::factory()->create();
        app(StockService::class)->recordOpening($this->part->id, $this->shelf->id, '10');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_technician_records_as_himself_and_as_of_now_whatever_he_sends(): void
    {
        $id = $this->record()
            ->assertCreated()
            ->assertJsonPath('data.technician', ['id' => $this->sam->id, 'name' => 'Sam Rivera', 'user_id' => $this->user->id])
            ->assertJsonPath('data.created_by', $this->user->id)
            ->json('data.id');

        $this->assertSame('2026-11-02 08:00:00', StockMovement::findOrFail($id)->moved_at->toDateTimeString());
    }

    public function test_the_office_still_says_who_did_it_and_when(): void
    {
        $this->actAs(User::factory()->create());

        $id = $this->record()->assertCreated()->assertJsonPath('data.technician.id', $this->other->id)->json('data.id');

        $this->assertSame('2026-10-20 09:00:00', StockMovement::findOrFail($id)->moved_at->toDateTimeString());
    }

    public function test_the_history_filters_by_who_did_it_without_the_undo(): void
    {
        $mine = $this->record()->json('data.id');
        $this->postJson("/api/stock-movements/{$mine}/mistaken", [], $this->headers())->assertOk();
        $this->actAs(User::factory()->create());
        $this->record()->assertCreated();

        $this->getJson("/api/stock-movements?done_by_technician_ids[]={$this->sam->id}", $this->headers())
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $mine);
    }

    public function test_parts_he_takes_are_with_him_until_he_uses_them_or_brings_them_back(): void
    {
        $issue = TicketIssue::factory()->create();
        $this->send('taken', $this->shelf->id, 4)->assertCreated()->assertJsonPath('data.technician.id', $this->sam->id);
        $this->assertSame(['6.00', '4.00'], $this->onHand());

        $carried = StorageLocation::firstWhere('technician_id', $this->sam->id);
        $this->send('used', $carried->id, 1, ['ticket_issue_id' => $issue->id])->assertCreated();
        $this->send('brought_back', $this->shelf->id, 2)->assertCreated();
        $this->assertSame(['8.00', '1.00'], $this->onHand());

        $this->getJson('/api/stock-held', $this->headers())->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.technician.name', 'Sam Rivera')
            ->assertJsonPath('data.0.items.0.part.id', $this->part->id)
            ->assertJsonPath('data.0.items.0.quantity', '1.00');

        // He cannot bring back or use more than he has.
        $this->send('brought_back', $this->shelf->id, 2)->assertUnprocessable()->assertJsonValidationErrors('lines.0.quantity');
        $this->send('used', $carried->id, 2, ['ticket_issue_id' => $issue->id])->assertUnprocessable()->assertJsonValidationErrors('lines.0.quantity');

        // What he carries is not a place to pick.
        $this->getJson('/api/storage-locations', $this->headers())->assertJsonPath('total', 1);
        $this->send('opening_stock', $carried->id, 1)->assertUnprocessable()->assertJsonValidationErrors('lines.0.storage_location_id');
    }

    public function test_a_technician_cannot_use_what_somebody_else_has(): void
    {
        $office = User::factory()->create();
        $this->actAs($office);
        $this->send('taken', $this->shelf->id, 1)->assertUnprocessable()->assertJsonValidationErrors('technician_id');
        $this->send('taken', $this->shelf->id, 1, ['technician_id' => $this->other->id])->assertCreated();
        $carried = StorageLocation::firstWhere('technician_id', $this->other->id);

        $this->actAs($this->user);
        $this->send('damaged_lost', $carried->id, 1)->assertUnprocessable()->assertJsonValidationErrors('lines.0.storage_location_id');
        $this->actAs($office);
        $this->send('damaged_lost', $carried->id, 1, ['technician_id' => $this->other->id])->assertCreated();
    }

    public function test_a_serial_goes_with_him_and_undoing_puts_it_back(): void
    {
        $part = Part::factory()->create(['track_serials' => true]);
        $this->send('opening_stock', $this->shelf->id, 1, [], $part, ['A1'])->assertCreated();
        $id = $this->send('taken', $this->shelf->id, 1, [], $part, ['A1'])->assertCreated()->json('data.id');
        $carried = StorageLocation::firstWhere('technician_id', $this->sam->id);
        $unit = PartUnit::firstWhere('serial_number', 'A1');
        $this->assertSame($carried->id, $unit->storage_location_id);
        $this->getJson('/api/stock-held', $this->headers())->assertJsonPath('data.0.items.0.serials', ['A1']);

        $this->postJson("/api/stock-movements/{$id}/mistaken", [], $this->headers())->assertOk();
        $this->assertSame($this->shelf->id, $unit->refresh()->storage_location_id);
        $this->getJson('/api/stock-held', $this->headers())->assertJsonPath('data.0.items', []);
    }

    public function test_the_office_corrects_how_many_he_took(): void
    {
        $id = $this->send('taken', $this->shelf->id, 4)->json('data.id');
        $this->actAs(User::factory()->create());

        $this->postJson("/api/stock-movements/{$id}/edit", $this->body('taken', $this->shelf->id, 9, ['technician_id' => $this->sam->id]), $this->headers())->assertOk();

        $this->assertSame(['1.00', '9.00'], $this->onHand());
    }

    /** @return array<int, string> on the shelf, with Sam */
    private function onHand(): array
    {
        $at = fn (int $location) => StockBalance::query()->where('part_id', $this->part->id)->where('storage_location_id', $location)->firstOrFail()->quantity;

        return [$at($this->shelf->id), $at(StorageLocation::firstWhere('technician_id', $this->sam->id)->id)];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<int, string>  $serials
     */
    private function send(string $type, int $location, int $quantity, array $extra = [], ?Part $part = null, array $serials = []): TestResponse
    {
        return $this->postJson('/api/stock-movements', $this->body($type, $location, $quantity, $extra, $part, $serials), $this->headers());
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<int, string>  $serials
     * @return array<string, mixed>
     */
    private function body(string $type, int $location, int $quantity, array $extra = [], ?Part $part = null, array $serials = []): array
    {
        $line = ['part_id' => ($part ?? $this->part)->id, 'storage_location_id' => $location, 'quantity' => $quantity];

        return ['moved_at' => now()->toDateTimeString(), 'type' => $type, 'lines' => [$line + ($serials ? ['serials' => $serials] : [])], ...$extra];
    }

    public function test_the_ticket_picker_finds_a_ticket_by_its_store(): void
    {
        $issue = TicketIssue::factory()->create();
        TicketIssue::factory()->create();
        $number = $issue->ticket->store->store_number;

        $this->getJson('/api/ticket-issues?search='.urlencode($number), $this->headers())
            ->assertOk()
            ->assertJsonFragment(['id' => $issue->id, 'ticket_id' => $issue->ticket_id])
            ->assertJsonCount(1, 'data');
    }

    private function record(): TestResponse
    {
        return $this->postJson('/api/stock-movements', [
            'moved_at' => '2026-10-20 09:00:00',
            'type' => StockMovementType::DamagedLost->value,
            'technician_id' => $this->other->id,
            'lines' => [['part_id' => $this->part->id, 'storage_location_id' => $this->shelf->id, 'quantity' => 1]],
        ], $this->headers());
    }
}
