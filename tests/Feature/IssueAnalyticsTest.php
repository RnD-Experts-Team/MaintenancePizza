<?php

namespace Tests\Feature;

use App\Models\Issue;
use App\Models\Part;
use App\Models\StorageLocation;
use App\Models\Store;
use App\Models\Technician;
use App\Models\Ticket;
use App\Models\TicketIssue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * GET maintenance-analytics/issues (docs §6): the issues reported in a range,
 * how fast they were fixed and everything they cost (payment lines shared
 * between their issues, uncovered inspection fees, parts used from storage),
 * mistaken payments and movements out, refunds netting.
 */
class IssueAnalyticsTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private Store $a;

    private Store $b;

    private Issue $oven;

    private Issue $fryer;

    private Part $motor;

    private TicketIssue $ti1;

    private TicketIssue $ti2;

    private TicketIssue $ti3;

    private const OCTOBER = ['from' => '2026-10-01', 'to' => '2026-10-31'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeAuthServer();

        $this->a = Store::factory()->create(['store_number' => '03795-00001']);
        $this->b = Store::factory()->create(['store_number' => '03795-00002']);
        $this->oven = Issue::factory()->create(['title' => 'Oven']);
        $this->fryer = Issue::factory()->create(['title' => 'Fryer']);
        $this->motor = Part::factory()->create(['name' => 'Fan motor', 'track_serials' => false]);
        $technician = Technician::factory()->create();
        $shelf = StorageLocation::factory()->create();

        // ti1: oven at A, closed after 4 days. ti2: oven at A, still open. ti3: fryer at B, cancelled.
        $this->ti1 = $this->issueAt($this->a, $this->oven, '2026-10-02 09:00:00', 'closed', '2026-10-06 09:00:00', 'repaired');
        $this->ti2 = $this->issueAt($this->a, $this->oven, '2026-10-10 09:00:00', 'scheduled');
        $this->ti3 = $this->issueAt($this->b, $this->fryer, '2026-10-15 09:00:00', 'cancelled');
        // Out: reported in September, and an issue of a deleted ticket.
        $this->issueAt($this->a, $this->oven, '2026-09-20 09:00:00', 'new');
        $this->issueAt($this->b, $this->fryer, '2026-10-20 09:00:00', 'new')->ticket->delete();

        $tech = ['technician_id' => $technician->id];
        // Paid in November: still the cost of an issue reported in October.
        [$hourly, [$hourlyLine]] = $this->pay($tech + ['paid_at' => '2026-11-05'], [
            ['type' => 'hourly', 'store_id' => $this->a->id, 'amount' => '100.00', 'issues' => [$this->ti1->id]],
        ]);
        // 40 of it came back: nets ti1's labor.
        $this->pay($tech + ['paid_at' => '2026-11-06', 'kind' => 'refund', 'refund_of_payment_id' => $hourly], [
            ['type' => 'hourly', 'store_id' => $this->a->id, 'amount' => '-40.00', 'refund_of_line_id' => $hourlyLine, 'issues' => [$this->ti1->id]],
        ]);
        // 300 fixed shared by ti1 and ti2: 150 each, never 300 twice.
        $this->pay($tech + ['paid_at' => '2026-10-12'], [
            ['type' => 'fixed', 'store_id' => $this->a->id, 'amount' => '300.00', 'issues' => [$this->ti1->id, $this->ti2->id]],
            ['type' => 'parts', 'store_id' => $this->a->id, 'amount' => '80.00', 'part_id' => $this->motor->id, 'quantity' => 2, 'unit_cost' => 40, 'issues' => [$this->ti2->id]],
        ]);
        // A mistaken payment counts for nothing.
        $this->pay($tech + ['paid_at' => '2026-10-12', 'mistaken' => true], [
            ['type' => 'fixed', 'store_id' => $this->a->id, 'amount' => '999.00', 'issues' => [$this->ti1->id]],
        ]);

        // ti1: a 25 fee nobody paid yet (counts); ti3: a 30 fee paid by an inspection line (counted once).
        DB::table('issue_inspections')->insert(['ticket_issue_id' => $this->ti1->id, 'status' => 'done', 'inspection_fee' => 25, 'created_at' => now(), 'updated_at' => now()]);
        $paidFee = DB::table('issue_inspections')->insertGetId(['ticket_issue_id' => $this->ti3->id, 'status' => 'done', 'inspection_fee' => 30, 'created_at' => now(), 'updated_at' => now()]);
        $this->pay($tech + ['paid_at' => '2026-10-16'], [
            ['type' => 'inspection', 'store_id' => $this->b->id, 'amount' => '30.00', 'issue_inspection_id' => $paidFee, 'issues' => [$this->ti3->id]],
        ]);

        // ti2: 1 motor used from storage at 10 (the mistaken 5 are out).
        $this->used($shelf, $this->ti2, 1, false);
        $this->used($shelf, $this->ti2, 5, true);
    }

    private function issueAt(Store $store, Issue $issue, string $at, string $status, ?string $closedAt = null, ?string $resolution = null): TicketIssue
    {
        $ticket = Ticket::factory()->for($store)->create();
        $row = TicketIssue::factory()->for($ticket)->create(['issue_id' => $issue->id, 'other_title' => null, 'status' => $status]);
        DB::table('ticket_issues')->where('id', $row->id)->update(['created_at' => $at, 'closed_at' => $closedAt, 'resolution' => $resolution, 'priority' => 'high', 'impact' => 'slowed']);

        return $row->refresh();
    }

    /** @return array{0: int, 1: list<int>} */
    private function pay(array $payment, array $lines): array
    {
        $paymentId = DB::table('payments')->insertGetId($payment + [
            'total' => collect($lines)->sum(fn ($l) => (float) $l['amount']),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $ids = [];
        foreach ($lines as $i => $line) {
            $issues = $line['issues'] ?? [];
            unset($line['issues']);
            $ids[] = $lineId = DB::table('payment_lines')->insertGetId($line + [
                'payment_id' => $paymentId, 'sort_order' => $i, 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($issues as $issueId) {
                DB::table('payment_line_ticket_issue')->insert(['payment_line_id' => $lineId, 'ticket_issue_id' => $issueId]);
            }
        }

        return [$paymentId, $ids];
    }

    private function used(StorageLocation $shelf, TicketIssue $issue, int $quantity, bool $mistaken): void
    {
        $movement = DB::table('stock_movements')->insertGetId([
            'moved_at' => '2026-10-11 10:00:00', 'type' => 'used', 'ticket_issue_id' => $issue->id,
            'mistaken' => $mistaken, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('stock_movement_lines')->insert([
            'stock_movement_id' => $movement, 'part_id' => $this->motor->id, 'storage_location_id' => $shelf->id,
            'quantity' => $quantity, 'direction' => -1, 'unit_cost' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function report(array $query = []): array
    {
        return $this->getJson('/api/maintenance-analytics/issues?'.http_build_query(self::OCTOBER + $query), $this->headers())
            ->assertOk()->json('data');
    }

    public function test_totals_count_the_issues_reported_in_the_range_and_everything_they_cost(): void
    {
        $data = $this->report();

        $this->assertSame([
            'reported' => 3, 'tickets' => 3, 'stores' => 2, 'issue_types' => 2,
            'open' => 1, 'closed' => 1, 'cancelled' => 1,
            'avg_days_to_close' => 4, 'median_days_to_close' => 4,
            // ti1 60 + 150 + 25 fee, ti2 150 + 80 + 10 used, ti3 30.
            'cost_total' => '505.00', 'cost_per_issue' => '168.33',
            'parts_value' => '90.00', 'parts_quantity' => '3',
            'repeat_pairs' => 1,
        ], $data['totals']);
        $this->assertSame(['labor' => '60.00', 'inspection' => '55.00', 'parts' => '80.00', 'gas' => '0.00', 'fixed' => '300.00', 'other' => '0.00', 'stock_used' => '10.00', 'total' => '505.00'], $data['cost_by_type']);
    }

    public function test_by_issue_by_store_and_the_store_issue_grid(): void
    {
        $data = $this->report();

        $oven = $data['by_issue'][0];
        $this->assertSame(['Oven', 2, 1, 1, 0, '475.00', '237.50'], [$oven['title'], $oven['reported'], $oven['open'], $oven['closed'], $oven['cancelled'], $oven['cost']['total'], $oven['cost_per_report']]);
        $this->assertSame([['store' => '03795-00001', 'count' => 2]], $oven['repeat_stores']);
        $this->assertSame(['Fryer', 1, '30.00'], [$data['by_issue'][1]['title'], $data['by_issue'][1]['reported'], $data['by_issue'][1]['cost']['total']]);

        $this->assertSame(['03795-00001', 2, '475.00', 'Oven', 2], [$data['by_store'][0]['store'], $data['by_store'][0]['reported'], $data['by_store'][0]['cost_total'], $data['by_store'][0]['top_issue']['title'], $data['by_store'][0]['top_issue']['count']]);
        $this->assertCount(2, $data['matrix']);
        $this->assertSame(['store' => '03795-00001', 'issue_id' => $this->oven->id, 'title' => 'Oven', 'count' => 2, 'cost' => '475.00'], $data['matrix'][0]);
    }

    public function test_trend_breakdowns_and_parts(): void
    {
        $data = $this->report();

        $this->assertSame('week', $data['range']['trend_by']);
        $this->assertSame(['period' => '2026-09-28', 'reported' => 1, 'closed' => 0], $data['trend'][0]);
        $this->assertSame(['period' => '2026-10-05', 'reported' => 1, 'closed' => 1], $data['trend'][1]);
        $this->assertSame(3, array_sum(array_column($data['trend'], 'reported')));

        $status = collect($data['by_status'])->pluck('count', 'value')->all();
        $this->assertSame(['scheduled' => 1, 'closed' => 1, 'cancelled' => 1], $status);
        $this->assertSame([['value' => 'repaired', 'label' => 'Repaired', 'count' => 1]], $data['by_resolution']);
        $this->assertSame(3, collect($data['by_priority'])->firstWhere('value', 'high')['count']);

        $this->assertSame([[
            'part_id' => $this->motor->id, 'name' => 'Fan motor', 'quantity' => '3', 'value' => '90.00',
            'ticket_issues' => 1, 'issue_types' => 1, 'top_issue' => ['issue_id' => $this->oven->id, 'title' => 'Oven'],
        ]], $data['parts']);
    }

    public function test_store_and_issue_filters(): void
    {
        $atB = $this->report(['stores' => ['03795-00002']]);
        $this->assertSame([1, '30.00'], [$atB['totals']['reported'], $atB['totals']['cost_total']]);

        $ovens = $this->report(['issue_ids' => [$this->oven->id]]);
        $this->assertSame([2, '475.00'], [$ovens['totals']['reported'], $ovens['totals']['cost_total']]);
        $this->assertSame('3', $ovens['parts'][0]['quantity']);

        $this->getJson('/api/maintenance-analytics/issues?from=2026-10-31&to=2026-10-01', $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('to');
    }

    public function test_a_long_range_trends_by_month_and_an_empty_one_is_all_zeros(): void
    {
        $year = $this->getJson('/api/maintenance-analytics/issues?from=2026-01-01&to=2026-12-31', $this->headers())->assertOk()->json('data');
        $this->assertSame('month', $year['range']['trend_by']);
        $this->assertCount(12, $year['trend']);
        $this->assertSame(['period' => '2026-10', 'reported' => 3, 'closed' => 1], $year['trend'][9]);

        $empty = $this->getJson('/api/maintenance-analytics/issues?from=2025-01-01&to=2025-01-31', $this->headers())->assertOk()->json('data');
        $this->assertSame(0, $empty['totals']['reported']);
        $this->assertNull($empty['totals']['cost_per_issue']);
        $this->assertSame([], $empty['by_issue']);
        $this->assertSame([], $empty['parts']);
    }
}
