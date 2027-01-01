<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Category;
use App\Models\EquipmentGroup;
use App\Models\EquipmentType;
use App\Models\Issue;
use App\Models\Payment;
use App\Models\Store;
use App\Models\Technician;
use App\Models\Ticket;
use App\Models\TicketIssue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * GET /api/mos-scorecard/…/export/csv for the week Dec 8-14 2026, read at
 * noon (New York) on Dec 12.
 */
class MosScorecardExportTest extends TestCase
{
    use RefreshDatabase;

    private const RANGE = '?start_date=2026-12-08&end_date=2026-12-14';

    private const KEY = ['X-Secret-Key' => 'test-secret', 'Accept' => 'application/json'];

    private Store $store;

    private Issue $oven;

    private User $mos;

    private User $manager;

    private Technician $ours;

    private Technician $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.x_secret_key' => 'test-secret']);
        $this->travelTo('2026-12-12 17:00:00');

        $this->mos = User::query()->create(['id' => 20, 'name' => 'Mo S', 'email' => 'mos@example.com']);
        $this->manager = User::query()->create(['id' => 21, 'name' => 'Manager', 'email' => 'sm@example.com']);
        $this->store = Store::factory()->create(['store_number' => '03795-00001']);
        $this->oven = Issue::factory()->create(['title' => 'Oven (test)']);
        $this->ours = $this->technician('Ahmad', 'In-house');
        $this->vendor = $this->technician('Bolt Repairs', 'Company');

