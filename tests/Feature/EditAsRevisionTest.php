<?php

namespace Tests\Feature;

use App\Models\Part;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\StorageLocation;
use App\Models\Technician;
use App\Models\TicketIssue;
use App\Models\TripAudit;
use App\Models\TripStop;
use App\Models\TripStopIssue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * Editing a record that used to be fixable only by marking it mistaken and
 * adding a new one: the old row is marked mistaken (so every sum leaves it
 * out), the new one names the row it replaces and who edited it.
 */
class EditAsRevisionTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private Part $part;

    private StorageLocation $shelf;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-10 12:00:00');
        Storage::fake('public');
        $this->fakeAuthServer();
        $this->part = Part::factory()->create(['name' => 'Fan motor', 'track_serials' => false]);
        $this->shelf = StorageLocation::factory()->create(['name' => 'Main shelf']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------- Stock

    /** @return array<string, mixed> */
    private function movement(string $type, string $quantity, ?int $issueId = null): array
    {
        return array_filter([
            'moved_at' => '2026-11-05 09:00:00',
            'type' => $type,
            'ticket_issue_id' => $issueId,
            'lines' => [['part_id' => $this->part->id, 'storage_location_id' => $this->shelf->id, 'quantity' => $quantity, 'unit_cost' => '10']],
        ], fn ($v) => $v !== null);
    }

    private function balance(): string
    {
        return number_format((float) StockBalance::query()
            ->where('part_id', $this->part->id)
            ->where('storage_location_id', $this->shelf->id)
            ->value('quantity'), 2, '.', '');
    }

    public function test_editing_a_movement_replaces_it_and_only_the_new_version_counts(): void
    {
        $issue = TicketIssue::factory()->create();
        $this->postJson('/api/stock-movements', $this->movement('opening_stock', '3'), $this->headers())->assertCreated();
        $used = $this->postJson('/api/stock-movements', $this->movement('used', '3', $issue->id) + ['notes' => [['body' => 'Took them for the walk-in']]], $this->headers())
            ->assertCreated()->json('data');
        $this->assertSame('0.00', $this->balance());

        // Nothing is left on the shelf, yet 2 instead of 3 fits: the 3 come back first.
        $response = $this->postJson("/api/stock-movements/{$used['id']}/edit", $this->movement('used', '2', $issue->id), $this->headers())
            ->assertOk()
            ->assertJsonPath('data.revision_of_id', $used['id'])
            ->assertJsonPath('data.edited_by.name', 'Dana Whitfield')
            ->assertJsonPath('data.mistaken', false)
            ->assertJsonPath('data.notes.0.body', 'Took them for the walk-in')
            ->assertJsonPath('replaced.id', $used['id'])
            ->assertJsonPath('replaced.mistaken', true)
            ->assertJsonPath('replaced.notes', []);
        $revisionId = $response->json('data.id');
        $this->assertSame($revisionId, $response->json('replaced.replaced_by_id'));

        $this->assertSame('1.00', $this->balance());
        $this->assertTrue(StockMovement::query()->where('reverses_stock_movement_id', $used['id'])->exists());

        // The ticket's stock used counts the new version only.
        $this->getJson("/api/stores/{$issue->ticket->store->store_number}/tickets/{$issue->ticket_id}/issues/{$issue->id}", $this->headers())
            ->assertOk()
            ->assertJsonCount(1, 'data.stock_used')
            ->assertJsonPath('data.stock_used.0.movement_id', $revisionId)
            ->assertJsonPath('data.costs.stock_used_value', '20.00');

        // The list shows both, the old one pointing at its replacement.
        $rows = collect($this->getJson('/api/stock-movements', $this->headers())->assertOk()->json('data'))->keyBy('id');
        $this->assertSame($revisionId, $rows[$used['id']]['replaced_by_id']);
        $this->assertSame('Dana Whitfield', $rows[$revisionId]['edited_by']['name']);

        // An edit can be edited again; the replaced one cannot.
        $this->postJson("/api/stock-movements/{$used['id']}/edit", $this->movement('used', '1', $issue->id), $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson("/api/stock-movements/{$revisionId}/edit", $this->movement('used', '1', $issue->id), $this->headers())
            ->assertOk()->assertJsonPath('data.revision_of_id', $revisionId);
        $this->assertSame('2.00', $this->balance());
    }

    public function test_an_edit_still_cannot_take_more_than_is_there(): void
    {
        $this->postJson('/api/stock-movements', $this->movement('opening_stock', '3'), $this->headers())->assertCreated();
        $used = $this->postJson('/api/stock-movements', $this->movement('used', '2'), $this->headers())->assertCreated()->json('data');

        $this->postJson("/api/stock-movements/{$used['id']}/edit", $this->movement('used', '4'), $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('lines.0.quantity');
        $this->assertSame('1.00', $this->balance());
        $this->assertFalse(StockMovement::query()->findOrFail($used['id'])->mistaken);
    }

    public function test_only_movements_recorded_by_hand_can_be_edited(): void
    {
        $opening = $this->postJson('/api/stock-movements', $this->movement('opening_stock', '3'), $this->headers())->assertCreated()->json('data');
        $undo = $this->postJson("/api/stock-movements/{$opening['id']}/mistaken", [], $this->headers())->assertOk()->json('reversal');

        $this->postJson("/api/stock-movements/{$undo['id']}/edit", $this->movement('opening_stock', '1'), $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->postJson("/api/stock-movements/{$opening['id']}/edit", $this->movement('opening_stock', '1'), $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    // ------------------------------------------------------------- Trip stops

    /** @return array{0: array<string, mixed>, 1: TicketIssue, 2: TicketIssue} */
    private function tripWithAStop(): array
    {
        $first = TicketIssue::factory()->create();
        $second = TicketIssue::factory()->create(['ticket_id' => $first->ticket_id]);
        $technician = Technician::factory()->create(['name' => 'Sam Rivera']);

        $trip = $this->postJson('/api/trips', [
            'technician_id' => $technician->id,
            'planned_date' => '2026-11-10',
            'stops' => [['store_id' => $first->ticket->store_id, 'ticket_issue_ids' => [$first->id]]],
        ], $this->headers())->assertCreated()->json('data');

        return [$trip, $first, $second];
    }

    public function test_editing_a_stop_replaces_it_and_keeps_what_already_happened(): void
    {
        [$trip, $first, $second] = $this->tripWithAStop();
        $stopId = $trip['stops'][0]['id'];
        TripStop::query()->whereKey($stopId)->update(['status' => 'arrived', 'arrived_at' => '2026-11-10 09:30:00']);
        TripStopIssue::query()->where('trip_stop_id', $stopId)->update(['task_status' => 'done', 'done_at' => '2026-11-10 10:00:00']);

        $data = $this->postJson("/api/trips/{$trip['id']}/stops/{$stopId}/edit", [
            'store_id' => $first->ticket->store_id,
            'ticket_issue_ids' => [$first->id, $second->id],
            'purpose' => 'inspection',
            'reason' => 'Forgot the second issue',
        ], $this->headers())->assertOk()->json('data');

        $stops = collect($data['stops'])->keyBy('id');
        $old = $stops[$stopId];
        $new = $stops->firstWhere('revision_of_id', $stopId);
        $this->assertTrue($old['mistaken']);
        $this->assertSame($new['id'], $old['replaced_by_id']);
        $this->assertFalse($new['mistaken']);
        $this->assertSame('Dana Whitfield', $new['edited_by']['name']);
        $this->assertSame('arrived', $new['status']);
        $this->assertSame($old['sort_order'], $new['sort_order']);

        $issues = collect($new['issues'])->keyBy('ticket_issue_id');
        $this->assertSame('done', $issues[$first->id]['task_status']);
        $this->assertSame('work', $issues[$first->id]['purpose']);
        $this->assertSame('pending', $issues[$second->id]['task_status']);
        $this->assertSame('inspection', $issues[$second->id]['purpose']);

        $this->assertTrue(TripAudit::query()->where('subject_id', $new['id'])->where('action', 'edited')->where('reason', 'Forgot the second issue')->exists());

        // The replaced stop can no longer be edited.
        $this->postJson("/api/trips/{$trip['id']}/stops/{$stopId}/edit", ['ticket_issue_ids' => [$first->id]], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_a_stop_cannot_be_moved_onto_another_visit_of_the_trip(): void
    {
        [$trip, $first] = $this->tripWithAStop();
        $elsewhere = TicketIssue::factory()->create();
        $trip = $this->postJson("/api/trips/{$trip['id']}/stops", [
            'store_id' => $elsewhere->ticket->store_id,
            'ticket_issue_ids' => [$elsewhere->id],
        ], $this->headers())->assertCreated()->json('data');

        $stopId = collect($trip['stops'])->firstWhere('store.id', $first->ticket->store_id)['id'];
        $this->postJson("/api/trips/{$trip['id']}/stops/{$stopId}/edit", [
            'store_id' => $elsewhere->ticket->store_id,
            'ticket_issue_ids' => [$elsewhere->id],
        ], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('store_id');
        $this->assertFalse(TripStop::query()->findOrFail($stopId)->mistaken);
    }
}
