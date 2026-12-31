<?php

namespace Tests\Feature;

use App\Enums\IssueStatus;
use App\Models\Technician;
use App\Models\TicketIssue;
use App\Models\Trip;
use App\Models\User;
use App\Services\TripService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * A technician with an account opens his own trips signed in, with no link
 * (docs/MAINTENANCE.md §3 "Signed-in technicians").
 */
class MyTripTest extends TestCase
{
    use FakesAuthServer;
    use RefreshDatabase;

    private Technician $technician;

    private TicketIssue $issue;

    private Trip $trip;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Carbon::setTestNow('2026-11-02 08:00:00');
        $user = $this->fakeAuthServer();

        $this->technician = Technician::factory()->create(['name' => 'Sam Rivera']);
        $this->technician->forceFill(['user_id' => $user->id])->save();
        $this->issue = TicketIssue::factory()->create(['status' => IssueStatus::Scheduled->value, 'other_title' => 'Fryer leaking']);
        ['trip' => $this->trip, 'token' => $this->token] = $this->schedule($this->issue, $this->technician);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_he_sees_only_his_own_trips(): void
    {
        $this->schedule(TicketIssue::factory()->create(), Technician::factory()->create());

        $this->getJson('/api/my/trips', $this->headers())
            ->assertOk()
            ->assertJsonPath('technician.name', 'Sam Rivera')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->trip->id)
            ->assertJsonPath('data.0.stops.0.issues.0.title', 'Fryer leaking');
    }

    public function test_an_account_linked_to_nobody_has_no_trips(): void
    {
        $this->actAs(User::factory()->create());

        $this->getJson('/api/my/trips', $this->headers())->assertOk()->assertJsonPath('technician', null)->assertJsonPath('data', []);
        $this->getJson("/api/my/trips/{$this->trip->id}", $this->headers())->assertNotFound();
    }

    public function test_somebody_elses_trip_is_a_404_whatever_he_does(): void
    {
        ['trip' => $other] = $this->schedule(TicketIssue::factory()->create(), Technician::factory()->create());

        $this->getJson("/api/my/trips/{$other->id}", $this->headers())->assertNotFound();
        $this->postJson("/api/my/trips/{$other->id}/clock-in", [], $this->headers())->assertNotFound();
        $this->assertSame(0, $other->sessions()->count());
    }

    public function test_he_works_the_trip_signed_in_after_the_link_has_expired(): void
    {
        Carbon::setTestNow('2026-11-09 08:00:00');
        $this->getJson("/api/public/trips/{$this->token}")->assertStatus(410);

        $url = "/api/my/trips/{$this->trip->id}";
        $stop = $this->trip->stops()->firstOrFail()->id;

        $this->postJson("{$url}/clock-in", [], $this->headers())->assertCreated()->assertJsonPath('data.state', 'on_clock');
        $this->postJson("{$url}/stops/{$stop}/arrive", [], $this->headers())->assertSuccessful();
        $this->postJson("{$url}/stops/{$stop}/issues/{$this->issue->id}/done", ['work_performed' => 'New hose'], $this->headers())->assertSuccessful();
        $this->postJson("{$url}/stops/{$stop}/leave", [], $this->headers())->assertSuccessful();
        $this->postJson("{$url}/clock-out", [], $this->headers())->assertSuccessful()->assertJsonPath('data.on_clock', false);
    }

    public function test_a_closed_trip_opens_but_takes_no_changes(): void
    {
        $this->trip->update(['status' => 'closed']);
        $url = "/api/my/trips/{$this->trip->id}";

        $this->getJson($url, $this->headers())->assertOk();
        $this->postJson("{$url}/clock-in", [], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->getJson('/api/my/trips', $this->headers())->assertJsonPath('meta.total', 0);
        $this->getJson('/api/my/trips?status=closed', $this->headers())->assertJsonPath('meta.total', 1);
    }

    public function test_a_mistaken_trip_is_gone(): void
    {
        $this->trip->update(['mistaken' => true]);

        $this->getJson("/api/my/trips/{$this->trip->id}", $this->headers())->assertNotFound();
        $this->getJson('/api/my/trips', $this->headers())->assertJsonPath('meta.total', 0);
    }

    public function test_a_job_carries_the_ticket_without_its_private_notes(): void
    {
        $this->issue->update(['contact_name' => 'Rana', 'contact_phone' => '555-0100']);
        $this->issue->notes()->forceCreate(['body' => 'Parts are in the back room']);
        $this->issue->notes()->forceCreate(['body' => 'Do not pay before Friday', 'is_private' => true]);

        $details = $this->getJson("/api/my/trips/{$this->trip->id}", $this->headers())->assertOk()
            ->assertJsonPath('data.stops.0.issues.0.details.contact_name', 'Rana')
            ->json('data.stops.0.issues.0.details');

        $this->assertSame(['Parts are in the back room'], array_column($details['notes'], 'body'));
        $this->assertStringNotContainsString('Friday', json_encode($details));
    }

    public function test_an_account_is_linked_by_email_to_one_technician_only(): void
    {
        $account = User::factory()->create(['email' => 'lee@example.com']);
        $lee = Technician::factory()->create(['name' => 'Lee']);
        $other = Technician::factory()->create();

        $this->patchJson("/api/technicians/{$lee->id}", ['account_email' => 'Lee@Example.com'], $this->headers())
            ->assertOk()->assertJsonPath('data.user.email', 'lee@example.com');
        $this->assertSame($account->id, $lee->fresh()->user_id);

        $this->patchJson("/api/technicians/{$other->id}", ['account_email' => 'lee@example.com'], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('account_email');
        $this->patchJson("/api/technicians/{$other->id}", ['account_email' => 'nobody@example.com'], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('account_email');

        // Another edit leaves the link; null takes it off.
        $this->patchJson("/api/technicians/{$lee->id}", ['phone' => '555-0101'], $this->headers())->assertJsonPath('data.user.id', $account->id);
        $this->patchJson("/api/technicians/{$lee->id}", ['account_email' => null], $this->headers())->assertJsonPath('data.user', null);
    }

    public function test_the_ticket_shows_the_whole_visit(): void
    {
        $this->trip->update(['instructions' => 'Use the back door']);
        $this->trip->notes()->forceCreate(['body' => 'Van in the shop']);
        $this->postJson("/api/my/trips/{$this->trip->id}/clock-in", [], $this->headers())->assertCreated();

        $ticket = $this->issue->ticket;
        $visit = $this->getJson("/api/stores/{$ticket->store->store_number}/tickets/{$ticket->id}/issues/{$this->issue->id}", $this->headers())
            ->assertOk()->json('data.visits.0');

        $this->assertSame('Use the back door', $visit['instructions']);
        $this->assertCount(1, $visit['sessions']);
        $this->assertSame(['Van in the shop'], array_column($visit['trip_notes'], 'body'));
    }

    /** @return array{trip: Trip, token: string} */
    private function schedule(TicketIssue $issue, Technician $technician): array
    {
        $result = app(TripService::class)->scheduleIssue($issue, $technician, '2026-11-02', null, 'work', null, User::factory()->create());

        return ['trip' => $result['trip'], 'token' => $result['token']];
    }
}