        // What makes a user the office here: they have recorded a payment.
        $this->payment($this->vendor, '2026-12-01');
    }

    private function technician(string $name, string $category): Technician
    {
        return Technician::factory()->create([
            'name' => $name,
            'category_id' => Category::query()->firstOrCreate(['name' => $category])->id,
        ]);
    }

    private function payment(Technician $technician, string $paidAt, bool $mistaken = false): Payment
    {
        $payment = Payment::query()->create([
            'paid_at' => $paidAt, 'technician_id' => $technician->id, 'method' => 'cash',
            'total' => '50.00', 'mistaken' => $mistaken, 'created_by' => $this->mos->id,
        ]);
        $payment->lines()->create(['type' => 'fixed', 'store_id' => $this->store->id, 'amount' => '50.00', 'sort_order' => 0]);

        return $payment;
    }

    /** @param  array<string, mixed>  $attributes */
    private function issue(string $at, array $attributes = []): TicketIssue
    {
        $issue = TicketIssue::factory()->for(Ticket::factory()->for($this->store))->create(['issue_id' => $this->oven->id]);
        $issue->forceFill($attributes + ['created_at' => $at])->saveQuietly();

        return $issue->refresh();
    }

    private function book(TicketIssue $issue, Technician $technician, string $at): void
    {
        $booking = Assignment::query()->create(['kind' => 'work', 'technician_id' => $technician->id, 'assigned_date' => '2026-12-10']);
        $booking->forceFill(['created_at' => $at, 'created_by' => $this->mos->id])->saveQuietly();
        $booking->ticketIssues()->attach($issue->id);
    }

    private function note(TicketIssue|Ticket $on, User $by, string $at, ?string $type = null): void
    {
        $note = $on->notes()->create(['type' => $type, 'body' => 'Called the vendor']);
        $note->forceFill(['created_by' => $by->id, 'created_at' => $at])->saveQuietly();
    }

    /** @return list<array<string, string>> */
    private function rows(string $dataset, string $query = self::RANGE): array
    {
        $body = $this->get("/api/mos-scorecard/{$dataset}/export/csv{$query}", self::KEY)->assertOk()->streamedContent();
        $lines = array_map(fn ($l) => str_getcsv($l, ',', '"', ''), explode("\n", trim($body)));
        $headers = array_shift($lines);

        return array_map(fn ($l) => array_combine($headers, $l), $lines);
    }

    public function test_every_export_needs_the_secret_and_the_ranged_ones_a_range(): void
    {
        foreach (['issues', 'daily-updates', 'payments', 'coverage'] as $dataset) {
            $this->getJson("/api/mos-scorecard/{$dataset}/export/csv".self::RANGE)->assertUnauthorized();
        }
        foreach (['issues', 'daily-updates', 'payments'] as $dataset) {
            $this->getJson("/api/mos-scorecard/{$dataset}/export/csv", self::KEY)->assertUnprocessable();
        }
    }

    public function test_issues_carry_store_days_closing_facts_and_the_first_booking(): void
    {
        $this->ours->coverageStores()->attach($this->store->id);
        $this->ours->abilities()->create(['issue_id' => $this->oven->id]);

        // Midnight in New York is 05:00 UTC; 03:00 UTC on the 10th is still the 9th there.
        $closed = $this->issue('2026-12-08 15:00:00', [
            'status' => 'closed', 'resolution' => 'repaired', 'work_performed' => 'New igniter',
            'target_completion_at' => '2026-12-09 05:00:00', 'closed_at' => '2026-12-10 03:00:00',
        ]);
        $this->note($closed, $this->mos, '2026-12-10 03:00:00', 'final_notes');
        $closed->statusChanges()->create(['from_status' => 'work_done', 'to_status' => 'closed'])->forceFill(['created_by' => $this->mos->id])->save();
        $this->book($closed, $this->vendor, '2026-12-08 16:00:00');
        $this->book($closed, $this->ours, '2026-12-09 16:00:00');
        $line = $this->payment($this->vendor, '2026-12-10')->lines()->sole();
        $line->ticketIssues()->attach($closed->id);

        $open = $this->issue('2026-11-01 15:00:00');
        $this->issue('2026-11-01 15:00:00', ['status' => 'closed', 'resolution' => 'repaired', 'closed_at' => '2026-11-20 15:00:00']);
        $this->issue('2026-11-01 15:00:00')->ticket->delete();

        $rows = $this->rows('issues');

        $this->assertEqualsCanonicalizing([(string) $closed->id, (string) $open->id], array_column($rows, 'Issue Row ID'));
        $row = collect($rows)->firstWhere('Issue Row ID', (string) $closed->id);
        $this->assertSame('03795-00001', $row['Store']);
        $this->assertSame('2026-12-09', $row['Target Date']);
        $this->assertSame('2026-12-09', $row['Finished Date']);
        $this->assertSame('Mo S', $row['Finished By']);
        $this->assertSame(['1', '1', '1'], [$row['Closing Note'], $row['Work Notes'], $row['Cost Recorded']]);
        $this->assertSame(['2026-12-08', 'Bolt Repairs', '0', '1'], [
            $row['First Booked Date'], $row['First Booked Technician'], $row['First Booked In-House'], $row['In-House Available'],
        ]);

        $row = collect($rows)->firstWhere('Issue Row ID', (string) $open->id);
        $this->assertSame(['', '', '0', ''], [$row['Finished Date'], $row['Target Date'], $row['Closing Note'], $row['First Booked In-House']]);
    }

    public function test_daily_updates_count_whole_open_days_and_only_the_office(): void
    {
        $issue = $this->issue('2026-12-08 15:00:00');
        $this->note($issue, $this->mos, '2026-12-10 15:00:00');
        $this->note($issue->ticket, $this->mos, '2026-12-11 15:00:00');
        $this->note($issue, $this->manager, '2026-12-09 15:00:00');
        $this->issue('2026-12-07 15:00:00', ['status' => 'closed', 'resolution' => 'repaired', 'closed_at' => '2026-12-09 15:00:00']);

        $rows = $this->rows('daily-updates');

        // Not the 8th (submitted), not the 12th (today); the closed one only on the 8th.
        $this->assertSame(
            ['2026-12-09' => '0', '2026-12-10' => '1', '2026-12-11' => '1'],
            collect($rows)->where('Issue Row ID', (string) $issue->id)->pluck('Updated', 'Date')->all(),
        );
        $this->assertSame(['2026-12-08'], collect($rows)->where('Issue Row ID', '!=', (string) $issue->id)->pluck('Date')->values()->all());
    }

    public function test_payments_say_who_was_paid_and_whether_the_invoice_is_there(): void
    {
        $good = $this->payment($this->vendor, '2026-12-09');
        $good->attachments()->create(['path' => 'x.pdf', 'original_name' => 'x.pdf', 'mime_type' => 'application/pdf', 'size' => 1]);
        $undone = $this->payment($this->vendor, '2026-12-14', mistaken: true);
        $own = $this->payment($this->ours, '2026-12-08');

        $rows = collect($this->rows('payments'))->keyBy('Payment ID');

        $this->assertEqualsCanonicalizing([$good->id, $undone->id, $own->id], $rows->keys()->all());
        $this->assertSame(['1', '1', '0', '03795-00001'], [$rows[$good->id]['Outside Vendor'], $rows[$good->id]['Invoice Attached'], $rows[$good->id]['Mistaken'], $rows[$good->id]['Stores']]);
        $this->assertSame(['0', '1'], [$rows[$undone->id]['Invoice Attached'], $rows[$undone->id]['Mistaken']]);
        $this->assertSame('0', $rows[$own->id]['Outside Vendor']);
    }

    public function test_coverage_lists_each_contact_once_per_group_and_empty_groups(): void
    {
        $cooking = EquipmentGroup::query()->where('name', 'Cooking & Holding')->sole();
        $type = EquipmentType::query()->create(['name' => 'Test oven', 'code' => 'test-oven', 'equipment_group_id' => $cooking->id]);
        $type->issues()->attach($this->oven->id);
        $roof = Issue::factory()->create(['title' => 'Roof (test)']);
        $this->vendor->abilities()->create(['issue_id' => $this->oven->id]);
        $this->vendor->abilities()->create(['issue_id' => $roof->id]);

        $rows = collect($this->rows('coverage', ''));

        $this->assertSame(EquipmentGroup::query()->orderBy('sort_order')->orderBy('id')->pluck('name')->all(), $rows->pluck('Category')->unique()->values()->all());
        $this->assertSame(['Cooking & Holding', 'Other'], $rows->where('Technician', 'Bolt Repairs')->pluck('Category')->values()->all());
        $this->assertSame('', $rows->firstWhere('Category', 'Security')['Technician ID']);
    }
}
