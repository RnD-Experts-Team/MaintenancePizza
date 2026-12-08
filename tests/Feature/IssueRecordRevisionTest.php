<?php

namespace Tests\Feature;

use App\Enums\IssueStatus;
use App\Models\Assignment;
use App\Models\IssueApproval;
use App\Models\IssueInspection;
use App\Models\Payment;
use App\Models\PaymentLine;
use App\Models\Technician;
use App\Models\TechnicianPurchase;
use App\Models\TripStopIssue;
use Illuminate\Support\Collection;
use Illuminate\Testing\TestResponse;

/**
 * Editing an issue's records and a technician's purchases (docs/MAINTENANCE.md
 * §7): the old version is kept, marked mistaken, and points at the version
 * that replaced it; the new one says who edited it. The issue's status never
 * moves, and anything that named the old version follows the new one.
 */
class IssueRecordRevisionTest extends IssueWorkflowTestCase
{
    /** @return Collection<int, array<string, mixed>> */
    private function rows(TestResponse $response, string $key): Collection
    {
        return collect($response->json("data.{$key}"));
    }

    /** The live row, after checking the replaced one points at it. */
    private function edited(TestResponse $response, string $key, int $oldId): array
    {
        $rows = $this->rows($response, $key)->keyBy('id');
        $live = $rows->firstWhere('revision_of_id', $oldId);
        $this->assertNotNull($live, "no new version of {$key} #{$oldId}");
        $this->assertTrue($rows[$oldId]['mistaken']);
        $this->assertSame($live['id'], $rows[$oldId]['replaced_by_id']);
        $this->assertFalse($live['mistaken']);
        $this->assertSame('Dana Whitfield', $live['edited_by']['name']);

        return $live;
    }

    public function test_a_question_and_its_answer_are_edited_without_moving_the_issue(): void
    {
        $question = $this->act('info-requests', ['question' => 'Photo of the lable?'])->assertOk()->json('data.info_requests.0');
        $this->assertStatus(IssueStatus::WaitingOnStore);

        // No answer yet: the answer cannot be edited.
        $this->assertRefused($this->act("info-requests/{$question['id']}/edit", ['question' => 'Photo of the label?', 'answer' => 'x']), 'answer');

        $live = $this->edited($this->act("info-requests/{$question['id']}/edit", ['question' => 'Photo of the label?'])->assertOk(), 'info_requests', $question['id']);
        $this->assertSame('Photo of the label?', $live['question']);
        $this->assertStatus(IssueStatus::WaitingOnStore);

        $this->act("info-requests/{$live['id']}/answer", ['answer' => 'Sent by mail'])->assertOk();
        $answered = $this->rows($this->read(), 'info_requests')->firstWhere('id', $live['id']);

        $again = $this->edited($this->act("info-requests/{$live['id']}/edit", ['question' => 'Photo of the label?', 'answer' => 'Sent by email', 'answered_by_name' => 'Sara'])->assertOk(), 'info_requests', $live['id']);
        $this->assertSame('Sent by email', $again['answer']);
        $this->assertSame('Sara', $again['answered_by_name']);
        $this->assertSame($answered['answered_at'], $again['answered_at']);
        $this->assertSame($question['created_at'], $again['created_at']);

        // The replaced one can't be edited, and an edit that changes nothing is refused.
        $this->assertRefused($this->act("info-requests/{$question['id']}/edit", ['question' => 'x']));
        $this->assertRefused($this->act("info-requests/{$again['id']}/edit", ['question' => 'Photo of the label?', 'answer' => 'Sent by email', 'answered_by_name' => 'Sara']), 'question');
    }

    public function test_editing_an_inspection_moves_its_booking_approvals_and_payments_to_the_new_version(): void
    {
        $inspection = $this->act('inspections', ['technician_id' => $this->technician->id, 'scheduled_date' => '2026-11-05', 'inspection_fee' => '40'])
            ->assertOk()->json('data.inspections.0');

        // Before the result, only the fee may change.
        $this->assertRefused($this->act("inspections/{$inspection['id']}/edit", ['findings' => 'x']), 'findings');

        $this->act("inspections/{$inspection['id']}/result", ['findings' => 'Fan motr seized', 'estimated_cost' => '400'])->assertOk();
        $this->act('approvals', ['amount' => '400', 'decision' => 'approved', 'approver_name' => 'Pat Owner', 'inspection_id' => $inspection['id']])->assertOk();
        $payment = Payment::query()->create(['paid_at' => '2026-11-06', 'technician_id' => $this->technician->id]);
        PaymentLine::query()->create(['payment_id' => $payment->id, 'type' => 'inspection', 'store_id' => $this->store->id, 'amount' => 40, 'issue_inspection_id' => $inspection['id']]);
        $status = $this->issue->fresh()->status;

        $response = $this->act("inspections/{$inspection['id']}/edit", ['findings' => 'Fan motor seized', 'estimated_cost' => '450', 'inspection_fee' => '45'])->assertOk();
        $live = $this->edited($response, 'inspections', $inspection['id']);
        $this->assertSame('Fan motor seized', $live['findings']);
        $this->assertSame('450.00', $live['estimated_cost']);
        $this->assertSame('45.00', $live['inspection_fee']);
        $this->assertSame('done', $live['status']);
        $this->assertSame($status, $this->issue->fresh()->status);

        $this->assertSame($live['id'], Assignment::query()->where('kind', 'inspection')->value('issue_inspection_id'));
        $this->assertSame($live['id'], IssueApproval::query()->value('issue_inspection_id'));
        $this->assertSame($live['id'], PaymentLine::query()->value('issue_inspection_id'));
        // Only the live estimate counts.
        $response->assertJsonPath('data.costs.estimated', '450.00');
    }

    public function test_an_approval_is_edited_and_its_level_follows_the_amount(): void
    {
        $this->putStatus(IssueStatus::WaitingApproval);
        $approval = $this->act('approvals', ['amount' => '150', 'decision' => 'approved', 'approver_name' => 'Pat Owner'])->assertOk()->json('data.approvals.0');
        $this->assertStatus(IssueStatus::InReview);

        $live = $this->edited($this->act("approvals/{$approval['id']}/edit", ['amount' => '1500', 'decision' => 'approved', 'approver_name' => 'Board', 'note' => 'Signed at the meeting'])->assertOk(), 'approvals', $approval['id']);
        $this->assertSame('1500.00', $live['amount']);
        $this->assertSame('management', $live['level']);
        $this->assertSame('Board', $live['approver_name']);
        $this->assertSame($approval['decided_at'], $live['decided_at']);
        $this->assertStatus(IssueStatus::InReview);
    }

    public function test_editing_an_older_decision_does_not_make_it_the_latest(): void
    {
        $this->putStatus(IssueStatus::WaitingApproval);
        $first = $this->act('approvals', ['amount' => '150', 'decision' => 'approved', 'approver_name' => 'Pat Owner'])->assertOk()->json('data.approvals.0');
        $this->travel(1)->minutes();
        $this->act('approvals', ['amount' => '900', 'decision' => 'approved', 'approver_name' => 'Pat Owner'])->assertOk();

        // The older one gets a new, higher id; the latest is still the one decided last.
        $this->act("approvals/{$first['id']}/edit", ['amount' => '175', 'decision' => 'approved', 'approver_name' => 'Pat Owner'])
            ->assertOk()
            ->assertJsonPath('data.costs.approved', '900.00');
    }

    public function test_editing_a_booking_moves_it_to_the_right_technician_and_trip(): void
    {
        $this->act('schedule', ['technician_id' => $this->technician->id, 'date' => '2026-11-05'])->assertOk();
        $booking = $this->rows($this->read(), 'schedules')->first();
        $this->act("schedules/{$booking['id']}/move", ['date' => '2026-11-06', 'reason' => 'Store closed'])->assertOk();
        $oldTrip = Assignment::query()->findOrFail($booking['id'])->trip_id;

        $other = Technician::factory()->create(['name' => 'Lee Fixer']);
        $response = $this->act("schedules/{$booking['id']}/edit", [
            'technician_id' => $other->id, 'date' => '2026-11-07', 'time' => '09:00', 'time_to' => '11:00',
        ])->assertOk();
        $live = $this->edited($response, 'schedules', $booking['id']);

        $this->assertSame('Lee Fixer', $live['technician']['name']);
        $this->assertSame('2026-11-07', $live['date']);
        $this->assertSame('09:00', $live['time']);
        $this->assertNotSame($oldTrip, $live['trip_id']);
        // The reschedule follows the booking; the issue is on Lee's trip only.
        $this->assertCount(1, $live['delays']);
        $this->assertSame('Store closed', $live['delays'][0]['reason']);
        $this->assertSame(['Lee Fixer'], collect($response->json('data.technicians'))->pluck('name')->all());
        $this->assertFalse(TripStopIssue::query()->whereHas('stop', fn ($q) => $q->where('trip_id', $oldTrip))->exists());
        $this->assertTrue(TripStopIssue::query()->whereHas('stop', fn ($q) => $q->where('trip_id', $live['trip_id']))->where('ticket_issue_id', $this->issue->id)->exists());
        $this->assertStatus(IssueStatus::Scheduled);

        $this->assertRefused($this->act("schedules/{$live['id']}/edit", ['technician_id' => $other->id, 'date' => '2026-11-07', 'time' => '09:00', 'time_to' => '11:00']), 'date');
    }

    public function test_an_inspection_booking_edit_moves_the_inspection_too(): void
    {
        $this->act('inspections', ['technician_id' => $this->technician->id, 'scheduled_date' => '2026-11-05'])->assertOk();
        $booking = $this->rows($this->read(), 'schedules')->first();

        $this->act("schedules/{$booking['id']}/edit", ['date' => '2026-11-08', 'time' => '10:00'])->assertOk();

        $inspection = IssueInspection::query()->firstOrFail();
        $this->assertSame('2026-11-08', $inspection->scheduled_date->toDateString());
        $this->assertSame('10:00:00', $inspection->scheduled_time);
    }

    public function test_a_reschedule_reason_is_edited(): void
    {
        $this->act('schedule', ['technician_id' => $this->technician->id, 'date' => '2026-11-05'])->assertOk();
        $booking = $this->rows($this->read(), 'schedules')->first();
        $delay = $this->act("schedules/{$booking['id']}/move", ['date' => '2026-11-06', 'reason' => 'Stor closed'])->assertOk()->json('data.schedules.0.delays.0');

        $delays = collect($this->act("schedules/{$booking['id']}/delays/{$delay['id']}/edit", ['reason' => 'Store closed'])->assertOk()->json('data.schedules.0.delays'))->keyBy('id');
        $live = $delays->firstWhere('revision_of_id', $delay['id']);
        $this->assertSame('Store closed', $live['reason']);
        $this->assertSame('Dana Whitfield', $live['edited_by']['name']);
        $this->assertTrue($delays[$delay['id']]['mistaken']);
        $this->assertSame('2026-11-06', $live['new_date']);
    }

    public function test_a_warranty_is_edited_and_stays_on_its_issue(): void
    {
        $this->putStatus(IssueStatus::Scheduled);
        $warranty = $this->act('work-done', ['work_performed' => 'New fan motor', 'warranty' => ['body' => 'One yaer on the motor', 'expiry_date' => '2027-11-03']])
            ->assertOk()->json('data.warranties.0');

        $url = "/api/stores/{$this->store->store_number}/tickets/{$this->ticket->id}/warranties/{$warranty['id']}/edit";
        $response = $this->postJson($url, ['body' => 'One year on the motor', 'expiry_date' => '2027-12-03'], $this->headers())->assertOk();
        $live = $this->edited($response, 'warranties', $warranty['id']);
        $this->assertSame('2027-12-03', $live['expiry_date']);
        $this->assertStatus(IssueStatus::WorkDone);
    }

    public function test_a_purchase_is_edited_until_it_is_paid_back(): void
    {
        $purchase = $this->postJson('/api/technician-purchases', [
            'technician_id' => $this->technician->id, 'description' => 'Zip ties', 'total_cost' => '12', 'ticket_issue_id' => $this->issue->id,
        ], $this->headers())->assertCreated()->json('data');

        $edited = $this->postJson("/api/technician-purchases/{$purchase['id']}/edit", [
            'description' => 'Zip ties (100)', 'total_cost' => '14.50', 'ticket_issue_id' => $this->issue->id, 'supplier_name' => 'Hardware Hank',
        ], $this->headers())->assertOk()
            ->assertJsonPath('data.revision_of_id', $purchase['id'])
            ->assertJsonPath('data.edited_by.name', 'Dana Whitfield')
            ->assertJsonPath('data.supplier.name', 'Hardware Hank')
            ->assertJsonPath('data.technician.id', $this->technician->id)
            ->json('data');
        $this->assertTrue(TechnicianPurchase::query()->findOrFail($purchase['id'])->mistaken);

        // Only the live one is waiting to be paid back.
        $unpaid = $this->getJson("/api/technician-purchases?technician_id={$this->technician->id}&unpaid=1", $this->headers())->assertOk()->json('data');
        $this->assertSame([$edited['id']], array_column($unpaid, 'id'));

        $payment = Payment::query()->create(['paid_at' => '2026-11-06', 'technician_id' => $this->technician->id]);
        $line = PaymentLine::query()->create(['payment_id' => $payment->id, 'type' => 'other', 'store_id' => $this->store->id, 'amount' => 14.5]);
        TechnicianPurchase::query()->whereKey($edited['id'])->update(['payment_line_id' => $line->id]);

        $this->postJson("/api/technician-purchases/{$edited['id']}/edit", ['description' => 'x', 'total_cost' => '1'], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('status');
    }
}
